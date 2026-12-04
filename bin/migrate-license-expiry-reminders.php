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
    fwrite(STDERR, "Aufruf: php bin\\migrate-license-expiry-reminders.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $database = database();
    if (!licenseCatalogAvailable($database) || !licensePermissionsAvailable($database)
        || !inventoryAccessPermissionsAvailable($database)) {
        throw new RuntimeException('Zuerst Inventar- und Lizenzberechtigungen sowie Lizenzkatalog migrieren.');
    }
    if (licenseExpiryRemindersAvailable($database)) {
        throw new RuntimeException('Die Lizenzablaufhinweise sind bereits eingerichtet.');
    }
    $schema = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
    if ($schema === false) {
        throw new RuntimeException('Das Datenbankschema konnte nicht gelesen werden.');
    }
    $statements = array_map('trim', explode(';', $schema));
    foreach (['license_expiry_reminders', 'license_expiry_reminder_recipients'] as $table) {
        $matches = array_values(array_filter($statements, static fn (string $statement): bool =>
            str_starts_with($statement, 'CREATE TABLE ' . $table . ' (')));
        if (count($matches) !== 1) {
            throw new RuntimeException('Schemadefinition für ' . $table . ' ist nicht eindeutig.');
        }
        $database->exec($matches[0]);
    }
    if (!licenseExpiryRemindersAvailable($database)) {
        throw new RuntimeException('Die Lizenzablaufhinweise wurden nicht vollständig angelegt.');
    }
    echo "Tabellen für Lizenzablaufhinweise wurden angelegt. Bestehende Lizenzdaten blieben unverändert.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "Migration der Lizenzablaufhinweise fehlgeschlagen: " . $exception->getMessage()
        . "\nMySQL-DDL ist nicht transaktional; gegebenenfalls das Schema prüfen.\n");
    exit(1);
}
