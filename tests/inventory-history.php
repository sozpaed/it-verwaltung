<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/inventory-history.php';
require_once dirname(__DIR__) . '/src/users.php';

$configPath = getenv('ITDOKU_2FA_TEST_CONFIG');
if (!is_string($configPath) || !is_file($configPath)) {
    throw new RuntimeException('ITDOKU_2FA_TEST_CONFIG muss auf eine isolierte Testdatenbank zeigen.');
}
$config = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($config) || !is_int($config['port'] ?? null) || $config['port'] < 1
    || $config['port'] > 65535 || $config['port'] === 3307 || !is_string($config['password'] ?? null)) {
    throw new RuntimeException('Ungültige isolierte Testdatenbankkonfiguration.');
}
$db = new PDO(
    'mysql:host=127.0.0.1;port=' . $config['port'] . ';dbname=itdoku_2fa_test;charset=utf8mb4',
    'itdoku_test',
    $config['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
);

function expectHistory(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$devices = [];
$identities = [];
$userId = null;
$originalHash = null;
try {
    $userId = createUser($db, 'test-history-' . bin2hex(random_bytes(6)), 'test-password-' . bin2hex(random_bytes(8)), true, false);
    $prefix = strtoupper(substr(bin2hex(random_bytes(6)), 0, 3));
    $insert = $db->prepare(
        "INSERT INTO devices (inventory_number, category, model, location, device_condition, notes)
         VALUES (?, '', '', '', '', '')"
    );
    $old = $prefix . '01PC001';
    $current = $prefix . '01PC002';
    $other = $prefix . '01PC003';
    foreach ([$old, $other] as $number) {
        $insert->execute([$number]);
        $devices[] = (int) $db->lastInsertId();
        $identities[] = inventoryHistoryRegister($db, end($devices));
    }
    inventoryHistoryRenumber($db, $devices[0], $current, $userId);
    $oldRecord = inventoryHistoryFind($db, strtolower($old));
    $newRecord = inventoryHistoryFind($db, $current);
    expectHistory($oldRecord !== null && $oldRecord['retired_at'] !== null && (int) $oldRecord['device_id'] === $devices[0]
        && $newRecord !== null && $newRecord['retired_at'] === null && (int) $newRecord['device_id'] === $devices[0],
        'Aktuelle und frühere Nummer sind nicht korrekt zugeordnet.');
    try {
        inventoryHistoryRenumber($db, $devices[1], $old, $userId);
        throw new RuntimeException('Eine frühere Inventarnummer wurde erneut vergeben.');
    } catch (PDOException $exception) {
        expectHistory(($exception->errorInfo[1] ?? null) === 1062, 'Unerwarteter Datenbankfehler bei Nummernkollision.');
    }
    expectHistory(inventoryHistoryFind($db, $other)['retired_at'] === null,
        'Eine fehlgeschlagene Nummernänderung wurde nicht zurückgerollt.');

    $originalHash = $db->query('SELECT last_hash FROM audit_log_state WHERE id = 1')->fetchColumn();
    $db->prepare('UPDATE audit_log_state SET last_hash = ? WHERE id = 1')->execute([str_repeat('f', 64)]);
    try {
        inventoryHistoryRenumber($db, $devices[0], $prefix . '01PC004', $userId);
        throw new RuntimeException('Manipuliertes Audit-Protokoll wurde akzeptiert.');
    } catch (RuntimeException $exception) {
        expectHistory(str_contains($exception->getMessage(), 'Integrität'), 'Unerwarteter Fehler beim Audit-Rollback.');
    }
    $db->prepare('UPDATE audit_log_state SET last_hash = ? WHERE id = 1')->execute([$originalHash]);
    $originalHash = null;
    expectHistory(inventoryHistoryFind($db, $current)['retired_at'] === null
        && inventoryHistoryFind($db, $prefix . '01PC004') === null,
        'Nummernänderung blieb trotz Audit-Fehler gespeichert.');
    $query = $db->prepare('SELECT inventory_number FROM devices WHERE id = ?');
    $query->execute([$devices[0]]);
    expectHistory($query->fetchColumn() === $current, 'Gerätenummer blieb trotz Audit-Fehler geändert.');
    echo "Inventarnummernhistorie, Kollision und Audit-Rollback erfolgreich getestet.\n";
} finally {
    if (is_string($originalHash)) {
        $db->prepare('UPDATE audit_log_state SET last_hash = ? WHERE id = 1')->execute([$originalHash]);
    }
    foreach ($identities as $id) {
        $db->prepare('DELETE FROM inventory_number_history WHERE identity_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM inventory_identities WHERE id = ?')->execute([$id]);
    }
    foreach ($devices as $id) {
        $db->prepare('DELETE FROM devices WHERE id = ?')->execute([$id]);
    }
    if ($userId !== null) {
        $db->prepare('DELETE FROM app_users WHERE id = ?')->execute([$userId]);
    }
}
