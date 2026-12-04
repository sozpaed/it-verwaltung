<?php

declare(strict_types=1);

require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/users.php';
require_once __DIR__ . '/license-secrets.php';

final class LicenseKeyAccessDeniedException extends RuntimeException
{
}

final class LicenseDeviceCapacityException extends RuntimeException
{
    public function __construct(
        public readonly int $poolId,
        public readonly int $deviceId,
        public readonly string $inventoryNumber,
        public readonly int $assignedCount,
        public readonly int $quantity
    ) {
        parent::__construct('Die gekaufte Platzzahl würde überschritten.');
    }
}

final class LicenseUserCapacityException extends RuntimeException
{
    public function __construct(
        public readonly int $poolId,
        public readonly string $userName,
        public readonly int $assignedCount,
        public readonly int $quantity
    ) {
        parent::__construct('Die gekaufte Platzzahl würde überschritten.');
    }
}

final class LicenseConcurrentCapacityException extends RuntimeException
{
    public function __construct(
        public readonly int $poolId,
        public readonly int $requestedCount,
        public readonly int $previousCount,
        public readonly int $quantity
    ) {
        parent::__construct('Die gekaufte Platzzahl würde überschritten.');
    }
}

function licenseCatalogAvailable(PDO $database): bool
{
    $count = (int) $database->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name IN ('software_products', 'license_pools', 'license_periods')"
    )->fetchColumn();
    if ($count !== 0 && $count !== 3) {
        throw new RuntimeException('Das Schema für die Lizenzverwaltung ist unvollständig.');
    }
    return $count === 3;
}

function licenseDeviceAssignmentsAvailable(PDO $database): bool
{
    return (int) $database->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'license_device_assignments'"
    )->fetchColumn() === 1;
}

function licenseUserAssignmentsAvailable(PDO $database): bool
{
    return (int) $database->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'license_user_assignments'"
    )->fetchColumn() === 1;
}

function licenseConcurrentUsageAvailable(PDO $database): bool
{
    return (int) $database->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'license_concurrent_usage'"
    )->fetchColumn() === 1;
}

function licenseImportIdsAvailable(PDO $database): bool
{
    $count = (int) $database->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND ((table_name = 'software_products' AND column_name = 'import_id')
             OR (table_name = 'license_pools' AND column_name = 'import_id'))"
    )->fetchColumn();
    if ($count !== 0 && $count !== 2) {
        throw new RuntimeException('Die Lizenz-Import-IDs sind nur teilweise eingerichtet.');
    }
    return $count === 2;
}

function licenseExpiryRemindersAvailable(PDO $database): bool
{
    $count = (int) $database->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name IN ('license_expiry_reminders', 'license_expiry_reminder_recipients')"
    )->fetchColumn();
    if ($count !== 0 && $count !== 2) {
        throw new RuntimeException('Die Lizenzablaufhinweise sind nur teilweise eingerichtet.');
    }
    return $count === 2;
}

function licenseExpiryReminderRecipients(PDO $database): array
{
    if (!inventoryAccessPermissionsAvailable($database)) {
        throw new RuntimeException('Inventar-Leserechte müssen vor Lizenzablaufhinweisen eingerichtet werden.');
    }
    return $database->query(
        'SELECT id, username FROM app_users WHERE active = 1 AND can_read_inventory = 1 ORDER BY username, id'
    )->fetchAll();
}

function licenseExpiryReminderSettings(PDO $database, array $poolIds): array
{
    if ($poolIds === [] || !licenseExpiryRemindersAvailable($database)) {
        return [];
    }
    $placeholders = implode(', ', array_fill(0, count($poolIds), '?'));
    $query = $database->prepare(
        'SELECT reminder.license_pool_id, reminder.lead_days, recipient.user_id
         FROM license_expiry_reminders reminder
         LEFT JOIN license_expiry_reminder_recipients recipient
           ON recipient.license_pool_id = reminder.license_pool_id
         WHERE reminder.license_pool_id IN (' . $placeholders . ')
         ORDER BY recipient.user_id'
    );
    $query->execute($poolIds);
    $result = [];
    foreach ($query->fetchAll() as $row) {
        $poolId = (int) $row['license_pool_id'];
        $result[$poolId] ??= ['lead_days' => (int) $row['lead_days'], 'recipients' => []];
        if ($row['user_id'] !== null) {
            $result[$poolId]['recipients'][] = (int) $row['user_id'];
        }
    }
    return $result;
}

function licenseExpiryAlertsForUser(PDO $database, int $userId): array
{
    if ($userId <= 0 || !licenseExpiryRemindersAvailable($database)) {
        return [];
    }
    $query = $database->prepare(
        'SELECT pool.id AS pool_id, product.name AS product_name, product.publisher,
                pool.license_model, period.valid_from, period.expires_on, reminder.lead_days
         FROM license_expiry_reminder_recipients recipient
         INNER JOIN app_users account ON account.id = recipient.user_id
         INNER JOIN license_expiry_reminders reminder ON reminder.license_pool_id = recipient.license_pool_id
         INNER JOIN license_pools pool ON pool.id = reminder.license_pool_id
         INNER JOIN software_products product ON product.id = pool.product_id
         INNER JOIN license_periods period ON period.id = (
             SELECT latest.id FROM license_periods latest
             WHERE latest.license_pool_id = pool.id
             ORDER BY latest.valid_from DESC, latest.id DESC LIMIT 1
         )
         WHERE recipient.user_id = ? AND account.active = 1 AND account.can_read_inventory = 1
           AND pool.status = \'active\' AND period.expires_on IS NOT NULL
           AND period.valid_from <= ?
         ORDER BY period.expires_on, product.name, pool.id'
    );
    $today = new DateTimeImmutable('today');
    $query->execute([$userId, $today->format('Y-m-d')]);
    return array_values(array_filter($query->fetchAll(), static function (array $alert) use ($today): bool {
        $through = $today->modify('+' . (int) $alert['lead_days'] . ' days')->format('Y-m-d');
        return $alert['expires_on'] <= $through;
    }));
}

