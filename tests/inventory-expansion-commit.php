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
foreach (['devices', 'inventory_identities', 'inventory_number_history', 'inventory_position_expansions',
    'inventory_position_expansion_items', 'audit_events'] as $table) {
    if ((int) $db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn() !== 0) {
        throw new RuntimeException('Die isolierte Testdatenbank muss ein leeres Inventar und Audit-Protokoll enthalten.');
    }
}
$auditState = $db->query('SELECT last_sequence, last_hash FROM audit_log_state WHERE id = 1')->fetch();
if ((int) $db->query('SELECT position_width FROM inventory_position_state WHERE id = 1')->fetchColumn() !== 3
    || $auditState === false || (int) $auditState['last_sequence'] !== 0 || $auditState['last_hash'] !== AUDIT_ZERO_HASH) {
    throw new RuntimeException('Ungültiger Ausgangszustand der isolierten Testdatenbank.');
}

function expectExpansionCommit(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectExpansionCommitFailure(callable $action, string $class, string $message): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        if ($exception instanceof $class && str_contains($exception->getMessage(), $message)) {
            return;
        }
        throw $exception;
    }
    throw new RuntimeException('Eine fehlerhafte Erweiterung wurde angenommen.');
}

$devices = [];
$identities = [];
$triggerCreated = false;
$originalHash = null;
$testGroupId = null;
try {
    expectExpansionCommitFailure(fn () => inventoryHistoryExpandPositions($db, 0), InvalidArgumentException::class, 'Benutzerkonto');
    foreach (['LNB01PC001', 'E0199MO999'] as $number) {
        $id = saveDevice($db, ['Inventarnummer' => $number], null);
        $devices[] = $id;
        $identities[] = inventoryHistoryRegister($db, $id);
    }
    $result = inventoryHistoryExpandPositions($db, 1);
    expectExpansionCommit($result['previous_width'] === 3 && $result['new_width'] === 4 && $result['device_count'] === 2,
        'Erweiterungsergebnis ist unvollständig.');
    expectExpansionCommit((int) $db->query('SELECT position_width FROM inventory_position_state WHERE id = 1')->fetchColumn() === 4,
        'Positionsbreite wurde nicht geändert.');
    $old = inventoryHistoryFind($db, 'LNB01PC001');
    $new = inventoryHistoryFind($db, 'LNB01PC0001');
    expectExpansionCommit($old !== null && $old['retired_at'] !== null && (int) $old['device_id'] === $devices[0]
        && $new !== null && $new['retired_at'] === null && (int) $new['device_id'] === $devices[0],
        'Nummernhistorie ist nach der Erweiterung nicht korrekt.');
    $items = $db->query('SELECT previous_number, new_number, relabeled_at FROM inventory_position_expansion_items ORDER BY identity_id')->fetchAll();
    expectExpansionCommit(count($items) === 2 && $items[0]['previous_number'] === 'LNB01PC001'
        && $items[0]['new_number'] === 'LNB01PC0001' && $items[0]['relabeled_at'] === null,
        'Wiedervorlage für Etiketten fehlt.');
    expectExpansionCommit(count(auditEvents($db)) === 1, 'Audit-Ereignis für die Erweiterung fehlt.');

    $db->prepare('INSERT INTO inventory_number_history (inventory_number, identity_id, retired_at) VALUES (?, ?, NOW(6))')
        ->execute(['lnb01pc00001', $identities[0]]);
    expectExpansionCommitFailure(fn () => inventoryHistoryExpandPositions($db, 1), RuntimeException::class, 'bereits vergeben');
    expectExpansionCommit((int) $db->query('SELECT position_width FROM inventory_position_state WHERE id = 1')->fetchColumn() === 4
        && (int) $db->query('SELECT COUNT(*) FROM inventory_position_expansions')->fetchColumn() === 1,
        'Konflikt änderte den Erweiterungszustand.');
    $db->prepare('DELETE FROM inventory_number_history WHERE inventory_number = ?')->execute(['lnb01pc00001']);

    $legacy = saveDevice($db, ['Inventarnummer' => 'ALT-001'], null);
    $devices[] = $legacy;
    $legacyIdentity = inventoryHistoryRegister($db, $legacy);
    $identities[] = $legacyIdentity;
    expectExpansionCommitFailure(fn () => inventoryHistoryExpandPositions($db, 1), RuntimeException::class, 'Positionsbreite');
    expectExpansionCommit((int) $db->query('SELECT position_width FROM inventory_position_state WHERE id = 1')->fetchColumn() === 4
        && (int) $db->query('SELECT COUNT(*) FROM inventory_position_expansions')->fetchColumn() === 1,
        'Ungültige Bestandsnummer änderte den Erweiterungszustand.');
    $db->prepare('DELETE FROM inventory_number_history WHERE identity_id = ?')->execute([$legacyIdentity]);
    $db->prepare('DELETE FROM inventory_identities WHERE id = ?')->execute([$legacyIdentity]);
    $db->prepare('DELETE FROM devices WHERE id = ?')->execute([$legacy]);

    $db->exec('CREATE TRIGGER test_position_failure BEFORE INSERT ON inventory_position_expansion_items
        FOR EACH ROW BEGIN IF NEW.identity_id = ' . $identities[1] . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test item failure'; END IF; END");
    $triggerCreated = true;
    expectExpansionCommitFailure(fn () => inventoryHistoryExpandPositions($db, 1), PDOException::class, 'test item failure');
    expectExpansionCommit((int) $db->query('SELECT position_width FROM inventory_position_state WHERE id = 1')->fetchColumn() === 4
        && (int) $db->query('SELECT COUNT(*) FROM inventory_position_expansions')->fetchColumn() === 1
        && inventoryHistoryFind($db, 'LNB01PC00001') === null
        && inventoryHistoryFind($db, 'LNB01PC0001')['retired_at'] === null,
        'Ein Fehler während der Erweiterung hinterließ Teiländerungen.');
    $db->beginTransaction();
    saveInventorySetting($db, 'group', ['name' => 'Transaktionstest'], null);
    $testGroupId = (int) $db->lastInsertId();
    expectExpansionCommitFailure(fn () => inventoryHistoryExpandPositions($db, 1), PDOException::class, 'test item failure');
    expectExpansionCommit($db->inTransaction()
        && (int) $db->query('SELECT COUNT(*) FROM inventory_position_expansions')->fetchColumn() === 1
        && inventoryHistoryFind($db, 'LNB01PC00001') === null
        && inventoryHistoryFind($db, 'LNB01PC0001')['retired_at'] === null,
        'Fehler in einer äußeren Transaktion hinterließ Teiländerungen.');
    $db->commit();
    $group = $db->prepare('SELECT COUNT(*) FROM inventory_settings WHERE id = ?');
    $group->execute([$testGroupId]);
    expectExpansionCommit((int) $group->fetchColumn() === 1, 'Äußere Transaktion wurde unerwartet zurückgerollt.');
    $db->prepare('DELETE FROM inventory_settings WHERE id = ?')->execute([$testGroupId]);
    $testGroupId = null;
    $db->exec('DROP TRIGGER test_position_failure');
    $triggerCreated = false;

    $originalHash = $db->query('SELECT last_hash FROM audit_log_state WHERE id = 1')->fetchColumn();
    $db->prepare('UPDATE audit_log_state SET last_hash = ? WHERE id = 1')->execute([str_repeat('f', 64)]);
    expectExpansionCommitFailure(fn () => inventoryHistoryExpandPositions($db, 1), RuntimeException::class, 'Integrität');
    expectExpansionCommit((int) $db->query('SELECT position_width FROM inventory_position_state WHERE id = 1')->fetchColumn() === 4
        && (int) $db->query('SELECT COUNT(*) FROM inventory_position_expansion_items')->fetchColumn() === 2
        && inventoryHistoryFind($db, 'LNB01PC00001') === null,
        'Audit-Fehler hinterließ Teiländerungen.');
    $db->prepare('UPDATE audit_log_state SET last_hash = ? WHERE id = 1')->execute([$originalHash]);
    $originalHash = null;

    $other->beginTransaction();
    $nested = inventoryHistoryExpandPositions($other, 1);
    expectExpansionCommit($nested['new_width'] === 5 && $other->inTransaction(),
        'Erweiterung beendete eine äußere Transaktion.');
    $other->rollBack();
    expectExpansionCommit((int) $db->query('SELECT position_width FROM inventory_position_state WHERE id = 1')->fetchColumn() === 4
        && inventoryHistoryFind($db, 'LNB01PC00001') === null && count(auditEvents($db)) === 1,
        'Rollback der äußeren Transaktion ließ eine Erweiterung bestehen.');

    $other->beginTransaction();
    $other->query('SELECT COUNT(*) FROM devices')->fetchColumn();
    $third = saveDevice($db, ['Inventarnummer' => 'LNB01PC0003'], null);
    $devices[] = $third;
    $identities[] = inventoryHistoryRegister($db, $third);
    $repeat = inventoryHistoryExpandPositions($other, 1);
    expectExpansionCommit($repeat['previous_width'] === 4 && $repeat['new_width'] === 5 && $repeat['device_count'] === 3,
        'Erweiterung verwendete einen veralteten Datenstand.');
    $other->commit();
    expectExpansionCommit(inventoryHistoryFind($db, 'LNB01PC00003')['retired_at'] === null
        && (int) $db->query('SELECT COUNT(*) FROM inventory_position_expansion_items WHERE relabeled_at IS NULL')->fetchColumn() === 5
        && count(auditEvents($db)) === 2, 'Wiederholte Erweiterung oder Wiedervorlage fehlt.');
    echo "Transaktionale Positionserweiterung und Rollback erfolgreich getestet.\n";
} finally {
    if ($other->inTransaction()) {
        $other->rollBack();
    }
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    if ($triggerCreated) {
        $db->exec('DROP TRIGGER test_position_failure');
    }
    if (is_string($originalHash)) {
        $db->prepare('UPDATE audit_log_state SET last_hash = ? WHERE id = 1')->execute([$originalHash]);
    }
    if ($testGroupId !== null) {
        $db->prepare('DELETE FROM inventory_settings WHERE id = ?')->execute([$testGroupId]);
    }
    $db->exec('DELETE FROM inventory_position_expansion_items');
    $db->exec('DELETE FROM inventory_position_expansions');
    foreach ($identities as $id) {
        $db->prepare('DELETE FROM inventory_number_history WHERE identity_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM inventory_identities WHERE id = ?')->execute([$id]);
    }
    foreach ($devices as $id) {
        $db->prepare('DELETE FROM devices WHERE id = ?')->execute([$id]);
    }
    $db->exec('UPDATE inventory_position_state SET position_width = 3 WHERE id = 1');
    $db->exec('DELETE FROM audit_events');
    $db->prepare('UPDATE audit_log_state SET last_sequence = 0, last_hash = ? WHERE id = 1')->execute([AUDIT_ZERO_HASH]);
}
