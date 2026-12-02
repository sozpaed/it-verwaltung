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
$first = new PDO($dsn, 'itdoku_test', $config['password'], $options);
$second = new PDO($dsn, 'itdoku_test', $config['password'], $options);
$second->exec('SET SESSION innodb_lock_wait_timeout = 1');
foreach (['devices', 'inventory_identities', 'inventory_number_history'] as $table) {
    if ((int) $first->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn() !== 0) {
        throw new RuntimeException('Die isolierte Testdatenbank muss ein leeres Inventar enthalten.');
    }
}

function expectLock(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectLockTimeout(callable $action): void
{
    try {
        $action();
    } catch (PDOException $exception) {
        if (($exception->errorInfo[1] ?? null) === 1205) {
            return;
        }
        throw $exception;
    }
    throw new RuntimeException('Paralleler Schreibvorgang wurde nicht durch die Nummernsperre blockiert.');
}

$areaId = null;
$identityId = null;
$snapshotIdentity = null;
$numbers = ['LNB01PC001', 'LOCK-MANUAL', 'TST1PC01', 'TST1PC02', 'TST1PC03', 'TST1PC50'];
try {
    try {
        inventoryNumberingLock($first);
        throw new RuntimeException('Nummernsperre ohne Transaktion wurde akzeptiert.');
    } catch (LogicException $exception) {
        expectLock(str_contains($exception->getMessage(), 'Transaktion'), 'Unerwarteter Sperrfehler.');
    }
    $deviceId = saveDevice($first, ['Inventarnummer' => $numbers[0]], null);
    $identityId = inventoryHistoryRegister($first, $deviceId);
    saveInventorySetting($first, 'area', ['name' => 'Sperrtest', 'code' => 'TST'], null);
    $areaId = (int) $first->lastInsertId();
    $categoryId = (int) $first->query("SELECT id FROM inventory_settings WHERE kind = 'category' AND name = 'Laptop'")->fetchColumn();
    $input = ['inventory_area_id' => (string) $areaId, 'inventory_category_id' => (string) $categoryId, 'Charge' => '1'];

    $first->beginTransaction();
    expectLock(inventoryNumberingLock($first), 'Nummernsperre fehlt.');
    expectLockTimeout(fn () => saveDevice($second, ['Inventarnummer' => $numbers[1]], null));
    expectLockTimeout(fn () => saveDeviceWithGeneratedNumber($second, $input, true));
    expectLockTimeout(fn () => inventoryHistoryRenumber($second, $deviceId, 'LNB01PC002', 1));
    expectLockTimeout(fn () => inventoryHistoryExpandPositions($second, 1));
    expectLock(!$second->inTransaction(), 'Fehlgeschlagener Schreibvorgang ließ eine Transaktion offen.');
    $first->rollBack();

    $manualId = saveDevice($second, ['Inventarnummer' => $numbers[1]], null);
    expectLock($manualId > 0, 'Manuelle Geräteanlage nach Freigabe fehlgeschlagen.');
    $generated = saveDeviceWithGeneratedNumber($second, $input, true);
    expectLock($generated === $numbers[2], 'Automatische Nummernvergabe nach Freigabe fehlgeschlagen.');
    $query = $second->prepare('SELECT COUNT(*) FROM devices WHERE inventory_number = ?');
    $query->execute([$generated]);
    expectLock((int) $query->fetchColumn() === 1, 'Automatisch vergebenes Gerät wurde nicht gespeichert.');

    $first->beginTransaction();
    inventoryNumberingLock($first);
    $snapshotId = saveDevice($first, ['Inventarnummer' => $numbers[3]], null);
    $snapshotIdentity = inventoryHistoryRegister($first, $snapshotId);
    saveDevice($first, ['Inventarnummer' => $numbers[5]], $snapshotId);
    inventoryHistorySynchronize($first, $snapshotId, $numbers[3]);
    $second->beginTransaction();
    $second->query('SELECT COUNT(*) FROM devices')->fetchColumn();
    $first->commit();
    expectLock(saveDeviceWithGeneratedNumber($second, $input, true) === $numbers[4],
        'Nummernvergabe verwendete nach Freigabe eine inzwischen historische Nummer.');
    $second->rollBack();

    $first->beginTransaction();
    $first->exec('DELETE FROM inventory_numbering_lock WHERE id = 1');
    try {
        inventoryNumberingLock($first);
        throw new RuntimeException('Fehlende Sperrzeile wurde akzeptiert.');
    } catch (RuntimeException $exception) {
        expectLock(str_contains($exception->getMessage(), 'Sperrzeile'), 'Unerwarteter Fehler bei fehlender Sperrzeile.');
    }
    $first->rollBack();
    echo "Gemeinsame Nummernsperre und parallele Schreibvorgänge erfolgreich getestet.\n";
} finally {
    if ($first->inTransaction()) {
        $first->rollBack();
    }
    if ($second->inTransaction()) {
        $second->rollBack();
    }
    if ($identityId !== null) {
        $first->prepare('DELETE FROM inventory_number_history WHERE identity_id = ?')->execute([$identityId]);
        $first->prepare('DELETE FROM inventory_identities WHERE id = ?')->execute([$identityId]);
    }
    if ($snapshotIdentity !== null) {
        $first->prepare('DELETE FROM inventory_number_history WHERE identity_id = ?')->execute([$snapshotIdentity]);
        $first->prepare('DELETE FROM inventory_identities WHERE id = ?')->execute([$snapshotIdentity]);
    }
    $delete = $first->prepare('DELETE FROM devices WHERE inventory_number = ?');
    foreach ($numbers as $number) {
        $delete->execute([$number]);
    }
    if ($areaId !== null) {
        $first->prepare('DELETE FROM inventory_settings WHERE id = ?')->execute([$areaId]);
    }
}
