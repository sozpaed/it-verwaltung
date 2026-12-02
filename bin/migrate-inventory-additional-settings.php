<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';
require_once dirname(__DIR__) . '/src/inventory-settings.php';

if (($argv[1] ?? '') !== '--wartungsmodus-bestaetigt' || count($argv) !== 2) {
    fwrite(STDERR, "Vorher Datenbank sichern und Anwendung sowie alle weiteren Schreiber stoppen.\n");
    fwrite(STDERR, "Aufruf: php bin\\migrate-inventory-additional-settings.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $db = database();
    if (inventoryAdditionalSettingsAvailable($db)) {
        throw new RuntimeException('Die erweiterten Inventareinstellungen sind bereits eingerichtet.');
    }
    $column = $db->query(
        "SELECT character_set_name AS charset, collation_name AS collation FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'inventory_settings' AND column_name = 'kind'"
    )->fetch(PDO::FETCH_ASSOC);
    if ($column === false || !is_string($column['charset']) || !is_string($column['collation'])
        || !preg_match('/\A[a-zA-Z0-9_]+\z/', $column['charset'])
        || !preg_match('/\A[a-zA-Z0-9_]+\z/', $column['collation'])) {
        throw new RuntimeException('Zeichensatz oder Sortierung der Einstellungsart ist ungültig.');
    }
    $db->exec('ALTER TABLE inventory_settings MODIFY COLUMN kind ' . INVENTORY_SETTINGS_EXTENDED_TYPE
        . ' CHARACTER SET ' . $column['charset'] . ' COLLATE ' . $column['collation'] . ' NOT NULL');
    if (!inventoryAdditionalSettingsAvailable($db)) {
        throw new RuntimeException('Das Schema wurde nicht wie erwartet erweitert.');
    }
    echo "Status-, Zustands- und Standorteinstellungen können angelegt werden. Bestehende Daten wurden nicht zugeordnet.\n";
} catch (PDOException|RuntimeException $exception) {
    fwrite(STDERR, "Migration der Inventareinstellungen fehlgeschlagen: " . $exception->getMessage()
        . "\nMySQL-DDL ist nicht transaktional; gegebenenfalls das Schema prüfen.\n");
    exit(1);
}
