<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/inventory-history.php';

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
foreach (['devices', 'inventory_identities', 'inventory_number_history'] as $table) {
    if ((int) $db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn() !== 0) {
        throw new RuntimeException('Die isolierte Testdatenbank muss ein leeres Inventar enthalten.');
    }
}

function expectExpansion(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectExpansionFailure(callable $action, string $class, string $message): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        if ($exception instanceof $class && str_contains($exception->getMessage(), $message)) {
            return;
        }
        throw $exception;
    }
    throw new RuntimeException('Eine ungültige Erweiterungsvorschau wurde akzeptiert.');
}

expectExpansionFailure(fn () => inventoryHistoryPreviewPositionExpansion($db, 3), LogicException::class, 'Transaktion');
$db->beginTransaction();
try {
    expectExpansionFailure(fn () => inventoryHistoryPreviewPositionExpansion($db, 2), InvalidArgumentException::class, 'Positionsbreite');
    expectExpansionFailure(fn () => inventoryHistoryPreviewPositionExpansion($db, 93), InvalidArgumentException::class, 'Positionsbreite');
    expectExpansion(inventoryHistoryPreviewPositionExpansion($db, 3) === [], 'Leeres Inventar lieferte Änderungen.');
    $insert = $db->prepare(
        "INSERT INTO devices (inventory_number, category, model, location, device_condition, notes)
         VALUES (?, '', '', '', '', '')"
    );
    $insert->execute(['LNB01PC001']);
    $first = (int) $db->lastInsertId();
    $identity = inventoryHistoryRegister($db, $first);
    $insert->execute(['E0199MO999']);
    $second = (int) $db->lastInsertId();
    inventoryHistoryRegister($db, $second);
    $expected = [
        ['device_id' => $first, 'previous_number' => 'LNB01PC001', 'new_number' => 'LNB01PC0001'],
        ['device_id' => $second, 'previous_number' => 'E0199MO999', 'new_number' => 'E0199MO0999'],
    ];
    expectExpansion(inventoryHistoryPreviewPositionExpansion($db, 3) === $expected,
        'Bereich oder Raum wurde nicht korrekt erweitert.');
    $db->prepare('INSERT INTO inventory_number_history (inventory_number, identity_id, retired_at) VALUES (?, ?, NOW(6))')
        ->execute(['lnb01pc0001', $identity]);
    expectExpansionFailure(fn () => inventoryHistoryPreviewPositionExpansion($db, 3), RuntimeException::class, 'bereits vergeben');
    $db->prepare('DELETE FROM inventory_number_history WHERE inventory_number = ?')->execute(['lnb01pc0001']);

    $insert->execute(['ABC01PC002']);
    $unregistered = (int) $db->lastInsertId();
    expectExpansionFailure(fn () => inventoryHistoryPreviewPositionExpansion($db, 3), RuntimeException::class, 'nicht konsistent');
    $db->prepare('DELETE FROM devices WHERE id = ?')->execute([$unregistered]);
    $db->prepare('UPDATE devices SET inventory_number = ? WHERE id = ?')->execute(['ALT-001', $first]);
    $db->prepare('UPDATE inventory_number_history SET inventory_number = ? WHERE active_identity_id = ?')
        ->execute(['ALT-001', $identity]);
    expectExpansionFailure(fn () => inventoryHistoryPreviewPositionExpansion($db, 3), RuntimeException::class, 'Positionsbreite');
    $db->prepare('UPDATE devices SET inventory_number = ? WHERE id = ?')->execute(['LNB01PC001', $first]);
    $db->prepare('UPDATE inventory_number_history SET inventory_number = ? WHERE active_identity_id = ?')
        ->execute(['LNB01PC001', $identity]);
    $db->prepare('UPDATE devices SET inventory_number = ? WHERE id = ?')->execute(['LNB01PC000', $first]);
    $db->prepare('UPDATE inventory_number_history SET inventory_number = ? WHERE active_identity_id = ?')
        ->execute(['LNB01PC000', $identity]);
    expectExpansionFailure(fn () => inventoryHistoryPreviewPositionExpansion($db, 3), RuntimeException::class, 'Ungültige Inventarnummer');
    $db->prepare('UPDATE devices SET inventory_number = ? WHERE id = ?')->execute(['LNB01PC001', $first]);
    $db->prepare('UPDATE inventory_number_history SET inventory_number = ? WHERE active_identity_id = ?')
        ->execute(['LNB01PC001', $identity]);
    expectExpansion(inventoryHistoryPreviewPositionExpansion($db, 3) === $expected,
        'Die Vorschau oder eine fehlgeschlagene Prüfung änderte das Inventar.');
    expectExpansion((int) $db->query('SELECT COUNT(*) FROM inventory_number_history WHERE retired_at IS NOT NULL')->fetchColumn() === 0,
        'Die Vorschau änderte die Historie.');

    $secondIdentity = (int) $db->query('SELECT id FROM inventory_identities WHERE device_id = ' . $second)->fetchColumn();
    $updateDevice = $db->prepare('UPDATE devices SET inventory_number = ? WHERE id = ?');
    $updateHistory = $db->prepare('UPDATE inventory_number_history SET inventory_number = ? WHERE active_identity_id = ?');
    foreach ([[$first, $identity, 'LNB01PC0001'], [$second, $secondIdentity, 'E0199MO0999']] as [$id, $identityId, $number]) {
        $updateDevice->execute([$number, $id]);
        $updateHistory->execute([$number, $identityId]);
    }
    $repeat = inventoryHistoryPreviewPositionExpansion($db, 4);
    expectExpansion($repeat[0]['new_number'] === 'LNB01PC00001' && $repeat[1]['new_number'] === 'E0199MO00999',
        'Wiederholte Erweiterung wurde nicht korrekt berechnet.');
    foreach ([[$first, $identity, 'LNB01PC001'], [$second, $secondIdentity, 'E0199MO999']] as [$id, $identityId, $number]) {
        $updateDevice->execute([$number, $id]);
        $updateHistory->execute([$number, $identityId]);
    }

    for ($position = 1; $position <= 250; $position++) {
        $insert->execute(['AAA01PC' . str_pad((string) $position, 3, '0', STR_PAD_LEFT)]);
        $lastId = (int) $db->lastInsertId();
        $lastIdentity = inventoryHistoryRegister($db, $lastId);
    }
    expectExpansion(count(inventoryHistoryPreviewPositionExpansion($db, 3)) === 252,
        'Die Vorschau berücksichtigt nicht alle Geräte bei mehr als 250 Nummern.');
    $db->prepare('INSERT INTO inventory_number_history (inventory_number, identity_id, retired_at) VALUES (?, ?, NOW(6))')
        ->execute(['AAA01PC0250', $lastIdentity]);
    expectExpansionFailure(fn () => inventoryHistoryPreviewPositionExpansion($db, 3), RuntimeException::class, 'bereits vergeben');
} finally {
    $db->rollBack();
}

$db->beginTransaction();
try {
    $position = str_repeat('0', 91) . '1';
    $insert->execute(['LNB01PC' . $position]);
    $id = (int) $db->lastInsertId();
    inventoryHistoryRegister($db, $id);
    $maximum = inventoryHistoryPreviewPositionExpansion($db, 92);
    expectExpansion($maximum[0]['new_number'] === 'LNB01PC0' . $position
        && strlen($maximum[0]['new_number']) === 100, 'Maximale Positionsbreite wurde nicht korrekt erweitert.');
    echo "Vorschau der Positionsblock-Erweiterung erfolgreich getestet.\n";
} finally {
    $db->rollBack();
}
