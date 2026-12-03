<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/licenses.php';

$path = getenv('ITDOKU_2FA_TEST_CONFIG');
if (!is_string($path) || !is_file($path)) {
    throw new RuntimeException('Eine isolierte Testdatenbank ist erforderlich.');
}
$config = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($config) || !is_int($config['port'] ?? null) || $config['port'] < 1
    || $config['port'] > 65535 || $config['port'] === 3307 || !is_string($config['password'] ?? null)) {
    throw new RuntimeException('Ungültige isolierte Testdatenbankkonfiguration.');
}
$db = new PDO(
    'mysql:host=127.0.0.1;port=' . $config['port'] . ';dbname=itdoku_2fa_test;charset=utf8mb4',
    'itdoku_test',
    $config['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false]
);

if (($argv[1] ?? null) === '--worker') {
    $directory = $argv[2];
    $worker = $argv[3];
    $db->beginTransaction();
    try {
        if (file_put_contents($directory . '/ready-' . $worker, 'ready') === false) {
            throw new RuntimeException('Testbarriere konnte nicht angelegt werden.');
        }
        $deadline = microtime(true) + 15;
        while (!is_file($directory . '/go')) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Testbarriere wurde nicht freigegeben.');
            }
            usleep(10000);
            clearstatcache();
        }
        if (($argv[7] ?? '') === 'user') {
            assignLicenseUser($db, (int) $argv[4], (int) $argv[5], $argv[6]);
        } else {
            assignLicenseDevice($db, (int) $argv[4], (int) $argv[5], (int) $argv[6]);
        }
        $db->commit();
        echo "assigned\n";
    } catch (LicenseDeviceCapacityException|LicenseUserCapacityException) {
        $db->rollBack();
        echo "limit\n";
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
    exit;
}

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'itdoku-assignment-race-' . bin2hex(random_bytes(12));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
}
$manager = null;
$product = null;
$pool = null;
$devices = [];
$workers = [];
$userMode = ($argv[1] ?? '') === '--user';
try {
    $suffix = bin2hex(random_bytes(6));
    $manager = createUser($db, 'assignment-race-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team', true, false, true, false);
    $product = saveLicenseProduct($db, ['product_name' => 'Paralleltest-' . $suffix, 'active' => '1'], $manager);
    $pool = saveLicensePool($db, ['product_id' => (string) $product, 'license_model' => $userMode ? 'user' : 'device',
        'purchased_quantity' => '1', 'status' => 'active'], $manager);
    $insert = $db->prepare(
        "INSERT INTO devices (inventory_number, category, model, location, device_condition, notes)
         VALUES (?, '', '', '', '', '')"
    );
    $targets = [];
    foreach ([1, 2] as $i) {
        if ($userMode) {
            $targets[] = 'test-user-race-' . $suffix . '-' . $i;
        } else {
            $insert->execute(['test-race-' . $suffix . '-' . $i]);
            $targets[] = (int) $db->lastInsertId();
            $devices[] = (int) $db->lastInsertId();
        }
    }
    foreach ($targets as $i => $target) {
        $process = proc_open([PHP_BINARY, __FILE__, '--worker', $directory, (string) $i,
            (string) $manager, (string) $pool, (string) $target, $userMode ? 'user' : 'device'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Paralleler Testprozess konnte nicht gestartet werden.');
        }
        fclose($pipes[0]);
        $workers[] = [$process, $pipes[1], $pipes[2]];
    }
    $deadline = microtime(true) + 10;
    while (!is_file($directory . '/ready-0') || !is_file($directory . '/ready-1')) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Parallele Testprozesse wurden nicht bereit.');
        }
        usleep(10000);
        clearstatcache();
    }
    if (file_put_contents($directory . '/go', 'go') === false) {
        throw new RuntimeException('Testbarriere konnte nicht freigegeben werden.');
    }
    $results = [];
    $failure = null;
    foreach ($workers as [$process, $stdout, $stderr]) {
        $output = stream_get_contents($stdout);
        $errors = stream_get_contents($stderr);
        fclose($stdout);
        fclose($stderr);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            $failure = "Paralleler Testprozess fehlgeschlagen (Exitcode $exitCode): " . $errors;
        }
        $results[] = trim($output);
    }
    $workers = [];
    if ($failure !== null) {
        throw new RuntimeException($failure);
    }
    sort($results);
    $table = $userMode ? 'license_user_assignments' : 'license_device_assignments';
    $query = $db->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE license_pool_id = ? AND removed_at IS NULL');
    $query->execute([$pool]);
    if ($results !== ['assigned', 'limit'] || (int) $query->fetchColumn() !== 1) {
        throw new RuntimeException('Gleichzeitige Zuordnungen überschritten die Platzzahl ohne Bestätigung.');
    }
    echo $userMode ? "Parallele Benutzerzuordnungen erfolgreich getestet.\n"
        : "Parallele Gerätezuordnungen erfolgreich getestet.\n";
} finally {
    foreach ($workers as [$process, $stdout, $stderr]) {
        stream_get_contents($stdout);
        stream_get_contents($stderr);
        fclose($stdout);
        fclose($stderr);
        proc_close($process);
    }
    if ($pool !== null) {
        $table = $userMode ? 'license_user_assignments' : 'license_device_assignments';
        $db->prepare('DELETE FROM ' . $table . ' WHERE license_pool_id = ?')->execute([$pool]);
        $db->prepare('DELETE FROM license_pools WHERE id = ?')->execute([$pool]);
    }
    if ($product !== null) {
        $db->prepare('DELETE FROM software_products WHERE id = ?')->execute([$product]);
    }
    foreach ($devices as $device) {
        $db->prepare('DELETE FROM devices WHERE id = ?')->execute([$device]);
    }
    if ($manager !== null) {
        $db->prepare('DELETE FROM app_users WHERE id = ?')->execute([$manager]);
    }
    foreach (['ready-0', 'ready-1', 'go'] as $file) {
        if (is_file($directory . '/' . $file) && !unlink($directory . '/' . $file)) {
            throw new RuntimeException('Testbarriere konnte nicht entfernt werden.');
        }
    }
    if (!rmdir($directory)) {
        throw new RuntimeException('Testverzeichnis konnte nicht entfernt werden.');
    }
}
