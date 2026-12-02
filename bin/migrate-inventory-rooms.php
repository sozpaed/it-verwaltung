<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';

if (($argv[1] ?? '') !== '--wartungsmodus-bestaetigt' || count($argv) !== 2) {
    fwrite(STDERR, "Vorher Datenbank sichern und Anwendung sowie alle weiteren Schreiber stoppen.\n");
    fwrite(STDERR, "Aufruf: php bin\\migrate-inventory-rooms.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $db = database();
    $existing = (int) $db->query(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
         AND table_name IN ('inventory_rooms', 'inventory_room_aliases')"
    )->fetchColumn();
    if ($existing !== 0) {
        throw new RuntimeException('Mindestens eine Raumtabelle existiert bereits. Das Schema vor einem erneuten Versuch prüfen.');
    }
    $schema = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
    if ($schema === false) {
        throw new RuntimeException('Das Datenbankschema konnte nicht gelesen werden.');
    }
    $statements = array_map('trim', explode(';', $schema));
    $definitions = [];
    foreach (['inventory_rooms', 'inventory_room_aliases'] as $table) {
        $matches = array_values(array_filter($statements, static fn (string $statement): bool =>
            str_starts_with($statement, 'CREATE TABLE ' . $table . ' (')));
        if (count($matches) !== 1) {
            throw new RuntimeException('Die Schemadefinition für ' . $table . ' ist nicht eindeutig.');
        }
        $definitions[] = $matches[0];
    }
    foreach ($definitions as $definition) {
        $db->exec($definition);
    }
    echo "Die Raumtabellen wurden angelegt. Bestehende Standorte wurden nicht zugeordnet.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "Raummigration fehlgeschlagen: " . $exception->getMessage()
        . "\nMySQL-DDL ist nicht transaktional; gegebenenfalls das Teilschema prüfen.\n");
    exit(1);
}
