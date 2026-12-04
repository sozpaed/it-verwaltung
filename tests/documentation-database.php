<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/documentation.php';

$configPath = getenv('ITDOKU_2FA_TEST_CONFIG');
if (!is_string($configPath) || !is_file($configPath)) {
    throw new RuntimeException('ITDOKU_2FA_TEST_CONFIG muss auf eine isolierte Testdatenbank zeigen.');
}
$config = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($config) || !is_int($config['port'] ?? null) || $config['port'] < 1
    || $config['port'] > 65535 || $config['port'] === 3307 || !is_string($config['password'] ?? null)) {
    throw new RuntimeException('Ungültige isolierte Testdatenbankkonfiguration.');
}
$database = new PDO(
    'mysql:host=127.0.0.1;port=' . $config['port'] . ';dbname=itdoku_2fa_test;charset=utf8mb4',
    'itdoku_test',
    $config['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false]
);
if ($database->query('SELECT DATABASE()')->fetchColumn() !== 'itdoku_2fa_test') {
    throw new RuntimeException('Unerwartete Testdatenbank.');
}
if (!documentationModuleAvailable($database)) {
    echo "Dokumentations-Datenbanktests übersprungen: Dokumentationsmigration fehlt.\n";
    exit;
}

function expectDocumentationDatabase(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectDocumentationDatabaseException(string $class, callable $action): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        if (!$exception instanceof $class) {
            throw $exception;
        }
        return;
    }
    throw new RuntimeException('Die erwartete Dokumentations-Ausnahme ist ausgeblieben.');
}

