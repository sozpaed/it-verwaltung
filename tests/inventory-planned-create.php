<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/inventory.php';

$configPath = getenv('ITDOKU_2FA_TEST_CONFIG');
if (!is_string($configPath) || !is_file($configPath)) {
    throw new RuntimeException('ITDOKU_2FA_TEST_CONFIG muss auf eine isolierte Testdatenbank zeigen.');
}
$config = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($config) || !is_int($config['port'] ?? null) || $config['port'] < 1
    || $config['port'] > 65535 || $config['port'] === 3307 || !is_string($config['password'] ?? null)) {
    throw new RuntimeException('Ungültige isolierte Testdatenbankkonfiguration.');
}
$dsn = 'mysql:host=127.0.0.1;port=' . $config['port'] . ';dbname=itdoku_2fa_test;charset=utf8mb4';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$db = new PDO($dsn, 'itdoku_test', $config['password'], $options);
$other = new PDO($dsn, 'itdoku_test', $config['password'], $options);
$other->exec('SET SESSION innodb_lock_wait_timeout = 1');
foreach (['devices', 'inventory_identities', 'inventory_number_history', 'inventory_position_expansions',
    'inventory_position_expansion_items', 'audit_events'] as $table) {
    if ((int) $db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn() !== 0) {
        throw new RuntimeException('Die isolierte Testdatenbank muss ein leeres Inventar und Audit-Protokoll enthalten.');
    }
}
$state = $db->query('SELECT last_sequence, last_hash FROM audit_log_state WHERE id = 1')->fetch();
if ((int) $db->query('SELECT position_width FROM inventory_position_state WHERE id = 1')->fetchColumn() !== 3
    || $state === false || (int) $state['last_sequence'] !== 0 || $state['last_hash'] !== AUDIT_ZERO_HASH) {
    throw new RuntimeException('Ungültiger Ausgangszustand der isolierten Testdatenbank.');
}

function expectPlannedCreate(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectPlannedCreateFailure(callable $action, string $class, string $message): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        if ($exception instanceof $class && str_contains($exception->getMessage(), $message)) {
            return;
        }
        throw $exception;
    }
    throw new RuntimeException('Die fehlerhafte Geräteanlage wurde angenommen.');
}

