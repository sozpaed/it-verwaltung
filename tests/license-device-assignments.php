<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/licenses.php';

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
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false]
);

function expectAssignment(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectAssignmentFailure(string $class, callable $action): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        if (get_class($exception) !== $class) {
            throw $exception;
        }
        return;
    }
    throw new RuntimeException('Die erwartete Ausnahme ist ausgeblieben.');
}

if (!licenseDeviceAssignmentsAvailable($db)) {
    throw new RuntimeException('Das Testschema für Geräte-Lizenzzuordnungen fehlt.');
}
$suffix = bin2hex(random_bytes(6));
$db->beginTransaction();
try {
    $manager = createUser($db, 'assignment-manager-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team', true, false, true, false);
    $viewer = createUser($db, 'assignment-viewer-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team', true, false, false, false);
    $product = saveLicenseProduct($db, ['product_name' => 'Zuordnungstest-' . $suffix, 'active' => '1'], $manager);
    $input = ['product_id' => (string) $product, 'license_model' => 'device',
        'purchased_quantity' => '1', 'status' => 'active'];
    $pool = saveLicensePool($db, $input, $manager);
    $deviceInsert = $db->prepare(
        "INSERT INTO devices (inventory_number, category, model, location, device_condition, notes)
         VALUES (?, '', '', '', '', '')"
    );
    $devices = [];
    foreach ([1, 2, 3] as $i) {
        $deviceInsert->execute(['test-assignment-' . $suffix . '-' . $i]);
        $devices[] = (int) $db->lastInsertId();
    }
    expectAssignmentFailure(RuntimeException::class, fn () => assignLicenseDevice($db, $viewer, $pool, $devices[0]));
    expectAssignmentFailure(InvalidArgumentException::class, fn () => assignLicenseDevice($db, $manager, $pool, PHP_INT_MAX));
    $first = assignLicenseDevice($db, $manager, $pool, $devices[0]);
    expectAssignmentFailure(InvalidArgumentException::class, fn () => assignLicenseDevice($db, $manager, $pool, $devices[0]));
    expectAssignmentFailure(LicenseDeviceCapacityException::class, fn () =>
        assignLicenseDevice($db, $manager, $pool, $devices[1]));
    expectAssignmentFailure(LicenseDeviceCapacityException::class, fn () =>
        assignLicenseDevice($db, $manager, $pool, $devices[1], 0, 1));
    expectAssignment(count(licenseDeviceAssignments($db, [$pool])) === 1,
        'Eine nicht bestätigte Überschreitung wurde gespeichert.');
    $second = assignLicenseDevice($db, $manager, $pool, $devices[1], 1, 1);
    expectAssignment(count(licenseDeviceAssignments($db, [$pool])) === 2,
        'Die bestätigte Überschreitung wurde nicht gespeichert.');
    expectAssignmentFailure(LicenseDeviceCapacityException::class, fn () =>
        assignLicenseDevice($db, $manager, $pool, $devices[2], 1, 1));
    $changedModel = $input;
    $changedModel['license_model'] = 'user';
    expectAssignmentFailure(InvalidArgumentException::class, fn () =>
        saveLicensePool($db, $changedModel, $manager, $pool));

    unassignLicenseDevice($db, $manager, $pool, $second);
    expectAssignmentFailure(InvalidArgumentException::class, fn () =>
        unassignLicenseDevice($db, $manager, $pool, $second));
    $record = $db->prepare('SELECT removed_at, removed_by FROM license_device_assignments WHERE id = ?');
    $record->execute([$second]);
    $removed = $record->fetch();
    expectAssignment(is_string($removed['removed_at']) && (int) $removed['removed_by'] === $manager,
        'Die Entfernung wurde nicht historisiert.');
    $reassigned = assignLicenseDevice($db, $manager, $pool, $devices[1], 1, 1);
    expectAssignment($reassigned !== $second, 'Erneute Zuordnung überschreibt die Historie.');

    $siteInput = ['product_id' => (string) $product, 'license_model' => 'site',
        'purchased_quantity' => '', 'status' => 'active'];
    $site = saveLicensePool($db, $siteInput, $manager);
    assignLicenseDevice($db, $manager, $site, $devices[0]);
    assignLicenseDevice($db, $manager, $site, $devices[1]);
    expectAssignment(count(licenseDeviceAssignments($db, [$site])) === 2,
        'Standortlizenzen wurden wie begrenzte Gerätelizenzen behandelt.');
    $siteInput['status'] = 'disabled';
    saveLicensePool($db, $siteInput, $manager, $site);
    expectAssignmentFailure(InvalidArgumentException::class, fn () =>
        assignLicenseDevice($db, $manager, $site, $devices[2]));
    archiveLicensePool($db, $manager, $pool);
    expectAssignmentFailure(InvalidArgumentException::class, fn () =>
        assignLicenseDevice($db, $manager, $pool, $devices[2]));
    unassignLicenseDevice($db, $manager, $pool, $first);
    expectAssignment(count(licenseDeviceAssignments($db, [$pool])) === 1,
        'Entfernen einer Zuordnung aus archiviertem Bestand fehlgeschlagen.');

    $otherInput = $input;
    $otherInput['license_model'] = 'user';
    $otherPool = saveLicensePool($db, $otherInput, $manager);
    expectAssignmentFailure(InvalidArgumentException::class, fn () =>
        assignLicenseDevice($db, $manager, $otherPool, $devices[0]));
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
}
echo "Geräte-Lizenzzuordnungen erfolgreich getestet.\n";
