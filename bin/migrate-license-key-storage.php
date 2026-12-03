<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';
require_once dirname(__DIR__) . '/src/licenses.php';

if (($argv[1] ?? '') !== '--wartungsmodus-bestaetigt' || count($argv) !== 2) {
    fwrite(STDERR, "Vorher Datenbank sichern und Anwendung sowie alle weiteren Schreiber stoppen.\n");
    fwrite(STDERR, "Aufruf: php bin\\migrate-license-key-storage.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $database = database();
    if (!licenseCatalogAvailable($database)) {
        throw new RuntimeException('Zuerst die Migration des Lizenzkatalogs ausführen.');
    }
    if (licenseKeyStorageAvailable($database)) {
        throw new RuntimeException('Die Lizenzschlüsseltabelle existiert bereits.');
    }
    $schema = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
    if ($schema === false) {
        throw new RuntimeException('Das Datenbankschema konnte nicht gelesen werden.');
    }
    $statements = array_map('trim', explode(';', $schema));
    $matches = array_values(array_filter($statements, static fn (string $statement): bool =>
        str_starts_with($statement, 'CREATE TABLE license_keys (')));
    if (count($matches) !== 1) {
        throw new RuntimeException('Die Schemadefinition für license_keys ist nicht eindeutig.');
    }
    $database->exec($matches[0]);
    echo "Die verschlüsselte Lizenzschlüsseltabelle wurde angelegt. Bestehende Lizenzmetadaten wurden nicht verändert.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "Migration der Lizenzschlüsseltabelle fehlgeschlagen: " . $exception->getMessage()
        . "\nMySQL-DDL ist nicht transaktional; gegebenenfalls das Teilschema prüfen.\n");
    exit(1);
}