function saveLicenseExpiryReminder(PDO $database, int $actorId, int $poolId, mixed $leadDays, mixed $recipientIds): array
{
    if (!licenseExpiryRemindersAvailable($database) || !inventoryAccessPermissionsAvailable($database)) {
        throw new RuntimeException('Die Lizenzablaufhinweise wurden noch nicht eingerichtet.');
    }
    requireLicenseManager($database, $actorId);
    $days = filter_var($leadDays, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 9999]]);
    if ($poolId <= 0 || $days === false || !is_array($recipientIds) || $recipientIds === []) {
        throw new InvalidArgumentException('Bitte Vorlaufzeit und mindestens einen Empfänger angeben.');
    }
    $recipients = [];
    foreach ($recipientIds as $recipientId) {
        $id = filter_var($recipientId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || isset($recipients[$id])) {
            throw new InvalidArgumentException('Ungültige oder doppelte Ablaufhinweis-Empfänger.');
        }
        $recipients[$id] = true;
    }
    $poolQuery = $database->prepare('SELECT id FROM license_pools WHERE id = ? AND status <> \'archived\' FOR UPDATE');
    $poolQuery->execute([$poolId]);
    if ($poolQuery->fetchColumn() === false) {
        throw new InvalidArgumentException('Der Lizenzbestand wurde nicht gefunden oder ist archiviert.');
    }
    $validRecipients = $database->prepare(
        'SELECT id FROM app_users WHERE active = 1 AND can_read_inventory = 1 AND id IN ('
        . implode(', ', array_fill(0, count($recipients), '?')) . ') FOR SHARE'
    );
    $validRecipients->execute(array_keys($recipients));
    if (count($validRecipients->fetchAll(PDO::FETCH_COLUMN)) !== count($recipients)) {
        throw new InvalidArgumentException('Alle Empfänger müssen aktive Konten mit Inventar-Leserecht sein.');
    }
    $database->prepare(
        'INSERT INTO license_expiry_reminders (license_pool_id, lead_days, updated_by, updated_at)
         VALUES (?, ?, ?, UTC_TIMESTAMP(6))
         ON DUPLICATE KEY UPDATE lead_days = VALUES(lead_days), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)'
    )->execute([$poolId, $days, $actorId]);
    $database->prepare('DELETE FROM license_expiry_reminder_recipients WHERE license_pool_id = ?')->execute([$poolId]);
    $insert = $database->prepare(
        'INSERT INTO license_expiry_reminder_recipients (license_pool_id, user_id) VALUES (?, ?)'
    );
    foreach (array_keys($recipients) as $recipientId) {
        $insert->execute([$poolId, $recipientId]);
    }
    return ['lead_days' => $days, 'recipient_count' => count($recipients)];
}

function clearLicenseExpiryReminder(PDO $database, int $actorId, int $poolId): void
{
    if (!licenseExpiryRemindersAvailable($database) || !inventoryAccessPermissionsAvailable($database)) {
        throw new RuntimeException('Die Lizenzablaufhinweise wurden noch nicht eingerichtet.');
    }
    requireLicenseManager($database, $actorId);
    if ($poolId <= 0) {
        throw new InvalidArgumentException('Ungültiger Lizenzbestand.');
    }
    $exists = $database->prepare('SELECT id FROM license_pools WHERE id = ? FOR UPDATE');
    $exists->execute([$poolId]);
    if ($exists->fetchColumn() === false) {
        throw new InvalidArgumentException('Der Lizenzbestand wurde nicht gefunden.');
    }
    $database->prepare('DELETE FROM license_expiry_reminder_recipients WHERE license_pool_id = ?')
        ->execute([$poolId]);
    $delete = $database->prepare('DELETE FROM license_expiry_reminders WHERE license_pool_id = ?');
    $delete->execute([$poolId]);
    if ($delete->rowCount() === 0) {
        throw new InvalidArgumentException('Für diesen Lizenzbestand ist kein Ablaufhinweis eingerichtet.');
    }
}

function licenseConcurrentUsage(PDO $database): array
{
    $result = [];
    foreach ($database->query('SELECT license_pool_id, usage_count, updated_at FROM license_concurrent_usage')->fetchAll() as $row) {
        $result[(int) $row['license_pool_id']] = $row;
    }
    return $result;
}

function changeLicenseConcurrentUsage(
    PDO $database,
    int $actorId,
    int $poolId,
    ?int $count,
    ?int $confirmedPrevious = null,
    ?int $confirmedQuantity = null,
    ?int $confirmedRequested = null
): ?int {
    if (!$database->inTransaction()) {
        throw new LogicException('Concurrent-Belegung benötigt eine laufende Transaktion.');
    }
    if (!licenseCatalogAvailable($database) || !licenseConcurrentUsageAvailable($database)) {
        throw new RuntimeException('Die Concurrent-Belegung wurde noch nicht eingerichtet.');
    }
    requireLicenseManager($database, $actorId);
    if ($poolId <= 0 || ($count !== null && ($count < 0 || $count > 999999999))) {
        throw new InvalidArgumentException('Ungültiger Lizenzbestand oder Belegungswert.');
    }
    $query = $database->prepare('SELECT license_model, purchased_quantity, status FROM license_pools WHERE id = ? FOR UPDATE');
    $query->execute([$poolId]);
    $pool = $query->fetch();
    if ($pool === false || $pool['license_model'] !== 'concurrent') {
        throw new InvalidArgumentException('Concurrent-Lizenzbestand wurde nicht gefunden.');
    }
    if ($count !== null && $pool['status'] !== 'active') {
        throw new InvalidArgumentException('Nur aktive Lizenzbestände können eine neue Belegung erhalten.');
    }
    $query = $database->prepare('SELECT usage_count FROM license_concurrent_usage WHERE license_pool_id = ? FOR UPDATE');
    $query->execute([$poolId]);
    $current = $query->fetchColumn();
    $previous = $current === false ? -1 : (int) $current;
    if ($count === null) {
        if ($previous === -1) {
            throw new InvalidArgumentException('Es ist keine Belegung erfasst.');
        }
        $database->prepare('DELETE FROM license_concurrent_usage WHERE license_pool_id = ?')->execute([$poolId]);
        return $previous;
    }
    $quantity = (int) $pool['purchased_quantity'];
    if ($quantity < 1) {
        throw new RuntimeException('Die Platzzahl des Lizenzbestands ist ungültig.');
    }
    if ($count > $quantity && ($confirmedPrevious !== $previous || $confirmedQuantity !== $quantity
        || $confirmedRequested !== $count)) {
        throw new LicenseConcurrentCapacityException($poolId, $count, $previous, $quantity);
    }
    if ($previous === -1) {
        $database->prepare(
            'INSERT INTO license_concurrent_usage (license_pool_id, usage_count, updated_by, updated_at)
             VALUES (?, ?, ?, UTC_TIMESTAMP(6))'
        )->execute([$poolId, $count, $actorId]);
    } else {
        $database->prepare(
            'UPDATE license_concurrent_usage SET usage_count = ?, updated_by = ?, updated_at = UTC_TIMESTAMP(6)
             WHERE license_pool_id = ?'
        )->execute([$count, $actorId, $poolId]);
    }
    return $previous === -1 ? null : $previous;
}

function requireLicenseUserAssignments(PDO $database): void
{
    if (!licenseCatalogAvailable($database) || !licenseUserAssignmentsAvailable($database)) {
        throw new RuntimeException('Die Benutzer-Lizenzzuordnungen wurden noch nicht eingerichtet.');
    }
    if (!$database->inTransaction()) {
        throw new LogicException('Benutzer-Lizenzzuordnungen benötigen eine laufende Transaktion.');
    }
}

