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
    fwrite(STDERR, "Aufruf: php bin\\migrate-inventory-deletion-mark.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $db = database();
    if (inventoryDeletionMarkingAvailable($db)) {
        throw new RuntimeException('Die Löschvormerkung ist bereits eingerichtet.');
    }
    $engine = $db->query(
        "SELECT engine FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'devices'"
    )->fetchColumn();
    if ($engine !== 'InnoDB') {
        throw new RuntimeException('Die Gerätetabelle entspricht nicht dem erwarteten InnoDB-Schema.');
    }
    $before = (int) $db->query('SELECT COUNT(*) FROM devices')->fetchColumn();
    $db->exec('ALTER TABLE devices
        ADD COLUMN deletion_marked TINYINT UNSIGNED NOT NULL DEFAULT 0,
        ADD CONSTRAINT ck_devices_deletion_marked CHECK (deletion_marked IN (0, 1))');
    $after = (int) $db->query('SELECT COUNT(*) FROM devices')->fetchColumn();
    $unmarked = (int) $db->query('SELECT COUNT(*) FROM devices WHERE deletion_marked = 0')->fetchColumn();
    if ($after !== $before || $unmarked !== $before || !inventoryDeletionMarkingAvailable($db)) {
        throw new RuntimeException('Die Löschvormerkung wurde nicht wie erwartet ergänzt.');
    }
    echo "Löschvormerkung ergänzt; {$after} bestehende Geräte blieben unmarkiert.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "Migration der Löschvormerkung fehlgeschlagen: " . $exception->getMessage()
        . "\nMySQL-DDL ist nicht transaktional; gegebenenfalls das Teilschema prüfen.\n");
    exit(1);
}