$suffix = bin2hex(random_bytes(8));
$database->beginTransaction();
try {
    $manager = createUser($database, 'doc-manager-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team', false, false, false, false, false, true, true);
    $admin = createUser($database, 'doc-admin-' . $suffix, bin2hex(random_bytes(16)),
        true, false, false, 'it_team', false, false, false, false, false, true, true);
    $editor = createUser($database, 'doc-editor-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team', false, false, false, false, false, true, false);
    $outsider = createUser($database, 'doc-outsider-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team');
    $reviewer = createUser($database, 'doc-reviewer-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team');
    $membership = $database->prepare(
        'INSERT INTO documentation_group_members (group_key, user_id) VALUES (\'it\', ?)'
    );
    $membership->execute([$manager]);
    $membership->execute([$admin]);
    $membership->execute([$editor]);
    $membership->execute([$reviewer]);

    $publicInput = [
        'document_type' => 'work_instruction',
        'title' => 'Testanweisung ' . $suffix,
        'is_restricted' => '0',
        'responsible_id' => (string) $manager,
        'next_review_on' => '2027-01-15',
        'markdown_content' => "# Erste Fassung\n\nNur intern.",
    ];
    $public = documentationCreate($database, $manager, true, $publicInput);
    $restrictedInput = $publicInput;
    $restrictedInput['title'] = 'Eingeschränkt ' . $suffix;
    $restrictedInput['is_restricted'] = '1';
    $restricted = documentationCreate($database, $manager, true, $restrictedInput);
    $publicSearch = documentationRows($database, $manager, true, documentationFilterValues([
        'dokumentation_suche' => 'Nur intern',
    ]));
    expectDocumentationDatabase(count($publicSearch) === 1 && (int) $publicSearch[0]['id'] === $public['id'],
        'Die Volltextsuche findet den Markdown-Inhalt nicht gezielt.');
    $restrictedSearch = documentationRows($database, $editor, false, documentationFilterValues([
        'dokumentation_suche' => 'Eingeschränkt',
    ]));
    expectDocumentationDatabase($restrictedSearch === [],
        'Die Volltextsuche zeigt eingeschränkte Dokumente ohne Leserecht an.');
    $literalWildcardSearch = documentationRows($database, $manager, true, documentationFilterValues([
        'dokumentation_suche' => '%',
    ]));
    expectDocumentationDatabase($literalWildcardSearch === [],
        'Suchplatzhalter werden nicht als normale Suchzeichen behandelt.');
    $restrictedInput['responsible_id'] = (string) $reviewer;
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => documentationCreate($database, $manager, true, $restrictedInput));
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => setDocumentationPermissions($database, $admin, $manager, false, false));
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => setDocumentationGroupMembership($database, $admin, $manager, 'it', false));
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => deactivateUserAccount($database, $admin, $manager));

    $editorRows = documentationRows($database, $editor, false);
    expectDocumentationDatabase(count($editorRows) === 1 && (int) $editorRows[0]['id'] === $public['id'],
        'Ein IT-Mitglied ohne Leserecht sieht eingeschränkte Dokumente.');
    expectDocumentationDatabase(count(documentationRows($database, $manager, true)) === 2,
        'Ein berechtigter Nutzer sieht nicht alle Dokumente.');
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => documentationGet($database, $restricted['id'], $editor, true));
    expectDocumentationDatabaseException(RuntimeException::class,
        fn () => documentationRows($database, $outsider, true));
    expectDocumentationDatabaseException(RuntimeException::class,
        fn () => documentationCreate($database, $outsider, true, $publicInput));

    $reviewInput = $publicInput;
    $reviewInput['title'] = 'Prüfung ' . $suffix;
    $reviewInput['responsible_id'] = (string) $reviewer;
    $reviewInput['next_review_on'] = (new DateTimeImmutable('today'))->modify('+14 days')->format('Y-m-d');
    $reviewDocument = documentationCreate($database, $manager, true, $reviewInput);
    $laterInput = $reviewInput;
    $laterInput['title'] .= ' später';
    $laterInput['document_type'] = 'service_overview';
    $laterInput['next_review_on'] = (new DateTimeImmutable('today'))->modify('+15 days')->format('Y-m-d');
    $laterDocument = documentationCreate($database, $manager, true, $laterInput);
    $dueInput = $reviewInput;
    $dueInput['title'] .= ' überfällig';
    $dueInput['next_review_on'] = (new DateTimeImmutable('today'))->modify('-1 day')->format('Y-m-d');
    $dueDocument = documentationCreate($database, $manager, true, $dueInput);
    $soonRows = documentationRows($database, $reviewer, false, documentationFilterValues([
        'dokumentation_pruefung' => 'soon',
    ]));
    $dueRows = documentationRows($database, $reviewer, false, documentationFilterValues([
        'dokumentation_pruefung' => 'due',
    ]));
    $typeRows = documentationRows($database, $reviewer, false, documentationFilterValues([
        'dokumentation_typ' => 'service_overview',
    ]));
    expectDocumentationDatabase(count($soonRows) === 1 && (int) $soonRows[0]['id'] === $reviewDocument['id']
        && count($dueRows) === 1 && (int) $dueRows[0]['id'] === $dueDocument['id']
        && count($typeRows) === 1 && (int) $typeRows[0]['id'] === $laterDocument['id'],
        'Dokumenttyp- oder Prüffälligkeitsfilter liefern falsche Ergebnisse.');
    $reviewReminders = documentationReviewReminders($database, $reviewer, false);
    $reminderById = array_column($reviewReminders, null, 'id');
    expectDocumentationDatabase(isset($reminderById[$reviewDocument['id']])
        && (int) $reminderById[$reviewDocument['id']]['days_until'] === 14
        && !isset($reminderById[$laterDocument['id']]),
        'Dashboardhinweise werden nicht exakt ab 14 Tagen vor dem Prüftermin angezeigt.');
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => documentationConfirmReview($database, $reviewDocument['id'], $editor, false, [
            'next_review_on' => (new DateTimeImmutable('today'))->modify('+12 months')->format('Y-m-d'),
        ]));
    $newReviewDate = (new DateTimeImmutable('today'))->modify('+12 months')->format('Y-m-d');
    $reviewed = documentationConfirmReview($database, $reviewDocument['id'], $reviewer, false, [
        'next_review_on' => $newReviewDate,
    ]);
    $reviewedDocument = documentationGet($database, $reviewDocument['id'], $reviewer, false);
    expectDocumentationDatabase($reviewed['version_number'] === 2
        && $reviewedDocument['next_review_on'] === $newReviewDate
        && $reviewedDocument['markdown_content'] === $reviewInput['markdown_content']
        && $reviewedDocument['author_name'] === 'doc-reviewer-' . $suffix,
        'Die Prüfung wurde nicht als neue Fassung mit unverändertem Inhalt gespeichert.');
    $remindersAfterReview = array_map('intval', array_column(
        documentationReviewReminders($database, $reviewer, false), 'id'
    ));
    expectDocumentationDatabase(!in_array($reviewDocument['id'], $remindersAfterReview, true),
        'Ein bestätigtes Dokument wird weiterhin als fällig angezeigt.');

    $updatedInput = $publicInput;
    $updatedInput['title'] .= ' aktualisiert';
    $updatedInput['markdown_content'] = "# Zweite Fassung\n\nÄnderung.";
    $updated = documentationUpdate($database, $public['id'], $editor, false, $updatedInput);
    expectDocumentationDatabase($updated['version_number'] === 2,
        'Eine Bearbeitung hat keine neue Version erzeugt.');
    $versionRows = documentationVersions($database, $public['id'], $editor, false);
    expectDocumentationDatabase(count($versionRows) === 2
        && (int) $versionRows[0]['version_number'] === 2
        && (int) $versionRows[1]['version_number'] === 1,
        'Die Versionshistorie ist unvollständig oder falsch sortiert.');
    $priorVersion = documentationGetVersion($database, $public['id'], 1, $editor, false);
    expectDocumentationDatabase($priorVersion['markdown_content'] === $publicInput['markdown_content'],
        'Eine frühere Dokumentfassung kann nicht gelesen werden.');

    $restored = documentationRestoreVersion($database, $public['id'], 1, $editor, false);
    $current = documentationGet($database, $public['id'], $editor, false);
    expectDocumentationDatabase($restored['version_number'] === 3
        && (int) $current['current_version'] === 3
        && $current['markdown_content'] === $publicInput['markdown_content'],
        'Die Wiederherstellung hat die gewählte Fassung nicht als neue Version angelegt.');
    expectDocumentationDatabase(count(documentationVersions($database, $public['id'], $editor, false)) === 3,
        'Die Wiederherstellung hat frühere Versionen nicht erhalten.');

    $versionsBeforeArchive = documentationVersions($database, $public['id'], $manager, false);
    $archived = documentationSetArchived($database, $public['id'], $manager, false, true);
    $archivedDocument = documentationGet($database, $public['id'], $manager, false);
    $archivedRows = documentationRows($database, $manager, false, documentationFilterValues([
        'dokumentation_status' => 'archived',
    ]));
    $allRows = documentationRows($database, $manager, false, documentationFilterValues([
        'dokumentation_status' => 'all',
    ]));
    $activeRows = documentationRows($database, $manager, false);
    expectDocumentationDatabase($archived['archived']
        && $archivedDocument['archived_at'] !== null
        && count($versionsBeforeArchive) === count(documentationVersions($database, $public['id'], $manager, false))
        && count(array_filter($archivedRows, static fn (array $row): bool =>
            (int) $row['id'] === $public['id'])) === 1
        && count(array_filter($allRows, static fn (array $row): bool =>
            (int) $row['id'] === $public['id'])) === 1
        && count(array_filter($activeRows, static fn (array $row): bool =>
            (int) $row['id'] === $public['id'])) === 0,
        'Die Archivierung hat Fassungen entfernt oder Dokumentfilter nicht aktualisiert.');
    expectDocumentationDatabase(documentationGetVersion(
        $database, $public['id'], 1, $manager, false
    )['markdown_content'] === $publicInput['markdown_content'],
        'Eine archivierte Fassung kann nicht mehr gelesen werden.');
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => documentationUpdate($database, $public['id'], $manager, false, $updatedInput));
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => documentationRestoreVersion($database, $public['id'], 1, $manager, false));
    expectDocumentationDatabaseException(RuntimeException::class,
        fn () => documentationSetArchived($database, $public['id'], $editor, false, true));

    $unarchived = documentationSetArchived($database, $public['id'], $manager, false, false);
    $restoredDocument = documentationGet($database, $public['id'], $manager, false);
    expectDocumentationDatabase(!$unarchived['archived'] && $restoredDocument['archived_at'] === null
        && count(documentationRows($database, $manager, false)) === count($activeRows) + 1,
        'Ein archiviertes Dokument wurde nicht inklusive Historie wiederhergestellt.');

    documentationSetArchived($database, $restricted['id'], $manager, true, true);
    expectDocumentationDatabase(documentationRows($database, $editor, false, documentationFilterValues([
        'dokumentation_status' => 'archived',
    ])) === [],
        'Die Archivübersicht umgeht das Leserecht für eingeschränkte Dokumente.');
    expectDocumentationDatabaseException(InvalidArgumentException::class,
        fn () => documentationGet($database, $restricted['id'], $editor, true));
    documentationSetArchived($database, $restricted['id'], $manager, true, false);

    $archivedReviewInput = $reviewInput;
    $archivedReviewInput['title'] .= ' archiviert';
    $archivedReviewInput['next_review_on'] = (new DateTimeImmutable('today'))->modify('+7 days')->format('Y-m-d');
    $archivedReviewDocument = documentationCreate($database, $manager, true, $archivedReviewInput);
    documentationSetArchived($database, $archivedReviewDocument['id'], $manager, false, true);
    $archivedReminderIds = array_map('intval', array_column(
        documentationReviewReminders($database, $reviewer, false), 'id'
    ));
    expectDocumentationDatabase(!in_array($archivedReviewDocument['id'], $archivedReminderIds, true),
        'Archivierte Dokumente erscheinen weiterhin in den Prüfhinweisen.');
    documentationSetArchived($database, $archivedReviewDocument['id'], $manager, false, false);
    $activeReminderIds = array_map('intval', array_column(
        documentationReviewReminders($database, $reviewer, false), 'id'
    ));
    expectDocumentationDatabase(in_array($archivedReviewDocument['id'], $activeReminderIds, true),
        'Wiederhergestellte Dokumente erscheinen nicht wieder in den Prüfhinweisen.');
} finally {
    if ($database->inTransaction()) {
        $database->rollBack();
    }
}

echo "Dokumentations-Datenbanktests erfolgreich.\n";