function licenseUserName(mixed $value): string
{
    $name = field(['Benutzerkennung' => $value], 'Benutzerkennung', 150);
    if (preg_match('/\p{C}/u', $name)) {
        throw new InvalidArgumentException('Die Benutzerkennung enthält unzulässige Steuerzeichen.');
    }
    return $name;
}

function assignLicenseUser(
    PDO $database,
    int $actorId,
    int $poolId,
    mixed $userName,
    ?int $confirmedCount = null,
    ?int $confirmedQuantity = null
): int {
    requireLicenseUserAssignments($database);
    requireLicenseManager($database, $actorId);
    if ($poolId <= 0) {
        throw new InvalidArgumentException('Ungültiger Lizenzbestand.');
    }
    $userName = licenseUserName($userName);
    $query = $database->prepare('SELECT license_model, purchased_quantity, status FROM license_pools WHERE id = ? FOR UPDATE');
    $query->execute([$poolId]);
    $pool = $query->fetch();
    if ($pool === false || $pool['status'] !== 'active') {
        throw new InvalidArgumentException('Der Lizenzbestand ist nicht aktiv oder wurde nicht gefunden.');
    }
    if ($pool['license_model'] !== 'user') {
        throw new InvalidArgumentException('Benutzerzuordnungen sind nur für benutzergebundene Lizenzen verfügbar.');
    }
    $query = $database->prepare(
        'SELECT id FROM license_user_assignments WHERE license_pool_id = ? AND active_user_name = ? FOR UPDATE'
    );
    $query->execute([$poolId, $userName]);
    if ($query->fetchColumn() !== false) {
        throw new InvalidArgumentException('Diese Benutzerkennung ist dem Lizenzbestand bereits zugeordnet.');
    }
    $query = $database->prepare(
        'SELECT id FROM license_user_assignments WHERE license_pool_id = ? AND removed_at IS NULL FOR UPDATE'
    );
    $query->execute([$poolId]);
    $count = count($query->fetchAll());
    $quantity = (int) $pool['purchased_quantity'];
    if ($quantity < 1) {
        throw new RuntimeException('Die Platzzahl des Lizenzbestands ist ungültig.');
    }
    if ($count >= $quantity && ($confirmedCount !== $count || $confirmedQuantity !== $quantity)) {
        throw new LicenseUserCapacityException($poolId, $userName, $count, $quantity);
    }
    $query = $database->prepare(
        'INSERT INTO license_user_assignments (license_pool_id, user_name, assigned_by) VALUES (?, ?, ?)'
    );
    $query->execute([$poolId, $userName, $actorId]);
    return (int) $database->lastInsertId();
}

function unassignLicenseUser(PDO $database, int $actorId, int $poolId, int $assignmentId): void
{
    requireLicenseUserAssignments($database);
    requireLicenseManager($database, $actorId);
    if ($poolId <= 0 || $assignmentId <= 0) {
        throw new InvalidArgumentException('Ungültige Benutzer-Lizenzzuordnung.');
    }
    $query = $database->prepare('SELECT id FROM license_pools WHERE id = ? FOR UPDATE');
    $query->execute([$poolId]);
    if ($query->fetchColumn() === false) {
        throw new InvalidArgumentException('Der Lizenzbestand wurde nicht gefunden.');
    }
    $query = $database->prepare(
        'SELECT id FROM license_user_assignments
         WHERE id = ? AND license_pool_id = ? AND removed_at IS NULL FOR UPDATE'
    );
    $query->execute([$assignmentId, $poolId]);
    if ($query->fetchColumn() === false) {
        throw new InvalidArgumentException('Die aktive Zuordnung wurde nicht gefunden.');
    }
    $database->prepare('UPDATE license_user_assignments SET removed_at = UTC_TIMESTAMP(6), removed_by = ? WHERE id = ?')
        ->execute([$actorId, $assignmentId]);
}

