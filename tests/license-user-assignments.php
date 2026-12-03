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

function expectUserAssignment(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectUserAssignmentFailure(string $class, callable $action): void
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

if (!licenseUserAssignmentsAvailable($db)) {
    throw new RuntimeException('Das Testschema für Benutzer-Lizenzzuordnungen fehlt.');
}
$suffix = bin2hex(random_bytes(6));
$db->beginTransaction();
try {
    $manager = createUser($db, 'user-assignment-manager-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team', true, false, true, false);
    $viewer = createUser($db, 'user-assignment-viewer-' . $suffix, bin2hex(random_bytes(16)),
        false, false, false, 'it_team', true, false, false, false);
    $product = saveLicenseProduct($db, ['product_name' => 'Benutzertest-' . $suffix, 'active' => '1'], $manager);
    $input = ['product_id' => (string) $product, 'license_model' => 'user',
        'purchased_quantity' => '1', 'status' => 'active'];
    $pool = saveLicensePool($db, $input, $manager);
    $firstName = 'Test.%_!' . $suffix;
    expectUserAssignmentFailure(RuntimeException::class, fn () => assignLicenseUser($db, $viewer, $pool, $firstName));
    foreach (['', "a\0b", str_repeat('a', 151), ["name"]] as $invalid) {
        expectUserAssignmentFailure(InvalidArgumentException::class, fn () => assignLicenseUser($db, $manager, $pool, $invalid));
    }
    $first = assignLicenseUser($db, $manager, $pool, ' ' . $firstName . ' ');
    expectUserAssignmentFailure(InvalidArgumentException::class, fn () =>
        assignLicenseUser($db, $manager, $pool, strtoupper($firstName)));
    $duplicate = $db->prepare(
        'INSERT INTO license_user_assignments (license_pool_id, user_name, assigned_by) VALUES (?, ?, ?)'
    );
    expectUserAssignmentFailure(PDOException::class, fn () =>
        $duplicate->execute([$pool, strtoupper($firstName), $manager]));
    $results = licensePools($db, $firstName);
    expectUserAssignment(count($results) === 1 && (int) $results[0]['id'] === $pool,
        'Die Suche nach Benutzerkennung fehlgeschlagen.');
    expectUserAssignment(licensePools($db, 'Test.___' . $suffix) === [],
        'Platzhalter wurden in der Kennungssuche nicht maskiert.');
    expectUserAssignmentFailure(LicenseUserCapacityException::class, fn () =>
        assignLicenseUser($db, $manager, $pool, 'other-' . $suffix));
    expectUserAssignmentFailure(LicenseUserCapacityException::class, fn () =>
        assignLicenseUser($db, $manager, $pool, 'other-' . $suffix, 0, 1));
    $second = assignLicenseUser($db, $manager, $pool, 'other-' . $suffix, 1, 1);
    expectUserAssignment(count(licenseUserAssignments($db, [$pool])) === 2,
        'Bestätigte Überschreitung wurde nicht gespeichert.');
    $changed = $input;
    $changed['license_model'] = 'device';
    expectUserAssignmentFailure(InvalidArgumentException::class, fn () =>
        saveLicensePool($db, $changed, $manager, $pool));
    unassignLicenseUser($db, $manager, $pool, $first);
    expectUserAssignment(licensePools($db, $firstName) === [],
        'Entfernte Benutzerzuordnung wurde gefunden.');
    $record = $db->prepare('SELECT user_name, removed_at, removed_by FROM license_user_assignments WHERE id = ?');
    $record->execute([$first]);
    $removed = $record->fetch();
    expectUserAssignment($removed['user_name'] === $firstName && is_string($removed['removed_at'])
        && (int) $removed['removed_by'] === $manager, 'Entfernung wurde nicht historisiert.');
    expectUserAssignmentFailure(InvalidArgumentException::class, fn () =>
        unassignLicenseUser($db, $manager, $pool, $first));
    $reassigned = assignLicenseUser($db, $manager, $pool, strtolower($firstName), 1, 1);
    expectUserAssignment($reassigned !== $first, 'Erneute Zuordnung überschreibt die Historie.');
    $input['status'] = 'disabled';
    saveLicensePool($db, $input, $manager, $pool);
    expectUserAssignmentFailure(InvalidArgumentException::class, fn () =>
        assignLicenseUser($db, $manager, $pool, 'disabled-' . $suffix, 2, 1));
    archiveLicensePool($db, $manager, $pool);
    expectUserAssignmentFailure(InvalidArgumentException::class, fn () =>
        assignLicenseUser($db, $manager, $pool, 'archived-' . $suffix, 2, 1));
    unassignLicenseUser($db, $manager, $pool, $second);
    expectUserAssignment(count(licenseUserAssignments($db, [$pool])) === 1,
        'Entfernung aus archiviertem Bestand fehlgeschlagen.');
    $deviceInput = ['product_id' => (string) $product, 'license_model' => 'device',
        'purchased_quantity' => '1', 'status' => 'active'];
    $devicePool = saveLicensePool($db, $deviceInput, $manager);
    expectUserAssignmentFailure(InvalidArgumentException::class, fn () =>
        assignLicenseUser($db, $manager, $devicePool, $firstName));
    $input['status'] = 'active';
    $unicodePool = saveLicensePool($db, $input, $manager);
    assignLicenseUser($db, $manager, $unicodePool, 'Änderung-' . $suffix);
    expectUserAssignmentFailure(InvalidArgumentException::class, fn () =>
        assignLicenseUser($db, $manager, $unicodePool, 'änderung-' . $suffix));
    assignLicenseUser($db, $manager, $unicodePool, 'Anderung-' . $suffix, 1, 1);
    expectUserAssignment(count(licenseUserAssignments($db, [$unicodePool])) === 2,
        'Unterschiedliche Akzente wurden fälschlich als identische Kennung behandelt.');
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
}
echo "Benutzer-Lizenzzuordnungen erfolgreich getestet.\n";
