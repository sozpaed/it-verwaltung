<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/licenses.php';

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

echo "Lizenzkatalog-Validierungstests erfolgreich.\n";