function licenseUserAssignments(PDO $database, array $poolIds): array
{
    if ($poolIds === []) {
        return [];
    }
    foreach ($poolIds as $poolId) {
        if (!is_int($poolId) || $poolId <= 0) {
            throw new InvalidArgumentException('Ungültiger Lizenzbestand.');
        }
    }
    $poolIds = array_values(array_unique($poolIds));
    $query = $database->prepare(
        'SELECT id, license_pool_id, user_name, assigned_at FROM license_user_assignments
         WHERE removed_at IS NULL AND license_pool_id IN ('
         . implode(', ', array_fill(0, count($poolIds), '?')) . ') ORDER BY user_name, id'
    );
    $query->execute($poolIds);
    return $query->fetchAll();
}

function requireLicenseDeviceAssignments(PDO $database): void
{
    if (!licenseCatalogAvailable($database) || !licenseDeviceAssignmentsAvailable($database)) {
        throw new RuntimeException('Die Geräte-Lizenzzuordnungen wurden noch nicht eingerichtet.');
    }
    if (!$database->inTransaction()) {
        throw new LogicException('Geräte-Lizenzzuordnungen benötigen eine laufende Transaktion.');
    }
}

function assignLicenseDevice(
    PDO $database,
    int $actorId,
    int $poolId,
    int $deviceId,
    ?int $confirmedCount = null,
    ?int $confirmedQuantity = null
): int {
    requireLicenseDeviceAssignments($database);
    requireLicenseManager($database, $actorId);
    if ($poolId <= 0 || $deviceId <= 0) {
        throw new InvalidArgumentException('Ungültiger Lizenzbestand oder ungültiges Gerät.');
    }
    $poolQuery = $database->prepare(
        'SELECT license_model, purchased_quantity, status FROM license_pools WHERE id = ? FOR UPDATE'
    );
    $poolQuery->execute([$poolId]);
    $pool = $poolQuery->fetch();
    if ($pool === false || $pool['status'] !== 'active') {
        throw new InvalidArgumentException('Der Lizenzbestand ist nicht aktiv oder wurde nicht gefunden.');
    }
    if (!in_array($pool['license_model'], ['device', 'site'], true)) {
        throw new InvalidArgumentException('Gerätezuordnungen sind zunächst nur für Geräte- und Standortlizenzen verfügbar.');
    }
    $device = $database->prepare('SELECT inventory_number FROM devices WHERE id = ? FOR SHARE');
    $device->execute([$deviceId]);
    $inventoryNumber = $device->fetchColumn();
    if (!is_string($inventoryNumber)) {
        throw new InvalidArgumentException('Das Gerät wurde nicht gefunden.');
    }
    $existing = $database->prepare(
        'SELECT id FROM license_device_assignments WHERE license_pool_id = ? AND active_device_id = ? FOR UPDATE'
    );
    $existing->execute([$poolId, $deviceId]);
    if ($existing->fetchColumn()) {
        throw new InvalidArgumentException('Das Gerät ist diesem Lizenzbestand bereits zugeordnet.');
    }
    $countQuery = $database->prepare(
        'SELECT id FROM license_device_assignments WHERE license_pool_id = ? AND removed_at IS NULL FOR UPDATE'
    );
    $countQuery->execute([$poolId]);
    $count = count($countQuery->fetchAll());
    if ($pool['license_model'] === 'device') {
        $quantity = (int) $pool['purchased_quantity'];
        if ($quantity < 1) {
            throw new RuntimeException('Die Platzzahl des Lizenzbestands ist ungültig.');
        }
        if ($count >= $quantity && ($confirmedCount !== $count || $confirmedQuantity !== $quantity)) {
            throw new LicenseDeviceCapacityException($poolId, $deviceId, $inventoryNumber, $count, $quantity);
        }
    }
    $insert = $database->prepare(
        'INSERT INTO license_device_assignments (license_pool_id, device_id, assigned_by) VALUES (?, ?, ?)'
    );
    $insert->execute([$poolId, $deviceId, $actorId]);
    return (int) $database->lastInsertId();
}

function unassignLicenseDevice(PDO $database, int $actorId, int $poolId, int $assignmentId): void
{
    requireLicenseDeviceAssignments($database);
    requireLicenseManager($database, $actorId);
    if ($poolId <= 0 || $assignmentId <= 0) {
        throw new InvalidArgumentException('Ungültige Geräte-Lizenzzuordnung.');
    }
    $pool = $database->prepare('SELECT id FROM license_pools WHERE id = ? FOR UPDATE');
    $pool->execute([$poolId]);
    if (!$pool->fetchColumn()) {
        throw new InvalidArgumentException('Der Lizenzbestand wurde nicht gefunden.');
    }
    $assignment = $database->prepare(
        'SELECT id FROM license_device_assignments
         WHERE id = ? AND license_pool_id = ? AND removed_at IS NULL FOR UPDATE'
    );
    $assignment->execute([$assignmentId, $poolId]);
    if (!$assignment->fetchColumn()) {
        throw new InvalidArgumentException('Die aktive Zuordnung wurde nicht gefunden.');
    }
    $database->prepare('UPDATE license_device_assignments SET removed_at = UTC_TIMESTAMP(6), removed_by = ? WHERE id = ?')
        ->execute([$actorId, $assignmentId]);
}

function licenseDeviceAssignments(PDO $database, array $poolIds): array
{
    if ($poolIds === []) {
        return [];
    }
    foreach ($poolIds as $poolId) {
        if (!is_int($poolId) || $poolId <= 0) {
            throw new InvalidArgumentException('Ungültiger Lizenzbestand.');
        }
    }
    $poolIds = array_values(array_unique($poolIds));
    $query = $database->prepare(
        'SELECT a.id, a.license_pool_id, a.device_id, a.assigned_at, d.inventory_number, d.designation
         FROM license_device_assignments a INNER JOIN devices d ON d.id = a.device_id
         WHERE a.removed_at IS NULL AND a.license_pool_id IN ('
         . implode(', ', array_fill(0, count($poolIds), '?')) . ')
         ORDER BY d.inventory_number, a.id'
    );
    $query->execute($poolIds);
    return $query->fetchAll();
}

function deviceLicenseAssignments(PDO $database, int $deviceId): array
{
    if ($deviceId <= 0) {
        throw new InvalidArgumentException('Ungültige Geräte-ID.');
    }
    $query = $database->prepare(
        'SELECT p.name AS product_name, p.publisher, l.license_model, l.status
         FROM license_device_assignments a
         INNER JOIN license_pools l ON l.id = a.license_pool_id
         INNER JOIN software_products p ON p.id = l.product_id
         WHERE a.device_id = ? AND a.removed_at IS NULL
         ORDER BY p.name, l.id'
    );
    $query->execute([$deviceId]);
    return $query->fetchAll();
}

function requireLicenseManager(PDO $database, mixed $actorId): void
{
    if (!is_int($actorId) || $actorId <= 0) {
        throw new InvalidArgumentException('Ungültiges Benutzerkonto.');
    }
    if (!licensePermissionsAvailable($database)) {
        throw new RuntimeException('Die Migration für Lizenzberechtigungen wurde noch nicht ausgeführt.');
    }
    $actor = $database->prepare(
        'SELECT id FROM app_users WHERE id = ? AND active = 1 AND can_manage_licenses = 1 FOR SHARE'
    );
    $actor->execute([$actorId]);
    if (!$actor->fetchColumn()) {
        throw new RuntimeException('Nur aktive Konten mit Lizenzverwaltungsrecht dürfen Lizenzdaten ändern.');
    }
}

function licenseKeyStorageAvailable(PDO $database): bool
{
    $count = (int) $database->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'license_keys'"
    )->fetchColumn();
    if ($count !== 0 && $count !== 1) {
        throw new RuntimeException('Das Schema für Lizenzschlüssel ist unvollständig.');
    }
    return $count === 1;
}

function requireLicenseKeyStorage(PDO $database): void
{
    if (!licenseCatalogAvailable($database) || !licenseKeyStorageAvailable($database)) {
        throw new RuntimeException('Die Lizenzschlüsseltabelle wurde noch nicht eingerichtet.');
    }
}

function requireLicenseKeyViewer(PDO $database, mixed $actorId, bool $twoFactorComplete): void
{
    if (!is_int($actorId) || $actorId <= 0) {
        throw new InvalidArgumentException('Ungültiges Benutzerkonto.');
    }
    if (!$twoFactorComplete) {
        throw new LicenseKeyAccessDeniedException('Für die Klartextanzeige ist eine abgeschlossene 2FA erforderlich.');
    }
    if (!licensePermissionsAvailable($database)) {
        throw new RuntimeException('Die Migration für Lizenzberechtigungen wurde noch nicht ausgeführt.');
    }
    $actor = $database->prepare(
        'SELECT can_view_license_keys FROM app_users WHERE id = ? AND active = 1 FOR SHARE'
    );
    $actor->execute([$actorId]);
    $permissions = $actor->fetch();
    if ($permissions === false || !licenseKeyAccessAllowed($permissions, $twoFactorComplete)) {
        throw new LicenseKeyAccessDeniedException('Das Konto ist nicht für die Klartextanzeige berechtigt.');
    }
}

function licenseKeyRecordsForPools(PDO $database, array $poolIds): array
{
    if ($poolIds === []) {
        return [];
    }
    foreach ($poolIds as $poolId) {
        if (!is_int($poolId) || $poolId <= 0) {
            throw new InvalidArgumentException('Ungültiger Lizenzbestand.');
        }
    }
    $poolIds = array_values(array_unique($poolIds));
    $placeholders = implode(', ', array_fill(0, count($poolIds), '?'));
    $query = $database->prepare(
        'SELECT id, license_pool_id, status, created_at, revoked_at
         FROM license_keys WHERE license_pool_id IN (' . $placeholders . ')
         ORDER BY license_pool_id, created_at DESC, id DESC'
    );
    $query->execute($poolIds);
    return $query->fetchAll();
}

function storeLicenseKey(PDO $database, mixed $actorId, mixed $poolId, mixed $plaintext): int
{
    requireLicenseKeyStorage($database);
    requireLicenseManager($database, $actorId);
    if (!is_int($poolId) || $poolId <= 0) {
        throw new InvalidArgumentException('Ungültiger Lizenzbestand.');
    }
    if (!is_string($plaintext) || $plaintext === '' || strlen($plaintext) > 4096
        || str_contains($plaintext, "\0")) {
        throw new InvalidArgumentException('Der Lizenzschlüssel ist leer oder ungültig.');
    }
    $pool = $database->prepare('SELECT status FROM license_pools WHERE id = ? FOR UPDATE');
    $pool->execute([$poolId]);
    $status = $pool->fetchColumn();
    if (!is_string($status)) {
        throw new InvalidArgumentException('Der Lizenzbestand wurde nicht gefunden.');
    }
    if ($status === 'archived') {
        throw new InvalidArgumentException('Für archivierte Lizenzbestände können keine Schlüssel gespeichert werden.');
    }

    $keyId = random_int(1, PHP_INT_MAX);
    $encrypted = encryptLicenseSecretWithConfiguration($plaintext, $keyId, $poolId);
    $insert = $database->prepare(
        "INSERT INTO license_keys (id, license_pool_id, key_version, encrypted_value, status)
         VALUES (?, ?, ?, ?, 'active')"
    );
    $insert->execute([$keyId, $poolId, $encrypted['version'], $encrypted['ciphertext']]);
    return $keyId;
}

function readLicenseKey(PDO $database, mixed $actorId, mixed $keyId, bool $twoFactorComplete): array
{
    requireLicenseKeyStorage($database);
    requireLicenseKeyViewer($database, $actorId, $twoFactorComplete);
    if (!is_int($keyId) || $keyId <= 0) {
        throw new InvalidArgumentException('Ungültiger Lizenzschlüssel.');
    }
    $query = $database->prepare(
        'SELECT license_keys.id, license_keys.license_pool_id, license_keys.key_version,
                license_keys.encrypted_value, license_keys.status, license_pools.status AS pool_status
         FROM license_keys INNER JOIN license_pools ON license_pools.id = license_keys.license_pool_id
         WHERE license_keys.id = ? FOR SHARE'
    );
    $query->execute([$keyId]);
    $record = $query->fetch();
    if ($record === false || $record['status'] !== 'active' || $record['pool_status'] === 'archived') {
        throw new InvalidArgumentException('Der Lizenzschlüssel ist nicht verfügbar.');
    }
    return [
        'pool_id' => (int) $record['license_pool_id'],
        'value' => decryptLicenseSecretWithConfiguration(
            (string) $record['encrypted_value'],
            (int) $record['id'],
            (int) $record['key_version'],
            (int) $record['license_pool_id']
        ),
    ];
}

function searchLicenseKeysExact(PDO $database, mixed $actorId, mixed $plaintext, bool $twoFactorComplete): array
{
    requireLicenseKeyStorage($database);
    requireLicenseKeyViewer($database, $actorId, $twoFactorComplete);
    if (!is_string($plaintext) || $plaintext === '' || strlen($plaintext) > 4096
        || str_contains($plaintext, "\0")) {
        throw new InvalidArgumentException('Der Lizenzschlüssel ist leer oder ungültig.');
    }

    $keys = $database->query(
        "SELECT license_keys.id, license_keys.license_pool_id, license_keys.key_version,
                license_keys.encrypted_value
         FROM license_keys
         INNER JOIN license_pools ON license_pools.id = license_keys.license_pool_id
         WHERE license_keys.status = 'active' AND license_pools.status <> 'archived'
         ORDER BY license_keys.id"
    );
    $poolIds = [];
    while ($record = $keys->fetch()) {
        $candidate = decryptLicenseSecretWithConfiguration(
            (string) $record['encrypted_value'],
            (int) $record['id'],
            (int) $record['key_version'],
            (int) $record['license_pool_id']
        );
        $matches = hash_equals($candidate, $plaintext);
        unset($candidate);
        if ($matches) {
            $poolIds[] = (int) $record['license_pool_id'];
        }
    }
    return array_values(array_unique($poolIds));
}

function revokeLicenseKey(PDO $database, mixed $actorId, mixed $poolId, mixed $keyId): void
{
    requireLicenseKeyStorage($database);
    requireLicenseManager($database, $actorId);
    if (!is_int($poolId) || $poolId <= 0 || !is_int($keyId) || $keyId <= 0) {
        throw new InvalidArgumentException('Ungültiger Lizenzschlüssel.');
    }
    $pool = $database->prepare('SELECT id FROM license_pools WHERE id = ? FOR UPDATE');
    $pool->execute([$poolId]);
    if (!$pool->fetchColumn()) {
        throw new InvalidArgumentException('Der Lizenzbestand wurde nicht gefunden.');
    }
    $key = $database->prepare(
        'SELECT status FROM license_keys WHERE id = ? AND license_pool_id = ? FOR UPDATE'
    );
    $key->execute([$keyId, $poolId]);
    $status = $key->fetchColumn();
    if (!is_string($status)) {
        throw new InvalidArgumentException('Der Lizenzschlüssel wurde nicht gefunden.');
    }
    if ($status === 'revoked') {
        throw new InvalidArgumentException('Der Lizenzschlüssel ist bereits widerrufen.');
    }
    $revoke = $database->prepare(
        "UPDATE license_keys SET status = 'revoked', revoked_at = UTC_TIMESTAMP() WHERE id = ?"
    );
    $revoke->execute([$keyId]);
}

function licenseProductValues(array $input): array
{
    if (isset($input['active']) && $input['active'] !== '1') {
        throw new InvalidArgumentException('Ungültiger Produktstatus.');
    }
    return [
        'name' => field($input, 'product_name', 150),
        'publisher' => field($input, 'publisher', 150, false),
        'notes' => field($input, 'product_notes', 2000, false),
        'active' => isset($input['active']),
    ];
}

function licensePoolValues(array $input): array
{
    $productId = filter_var($input['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($productId === false) {
        throw new InvalidArgumentException('Bitte ein Softwareprodukt auswählen.');
    }
    $model = field($input, 'license_model', 20);
    if (!in_array($model, ['device', 'installation', 'user', 'concurrent', 'site'], true)) {
        throw new InvalidArgumentException('Ungültiges Lizenzmodell.');
    }
    $quantityInput = field($input, 'purchased_quantity', 10, false);
    if ($model === 'site') {
        if ($quantityInput !== '') {
            throw new InvalidArgumentException('Schul- oder Standortlizenzen werden ohne begrenzte Platzzahl geführt.');
        }
        $quantity = null;
    } else {
        if (!preg_match('/\A[1-9][0-9]{0,8}\z/', $quantityInput)) {
            throw new InvalidArgumentException('Bitte eine positive gekaufte Platzzahl angeben.');
        }
        $quantity = (int) $quantityInput;
    }

    $price = field($input, 'purchase_price', 13, false);
    if ($price !== '' && !preg_match('/\A[0-9]{1,10}(?:[.,][0-9]{1,2})?\z/', $price)) {
        throw new InvalidArgumentException('Der Kaufpreis muss eine nicht negative Zahl mit höchstens zwei Nachkommastellen sein.');
    }
    $status = field($input, 'status', 20);
    if (!in_array($status, ['active', 'disabled'], true)) {
        throw new InvalidArgumentException('Ungültiger Lizenzstatus.');
    }

    return [
        'product_id' => (int) $productId,
        'license_model' => $model,
        'purchased_quantity' => $quantity,
        'supplier' => field($input, 'supplier', 150, false),
        'purchase_date' => dateField($input, 'purchase_date', false),
        'purchase_price' => $price === '' ? null : str_replace(',', '.', $price),
        'contract_reference' => field($input, 'contract_reference', 100, false),
        'notes' => field($input, 'license_notes', 2000, false),
        'status' => $status,
    ];
}

function licensePeriodValues(array $input): array
{
    $validFrom = dateField($input, 'valid_from');
    $expiresOn = dateField($input, 'expires_on', false);
    if ($expiresOn !== null && $expiresOn < $validFrom) {
        throw new InvalidArgumentException('Das Ablaufdatum darf nicht vor dem Gültigkeitsbeginn liegen.');
    }
    $renewalCycle = field($input, 'renewal_cycle', 20);
    if (!in_array($renewalCycle, ['manual', 'monthly', 'annual', 'other'], true)) {
        throw new InvalidArgumentException('Ungültiger Verlängerungsrhythmus.');
    }
    return [
        'valid_from' => $validFrom,
        'expires_on' => $expiresOn,
        'renewal_cycle' => $renewalCycle,
    ];
}

function saveLicenseProduct(PDO $database, array $input, mixed $actorId, ?int $productId = null): int
{
    if (!licenseCatalogAvailable($database)) {
        throw new RuntimeException('Die Lizenzdatenbank wurde noch nicht eingerichtet.');
    }
    requireLicenseManager($database, $actorId);
    $values = licenseProductValues($input);
    if ($productId !== null) {
        if ($productId <= 0) {
            throw new InvalidArgumentException('Ungültiges Softwareprodukt.');
        }
        $existing = $database->prepare('SELECT id FROM software_products WHERE id = ? FOR UPDATE');
        $existing->execute([$productId]);
        if (!$existing->fetchColumn()) {
            throw new InvalidArgumentException('Das Softwareprodukt wurde nicht gefunden.');
        }
        $update = $database->prepare(
            'UPDATE software_products SET name = ?, publisher = ?, notes = ?, active = ? WHERE id = ?'
        );
        $update->execute([
            $values['name'], $values['publisher'], $values['notes'], $values['active'] ? 1 : 0, $productId,
        ]);
        return $productId;
    }

    $insert = $database->prepare(
        'INSERT INTO software_products (name, publisher, notes, active) VALUES (?, ?, ?, ?)'
    );
    $insert->execute([$values['name'], $values['publisher'], $values['notes'], $values['active'] ? 1 : 0]);
    return (int) $database->lastInsertId();
}

function saveLicensePool(PDO $database, array $input, mixed $actorId, ?int $poolId = null): int
{
    if (!licenseCatalogAvailable($database)) {
        throw new RuntimeException('Die Lizenzdatenbank wurde noch nicht eingerichtet.');
    }
    requireLicenseManager($database, $actorId);
    $values = licensePoolValues($input);
    $product = $database->prepare('SELECT id FROM software_products WHERE id = ? FOR SHARE');
    $product->execute([$values['product_id']]);
    if (!$product->fetchColumn()) {
        throw new InvalidArgumentException('Das Softwareprodukt wurde nicht gefunden.');
    }

    $columns = [
        'product_id', 'license_model', 'purchased_quantity', 'supplier', 'purchase_date',
        'purchase_price', 'contract_reference', 'notes', 'status',
    ];
    $parameters = array_map(static fn (string $column): mixed => $values[$column], $columns);
    if ($poolId !== null) {
        if ($poolId <= 0) {
            throw new InvalidArgumentException('Ungültiger Lizenzbestand.');
        }
        $existing = $database->prepare('SELECT status, product_id, license_model FROM license_pools WHERE id = ? FOR UPDATE');
        $existing->execute([$poolId]);
        $existingPool = $existing->fetch();
        if ($existingPool === false) {
            throw new InvalidArgumentException('Der Lizenzbestand wurde nicht gefunden.');
        }
        if ($existingPool['status'] === 'archived') {
            throw new InvalidArgumentException('Archivierte Lizenzbestände können nicht mehr geändert werden.');
        }
        if ((int) $existingPool['product_id'] !== $values['product_id']
                || $existingPool['license_model'] !== $values['license_model']) {
            if (licenseConcurrentUsageAvailable($database)) {
                $usage = $database->prepare('SELECT license_pool_id FROM license_concurrent_usage WHERE license_pool_id = ? FOR UPDATE');
                $usage->execute([$poolId]);
                if ($usage->fetchColumn() !== false) {
                    throw new InvalidArgumentException('Produkt und Lizenzmodell können mit erfasster Concurrent-Belegung nicht geändert werden. Bitte zuerst die Belegung entfernen.');
                }
            }
            foreach ([
                'license_device_assignments' => licenseDeviceAssignmentsAvailable($database),
                'license_user_assignments' => licenseUserAssignmentsAvailable($database),
            ] as $table => $available) {
                if ($available) {
                    $activeAssignments = $database->prepare(
                        'SELECT id FROM ' . $table . ' WHERE license_pool_id = ? AND removed_at IS NULL FOR UPDATE'
                    );
                    $activeAssignments->execute([$poolId]);
                    if ($activeAssignments->fetch() !== false) {
                        throw new InvalidArgumentException('Produkt und Lizenzmodell können mit aktiven Zuordnungen nicht geändert werden.');
                    }
                }
            }
        }
        $assignments = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', $columns));
        $update = $database->prepare('UPDATE license_pools SET ' . $assignments . ' WHERE id = ?');
        $update->execute([...$parameters, $poolId]);
        return $poolId;
    }

    $insert = $database->prepare(
        'INSERT INTO license_pools (' . implode(', ', $columns) . ') VALUES ('
        . implode(', ', array_fill(0, count($columns), '?')) . ')'
    );
    $insert->execute($parameters);
    return (int) $database->lastInsertId();
}

function appendLicensePeriod(PDO $database, mixed $actorId, mixed $poolId, array $input): int
{
    if (!licenseCatalogAvailable($database)) {
        throw new RuntimeException('Die Lizenzdatenbank wurde noch nicht eingerichtet.');
    }
    requireLicenseManager($database, $actorId);
    if (!is_int($poolId) || $poolId <= 0) {
        throw new InvalidArgumentException('Ungültiger Lizenzbestand.');
    }
    $values = licensePeriodValues($input);
    $pool = $database->prepare('SELECT status FROM license_pools WHERE id = ? FOR UPDATE');
    $pool->execute([$poolId]);
    $status = $pool->fetchColumn();
    if (!is_string($status)) {
        throw new InvalidArgumentException('Der Lizenzbestand wurde nicht gefunden.');
    }
    if ($status === 'archived') {
        throw new InvalidArgumentException('Für archivierte Lizenzbestände können keine Laufzeiten ergänzt werden.');
    }

    $latest = $database->prepare(
        'SELECT valid_from, expires_on FROM license_periods
         WHERE license_pool_id = ? ORDER BY valid_from DESC, id DESC LIMIT 1 FOR UPDATE'
    );
    $latest->execute([$poolId]);
    $previous = $latest->fetch();
    if ($previous !== false && ($previous['expires_on'] === null
        || $values['valid_from'] <= $previous['expires_on'])) {
        throw new InvalidArgumentException('Die neue Laufzeit muss nach der vorherigen Laufzeit beginnen.');
    }
    $insert = $database->prepare(
        'INSERT INTO license_periods (license_pool_id, valid_from, expires_on, renewal_cycle)
         VALUES (?, ?, ?, ?)'
    );
    $insert->execute([$poolId, $values['valid_from'], $values['expires_on'], $values['renewal_cycle']]);
    return (int) $database->lastInsertId();
}

function archiveLicensePool(PDO $database, mixed $actorId, mixed $poolId): void
{
    if (!licenseCatalogAvailable($database)) {
        throw new RuntimeException('Die Lizenzdatenbank wurde noch nicht eingerichtet.');
    }
    requireLicenseManager($database, $actorId);
    if (!is_int($poolId) || $poolId <= 0) {
        throw new InvalidArgumentException('Ungültiger Lizenzbestand.');
    }
    $pool = $database->prepare('SELECT status FROM license_pools WHERE id = ? FOR UPDATE');
    $pool->execute([$poolId]);
    $status = $pool->fetchColumn();
    if (!is_string($status)) {
        throw new InvalidArgumentException('Der Lizenzbestand wurde nicht gefunden.');
    }
    if ($status === 'archived') {
        throw new InvalidArgumentException('Der Lizenzbestand ist bereits archiviert.');
    }
    $update = $database->prepare("UPDATE license_pools SET status = 'archived' WHERE id = ?");
    $update->execute([$poolId]);
}

function licenseProducts(PDO $database): array
{
    return $database->query(
        'SELECT id, name, publisher, notes, active FROM software_products ORDER BY name, publisher, id'
    )->fetchAll();
}

function licensePeriods(PDO $database): array
{
    return $database->query(
        'SELECT license_pool_id, valid_from, expires_on, renewal_cycle
         FROM license_periods ORDER BY license_pool_id, valid_from DESC, id DESC'
    )->fetchAll();
}

function licensePools(PDO $database, string $search = ''): array
{
    $importIdColumn = licenseImportIdsAvailable($database) ? 'pool.import_id' : 'NULL';
    $sql = 'SELECT pool.id, pool.product_id, product.name AS product_name, product.publisher,
                   ' . $importIdColumn . ' AS import_id, pool.license_model, pool.purchased_quantity, pool.supplier, pool.purchase_date,
                   pool.purchase_price, pool.contract_reference, pool.notes, pool.status,
                   (SELECT period.valid_from FROM license_periods period
                    WHERE period.license_pool_id = pool.id
                    ORDER BY period.valid_from DESC, period.id DESC LIMIT 1) AS valid_from,
                   (SELECT period.expires_on FROM license_periods period
                    WHERE period.license_pool_id = pool.id
                    ORDER BY period.valid_from DESC, period.id DESC LIMIT 1) AS expires_on,
                   (SELECT period.renewal_cycle FROM license_periods period
                    WHERE period.license_pool_id = pool.id
                    ORDER BY period.valid_from DESC, period.id DESC LIMIT 1) AS renewal_cycle
            FROM license_pools pool INNER JOIN software_products product ON product.id = pool.product_id';
    $parameters = [];
    if ($search !== '') {
        $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
        $sql .= " WHERE (product.name LIKE ? ESCAPE '!' OR product.publisher LIKE ? ESCAPE '!'
                   OR pool.supplier LIKE ? ESCAPE '!' OR pool.contract_reference LIKE ? ESCAPE '!'";
        $parameters = [$pattern, $pattern, $pattern, $pattern];
        if (licenseDeviceAssignmentsAvailable($database)) {
            $sql .= " OR EXISTS (
                SELECT 1 FROM license_device_assignments assignment
                INNER JOIN devices device ON device.id = assignment.device_id
                WHERE assignment.license_pool_id = pool.id AND assignment.removed_at IS NULL
                  AND (device.inventory_number LIKE ? ESCAPE '!' OR device.designation LIKE ? ESCAPE '!')
            )";
            $parameters[] = $pattern;
            $parameters[] = $pattern;
        }
        if (licenseUserAssignmentsAvailable($database)) {
            $sql .= " OR EXISTS (
                SELECT 1 FROM license_user_assignments user_assignment
                WHERE user_assignment.license_pool_id = pool.id AND user_assignment.removed_at IS NULL
                  AND user_assignment.user_name LIKE ? ESCAPE '!'
            )";
            $parameters[] = $pattern;
        }
        $sql .= ')';
    }
    $sql .= ' ORDER BY product.name, pool.id DESC';
    $query = $database->prepare($sql);
    $query->execute($parameters);
    return $query->fetchAll();
}

