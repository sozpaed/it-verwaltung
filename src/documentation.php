<?php

declare(strict_types=1);

require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/licenses.php';
require_once __DIR__ . '/tickets.php';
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

function documentationDeviceLinksAvailable(PDO $database): bool
{
    $query = $database->query(
        "SELECT engine FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'document_device_links'"
    );
    $engine = $query->fetchColumn();
    if ($engine === false) {
        return false;
    }
    if ($engine !== 'InnoDB') {
        throw new RuntimeException('Die Tabelle für Dokument-Geräteverknüpfungen muss InnoDB verwenden.');
    }
    return true;
}

function documentationRequireInventoryRead(PDO $database, int $userId): void
{
    if (!inventoryAccessPermissionsAvailable($database)) {
        throw new RuntimeException('Inventarberechtigungen sind nicht eingerichtet.');
    }
    $query = $database->prepare('SELECT can_read_inventory FROM app_users WHERE id = ? AND active = 1');
    $query->execute([$userId]);
    if (!(bool) $query->fetchColumn()) {
        throw new RuntimeException('Für Inventar- und Lizenzverknüpfungen ist das Inventar-Leserecht erforderlich.');
    }
}

function documentationDeviceLinks(PDO $database, int $documentId, int $actorId, bool $twoFactorComplete): array
{
    if (!documentationDeviceLinksAvailable($database)) {
        throw new RuntimeException('Dokument-Geräteverknüpfungen sind nicht eingerichtet.');
    }
    documentationRequireInventoryRead($database, $actorId);
    documentationGet($database, $documentId, $actorId, $twoFactorComplete);
    $query = $database->prepare(
        'SELECT d.id, d.inventory_number, d.designation
         FROM document_device_links l INNER JOIN devices d ON d.id = l.device_id
         WHERE l.document_id = ? ORDER BY d.inventory_number'
    );
    $query->execute([$documentId]);
    return $query->fetchAll();
}

function documentationForDevice(PDO $database, int $deviceId, int $userId, bool $twoFactorComplete): array
{
    if (!documentationModuleAvailable($database) || !documentationDeviceLinksAvailable($database)) {
        throw new RuntimeException('Dokument-Geräteverknüpfungen sind nicht eingerichtet.');
    }
    documentationRequireInventoryRead($database, $userId);
    $account = documentationAccount($database, $userId);
    if ($account === null || !$account['group_member']) {
        throw new RuntimeException('Die IT-Gruppenmitgliedschaft ist erforderlich.');
    }
    $restrictedAllowed = restrictedDocumentationAccessAllowed($account, true, $twoFactorComplete);
    $query = $database->prepare(
        "SELECT d.id, d.title, d.is_restricted, d.archived_at
         FROM document_device_links l
         INNER JOIN documents d ON d.id = l.document_id
         INNER JOIN document_target_groups target ON target.document_id = d.id AND target.group_key = 'it'
         WHERE l.device_id = ? AND (d.is_restricted = 0 OR ? = 1)
         ORDER BY d.title, d.id"
    );
    $query->execute([$deviceId, $restrictedAllowed ? 1 : 0]);
    return $query->fetchAll();
}

function documentationDeviceOptions(PDO $database, int $actorId): array
{
    documentationRequireInventoryRead($database, $actorId);
    return $database->query('SELECT id, inventory_number, designation FROM devices ORDER BY inventory_number')
        ->fetchAll();
}

