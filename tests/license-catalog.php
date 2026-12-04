<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/database.php';
require_once dirname(__DIR__) . '/src/users.php';
require_once dirname(__DIR__) . '/src/licenses.php';

function expectLicenseCatalogDatabase(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectLicenseCatalogDatabaseException(string $class, callable $action): void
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

$database = database();
if (!licensePermissionsAvailable($database) || !licenseCatalogAvailable($database)
    || !licenseKeyStorageAvailable($database)) {
    throw new RuntimeException('Lizenzberechtigungen, Lizenzkatalog und Schlüsseltabelle müssen zuerst migriert sein.');
}

$suffix = bin2hex(random_bytes(10));
$previousActiveVersion = getenv('ITDOKU_LICENSE_KEY_ACTIVE_VERSION');
$previousKeyV1 = getenv('ITDOKU_LICENSE_KEY_V1');
putenv('ITDOKU_LICENSE_KEY_ACTIVE_VERSION=1');
putenv('ITDOKU_LICENSE_KEY_V1=' . bin2hex(random_bytes(32)));
$database->beginTransaction();
try {
    $password = bin2hex(random_bytes(16));
    $managerId = createUser(
        $database, 'license-manager-' . $suffix, $password,
        false, false, false, 'it_team', true, false, true, false
    );
    $viewerId = createUser(
        $database, 'license-viewer-' . $suffix, $password,
        false, false, false, 'it_team', true, false, false, false
    );
    $keyViewerId = createUser(
        $database, 'license-key-viewer-' . $suffix, $password,
        false, false, false, 'it_team', true, false, false, true
    );
    $productName = 'Testprodukt-' . $suffix;
    $productId = saveLicenseProduct($database, [
        'product_name' => $productName,
        'publisher' => 'Testhersteller',
        'product_notes' => 'Temporärer Testdatensatz',
        'active' => '1',
    ], $managerId);
    expectLicenseCatalogDatabase($productId > 0, 'Das Testprodukt wurde nicht angelegt.');

    $poolInput = [
        'product_id' => (string) $productId,
        'license_model' => 'site',
        'purchased_quantity' => '',
        'supplier' => 'Testlieferant',
        'purchase_date' => '2025-01-01',
        'purchase_price' => '0',
        'contract_reference' => 'test-' . $suffix,
        'license_notes' => 'Temporärer Testbestand',
        'status' => 'active',
    ];
    $poolId = saveLicensePool($database, $poolInput, $managerId);
    putenv('ITDOKU_LICENSE_KEY_ACTIVE_VERSION');
    expectLicenseCatalogDatabaseException(RuntimeException::class, fn () =>
        storeLicenseKey($database, $managerId, $poolId, 'KEY-MUST-NOT-BE-SAVED'));
    putenv('ITDOKU_LICENSE_KEY_ACTIVE_VERSION=1');
    expectLicenseCatalogDatabase(licenseKeyRecordsForPools($database, [$poolId]) === [],
        'Ohne Verschlüsselungskonfiguration wurde unerwartet ein Schlüssel gespeichert.');
    $periodId = appendLicensePeriod($database, $managerId, $poolId, [
        'valid_from' => '2025-01-01',
        'expires_on' => '2025-12-31',
        'renewal_cycle' => 'annual',
    ]);
    expectLicenseCatalogDatabase($periodId > 0, 'Die erste Testlaufzeit wurde nicht angelegt.');
    $plaintextKey = 'TEST-LICENSE-KEY-' . $suffix;
    $keyId = storeLicenseKey($database, $managerId, $poolId, $plaintextKey);
    $storedKey = $database->prepare('SELECT key_version, encrypted_value FROM license_keys WHERE id = ?');
    $storedKey->execute([$keyId]);
    $storedKey = $storedKey->fetch();
    expectLicenseCatalogDatabase($storedKey !== false
        && (int) $storedKey['key_version'] === 1
        && !str_contains($storedKey['encrypted_value'], $plaintextKey),
        'Der Lizenzschlüssel wurde nicht ausschließlich verschlüsselt gespeichert.');
    $readKey = readLicenseKey($database, $keyViewerId, $keyId, true);
    expectLicenseCatalogDatabase($readKey['pool_id'] === $poolId && $readKey['value'] === $plaintextKey,
        'Der berechtigte Schlüsselzugriff lieferte keinen passenden Klartext.');
    expectLicenseCatalogDatabase(
        searchLicenseKeysExact($database, $keyViewerId, $plaintextKey, true) === [$poolId],
        'Die exakte Schlüsselsuche fand den zugehörigen Lizenzbestand nicht.'
    );
    expectLicenseCatalogDatabase(
        searchLicenseKeysExact($database, $keyViewerId, substr($plaintextKey, 0, -1), true) === [],
        'Die Schlüsselsuche akzeptierte einen Teiltreffer.'
    );
    expectLicenseCatalogDatabaseException(LicenseKeyAccessDeniedException::class, fn () =>
        searchLicenseKeysExact($database, $keyViewerId, $plaintextKey, false));
    expectLicenseCatalogDatabaseException(LicenseKeyAccessDeniedException::class, fn () =>
        searchLicenseKeysExact($database, $managerId, $plaintextKey, true));
    expectLicenseCatalogDatabase(count(licenseKeyRecordsForPools($database, [$poolId])) === 1,
        'Die Schlüsselmetadaten wurden nicht zurückgelesen.');
    expectLicenseCatalogDatabaseException(LicenseKeyAccessDeniedException::class, fn () =>
        readLicenseKey($database, $keyViewerId, $keyId, false));
    expectLicenseCatalogDatabaseException(LicenseKeyAccessDeniedException::class, fn () =>
        readLicenseKey($database, $viewerId, $keyId, true));
    expectLicenseCatalogDatabaseException(LicenseKeyAccessDeniedException::class, fn () =>
        readLicenseKey($database, $managerId, $keyId, true));
    expectLicenseCatalogDatabaseException(RuntimeException::class, fn () =>
        storeLicenseKey($database, $viewerId, $poolId, 'UNAUTHORIZED-KEY'));

    expectLicenseCatalogDatabaseException(InvalidArgumentException::class, fn () =>
        appendLicensePeriod($database, $managerId, $poolId, [
            'valid_from' => '2025-06-01',
            'expires_on' => '2026-05-31',
            'renewal_cycle' => 'annual',
        ]));

    $secondPeriodId = appendLicensePeriod($database, $managerId, $poolId, [
        'valid_from' => '2026-01-01',
        'expires_on' => '2026-12-31',
        'renewal_cycle' => 'annual',
    ]);
    $matchingPools = licensePools($database, $productName);
    expectLicenseCatalogDatabase(count($matchingPools) === 1
        && (int) $matchingPools[0]['id'] === $poolId
        && $matchingPools[0]['purchased_quantity'] === null
        && $matchingPools[0]['valid_from'] === '2026-01-01',
        'Lizenzbestand, Suche oder neueste Laufzeit wurde nicht korrekt zurückgelesen.');
    if (licenseDeviceAssignmentsAvailable($database)) {
        $insertDevice = $database->prepare(
            "INSERT INTO devices (inventory_number, designation, category, model, location, device_condition, notes)
             VALUES (?, ?, '', '', '', '', '')"
        );
        $number = 'lizenz-test-%_!' . $suffix;
        $designation = 'Gerät-' . $suffix;
        $insertDevice->execute([$number, $designation]);
        $deviceId = (int) $database->lastInsertId();
        $insertDevice->execute(['lizenz-test-zweit-' . $suffix, $designation]);
        $secondDeviceId = (int) $database->lastInsertId();
        $assignment = assignLicenseDevice($database, $managerId, $poolId, $deviceId);
        assignLicenseDevice($database, $managerId, $poolId, $secondDeviceId);
        foreach ([$number, $designation] as $term) {
            $results = licensePools($database, $term);
            expectLicenseCatalogDatabase(count($results) === 1 && (int) $results[0]['id'] === $poolId,
                'Suche nach zugeordnetem Gerät fehlgeschlagen oder lieferte doppelte Bestände.');
        }
        expectLicenseCatalogDatabase(licensePools($database, 'lizenz-test-___' . $suffix) === [],
            'SQL-Platzhalter in der Gerätesuche wurden nicht als Text behandelt.');
        unassignLicenseDevice($database, $managerId, $poolId, $assignment);
        expectLicenseCatalogDatabase(licensePools($database, $number) === [],
            'Eine entfernte Gerätezuordnung erschien noch in der Suche.');
    }
    $periods = array_values(array_filter(
        licensePeriods($database),
        static fn (array $period): bool => (int) $period['license_pool_id'] === $poolId
    ));
    expectLicenseCatalogDatabase(count($periods) === 2
        && (int) $periods[0]['license_pool_id'] === $poolId
        && $periods[0]['valid_from'] === '2026-01-01'
        && $periodId !== $secondPeriodId,
        'Der vollständige Laufzeitverlauf wurde nicht gespeichert.');

    expectLicenseCatalogDatabase(licensePoolStatusLabel(
        $matchingPools[0], new DateTimeImmutable('2026-06-15')
    ) === 'Aktiv',
        'Der aktuelle Status wurde nicht aus der neuesten Laufzeit abgeleitet.');
    expectLicenseCatalogDatabaseException(RuntimeException::class, fn () =>
        saveLicenseProduct($database, ['product_name' => 'Nicht berechtigt'], $viewerId));

    revokeLicenseKey($database, $managerId, $poolId, $keyId);
    expectLicenseCatalogDatabaseException(InvalidArgumentException::class, fn () =>
        readLicenseKey($database, $keyViewerId, $keyId, true));

    archiveLicensePool($database, $managerId, $poolId);
    expectLicenseCatalogDatabaseException(InvalidArgumentException::class, fn () =>
        saveLicensePool($database, $poolInput, $managerId, $poolId));
    expectLicenseCatalogDatabaseException(InvalidArgumentException::class, fn () =>
        appendLicensePeriod($database, $managerId, $poolId, [
            'valid_from' => '2027-01-01',
            'expires_on' => '2027-12-31',
            'renewal_cycle' => 'annual',
        ]));
    expectLicenseCatalogDatabaseException(InvalidArgumentException::class, fn () =>
        archiveLicensePool($database, $managerId, $poolId));
} finally {
    if ($database->inTransaction()) {
        $database->rollBack();
    }
    if ($previousActiveVersion === false) {
        putenv('ITDOKU_LICENSE_KEY_ACTIVE_VERSION');
    } else {
        putenv('ITDOKU_LICENSE_KEY_ACTIVE_VERSION=' . $previousActiveVersion);
    }
    if ($previousKeyV1 === false) {
        putenv('ITDOKU_LICENSE_KEY_V1');
    } else {
        putenv('ITDOKU_LICENSE_KEY_V1=' . $previousKeyV1);
    }
}

echo "Lizenzkatalog-Datenbanktests erfolgreich.\n";