function licenseMetadataCsv(array $pools): string
{
    $stream = fopen('php://temp', 'w+');
    if ($stream === false) {
        throw new RuntimeException('CSV-Ausgabe konnte nicht erstellt werden.');
    }
    try {
        $columns = [
            'import_id' => 'Import-ID', 'product_name' => 'Produkt', 'publisher' => 'Hersteller',
            'license_model' => 'Lizenzmodell', 'purchased_quantity' => 'Gekaufte Plätze',
            'status' => 'Status', 'supplier' => 'Lieferant', 'purchase_date' => 'Kaufdatum',
            'purchase_price' => 'Kaufpreis', 'contract_reference' => 'Vertragsreferenz',
            'valid_from' => 'Gültig ab', 'expires_on' => 'Ablaufdatum', 'renewal_cycle' => 'Verlängerung',
        ];
        if (fwrite($stream, "\xEF\xBB\xBF") !== 3
            || fputcsv($stream, array_values($columns), ';', '"', '') === false) {
            throw new RuntimeException('CSV-Ausgabe konnte nicht geschrieben werden.');
        }
        foreach ($pools as $pool) {
            $values = [];
            foreach (array_keys($columns) as $column) {
                if (!array_key_exists($column, $pool)) {
                    throw new RuntimeException('Bestandsmetadaten für den CSV-Export sind unvollständig.');
                }
                $value = (string) ($pool[$column] ?? '');
                if (preg_match('/\A(?:[\t\r\n]|[\x00-\x20]*[=+\-@])/', $value) === 1) {
                    $value = "'" . $value;
                }
                $values[] = $value;
            }
            if (fputcsv($stream, $values, ';', '"', '') === false) {
                throw new RuntimeException('CSV-Ausgabe konnte nicht geschrieben werden.');
            }
        }
        if (!rewind($stream) || ($csv = stream_get_contents($stream)) === false) {
            throw new RuntimeException('CSV-Ausgabe konnte nicht gelesen werden.');
        }
        return $csv;
    } finally {
        fclose($stream);
    }
}