function documentationChangeDeviceLink(
    PDO $database,
    int $documentId,
    int $deviceId,
    int $actorId,
    bool $twoFactorComplete,
    bool $link
): void {
    if (!documentationDeviceLinksAvailable($database)) {
        throw new RuntimeException('Dokument-Geräteverknüpfungen sind nicht eingerichtet.');
    }
    documentationRequireInventoryRead($database, $actorId);
    documentationRequireManager($database, $actorId, false, $twoFactorComplete);
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $query = $database->prepare(
            "SELECT d.is_restricted FROM documents d
             INNER JOIN document_target_groups target ON target.document_id = d.id AND target.group_key = 'it'
             WHERE d.id = ? AND d.archived_at IS NULL FOR UPDATE"
        );
        $query->execute([$documentId]);
        $document = $query->fetch();
        if ($document === false
            || !documentationCanRead($database, $actorId, (bool) $document['is_restricted'], $twoFactorComplete)) {
            throw new InvalidArgumentException('Dokument nicht gefunden oder archiviert.');
        }
        $device = $database->prepare('SELECT id FROM devices WHERE id = ? FOR UPDATE');
        $device->execute([$deviceId]);
        if (!$device->fetchColumn()) {
            throw new InvalidArgumentException('Das Inventarobjekt wurde nicht gefunden.');
        }
        if ($link) {
            $existing = $database->prepare(
                'SELECT 1 FROM document_device_links WHERE document_id = ? AND device_id = ?'
            );
            $existing->execute([$documentId, $deviceId]);
            if ($existing->fetchColumn()) {
                throw new InvalidArgumentException('Das Inventarobjekt ist bereits verknüpft.');
            }
            $change = $database->prepare(
                'INSERT INTO document_device_links (document_id, device_id) VALUES (?, ?)'
            );
        } else {
            $change = $database->prepare(
                'DELETE FROM document_device_links WHERE document_id = ? AND device_id = ?'
            );
        }
        $change->execute([$documentId, $deviceId]);
        if (!$link && $change->rowCount() !== 1) {
            throw new InvalidArgumentException('Die Geräteverknüpfung wurde nicht gefunden.');
        }
        if ($ownsTransaction) {
            $database->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function documentationTicketLinksAvailable(PDO $database): bool
{
    $query = $database->query(
        "SELECT engine FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'document_ticket_links'"
    );
    $engine = $query->fetchColumn();
    if ($engine === false) {
        return false;
    }
    if ($engine !== 'InnoDB') {
        throw new RuntimeException('Die Tabelle für Dokument-Ticketverknüpfungen muss InnoDB verwenden.');
    }
    return true;
}

function documentationRequireTicketRead(PDO $database, int $userId): void
{
    if (!ticketPermissionsAvailable($database) || !ticketsAvailable($database)) {
        throw new RuntimeException('Das Ticketmodul ist nicht eingerichtet.');
    }
    if (!ticketActorAllowed($database, $userId)) {
        throw new RuntimeException('Das Ticketbearbeitungsrecht ist erforderlich.');
    }
}

function documentationTicketLinks(PDO $database, int $documentId, int $userId, bool $twoFactorComplete): array
{
    if (!documentationTicketLinksAvailable($database)) {
        throw new RuntimeException('Dokument-Ticketverknüpfungen sind nicht eingerichtet.');
    }
    documentationRequireTicketRead($database, $userId);
    documentationGet($database, $documentId, $userId, $twoFactorComplete);
    $query = $database->prepare(
        'SELECT t.id, t.subject, t.status FROM document_ticket_links l
         INNER JOIN tickets t ON t.id = l.ticket_id WHERE l.document_id = ? ORDER BY t.id DESC'
    );
    $query->execute([$documentId]);
    return $query->fetchAll();
}

function documentationTicketOptions(PDO $database, int $userId): array
{
    documentationRequireTicketRead($database, $userId);
    return $database->query(
        "SELECT id, subject FROM tickets WHERE status IN ('new', 'in_progress', 'waiting', 'resolved')
         ORDER BY id DESC"
    )->fetchAll();
}

function documentationForTicket(PDO $database, int $ticketId, int $userId, bool $twoFactorComplete): array
{
    if (!documentationModuleAvailable($database) || !documentationTicketLinksAvailable($database)) {
        throw new RuntimeException('Dokument-Ticketverknüpfungen sind nicht eingerichtet.');
    }
    documentationRequireTicketRead($database, $userId);
    $account = documentationAccount($database, $userId);
    if ($account === null || !$account['group_member']) {
        throw new RuntimeException('Die IT-Gruppenmitgliedschaft ist erforderlich.');
    }
    $restrictedAllowed = restrictedDocumentationAccessAllowed($account, true, $twoFactorComplete);
    $query = $database->prepare(
        "SELECT d.id, d.title, d.is_restricted, d.archived_at
         FROM document_ticket_links l
         INNER JOIN documents d ON d.id = l.document_id
         INNER JOIN document_target_groups target ON target.document_id = d.id AND target.group_key = 'it'
         WHERE l.ticket_id = ? AND (d.is_restricted = 0 OR ? = 1)
         ORDER BY d.title, d.id"
    );
    $query->execute([$ticketId, $restrictedAllowed ? 1 : 0]);
    return $query->fetchAll();
}

function documentationChangeTicketLink(
    PDO $database,
    int $documentId,
    int $ticketId,
    int $actorId,
    bool $twoFactorComplete,
    bool $link
): void {
    if (!documentationTicketLinksAvailable($database)) {
        throw new RuntimeException('Dokument-Ticketverknüpfungen sind nicht eingerichtet.');
    }
    documentationRequireTicketRead($database, $actorId);
    documentationRequireManager($database, $actorId, false, $twoFactorComplete);
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $query = $database->prepare(
            "SELECT d.is_restricted FROM documents d
             INNER JOIN document_target_groups target ON target.document_id = d.id AND target.group_key = 'it'
             WHERE d.id = ? AND d.archived_at IS NULL FOR UPDATE"
        );
        $query->execute([$documentId]);
        $document = $query->fetch();
        if ($document === false
            || !documentationCanRead($database, $actorId, (bool) $document['is_restricted'], $twoFactorComplete)) {
            throw new InvalidArgumentException('Dokument nicht gefunden oder archiviert.');
        }
        $ticket = $database->prepare('SELECT status FROM tickets WHERE id = ? FOR UPDATE');
        $ticket->execute([$ticketId]);
        $status = $ticket->fetchColumn();
        if (!is_string($status) || !in_array($status, TICKET_EDITABLE_STATUSES, true)) {
            throw new InvalidArgumentException('Ticket nicht gefunden, deaktiviert oder archiviert.');
        }
        if ($link) {
            $existing = $database->prepare(
                'SELECT 1 FROM document_ticket_links WHERE document_id = ? AND ticket_id = ?'
            );
            $existing->execute([$documentId, $ticketId]);
            if ($existing->fetchColumn()) {
                throw new InvalidArgumentException('Das Ticket ist bereits verknüpft.');
            }
            $change = $database->prepare('INSERT INTO document_ticket_links (document_id, ticket_id) VALUES (?, ?)');
        } else {
            $change = $database->prepare('DELETE FROM document_ticket_links WHERE document_id = ? AND ticket_id = ?');
        }
        $change->execute([$documentId, $ticketId]);
        if (!$link && $change->rowCount() !== 1) {
            throw new InvalidArgumentException('Die Ticketverknüpfung wurde nicht gefunden.');
        }
        if ($ownsTransaction) {
            $database->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function documentationRelationsAvailable(PDO $database): bool
{
    $query = $database->query(
        "SELECT engine FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'document_relations'"
    );
    $engine = $query->fetchColumn();
    if ($engine === false) {
        return false;
    }
    if ($engine !== 'InnoDB') {
        throw new RuntimeException('Die Tabelle für Dokumentverknüpfungen muss InnoDB verwenden.');
    }
    return true;
}

function documentationRelatedDocuments(PDO $database, int $documentId, int $userId, bool $twoFactorComplete): array
{
    if (!documentationRelationsAvailable($database)) {
        throw new RuntimeException('Dokumentverknüpfungen sind nicht eingerichtet.');
    }
    documentationGet($database, $documentId, $userId, $twoFactorComplete);
    $account = documentationAccount($database, $userId);
    if ($account === null || !$account['group_member']) {
        throw new RuntimeException('Die IT-Gruppenmitgliedschaft ist erforderlich.');
    }
    $restrictedAllowed = restrictedDocumentationAccessAllowed($account, true, $twoFactorComplete);
    $query = $database->prepare(
        "SELECT d.id, d.title, d.is_restricted, d.archived_at
         FROM document_relations r
         INNER JOIN documents d ON d.id = CASE
             WHEN r.document_low_id = ? THEN r.document_high_id ELSE r.document_low_id END
         INNER JOIN document_target_groups target ON target.document_id = d.id AND target.group_key = 'it'
         WHERE (r.document_low_id = ? OR r.document_high_id = ?)
           AND (d.is_restricted = 0 OR ? = 1)
         ORDER BY d.title, d.id"
    );
    $query->execute([$documentId, $documentId, $documentId, $restrictedAllowed ? 1 : 0]);
    return $query->fetchAll();
}

function documentationChangeRelation(
    PDO $database,
    int $documentId,
    int $relatedId,
    int $actorId,
    bool $twoFactorComplete,
    bool $link
): void {
    if (!documentationRelationsAvailable($database)) {
        throw new RuntimeException('Dokumentverknüpfungen sind nicht eingerichtet.');
    }
    documentationRequireManager($database, $actorId, false, $twoFactorComplete);
    if ($documentId === $relatedId) {
        throw new InvalidArgumentException('Ein Dokument kann nicht mit sich selbst verknüpft werden.');
    }
    $lowId = min($documentId, $relatedId);
    $highId = max($documentId, $relatedId);
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $query = $database->prepare(
            "SELECT d.id, d.is_restricted, d.archived_at FROM documents d
             INNER JOIN document_target_groups target ON target.document_id = d.id AND target.group_key = 'it'
             WHERE d.id IN (?, ?) ORDER BY d.id FOR UPDATE"
        );
        $query->execute([$lowId, $highId]);
        $documents = $query->fetchAll();
        if (count($documents) !== 2) {
            throw new InvalidArgumentException('Dokument nicht gefunden.');
        }
        foreach ($documents as $document) {
            if ($document['archived_at'] !== null
                || !documentationCanRead($database, $actorId, (bool) $document['is_restricted'], $twoFactorComplete)) {
                throw new InvalidArgumentException('Dokument nicht gefunden oder archiviert.');
            }
        }
        if ($link) {
            $existing = $database->prepare(
                'SELECT 1 FROM document_relations WHERE document_low_id = ? AND document_high_id = ?'
            );
            $existing->execute([$lowId, $highId]);
            if ($existing->fetchColumn()) {
                throw new InvalidArgumentException('Die Dokumente sind bereits verknüpft.');
            }
            $change = $database->prepare(
                'INSERT INTO document_relations (document_low_id, document_high_id) VALUES (?, ?)'
            );
        } else {
            $change = $database->prepare(
                'DELETE FROM document_relations WHERE document_low_id = ? AND document_high_id = ?'
            );
        }
        $change->execute([$lowId, $highId]);
        if (!$link && $change->rowCount() !== 1) {
            throw new InvalidArgumentException('Die Dokumentverknüpfung wurde nicht gefunden.');
        }
        if ($ownsTransaction) {
            $database->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function documentationLicensePoolLinksAvailable(PDO $database): bool
{
    $query = $database->query(
        "SELECT engine FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'document_license_pool_links'"
    );
    $engine = $query->fetchColumn();
    if ($engine === false) {
        return false;
    }
    if ($engine !== 'InnoDB') {
        throw new RuntimeException('Die Tabelle für Dokument-Lizenzverknüpfungen muss InnoDB verwenden.');
    }
    return true;
}

function documentationLicensePoolLinks(PDO $database, int $documentId, int $userId, bool $twoFactorComplete): array
{
    if (!licenseCatalogAvailable($database) || !documentationLicensePoolLinksAvailable($database)) {
        throw new RuntimeException('Dokument-Lizenzverknüpfungen sind nicht eingerichtet.');
    }
    documentationRequireInventoryRead($database, $userId);
    documentationGet($database, $documentId, $userId, $twoFactorComplete);
    $query = $database->prepare(
        'SELECT p.id, p.status, p.license_model, product.name AS product_name, product.publisher
         FROM document_license_pool_links l
         INNER JOIN license_pools p ON p.id = l.license_pool_id
         INNER JOIN software_products product ON product.id = p.product_id
         WHERE l.document_id = ? ORDER BY product.name, p.id'
    );
    $query->execute([$documentId]);
    return $query->fetchAll();
}

function documentationLicensePoolOptions(PDO $database, int $userId): array
{
    if (!licenseCatalogAvailable($database)) {
        throw new RuntimeException('Der Lizenzkatalog ist nicht eingerichtet.');
    }
    documentationRequireInventoryRead($database, $userId);
    return $database->query(
        "SELECT p.id, p.license_model, p.status, product.name AS product_name, product.publisher
         FROM license_pools p INNER JOIN software_products product ON product.id = p.product_id
         WHERE p.status <> 'archived' ORDER BY product.name, p.id"
    )->fetchAll();
}

function documentationForLicensePools(
    PDO $database,
    array $poolIds,
    int $userId,
    bool $twoFactorComplete
): array {
    if (!documentationModuleAvailable($database) || !licenseCatalogAvailable($database)
        || !documentationLicensePoolLinksAvailable($database)) {
        throw new RuntimeException('Dokument-Lizenzverknüpfungen sind nicht eingerichtet.');
    }
    documentationRequireInventoryRead($database, $userId);
    $account = documentationAccount($database, $userId);
    if ($account === null || !$account['group_member']) {
        throw new RuntimeException('Die IT-Gruppenmitgliedschaft ist erforderlich.');
    }
    foreach ($poolIds as $poolId) {
        if (!is_int($poolId) || $poolId < 1) {
            throw new InvalidArgumentException('Ungültiger Lizenzbestand.');
        }
    }
    if ($poolIds === []) {
        return [];
    }
    $restrictedAllowed = restrictedDocumentationAccessAllowed($account, true, $twoFactorComplete);
    $placeholders = implode(', ', array_fill(0, count($poolIds), '?'));
    $query = $database->prepare(
        "SELECT l.license_pool_id, d.id, d.title, d.is_restricted, d.archived_at
         FROM document_license_pool_links l
         INNER JOIN documents d ON d.id = l.document_id
         INNER JOIN document_target_groups target ON target.document_id = d.id AND target.group_key = 'it'
         WHERE l.license_pool_id IN ($placeholders) AND (d.is_restricted = 0 OR ? = 1)
         ORDER BY d.title, d.id"
    );
    $query->execute([...$poolIds, $restrictedAllowed ? 1 : 0]);
    return $query->fetchAll();
}

function documentationChangeLicensePoolLink(
    PDO $database,
    int $documentId,
    int $poolId,
    int $actorId,
    bool $twoFactorComplete,
    bool $link
): void {
    if (!licenseCatalogAvailable($database) || !documentationLicensePoolLinksAvailable($database)) {
        throw new RuntimeException('Dokument-Lizenzverknüpfungen sind nicht eingerichtet.');
    }
    documentationRequireInventoryRead($database, $actorId);
    documentationRequireManager($database, $actorId, false, $twoFactorComplete);
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $query = $database->prepare(
            "SELECT d.is_restricted FROM documents d
             INNER JOIN document_target_groups target ON target.document_id = d.id AND target.group_key = 'it'
             WHERE d.id = ? AND d.archived_at IS NULL FOR UPDATE"
        );
        $query->execute([$documentId]);
        $document = $query->fetch();
        if ($document === false
            || !documentationCanRead($database, $actorId, (bool) $document['is_restricted'], $twoFactorComplete)) {
            throw new InvalidArgumentException('Dokument nicht gefunden oder archiviert.');
        }
        $pool = $database->prepare('SELECT status FROM license_pools WHERE id = ? FOR UPDATE');
        $pool->execute([$poolId]);
        $status = $pool->fetchColumn();
        if (!is_string($status) || $status === 'archived') {
            throw new InvalidArgumentException('Lizenzbestand nicht gefunden oder archiviert.');
        }
        if ($link) {
            $existing = $database->prepare(
                'SELECT 1 FROM document_license_pool_links WHERE document_id = ? AND license_pool_id = ?'
            );
            $existing->execute([$documentId, $poolId]);
            if ($existing->fetchColumn()) {
                throw new InvalidArgumentException('Der Lizenzbestand ist bereits verknüpft.');
            }
            $change = $database->prepare(
                'INSERT INTO document_license_pool_links (document_id, license_pool_id) VALUES (?, ?)'
            );
        } else {
            $change = $database->prepare(
                'DELETE FROM document_license_pool_links WHERE document_id = ? AND license_pool_id = ?'
            );
        }
        $change->execute([$documentId, $poolId]);
        if (!$link && $change->rowCount() !== 1) {
            throw new InvalidArgumentException('Die Lizenzverknüpfung wurde nicht gefunden.');
        }
        if ($ownsTransaction) {
            $database->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function documentationSoftwareProductLinksAvailable(PDO $database): bool
{
    $query = $database->query(
        "SELECT engine FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'document_software_product_links'"
    );
    $engine = $query->fetchColumn();
    if ($engine === false) {
        return false;
    }
    if ($engine !== 'InnoDB') {
        throw new RuntimeException('Die Tabelle für Dokument-Softwareproduktverknüpfungen muss InnoDB verwenden.');
    }
    return true;
}

function documentationSoftwareProductLinks(PDO $database, int $documentId, int $userId, bool $twoFactorComplete): array
{
    if (!licenseCatalogAvailable($database) || !documentationSoftwareProductLinksAvailable($database)) {
        throw new RuntimeException('Dokument-Softwareproduktverknüpfungen sind nicht eingerichtet.');
    }
    documentationRequireInventoryRead($database, $userId);
    documentationGet($database, $documentId, $userId, $twoFactorComplete);
    $query = $database->prepare(
        'SELECT p.id, p.name, p.publisher, p.active
         FROM document_software_product_links l
         INNER JOIN software_products p ON p.id = l.software_product_id
         WHERE l.document_id = ? ORDER BY p.name, p.publisher, p.id'
    );
    $query->execute([$documentId]);
    return $query->fetchAll();
}

function documentationSoftwareProductOptions(PDO $database, int $userId): array
{
    if (!licenseCatalogAvailable($database)) {
        throw new RuntimeException('Der Lizenzkatalog ist nicht eingerichtet.');
    }
    documentationRequireInventoryRead($database, $userId);
    return $database->query('SELECT id, name, publisher, active FROM software_products ORDER BY name, publisher, id')
        ->fetchAll();
}

function documentationForSoftwareProducts(
    PDO $database,
    array $productIds,
    int $userId,
    bool $twoFactorComplete
): array {
    if (!documentationModuleAvailable($database) || !licenseCatalogAvailable($database)
        || !documentationSoftwareProductLinksAvailable($database)) {
        throw new RuntimeException('Dokument-Softwareproduktverknüpfungen sind nicht eingerichtet.');
    }
    documentationRequireInventoryRead($database, $userId);
    $account = documentationAccount($database, $userId);
    if ($account === null || !$account['group_member']) {
        throw new RuntimeException('Die IT-Gruppenmitgliedschaft ist erforderlich.');
    }
    foreach ($productIds as $productId) {
        if (!is_int($productId) || $productId < 1) {
            throw new InvalidArgumentException('Ungültiges Softwareprodukt.');
        }
    }
    if ($productIds === []) {
        return [];
    }
    $restrictedAllowed = restrictedDocumentationAccessAllowed($account, true, $twoFactorComplete);
    $placeholders = implode(', ', array_fill(0, count($productIds), '?'));
    $query = $database->prepare(
        "SELECT l.software_product_id, d.id, d.title, d.is_restricted, d.archived_at
         FROM document_software_product_links l
         INNER JOIN documents d ON d.id = l.document_id
         INNER JOIN document_target_groups target ON target.document_id = d.id AND target.group_key = 'it'
         WHERE l.software_product_id IN ($placeholders) AND (d.is_restricted = 0 OR ? = 1)
         ORDER BY d.title, d.id"
    );
    $query->execute([...$productIds, $restrictedAllowed ? 1 : 0]);
    return $query->fetchAll();
}

function documentationChangeSoftwareProductLink(
    PDO $database,
    int $documentId,
    int $productId,
    int $actorId,
    bool $twoFactorComplete,
    bool $link
): void {
    if (!licenseCatalogAvailable($database) || !documentationSoftwareProductLinksAvailable($database)) {
        throw new RuntimeException('Dokument-Softwareproduktverknüpfungen sind nicht eingerichtet.');
    }
    documentationRequireInventoryRead($database, $actorId);
    documentationRequireManager($database, $actorId, false, $twoFactorComplete);
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $query = $database->prepare(
            "SELECT d.is_restricted FROM documents d
             INNER JOIN document_target_groups target ON target.document_id = d.id AND target.group_key = 'it'
             WHERE d.id = ? AND d.archived_at IS NULL FOR UPDATE"
        );
        $query->execute([$documentId]);
        $document = $query->fetch();
        if ($document === false
            || !documentationCanRead($database, $actorId, (bool) $document['is_restricted'], $twoFactorComplete)) {
            throw new InvalidArgumentException('Dokument nicht gefunden oder archiviert.');
        }
        $product = $database->prepare('SELECT id FROM software_products WHERE id = ? FOR UPDATE');
        $product->execute([$productId]);
        if (!$product->fetchColumn()) {
            throw new InvalidArgumentException('Softwareprodukt nicht gefunden.');
        }
        if ($link) {
            $existing = $database->prepare(
                'SELECT 1 FROM document_software_product_links WHERE document_id = ? AND software_product_id = ?'
            );
            $existing->execute([$documentId, $productId]);
            if ($existing->fetchColumn()) {
                throw new InvalidArgumentException('Das Softwareprodukt ist bereits verknüpft.');
            }
            $change = $database->prepare(
                'INSERT INTO document_software_product_links (document_id, software_product_id) VALUES (?, ?)'
            );
        } else {
            $change = $database->prepare(
                'DELETE FROM document_software_product_links WHERE document_id = ? AND software_product_id = ?'
            );
        }
        $change->execute([$documentId, $productId]);
        if (!$link && $change->rowCount() !== 1) {
            throw new InvalidArgumentException('Die Softwareproduktverknüpfung wurde nicht gefunden.');
        }
        if ($ownsTransaction) {
            $database->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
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
