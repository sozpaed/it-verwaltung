<?php

declare(strict_types=1);

require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/users.php';

const DOCUMENT_TYPES = [
    'work_instruction' => 'Arbeitsanweisung',
    'service_overview' => 'System-/Dienstübersicht',
    'infrastructure_overview' => 'Infrastrukturübersicht',
];
const DOCUMENTATION_REVIEW_NOTICE_DAYS = 14;

function documentationModuleAvailable(PDO $database): bool
{
    $query = $database->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name IN ('documents', 'document_versions', 'document_target_groups')"
    );
    $count = (int) $query->fetchColumn();
    if ($count !== 0 && $count !== 3) {
        throw new RuntimeException('Das Schema für die IT-Dokumentation ist unvollständig.');
    }
    if ($count !== 3) {
        return false;
    }
    $engines = $database->query(
        "SELECT table_name, engine FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name IN ('documents', 'document_versions', 'document_target_groups')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach (['documents', 'document_versions', 'document_target_groups'] as $table) {
        if (($engines[$table] ?? null) !== 'InnoDB') {
            throw new RuntimeException('Die Dokumentationstabellen müssen InnoDB verwenden.');
        }
    }
    return documentationAccessAvailable($database);
}

function documentationValues(array $input): array
{
    $type = field($input, 'document_type', 40);
    if (!isset(DOCUMENT_TYPES[$type])) {
        throw new InvalidArgumentException('Bitte einen gültigen Dokumenttyp auswählen.');
    }
    $restricted = $input['is_restricted'] ?? '';
    if (!in_array($restricted, ['', '0', '1'], true)) {
        throw new InvalidArgumentException('Ungültige Dokumenteinstufung.');
    }

    return [
        'document_type' => $type,
        'title' => field($input, 'title', 180),
        'is_restricted' => $restricted === '1',
        'responsible_id' => settingId($input['responsible_id'] ?? null, true),
        'next_review_on' => dateField($input, 'next_review_on'),
        'markdown_content' => field($input, 'markdown_content', 100000),
    ];
}

function documentationNextReviewDate(array $input): string
{
    $nextReviewOn = dateField($input, 'next_review_on');
    if ($nextReviewOn === null || $nextReviewOn <= (new DateTimeImmutable('today'))->format('Y-m-d')) {
        throw new InvalidArgumentException('Der nächste Prüftermin muss in der Zukunft liegen.');
    }
    return $nextReviewOn;
}

function documentationFilterValues(array $input): array
{
    $search = field($input, 'dokumentation_suche', 150, false);
    $documentType = field($input, 'dokumentation_typ', 40, false);
    $review = field($input, 'dokumentation_pruefung', 10, false);
    $status = field($input, 'dokumentation_status', 10, false);
    if (($documentType !== '' && !isset(DOCUMENT_TYPES[$documentType]))
        || !in_array($review, ['', 'due', 'soon'], true)
        || !in_array($status, ['', 'active', 'archived', 'all'], true)) {
        throw new InvalidArgumentException('Ungültiger Dokumentfilter.');
    }

    return [
        'search' => $search,
        'document_type' => $documentType,
        'review' => $review,
        'status' => $status === '' ? 'active' : $status,
    ];
}

function documentationAccount(PDO $database, int $userId): ?array
{
    if (!documentationAccessAvailable($database)) {
        throw new RuntimeException('Dokumentationsrechte und Zielgruppen sind nicht eingerichtet.');
    }
    $query = $database->prepare(
        'SELECT id, can_manage_documentation, can_read_restricted_documents
         FROM app_users WHERE id = ? AND active = 1'
    );
    $query->execute([$userId]);
    $account = $query->fetch();
    if ($account === false) {
        return null;
    }
    $account['group_member'] = documentationGroupMember($database, $userId, 'it');
    return $account;
}

function documentationCanRead(PDO $database, int $userId, bool $restricted, bool $twoFactorComplete): bool
{
    $account = documentationAccount($database, $userId);
    if ($account === null || !$account['group_member']) {
        return false;
    }
    return !$restricted || restrictedDocumentationAccessAllowed($account, true, $twoFactorComplete);
}