function licenseModelLabels(): array
{
    return [
        'device' => 'Pro Gerät',
        'installation' => 'Pro Installation',
        'user' => 'Pro Benutzerkennung',
        'concurrent' => 'Gleichzeitige Nutzung',
        'site' => 'Schul- oder Standortlizenz',
    ];
}

function licenseStatusLabels(): array
{
    return ['active' => 'Aktiv', 'disabled' => 'Stillgelegt', 'archived' => 'Archiviert'];
}

function licensePoolStatusLabel(array $pool, ?DateTimeImmutable $today = null): string
{
    $labels = licenseStatusLabels();
    $status = $pool['status'] ?? null;
    if (!is_string($status) || !isset($labels[$status])) {
        throw new InvalidArgumentException('Ungültiger Lizenzstatus.');
    }
    if ($status !== 'active') {
        return $labels[$status];
    }
    $validFrom = $pool['valid_from'] ?? null;
    if (!is_string($validFrom)) {
        return 'Aktiv (keine Laufzeit erfasst)';
    }
    $todayText = ($today ?? new DateTimeImmutable('today'))->format('Y-m-d');
    if ($validFrom > $todayText) {
        return 'Geplant';
    }
    $expiresOn = $pool['expires_on'] ?? null;
    if (is_string($expiresOn) && $expiresOn < $todayText) {
        return 'Abgelaufen';
    }
    return 'Aktiv';
}

