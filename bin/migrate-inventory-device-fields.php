<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';
require_once dirname(__DIR__) . '/src/inventory-settings.php';
require_once dirname(__DIR__) . '/src/inventory-rooms.php';

if (($argv[1] ?? '') !== '--wartungsmodus-bestaetigt' || count($argv) !== 2) {
    fwrite(STDERR, "Vorher Datenbank sichern und Anwendung sowie alle weiteren Schreiber stoppen.\n");
    fwrite(STDERR, "Aufruf: php bin\\migrate-inventory-device-fields.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $db = database();
    if (!inventoryAdditionalSettingsAvailable($db) || !inventoryRoomsAvailable($db)) {
        throw new RuntimeException('Zuerst Status-, Zustands- und Standorteinstellungen sowie Raumverwaltung einrichten.');
    }
    if (inventoryPlannedDeviceFieldsAvailable($db)) {
        throw new RuntimeException('Die geplanten Gerätefelder sind bereits eingerichtet.');
    }
    $engine = $db->query(
        "SELECT engine FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'devices'"
    )->fetchColumn();
    $referencedEngines = (int) $db->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND engine = 'InnoDB'
           AND table_name IN ('inventory_settings', 'inventory_rooms')"
    )->fetchColumn();
    $requiredColumns = (int) $db->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'devices'
           AND column_name IN ('inventory_area_id', 'inventory_group_id', 'inventory_category_id')"
    )->fetchColumn();
    if ($engine !== 'InnoDB' || $referencedEngines !== 2 || $requiredColumns !== 3) {
        throw new RuntimeException('Die vorhandene Gerätetabelle entspricht nicht dem erwarteten InnoDB-Schema.');
    }
    $before = (int) $db->query('SELECT COUNT(*) FROM devices')->fetchColumn();
    $db->exec(
        "ALTER TABLE devices
         ADD COLUMN inventory_room_id BIGINT UNSIGNED NULL,
         ADD COLUMN inventory_batch CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL,
         ADD COLUMN inventory_status_id BIGINT UNSIGNED NULL,
         ADD COLUMN inventory_condition_id BIGINT UNSIGNED NULL,
         ADD COLUMN inventory_location_id BIGINT UNSIGNED NULL,
         ADD CONSTRAINT fk_devices_room FOREIGN KEY (inventory_room_id) REFERENCES inventory_rooms(id),
         ADD CONSTRAINT fk_devices_status FOREIGN KEY (inventory_status_id) REFERENCES inventory_settings(id),
         ADD CONSTRAINT fk_devices_condition FOREIGN KEY (inventory_condition_id) REFERENCES inventory_settings(id),
         ADD CONSTRAINT fk_devices_location FOREIGN KEY (inventory_location_id) REFERENCES inventory_settings(id),
         ADD CONSTRAINT ck_devices_inventory_location CHECK (
             inventory_area_id IS NULL OR inventory_room_id IS NULL
         ),
         ADD CONSTRAINT ck_devices_inventory_batch CHECK (
             inventory_batch IS NULL OR inventory_batch REGEXP '^(0[1-9]|[1-9][0-9])$'
         )"
    );
    $after = (int) $db->query('SELECT COUNT(*) FROM devices')->fetchColumn();
    $emptyFields = (int) $db->query(
        'SELECT COUNT(*) FROM devices
         WHERE inventory_room_id IS NULL AND inventory_batch IS NULL AND inventory_status_id IS NULL
           AND inventory_condition_id IS NULL AND inventory_location_id IS NULL'
    )->fetchColumn();
    if ($after !== $before || $emptyFields !== $before || !inventoryPlannedDeviceFieldsAvailable($db)) {
        throw new RuntimeException('Die Gerätefelder wurden nicht wie erwartet ergänzt oder bestehende Daten sind verändert.');
    }
    echo "Gerätefelder ergänzt; {$after} bestehende Geräte und Freitextwerte blieben erhalten. Es wurden keine Stammdaten zugeordnet.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "Migration der Gerätefelder fehlgeschlagen: " . $exception->getMessage()
        . "\nMySQL-DDL ist nicht transaktional; gegebenenfalls das Teilschema prüfen.\n");
    exit(1);
}