$createdIds = [];
try {
    expectPlannedCreateFailure(
        fn () => createDeviceWithPlannedNumber($db, [], 'area', 'LNB', '00', 'PC', 1),
        InvalidArgumentException::class, 'Charge'
    );
    $db->beginTransaction();
    $first = createDeviceWithPlannedNumber($db, [], 'area', 'LNB', '01', 'PC', 1);
    $identity = (int) $db->query('SELECT id FROM inventory_identities WHERE device_id = ' . $first['id'])->fetchColumn();
    $db->prepare('INSERT INTO inventory_number_history (inventory_number, identity_id, retired_at) VALUES (?, ?, NOW(6))')
        ->execute(['lnb01pc002', $identity]);
    $next = createDeviceWithPlannedNumber($db, [], 'area', 'LNB', '01', 'PC', 1);
    expectPlannedCreate($first['number'] === 'LNB01PC001' && $next['number'] === 'LNB01PC003'
        && $first['expansions'] === 0 && $next['expansions'] === 0,
        'Aktuelle oder historische Nummern wurden nicht korrekt übersprungen.');
    expectPlannedCreate(inventoryHistoryFind($db, $next['number'])['device_id'] == $next['id'],
        'Geräteanlage und Historie wurden nicht gemeinsam gespeichert.');
    expectPlannedCreateFailure(
        fn () => createDeviceWithPlannedNumber($other, [], 'room', 'E01', '01', 'PC', 1),
        PDOException::class, 'Lock wait timeout'
    );
    expectPlannedCreate(!$other->inTransaction(), 'Fehlgeschlagene parallele Anlage ließ eine Transaktion offen.');
    $db->rollBack();

    $db->beginTransaction();
    $db->exec('INSERT INTO inventory_identities (device_id, deleted_at) VALUES (NULL, NOW(6))');
    $deletedIdentity = (int) $db->lastInsertId();
    $history = $db->prepare('INSERT INTO inventory_number_history (inventory_number, identity_id, retired_at) VALUES (?, ?, NOW(6))');
    for ($position = 1; $position <= 999; $position++) {
        $history->execute(['LNB01PC' . str_pad((string) $position, 3, '0', STR_PAD_LEFT), $deletedIdentity]);
    }
    $history->execute(['lnb01pc0001', $deletedIdentity]);
    $existingId = saveDevice($db, ['Inventarnummer' => 'E0102MO001'], null);
    inventoryHistoryRegister($db, $existingId);
    expectPlannedCreateFailure(
        fn () => createDeviceWithPlannedNumber($db, ['inventory_area_id' => '999999999'], 'area', 'LNB', '01', 'PC', 1),
        PDOException::class, 'foreign key constraint fails'
    );
    expectPlannedCreate($db->inTransaction()
        && (int) $db->query('SELECT position_width FROM inventory_position_state WHERE id = 1')->fetchColumn() === 3
        && (int) $db->query('SELECT COUNT(*) FROM inventory_position_expansions')->fetchColumn() === 0
        && (int) $db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() === 0
        && inventoryHistoryFind($db, 'E0102MO0001') === null,
        'Ein Fehler nach der Erweiterung hinterließ Teiländerungen in der äußeren Transaktion.');
    $created = createDeviceWithPlannedNumber($db, [], 'area', 'LNB', '01', 'PC', 1);
    expectPlannedCreate($created['number'] === 'LNB01PC0002' && $created['expansions'] === 1
        && (int) $db->query('SELECT position_width FROM inventory_position_state WHERE id = 1')->fetchColumn() === 4,
        'Blockerschöpfung und Erweiterung wurden nicht korrekt verarbeitet.');
    expectPlannedCreate(inventoryHistoryFind($db, 'E0102MO001')['retired_at'] !== null
        && inventoryHistoryFind($db, 'E0102MO0001')['retired_at'] === null
        && (int) inventoryHistoryFind($db, $created['number'])['device_id'] === $created['id']
        && (int) $db->query('SELECT COUNT(*) FROM inventory_position_expansion_items WHERE relabeled_at IS NULL')->fetchColumn() === 1
        && (int) $db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() === 2,
        'Erweiterung, Wiedervorlage, Geräteanlage oder Audit sind unvollständig.');
    $db->rollBack();
    expectPlannedCreate((int) $db->query('SELECT position_width FROM inventory_position_state WHERE id = 1')->fetchColumn() === 3
        && (int) $db->query('SELECT COUNT(*) FROM devices')->fetchColumn() === 0
        && (int) $db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() === 0,
        'Rollback der äußeren Transaktion hat nicht alle Änderungen entfernt.');

    $db->beginTransaction();
    $db->exec('INSERT INTO inventory_identities (device_id, deleted_at) VALUES (NULL, NOW(6))');
    $deletedIdentity = (int) $db->lastInsertId();
    for ($position = 1; $position <= 999; $position++) {
        $history->execute(['LNB01PC' . str_pad((string) $position, 3, '0', STR_PAD_LEFT), $deletedIdentity]);
    }
    $empty = createDeviceWithPlannedNumber($db, [], 'area', 'LNB', '01', 'PC', 1);
    expectPlannedCreate($empty['number'] === 'LNB01PC0001' && $empty['expansions'] === 1
        && (int) $db->query('SELECT COUNT(*) FROM inventory_position_expansion_items')->fetchColumn() === 0,
        'Ein nur durch gelöschte Geräte belegter Block konnte nicht erweitert werden.');
    $db->rollBack();

    $other->beginTransaction();
    $other->query('SELECT COUNT(*) FROM devices')->fetchColumn();
    $standalone = createDeviceWithPlannedNumber($db, [], 'room', 'E01', '99', 'MO', 1);
    $createdIds[] = $standalone['id'];
    expectPlannedCreate(!$db->inTransaction() && $standalone['number'] === 'E0199MO001'
        && count(auditEvents($db)) === 1, 'Eigenständige Geräteanlage wurde nicht vollständig bestätigt.');
    $stale = createDeviceWithPlannedNumber($other, [], 'room', 'E01', '99', 'MO', 1);
    $createdIds[] = $stale['id'];
    expectPlannedCreate($stale['number'] === 'E0199MO002', 'Anlage verwendete einen veralteten Datenstand.');
    $other->commit();
    expectPlannedCreate(count(auditEvents($db)) === 2, 'Audit-Protokoll nach paralleler Anlage ist unvollständig.');
    echo "Geplante Geräteanlage, Blockerweiterung und Rollback erfolgreich getestet.\n";
} finally {
    if ($other->inTransaction()) {
        $other->rollBack();
    }
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    foreach ($createdIds as $createdId) {
        $identityQuery = $db->prepare('SELECT id FROM inventory_identities WHERE device_id = ?');
        $identityQuery->execute([$createdId]);
        $createdIdentity = $identityQuery->fetchColumn();
        if ($createdIdentity !== false) {
            $db->prepare('DELETE FROM inventory_number_history WHERE identity_id = ?')->execute([$createdIdentity]);
            $db->prepare('DELETE FROM inventory_identities WHERE id = ?')->execute([$createdIdentity]);
        }
        $db->prepare('DELETE FROM devices WHERE id = ?')->execute([$createdId]);
    }
    $db->exec('DELETE FROM audit_events');
    $db->prepare('UPDATE audit_log_state SET last_sequence = 0, last_hash = ? WHERE id = 1')->execute([AUDIT_ZERO_HASH]);
}