function filterLicensePools(
    array $pools,
    string $model,
    string $status,
    ?DateTimeImmutable $today = null,
    ?string $expiresFrom = null,
    ?string $expiresTo = null,
    ?int $expiresWithinDays = null
): array {
    $statuses = [
        'active' => ['Aktiv', 'Aktiv (keine Laufzeit erfasst)'],
        'planned' => ['Geplant'],
        'expired' => ['Abgelaufen'],
        'disabled' => ['Stillgelegt'],
        'archived' => ['Archiviert'],
    ];
    if (($model !== '' && !array_key_exists($model, licenseModelLabels()))
        || ($status !== '' && !array_key_exists($status, $statuses))) {
        throw new InvalidArgumentException('Ungültiger Lizenzfilter.');
    }
    $expiresFrom = dateField(['Ablauf ab' => $expiresFrom ?? ''], 'Ablauf ab', false);
    $expiresTo = dateField(['Ablauf bis' => $expiresTo ?? ''], 'Ablauf bis', false);
    if ($expiresFrom !== null && $expiresTo !== null && $expiresFrom > $expiresTo) {
        throw new InvalidArgumentException('Das Beginn-Datum darf nicht nach dem Enddatum liegen.');
    }
    if ($expiresWithinDays !== null && ($expiresWithinDays < 0 || $expiresWithinDays > 9999)) {
        throw new InvalidArgumentException('Ungültiger Zeitraum für bald ablaufende Lizenzen.');
    }
    $today ??= new DateTimeImmutable('today');
    $todayText = $today->format('Y-m-d');
    $upcomingEnd = $expiresWithinDays === null ? null : $today->modify('+' . $expiresWithinDays . ' days')->format('Y-m-d');
    return array_values(array_filter($pools, static fn (array $pool): bool =>
        ($model === '' || $pool['license_model'] === $model)
        && ($status === '' || in_array(licensePoolStatusLabel($pool, $today), $statuses[$status], true))
        && (($expiresFrom === null && $expiresTo === null)
            || (is_string($pool['expires_on'])
                && ($expiresFrom === null || $pool['expires_on'] >= $expiresFrom)
                && ($expiresTo === null || $pool['expires_on'] <= $expiresTo)))
        && ($upcomingEnd === null || (is_string($pool['expires_on'])
            && $pool['expires_on'] >= $todayText && $pool['expires_on'] <= $upcomingEnd))
    ));
}