function documentationCanManage(PDO $database, int $userId): bool
{
    $account = documentationAccount($database, $userId);
    return $account !== null && $account['group_member'] && (bool) $account['can_manage_documentation'];
}

function documentationResponsibleRows(PDO $database): array
{
    if (!documentationAccessAvailable($database)) {
        throw new RuntimeException('Dokumentationsrechte und Zielgruppen sind nicht eingerichtet.');
    }
    return $database->query(
        "SELECT u.id, u.username, u.can_read_restricted_documents FROM app_users u
         INNER JOIN documentation_group_members gm ON gm.user_id = u.id AND gm.group_key = 'it'
         WHERE u.active = 1 ORDER BY u.username"
    )->fetchAll();
}

function documentationValidateResponsible(PDO $database, int $responsibleId, bool $restricted): void
{
    $restrictedPermission = $restricted ? ' AND u.can_read_restricted_documents = 1' : '';
    $query = $database->prepare(
        "SELECT 1 FROM app_users u
         INNER JOIN documentation_group_members gm ON gm.user_id = u.id AND gm.group_key = 'it'
         WHERE u.id = ? AND u.active = 1" . $restrictedPermission . ' FOR UPDATE'
    );
    $query->execute([$responsibleId]);
    if (!$query->fetchColumn()) {
        throw new InvalidArgumentException($restricted
            ? 'Für ein eingeschränktes Dokument muss die verantwortliche Person aktives IT-Mitglied mit Leserecht für eingeschränkte Dokumente sein.'
            : 'Die verantwortliche Person muss ein aktives Mitglied der IT-Zielgruppe sein.');
    }
}

function documentationRequireManager(PDO $database, int $actorId, bool $restricted, bool $twoFactorComplete): void
{
    if (!documentationCanManage($database, $actorId)) {
        throw new RuntimeException('Das Dokumentationsbearbeitungsrecht und die IT-Gruppenmitgliedschaft sind erforderlich.');
    }
    if ($restricted && !documentationCanRead($database, $actorId, true, $twoFactorComplete)) {
        throw new RuntimeException('Eingeschränkte Dokumente erfordern ein separates Leserecht und abgeschlossene 2FA.');
    }
}

