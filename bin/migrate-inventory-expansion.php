<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';
require_once dirname(__DIR__) . '/src/inventory-history.php';

if (($argv[1] ?? '') !== '--wartungsmodus-bestaetigt' || count($argv) !== 2) {
    fwrite(STDERR, "Vorher Datenbank sichern und Anwendung sowie alle weiteren Schreiber stoppen.\n");
    fwrite(STDERR, "Aufruf: php bin\\migrate-inventory-expansion.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $db = database();
    if (!inventoryNumberingLockAvailable($db) || !inventoryHistoryAvailable($db)) {
        throw new RuntimeException('Nummernsperre und Nummernhistorie müssen zuerst eingerichtet sein.');
    }
    $db->beginTransaction();
    try {
        if (!inventoryNumberingLock($db)) {
            throw new RuntimeException('Die Sperrzeile für Inventarnummern fehlt.');
        }
        $db->rollBack();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
    $existing = (int) $db->query(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
         AND table_name IN ('inventory_position_state', 'inventory_position_expansions', 'inventory_position_expansion_items')"
    )->fetchColumn();
    if ($existing !== 0) {
        throw new RuntimeException('Mindestens eine Erweiterungstabelle existiert bereits. Das Schema vor einem erneuten Versuch prüfen.');
    }
    $schema = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
    if ($schema === false) {
        throw new RuntimeException('Das Datenbankschema konnte nicht gelesen werden.');
    }
    $statements = array_map('trim', explode(';', $schema));
    $definitions = [];
    foreach (['inventory_position_state', 'inventory_position_expansions', 'inventory_position_expansion_items'] as $table) {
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
    $db->exec('INSERT INTO inventory_position_state (id, position_width) VALUES (1, 3)');
    echo "Die Tabellen zur vorbereiteten Positionserweiterung wurden angelegt. Inventarnummern wurden nicht geändert.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "Migration der Positionserweiterung fehlgeschlagen: " . $exception->getMessage()
        . "\nMySQL-DDL ist nicht transaktional; gegebenenfalls das Teilschema prüfen.\n");
    exit(1);
}
