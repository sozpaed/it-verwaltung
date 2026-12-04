<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/licenses.php';
require_once dirname(__DIR__) . '/src/license-import.php';

function expectLicenseCatalog(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectLicenseCatalogException(string $class, callable $action): void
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

$csv = licenseMetadataCsv([[
    'import_id' => '42', 'product_name' => ' ="Gefährlich"', 'publisher' => "Text;\"Zitat\"\nZeile",
    'license_model' => 'device', 'purchased_quantity' => 2, 'status' => 'active',
    'supplier' => "\tFormel", 'purchase_date' => null, 'purchase_price' => '12.50',
    'contract_reference' => '+1', 'valid_from' => '2025-01-01', 'expires_on' => null,
    'renewal_cycle' => 'manual', 'notes' => 'GEHEIME-BEMERKUNG', 'encrypted_value' => 'GEHEIMER-SCHLUESSEL',
]]);
$stream = fopen('php://temp', 'w+');
fwrite($stream, substr($csv, 3));
rewind($stream);
$headers = fgetcsv($stream, 0, ';', '"', '');
$row = fgetcsv($stream, 0, ';', '"', '');
fclose($stream);
expectLicenseCatalog(str_starts_with($csv, "\xEF\xBB\xBF") && count($headers) === 13 && count($row) === 13
    && $row[0] === '42' && $row[1] === "' =\"Gefährlich\"" && $row[2] === "Text;\"Zitat\"\nZeile"
    && $row[6] === "'\tFormel" && $row[9] === "'+1" && $row[7] === ''
    && !str_contains($csv, 'GEHEIM'), 'CSV-Export ist fehlerhaft oder enthält ausgeschlossene Daten.');

$productsCsv = "import_id;name;publisher\np1;Testprodukt;Hersteller\n";
$poolsCsv = "import_id;product_import_id;license_model;purchased_quantity;supplier;purchase_date;purchase_price;contract_reference;status;valid_from;expires_on;renewal_cycle\n"
    . "l1;p1;device;2;;;;;active;2025-01-01;2025-12-31;annual\n";
$import = validateLicenseImport($productsCsv, $poolsCsv);
expectLicenseCatalog(count($import['products']) === 1 && count($import['pools']) === 1,
    'Gültige Lizenzimportdateien wurden nicht erkannt.');
foreach ([
    [$productsCsv . "p1;Doppelt;Hersteller\n", $poolsCsv],
    [$productsCsv, str_replace('l1;p1;', 'l1;unbekannt;', $poolsCsv)],
    [$productsCsv, str_replace('device;2;', 'device;0;', $poolsCsv)],
    [$productsCsv, str_replace('2025-12-31', '2024-01-01', $poolsCsv)],
    [str_replace('Testprodukt', '"nicht geschlossen', $productsCsv), $poolsCsv],
    [str_replace('publisher', 'license_key', $productsCsv), $poolsCsv],
] as [$invalidProducts, $invalidPools]) {
    expectLicenseCatalogException(InvalidArgumentException::class,
        fn () => validateLicenseImport($invalidProducts, $invalidPools));
}

$product = licenseProductValues([
    'product_name' => '  Office Suite  ',
    'publisher' => ' Example ',
    'product_notes' => 'Schulversion',
    'active' => '1',
]);
expectLicenseCatalog($product === [
    'name' => 'Office Suite',
    'publisher' => 'Example',
    'notes' => 'Schulversion',
    'active' => true,
], 'Produktangaben wurden nicht korrekt normalisiert.');
expectLicenseCatalog(!licenseProductValues(['product_name' => 'Reader'])['active'],
    'Produkte ohne Aktivierungsfeld müssen inaktiv sein.');
expectLicenseCatalogException(InvalidArgumentException::class,
    fn () => licenseProductValues(['product_name' => '']));

$pool = licensePoolValues([
    'product_id' => '12',
    'license_model' => 'device',
    'purchased_quantity' => '25',
    'supplier' => 'Lieferant',
    'purchase_date' => '2025-01-15',
    'purchase_price' => '12,50',
    'contract_reference' => 'Vertrag-1',
    'license_notes' => '',
    'status' => 'active',
]);
expectLicenseCatalog($pool['product_id'] === 12 && $pool['purchased_quantity'] === 25
    && $pool['purchase_price'] === '12.50' && $pool['purchase_date'] === '2025-01-15',
    'Lizenzbestandsangaben wurden nicht korrekt normalisiert.');
$sitePool = licensePoolValues([
    'product_id' => '12',
    'license_model' => 'site',
    'purchased_quantity' => '',
    'status' => 'active',
]);
expectLicenseCatalog($sitePool['purchased_quantity'] === null,
    'Standortlizenzen müssen eine unbegrenzte Platzzahl abbilden.');
foreach ([
    ['product_id' => '12', 'license_model' => 'device', 'purchased_quantity' => '0', 'status' => 'active'],
    ['product_id' => '12', 'license_model' => 'site', 'purchased_quantity' => '1', 'status' => 'active'],
    ['product_id' => '12', 'license_model' => 'user', 'purchased_quantity' => '2', 'purchase_price' => '-1', 'status' => 'active'],
    ['product_id' => '12', 'license_model' => 'user', 'purchased_quantity' => '2', 'status' => 'archived'],
    ['product_id' => '0', 'license_model' => 'user', 'purchased_quantity' => '2', 'status' => 'active'],
] as $invalidPool) {
    expectLicenseCatalogException(InvalidArgumentException::class,
        fn () => licensePoolValues($invalidPool));
}

$period = licensePeriodValues([
    'valid_from' => '2025-01-01',
    'expires_on' => '2025-12-31',
    'renewal_cycle' => 'annual',
]);
expectLicenseCatalog($period['valid_from'] === '2025-01-01' && $period['expires_on'] === '2025-12-31'
    && $period['renewal_cycle'] === 'annual', 'Laufzeitangaben wurden nicht korrekt validiert.');
expectLicenseCatalogException(InvalidArgumentException::class,
    fn () => licensePeriodValues([
        'valid_from' => '2025-12-31',
        'expires_on' => '2025-01-01',
        'renewal_cycle' => 'annual',
    ]));
expectLicenseCatalogException(InvalidArgumentException::class,
    fn () => licensePeriodValues([
        'valid_from' => '2025-02-30',
        'renewal_cycle' => 'unknown',
    ]));

$today = new DateTimeImmutable('2025-06-15');
expectLicenseCatalog(licensePoolStatusLabel([
    'status' => 'active', 'valid_from' => '2025-07-01', 'expires_on' => '2025-12-31',
], $today) === 'Geplant', 'Zukünftige Lizenzlaufzeit wird nicht als geplant erkannt.');
expectLicenseCatalog(licensePoolStatusLabel([
    'status' => 'active', 'valid_from' => '2025-01-01', 'expires_on' => '2025-06-14',
], $today) === 'Abgelaufen', 'Abgelaufene Lizenzlaufzeit wird nicht erkannt.');
expectLicenseCatalog(licensePoolStatusLabel([
    'status' => 'active', 'valid_from' => '2025-01-01', 'expires_on' => '2025-06-15',
], $today) === 'Aktiv', 'Der Ablauf am aktuellen Datum muss bis Tagesende aktiv bleiben.');
expectLicenseCatalog(licensePoolStatusLabel([
    'status' => 'active', 'valid_from' => null, 'expires_on' => null,
], $today) === 'Aktiv (keine Laufzeit erfasst)', 'Fehlende Laufzeit wird nicht deutlich angezeigt.');
expectLicenseCatalog(licensePoolStatusLabel([
    'status' => 'disabled', 'valid_from' => '2025-01-01', 'expires_on' => '2025-01-31',
], $today) === 'Stillgelegt', 'Der manuelle Stilllegungsstatus muss Vorrang haben.');

$filterPools = [
    ['id' => 1, 'license_model' => 'user', 'status' => 'active', 'valid_from' => null, 'expires_on' => null],
    ['id' => 2, 'license_model' => 'user', 'status' => 'active', 'valid_from' => '2025-01-01', 'expires_on' => '2025-06-15'],
    ['id' => 3, 'license_model' => 'device', 'status' => 'active', 'valid_from' => '2025-07-01', 'expires_on' => null],
    ['id' => 4, 'license_model' => 'user', 'status' => 'active', 'valid_from' => '2025-01-01', 'expires_on' => '2025-06-14'],
    ['id' => 5, 'license_model' => 'user', 'status' => 'disabled', 'valid_from' => '2025-01-01', 'expires_on' => '2025-06-14'],
    ['id' => 6, 'license_model' => 'device', 'status' => 'archived', 'valid_from' => null, 'expires_on' => null],
];
foreach ([
    ['', '', [1, 2, 3, 4, 5, 6]],
    ['user', 'active', [1, 2]],
    ['', 'planned', [3]],
    ['', 'expired', [4]],
    ['user', 'disabled', [5]],
    ['', 'archived', [6]],
    ['site', 'active', []],
] as [$model, $status, $expected]) {
    expectLicenseCatalog(array_column(filterLicensePools($filterPools, $model, $status, $today), 'id') === $expected,
        'Lizenzfilter lieferte nicht die erwarteten Bestände.');
}
expectLicenseCatalogException(InvalidArgumentException::class, fn () => filterLicensePools([], 'invalid', ''));
expectLicenseCatalogException(InvalidArgumentException::class, fn () => filterLicensePools([], '', 'invalid'));
foreach ([
    ['user', 'active', '2025-06-15', '2025-06-15', [2]],
    ['', '', null, '2025-06-14', [4, 5]],
    ['', '', '2025-06-15', null, [2]],
    ['device', 'planned', '2025-01-01', null, []],
] as [$model, $status, $from, $to, $expected]) {
    expectLicenseCatalog(array_column(filterLicensePools($filterPools, $model, $status, $today, $from, $to), 'id') === $expected,
        'Ablaufdatumsfilter lieferte nicht die erwarteten Bestände.');
}
expectLicenseCatalogException(InvalidArgumentException::class,
    fn () => filterLicensePools([], '', '', $today, '2025-02-30', null));
expectLicenseCatalogException(InvalidArgumentException::class,
    fn () => filterLicensePools([], '', '', $today, '2025-06-16', '2025-06-15'));

$upcomingPools = [
    ['id' => 1, 'license_model' => 'user', 'status' => 'active', 'valid_from' => '2025-01-01', 'expires_on' => '2025-06-14'],
    ['id' => 2, 'license_model' => 'user', 'status' => 'active', 'valid_from' => '2025-01-01', 'expires_on' => '2025-06-15'],
    ['id' => 3, 'license_model' => 'user', 'status' => 'disabled', 'valid_from' => '2025-01-01', 'expires_on' => '2025-06-17'],
    ['id' => 4, 'license_model' => 'device', 'status' => 'active', 'valid_from' => '2025-01-01', 'expires_on' => '2025-06-18'],
    ['id' => 5, 'license_model' => 'user', 'status' => 'active', 'valid_from' => null, 'expires_on' => null],
];
expectLicenseCatalog(array_column(filterLicensePools($upcomingPools, '', '', $today, null, null, 0), 'id') === [2],
    'Die Suche für heute berücksichtigt den Ablauftag nicht korrekt.');
expectLicenseCatalog(array_column(filterLicensePools($upcomingPools, '', '', $today, null, null, 2), 'id') === [2, 3],
    'Der Zeitraum für bald ablaufende Lizenzen berücksichtigt Grenzen oder Status nicht korrekt.');
expectLicenseCatalog(array_column(
    filterLicensePools($upcomingPools, 'user', 'active', $today, '2025-06-16', null, 2), 'id'
) === [], 'Der Zeitraum für bald ablaufende Lizenzen wird nicht mit anderen Filtern kombiniert.');
foreach ([-1, 10000] as $days) {
    expectLicenseCatalogException(InvalidArgumentException::class,
        fn () => filterLicensePools([], '', '', $today, null, null, $days));
}

$occupancyPools = [
    ['id' => 1, 'license_model' => 'device', 'purchased_quantity' => 2],
    ['id' => 2, 'license_model' => 'device', 'purchased_quantity' => 1],
    ['id' => 3, 'license_model' => 'user', 'purchased_quantity' => 1],
    ['id' => 4, 'license_model' => 'site', 'purchased_quantity' => null],
    ['id' => 5, 'license_model' => 'installation', 'purchased_quantity' => 2],
    ['id' => 6, 'license_model' => 'concurrent', 'purchased_quantity' => 2],
    ['id' => 7, 'license_model' => 'user', 'purchased_quantity' => 2],
    ['id' => 8, 'license_model' => 'device', 'purchased_quantity' => 1],
];
$deviceAssignments = [1 => [[], []], 2 => [[], []], 4 => [[]]];
$userAssignments = [3 => [[]], 7 => [[]]];
foreach ([
    ['', [1, 2, 3, 4, 5, 6, 7, 8]],
    ['free', [7, 8]],
    ['assigned', [1, 2, 3, 4, 7]],
    ['over', [2]],
] as [$occupancy, $expected]) {
    expectLicenseCatalog(array_column(
        filterLicensePoolsByOccupancy($occupancyPools, $occupancy, $deviceAssignments, $userAssignments), 'id'
    ) === $expected, 'Belegungsfilter lieferte nicht die erwarteten Bestände.');
}
expectLicenseCatalog(array_column(
    filterLicensePoolsByOccupancy($occupancyPools, 'free', null, $userAssignments), 'id'
) === [7], 'Eine fehlende Zuordnungstabelle wurde als leere Belegung behandelt.');
expectLicenseCatalog(array_column(
    filterLicensePoolsByOccupancy($occupancyPools, 'assigned', $deviceAssignments, null), 'id'
) === [1, 2, 4], 'Eine fehlende Benutzerzuordnungstabelle wurde nicht berücksichtigt.');
expectLicenseCatalogException(InvalidArgumentException::class,
    fn () => filterLicensePoolsByOccupancy([], 'invalid', [], []));
expectLicenseCatalogException(RuntimeException::class,
    fn () => filterLicensePoolsByOccupancy(
        [['id' => 8, 'license_model' => 'device', 'purchased_quantity' => null]], 'free', [], []
    ));
$concurrentPools = [
    ['id' => 1, 'license_model' => 'concurrent', 'purchased_quantity' => 2],
    ['id' => 2, 'license_model' => 'concurrent', 'purchased_quantity' => 2],
    ['id' => 3, 'license_model' => 'concurrent', 'purchased_quantity' => 2],
    ['id' => 4, 'license_model' => 'concurrent', 'purchased_quantity' => 2],
];
$concurrentUsage = [1 => ['usage_count' => 0], 2 => ['usage_count' => 2], 3 => ['usage_count' => 3]];
foreach (['free' => [1], 'assigned' => [2, 3], 'over' => [3]] as $filter => $expected) {
    expectLicenseCatalog(array_column(
        filterLicensePoolsByOccupancy($concurrentPools, $filter, [], [], $concurrentUsage), 'id'
    ) === $expected, 'Manuell erfasste oder unbekannte Concurrent-Belegung wurde falsch gefiltert.');
}

echo "Lizenzkatalog-Validierungstests erfolgreich.\n";
