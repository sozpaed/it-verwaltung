<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';
require_once dirname(__DIR__) . '/src/license-import.php';

if (($argv[1] ?? '') !== '--wartungsmodus-bestaetigt' || count($argv) !== 2) {
    fwrite(STDERR, "Vorher Datenbank sichern und Anwendung sowie alle weiteren Schreiber stoppen.\n");
    fwrite(STDERR, "Aufruf: php bin\\migrate-license-import-ids.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $database = database();
    if (!licenseCatalogAvailable($database)) {
        throw new RuntimeException('Zuerst den Lizenzkatalog migrieren.');
    }
    if (licenseImportIdsAvailable($database)) {
        throw new RuntimeException('Die Lizenz-Import-IDs sind bereits eingerichtet.');
    }
    $database->exec(
        'ALTER TABLE software_products
         ADD COLUMN import_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
         ADD UNIQUE KEY uq_software_product_import_id (import_id)'
    );
    $database->exec(
        'ALTER TABLE license_pools
         ADD COLUMN import_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
         ADD UNIQUE KEY uq_license_pool_import_id (import_id)'
    );
    if (!licenseImportIdsAvailable($database)) {
        throw new RuntimeException('Die Import-ID-Spalten wurden nicht vollständig angelegt.');
    }
    echo "Stabile Import-IDs für Produkte und Lizenzbestände wurden angelegt. Bestehende Daten blieben unverändert.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "Migration der Lizenz-Import-IDs fehlgeschlagen: " . $exception->getMessage()
        . "\nMySQL-DDL ist nicht transaktional; gegebenenfalls das Schema prüfen.\n");
    exit(1);
}