function documentationInsertVersion(
    PDO $database,
    int $documentId,
    int $versionNumber,
    array $values,
    int $actorId
): void {
    $insert = $database->prepare(
        'INSERT INTO document_versions
            (document_id, version_number, title, document_type, is_restricted,
             responsible_id, next_review_on, markdown_content, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insert->execute([
        $documentId,
        $versionNumber,
        $values['title'],
        $values['document_type'],
        $values['is_restricted'] ? 1 : 0,
        $values['responsible_id'],
        $values['next_review_on'],
        $values['markdown_content'],
        $actorId,
    ]);
}

function documentationCreate(PDO $database, int $actorId, bool $twoFactorComplete, array $input): array
{
    if (!documentationModuleAvailable($database)) {
        throw new RuntimeException('Das Dokumentationsmodul ist noch nicht eingerichtet.');
    }
    $values = documentationValues($input);
    documentationRequireManager($database, $actorId, $values['is_restricted'], $twoFactorComplete);

    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        documentationValidateResponsible($database, $values['responsible_id'], $values['is_restricted']);
        $insert = $database->prepare(
            'INSERT INTO documents
                (document_type, title, is_restricted, responsible_id, next_review_on,
                 created_by, current_version)
             VALUES (?, ?, ?, ?, ?, ?, 1)'
        );
        $insert->execute([
            $values['document_type'],
            $values['title'],
            $values['is_restricted'] ? 1 : 0,
            $values['responsible_id'],
            $values['next_review_on'],
            $actorId,
        ]);
        $documentId = (int) $database->lastInsertId();
        $target = $database->prepare(
            'INSERT INTO document_target_groups (document_id, group_key) VALUES (?, \'it\')'
        );
        $target->execute([$documentId]);
        documentationInsertVersion($database, $documentId, 1, $values, $actorId);
        if ($ownsTransaction) {
            $database->commit();
        }
        return ['id' => $documentId, 'version_number' => 1, 'document_type' => $values['document_type'],
            'is_restricted' => $values['is_restricted']];
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function documentationGet(PDO $database, int $documentId, int $userId, bool $twoFactorComplete): array
{
    if (!documentationModuleAvailable($database)) {
        throw new RuntimeException('Das Dokumentationsmodul ist noch nicht eingerichtet.');
    }
    $query = $database->prepare(
        "SELECT d.id, d.document_type, d.title, d.is_restricted, d.responsible_id, d.archived_at,
                d.next_review_on, d.current_version, v.markdown_content,
                responsible.username AS responsible_name, author.username AS author_name,
                v.created_at AS version_created_at
         FROM documents d
         INNER JOIN document_target_groups target ON target.document_id = d.id AND target.group_key = 'it'
         INNER JOIN document_versions v ON v.document_id = d.id AND v.version_number = d.current_version
         LEFT JOIN app_users responsible ON responsible.id = d.responsible_id
         LEFT JOIN app_users author ON author.id = v.created_by
         WHERE d.id = ?"
    );
    $query->execute([$documentId]);
    $document = $query->fetch();
    if ($document === false || !documentationCanRead($database, $userId, (bool) $document['is_restricted'], $twoFactorComplete)) {
        throw new InvalidArgumentException('Dokument nicht gefunden.');
    }
    return $document;
}

function documentationRows(
    PDO $database,
    int $userId,
    bool $twoFactorComplete,
    array $filters = []
): array
{
    if (!documentationModuleAvailable($database)) {
        throw new RuntimeException('Das Dokumentationsmodul ist noch nicht eingerichtet.');
    }
    $account = documentationAccount($database, $userId);
    if ($account === null || !$account['group_member']) {
        throw new RuntimeException('Die IT-Gruppenmitgliedschaft ist erforderlich.');
    }
    $restrictedAllowed = restrictedDocumentationAccessAllowed($account, true, $twoFactorComplete);
    $conditions = ['(d.is_restricted = 0 OR ? = 1)'];
    $parameters = [$restrictedAllowed ? 1 : 0];
    $status = $filters['status'] ?? 'active';
    if (!in_array($status, ['active', 'archived', 'all'], true)) {
        throw new InvalidArgumentException('Ungültiger Dokumentfilter.');
    }
    if ($status === 'active') {
        $conditions[] = 'd.archived_at IS NULL';
    } elseif ($status === 'archived') {
        $conditions[] = 'd.archived_at IS NOT NULL';
    }
    if (($filters['search'] ?? '') !== '') {
        $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['search']) . '%';
        $conditions[] = "(d.title LIKE ? ESCAPE '!' OR v.markdown_content LIKE ? ESCAPE '!')";
        array_push($parameters, $pattern, $pattern);
    }
    if (($filters['document_type'] ?? '') !== '') {
        $conditions[] = 'd.document_type = ?';
        $parameters[] = $filters['document_type'];
    }
    if (($filters['review'] ?? '') !== '') {
        $today = new DateTimeImmutable('today');
        if ($filters['review'] === 'due') {
            $conditions[] = 'd.next_review_on <= ?';
            $parameters[] = $today->format('Y-m-d');
        } elseif ($filters['review'] === 'soon') {
            $conditions[] = 'd.next_review_on > ? AND d.next_review_on <= ?';
            $parameters[] = $today->format('Y-m-d');
            $parameters[] = $today->modify('+' . DOCUMENTATION_REVIEW_NOTICE_DAYS . ' days')->format('Y-m-d');
        } else {
            throw new InvalidArgumentException('Ungültiger Dokumentfilter.');
        }
    }
    $query = $database->prepare(
        "SELECT d.id, d.document_type, d.title, d.is_restricted, d.archived_at, d.next_review_on,
                d.current_version, responsible.username AS responsible_name
         FROM documents d
         INNER JOIN document_target_groups target ON target.document_id = d.id AND target.group_key = 'it'
         INNER JOIN document_versions v ON v.document_id = d.id AND v.version_number = d.current_version
         LEFT JOIN app_users responsible ON responsible.id = d.responsible_id
         WHERE " . implode(' AND ', $conditions) . "
         ORDER BY d.title, d.id"
    );
    $query->execute($parameters);
    return $query->fetchAll();
}

function documentationSetArchived(
    PDO $database,
    int $documentId,
    int $actorId,
    bool $twoFactorComplete,
    bool $archived
): array {
    if (!documentationModuleAvailable($database)) {
        throw new RuntimeException('Das Dokumentationsmodul ist noch nicht eingerichtet.');
    }
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $query = $database->prepare(
            "SELECT d.is_restricted, d.archived_at, d.responsible_id
             FROM documents d
             INNER JOIN document_target_groups target
                ON target.document_id = d.id AND target.group_key = 'it'
             WHERE d.id = ? FOR UPDATE"
        );
        $query->execute([$documentId]);
        $document = $query->fetch();
        if ($document === false
            || !documentationCanRead($database, $actorId, (bool) $document['is_restricted'], $twoFactorComplete)) {
            throw new InvalidArgumentException('Dokument nicht gefunden.');
        }
        documentationRequireManager(
            $database,
            $actorId,
            (bool) $document['is_restricted'],
            $twoFactorComplete
        );
        $currentlyArchived = $document['archived_at'] !== null;
        if ($currentlyArchived === $archived) {
            throw new InvalidArgumentException($archived
                ? 'Das Dokument ist bereits archiviert.'
                : 'Das Dokument ist nicht archiviert.');
        }
        if (!$archived) {
            documentationValidateResponsible(
                $database,
                (int) $document['responsible_id'],
                (bool) $document['is_restricted']
            );
            $update = $database->prepare('UPDATE documents SET archived_at = NULL WHERE id = ?');
        } else {
            $update = $database->prepare(
                'UPDATE documents SET archived_at = CURRENT_TIMESTAMP(6) WHERE id = ?'
            );
        }
        $update->execute([$documentId]);
        if ($ownsTransaction) {
            $database->commit();
        }
        return ['id' => $documentId, 'archived' => $archived];
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function documentationReviewReminders(PDO $database, int $userId, bool $twoFactorComplete): array
{
    if (!documentationModuleAvailable($database)) {
        return [];
    }
    $account = documentationAccount($database, $userId);
    if ($account === null || !$account['group_member']) {
        return [];
    }
    $throughDate = (new DateTimeImmutable('today'))
        ->modify('+' . DOCUMENTATION_REVIEW_NOTICE_DAYS . ' days')
        ->format('Y-m-d');
    $restrictedAllowed = restrictedDocumentationAccessAllowed($account, true, $twoFactorComplete);
    $query = $database->prepare(
        "SELECT d.id, d.title, d.document_type, d.is_restricted, d.next_review_on
         FROM documents d
         INNER JOIN document_target_groups target
            ON target.document_id = d.id AND target.group_key = 'it'
         INNER JOIN document_versions v
            ON v.document_id = d.id AND v.version_number = d.current_version
         WHERE d.responsible_id = ? AND d.archived_at IS NULL
           AND d.next_review_on <= ? AND (d.is_restricted = 0 OR ? = 1)
         ORDER BY d.next_review_on, d.title, d.id"
    );
    $query->execute([$userId, $throughDate, $restrictedAllowed ? 1 : 0]);
    $today = new DateTimeImmutable('today');
    $rows = $query->fetchAll();
    foreach ($rows as &$row) {
        $row['days_until'] = (int) $today
            ->diff(new DateTimeImmutable((string) $row['next_review_on']))
            ->format('%r%a');
    }
    unset($row);
    return $rows;
}

function documentationConfirmReview(
    PDO $database,
    int $documentId,
    int $actorId,
    bool $twoFactorComplete,
    array $input
): array {
    if (!documentationModuleAvailable($database)) {
        throw new RuntimeException('Das Dokumentationsmodul ist noch nicht eingerichtet.');
    }
    $nextReviewOn = documentationNextReviewDate($input);

    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $query = $database->prepare(
            "SELECT d.current_version, d.responsible_id, d.is_restricted,
                    d.title, d.document_type, d.next_review_on, v.markdown_content
             FROM documents d
             INNER JOIN document_target_groups target
                ON target.document_id = d.id AND target.group_key = 'it'
             INNER JOIN document_versions v
                ON v.document_id = d.id AND v.version_number = d.current_version
             WHERE d.id = ? AND d.archived_at IS NULL FOR UPDATE"
        );
        $query->execute([$documentId]);
        $document = $query->fetch();
        if ($document === false || (int) $document['responsible_id'] !== $actorId
            || !documentationCanRead($database, $actorId, (bool) $document['is_restricted'], $twoFactorComplete)) {
            throw new InvalidArgumentException('Dokument nicht gefunden.');
        }

        $versionNumber = (int) $document['current_version'] + 1;
        $values = [
            'document_type' => $document['document_type'],
            'title' => $document['title'],
            'is_restricted' => (bool) $document['is_restricted'],
            'responsible_id' => $actorId,
            'next_review_on' => $nextReviewOn,
            'markdown_content' => $document['markdown_content'],
        ];
        $update = $database->prepare(
            'UPDATE documents SET next_review_on = ?, current_version = ? WHERE id = ?'
        );
        $update->execute([$nextReviewOn, $versionNumber, $documentId]);
        documentationInsertVersion($database, $documentId, $versionNumber, $values, $actorId);
        if ($ownsTransaction) {
            $database->commit();
        }
        return ['id' => $documentId, 'version_number' => $versionNumber, 'next_review_on' => $nextReviewOn];
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function documentationUpdate(
    PDO $database,
    int $documentId,
    int $actorId,
    bool $twoFactorComplete,
    array $input
): array {
    if (!documentationModuleAvailable($database)) {
        throw new RuntimeException('Das Dokumentationsmodul ist noch nicht eingerichtet.');
    }
    $values = documentationValues($input);
    documentationRequireManager($database, $actorId, $values['is_restricted'], $twoFactorComplete);

    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $query = $database->prepare(
            "SELECT d.current_version, d.is_restricted FROM documents d
             INNER JOIN document_target_groups target
                ON target.document_id = d.id AND target.group_key = 'it'
             WHERE d.id = ? AND d.archived_at IS NULL FOR UPDATE"
        );
        $query->execute([$documentId]);
        $document = $query->fetch();
        if ($document === false
            || !documentationCanRead($database, $actorId, (bool) $document['is_restricted'], $twoFactorComplete)) {
            throw new InvalidArgumentException('Dokument nicht gefunden.');
        }
        documentationValidateResponsible($database, $values['responsible_id'], $values['is_restricted']);
        $versionNumber = (int) $document['current_version'] + 1;
        $update = $database->prepare(
            'UPDATE documents SET document_type = ?, title = ?, is_restricted = ?,
             responsible_id = ?, next_review_on = ?, current_version = ? WHERE id = ?'
        );
        $update->execute([
            $values['document_type'], $values['title'], $values['is_restricted'] ? 1 : 0,
            $values['responsible_id'], $values['next_review_on'], $versionNumber, $documentId,
        ]);
        documentationInsertVersion($database, $documentId, $versionNumber, $values, $actorId);
        if ($ownsTransaction) {
            $database->commit();
        }
        return ['id' => $documentId, 'version_number' => $versionNumber,
            'document_type' => $values['document_type'], 'is_restricted' => $values['is_restricted']];
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function documentationVersions(PDO $database, int $documentId, int $userId, bool $twoFactorComplete): array
{
    $document = documentationGet($database, $documentId, $userId, $twoFactorComplete);
    $account = documentationAccount($database, $userId);
    if ($account === null) {
        throw new RuntimeException('Das Benutzerkonto ist nicht mehr aktiv.');
    }
    $restrictedAllowed = restrictedDocumentationAccessAllowed($account, true, $twoFactorComplete);
    $query = $database->prepare(
        'SELECT v.version_number, v.title, v.document_type, v.is_restricted,
                v.responsible_id, v.next_review_on, v.created_at, author.username AS author_name
         FROM document_versions v
         LEFT JOIN app_users author ON author.id = v.created_by
         WHERE v.document_id = ? AND (v.is_restricted = 0 OR ? = 1)
         ORDER BY v.version_number DESC'
    );
    $query->execute([$documentId, $restrictedAllowed ? 1 : 0]);
    return $query->fetchAll();
}

function documentationGetVersion(
    PDO $database,
    int $documentId,
    int $versionNumber,
    int $userId,
    bool $twoFactorComplete
): array {
    documentationGet($database, $documentId, $userId, $twoFactorComplete);
    $query = $database->prepare(
        'SELECT v.version_number, v.title, v.document_type, v.is_restricted,
                v.responsible_id, v.next_review_on, v.markdown_content, v.created_at,
                author.username AS author_name
         FROM document_versions v
         LEFT JOIN app_users author ON author.id = v.created_by
         WHERE v.document_id = ? AND v.version_number = ?'
    );
    $query->execute([$documentId, $versionNumber]);
    $version = $query->fetch();
    if ($version === false
        || !documentationCanRead($database, $userId, (bool) $version['is_restricted'], $twoFactorComplete)) {
        throw new InvalidArgumentException('Dokumentfassung nicht gefunden.');
    }
    return $version;
}

function documentationRestoreVersion(
    PDO $database,
    int $documentId,
    int $versionNumber,
    int $actorId,
    bool $twoFactorComplete
): array {
    if (!documentationModuleAvailable($database)) {
        throw new RuntimeException('Das Dokumentationsmodul ist noch nicht eingerichtet.');
    }
    documentationRequireManager($database, $actorId, false, $twoFactorComplete);
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $documentQuery = $database->prepare(
            "SELECT d.current_version, d.is_restricted FROM documents d
             INNER JOIN document_target_groups target
                ON target.document_id = d.id AND target.group_key = 'it'
             WHERE d.id = ? AND d.archived_at IS NULL FOR UPDATE"
        );
        $documentQuery->execute([$documentId]);
        $document = $documentQuery->fetch();
        if ($document === false
            || !documentationCanRead($database, $actorId, (bool) $document['is_restricted'], $twoFactorComplete)) {
            throw new InvalidArgumentException('Dokument nicht gefunden.');
        }
        $versionQuery = $database->prepare(
            'SELECT title, document_type, is_restricted, responsible_id, next_review_on, markdown_content
             FROM document_versions WHERE document_id = ? AND version_number = ?'
        );
        $versionQuery->execute([$documentId, $versionNumber]);
        $values = $versionQuery->fetch();
        if ($values === false
            || !documentationCanRead($database, $actorId, (bool) $values['is_restricted'], $twoFactorComplete)) {
            throw new InvalidArgumentException('Dokumentfassung nicht gefunden.');
        }
        documentationRequireManager($database, $actorId, (bool) $values['is_restricted'], $twoFactorComplete);
        documentationValidateResponsible(
            $database,
            (int) $values['responsible_id'],
            (bool) $values['is_restricted']
        );
        $newVersion = (int) $document['current_version'] + 1;
        $update = $database->prepare(
            'UPDATE documents SET document_type = ?, title = ?, is_restricted = ?,
             responsible_id = ?, next_review_on = ?, current_version = ? WHERE id = ?'
        );
        $update->execute([
            $values['document_type'], $values['title'], $values['is_restricted'] ? 1 : 0,
            $values['responsible_id'], $values['next_review_on'], $newVersion, $documentId,
        ]);
        documentationInsertVersion($database, $documentId, $newVersion, $values, $actorId);
        if ($ownsTransaction) {
            $database->commit();
        }
        return ['id' => $documentId, 'version_number' => $newVersion,
            'restored_version' => $versionNumber, 'document_type' => $values['document_type'],
            'is_restricted' => (bool) $values['is_restricted']];
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}