function filterLicensePoolsByOccupancy(
    array $pools,
    string $occupancy,
    ?array $deviceAssignments,
    ?array $userAssignments,
    ?array $concurrentUsage = null
): array {
    if (!in_array($occupancy, ['', 'free', 'assigned', 'over'], true)) {
        throw new InvalidArgumentException('Ungültiger Belegungsfilter.');
    }
    if ($occupancy === '') {
        return $pools;
    }
    return array_values(array_filter($pools, static function (array $pool) use (
        $occupancy, $deviceAssignments, $userAssignments, $concurrentUsage
    ): bool {
        if ($pool['license_model'] === 'concurrent') {
            $usage = $concurrentUsage[(int) $pool['id']] ?? null;
            if (!is_array($usage)) {
                return false;
            }
            $count = (int) $usage['usage_count'];
            $quantity = (int) $pool['purchased_quantity'];
            if ($quantity < 1) {
                throw new RuntimeException('Die Platzzahl des Lizenzbestands ist ungültig.');
            }
            return match ($occupancy) {
                'assigned' => $count > 0,
                'free' => $count < $quantity,
                'over' => $count > $quantity,
            };
        }
        $assignments = match ($pool['license_model']) {
            'device', 'site' => $deviceAssignments,
            'user' => $userAssignments,
            default => null,
        };
        if ($assignments === null) {
            return false;
        }
        $count = count($assignments[(int) $pool['id']] ?? []);
        if ($occupancy === 'assigned') {
            return $count > 0;
        }
        if ($pool['license_model'] === 'site') {
            return false;
        }
        if ($pool['purchased_quantity'] === null || (int) $pool['purchased_quantity'] < 1) {
            throw new RuntimeException('Die Platzzahl des Lizenzbestands ist ungültig.');
        }
        $quantity = (int) $pool['purchased_quantity'];
        return $occupancy === 'free' ? $count < $quantity : $count > $quantity;
    }));
}
