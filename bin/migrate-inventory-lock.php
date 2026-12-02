<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';
require_once dirname(__DIR__) . '/src/inventory-lock.php';

if (($argv[1] ?? '') !== '--wartungsmodus-bestaetigt' || count($argv) !== 2) {
    fwrite(STDERR, "Vorher Datenbank sichern und Anwendung sowie alle weiteren Schreiber stoppen.\n");
    fwrite(STDERR, "Aufruf: php bin\\migrate-inventory-lock.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $db = database();
    if (inventoryNumberingLockAvailable($db)) {
        throw new RuntimeException('Die Sperrtabelle existiert bereits. Das Schema vor einem erneuten Versuch prüfen.');
    }
    $schema = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
    if ($schema === false) {
        throw new RuntimeException('Das Datenbankschema konnte nicht gelesen werden.');
    }
    $statements = array_map('trim', explode(';', $schema));
    $matches = array_values(array_filter($statements, static fn (string $statement): bool =>
        str_starts_with($statement, 'CREATE TABLE inventory_numbering_lock (')));
    if (count($matches) !== 1) {
        throw new RuntimeException('Die Schemadefinition der Sperrtabelle ist nicht eindeutig.');
    }
    $db->exec($matches[0]);
    $db->exec('INSERT INTO inventory_numbering_lock (id) VALUES (1)');
    echo "Die Sperrtabelle für die Inventarnummernvergabe wurde angelegt.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "Migration der Nummernsperre fehlgeschlagen: " . $exception->getMessage()
        . "\nMySQL-DDL ist nicht transaktional; gegebenenfalls das Teilschema prüfen.\n");
    exit(1);
}
