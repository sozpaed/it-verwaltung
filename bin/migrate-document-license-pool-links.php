<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';
require_once dirname(__DIR__) . '/src/documentation.php';

if (($argv[1] ?? '') !== '--wartungsmodus-bestaetigt' || count($argv) !== 2) {
    fwrite(STDERR, "Vorher Datenbank sichern und Anwendung sowie alle weiteren Schreiber stoppen.\n");
    fwrite(STDERR, "Aufruf: php bin\\migrate-document-license-pool-links.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $database = database();
    if (!documentationModuleAvailable($database) || !licenseCatalogAvailable($database)) {
        throw new RuntimeException('Zuerst das Dokumentationsmodul und den Lizenzkatalog migrieren.');
    }
    if (documentationLicensePoolLinksAvailable($database)) {
        throw new RuntimeException('Die Tabelle für Dokument-Lizenzverknüpfungen existiert bereits.');
    }
    $schema = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
    if ($schema === false) {
        throw new RuntimeException('Das Datenbankschema konnte nicht gelesen werden.');
    }
    $statements = array_map('trim', explode(';', $schema));
    $matches = array_values(array_filter($statements, static fn (string $statement): bool =>
        str_starts_with($statement, 'CREATE TABLE document_license_pool_links (')));
    if (count($matches) !== 1) {
        throw new RuntimeException('Die Schemadefinition für Dokument-Lizenzverknüpfungen ist nicht eindeutig.');
    }
    $database->exec($matches[0]);
    echo "Die Tabelle für Dokument-Lizenzverknüpfungen wurde angelegt.\n";
} catch (PDOException|RuntimeException $exception) {
    fwrite(STDERR, "Migration fehlgeschlagen: " . $exception->getMessage()
        . "\nMySQL-DDL ist nicht transaktional; gegebenenfalls das Schema prüfen.\n");
    exit(1);
}
