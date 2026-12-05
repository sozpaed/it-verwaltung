<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';
require_once dirname(__DIR__) . '/src/inventory.php';

if (($argv[1] ?? '') !== '--wartungsmodus-bestaetigt' || count($argv) !== 2) {
    fwrite(STDERR, "Vorher Datenbank sichern und Anwendung sowie alle weiteren Schreiber stoppen.\n");
    fwrite(STDERR, "Aufruf: php bin\\migrate-inventory-purchase-fields.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $db = database();
    if (inventoryPurchaseFieldsAvailable($db)) {
        throw new RuntimeException('Händler und Garantieende sind bereits eingerichtet.');
    }
    $engine = $db->query(
        "SELECT engine FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'devices'"
    )->fetchColumn();
    if ($engine !== 'InnoDB') {
        throw new RuntimeException('Die Gerätetabelle entspricht nicht dem erwarteten InnoDB-Schema.');
    }
    $before = (int) $db->query('SELECT COUNT(*) FROM devices')->fetchColumn();
    $db->exec("ALTER TABLE devices
        ADD COLUMN dealer VARCHAR(150) NOT NULL DEFAULT '',
        ADD COLUMN warranty_ends_on DATE NULL");
    $after = (int) $db->query('SELECT COUNT(*) FROM devices')->fetchColumn();
    $empty = (int) $db->query("SELECT COUNT(*) FROM devices WHERE dealer = '' AND warranty_ends_on IS NULL")->fetchColumn();
    if ($after !== $before || $empty !== $before || !inventoryPurchaseFieldsAvailable($db)) {
        throw new RuntimeException('Die neuen Gerätefelder wurden nicht wie erwartet ergänzt.');
    }
    echo "Händler und Garantieende ergänzt; {$after} bestehende Geräte blieben erhalten.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "Migration der Kaufangaben fehlgeschlagen: " . $exception->getMessage()
        . "\nMySQL-DDL ist nicht transaktional; gegebenenfalls das Teilschema prüfen.\n");
    exit(1);
}
