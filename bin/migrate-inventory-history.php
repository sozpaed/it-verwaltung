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
    fwrite(STDERR, "Aufruf: php bin\\migrate-inventory-history.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $database = database();
    $tables = $database->query(
        "SELECT table_name FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name IN ('inventory_identities', 'inventory_number_history')"
    )->fetchAll(PDO::FETCH_COLUMN);
    if ($tables === []) {
        $schema = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
        if ($schema === false) {
            throw new RuntimeException('Das Datenbankschema konnte nicht gelesen werden.');
        }
        $statements = array_map('trim', explode(';', $schema));
        $definitions = [];
        foreach (['inventory_identities', 'inventory_number_history'] as $table) {
            $matching = array_values(array_filter($statements, static fn (string $statement): bool =>
                str_starts_with($statement, 'CREATE TABLE ' . $table . ' (')));
            if (count($matching) !== 1) {
                throw new RuntimeException('Die Schemadefinition für ' . $table . ' ist nicht eindeutig.');
            }
            $definitions[] = $matching[0];
        }
        foreach ($definitions as $definition) {
            $database->exec($definition);
        }
        echo "Die Tabellen für die vorbereitete Inventarnummernhistorie wurden angelegt.\n";
    } elseif (count($tables) !== 2) {
        throw new RuntimeException('Die Historientabellen sind nur teilweise vorhanden.');
    } else {
        $expected = [
            'inventory_identities:id' => ['bigint unsigned', 'NO'],
            'inventory_identities:device_id' => ['bigint unsigned', 'YES'],
            'inventory_identities:deleted_at' => ['datetime(6)', 'YES'],
            'inventory_number_history:inventory_number' => ['varchar(100)', 'NO'],
            'inventory_number_history:identity_id' => ['bigint unsigned', 'NO'],
            'inventory_number_history:assigned_at' => ['datetime(6)', 'NO'],
            'inventory_number_history:retired_at' => ['datetime(6)', 'YES'],
            'inventory_number_history:active_identity_id' => ['bigint unsigned', 'YES'],
        ];
        $columns = $database->query(
            "SELECT table_name, column_name, column_type, is_nullable, extra, collation_name, generation_expression
             FROM information_schema.columns WHERE table_schema = DATABASE()
             AND table_name IN ('inventory_identities', 'inventory_number_history')"
        )->fetchAll();
        if (count($columns) !== count($expected)) {
            throw new RuntimeException('Die vorhandenen Historientabellen sind unvollständig.');
        }
        foreach ($columns as $column) {
            $column = array_change_key_case($column, CASE_LOWER);
            $key = $column['table_name'] . ':' . $column['column_name'];
            if (!isset($expected[$key]) || $column['column_type'] !== $expected[$key][0]
                || $column['is_nullable'] !== $expected[$key][1]
                || ($key === 'inventory_number_history:inventory_number' && $column['collation_name'] !== 'utf8mb4_unicode_ci')
                || ($key === 'inventory_number_history:active_identity_id'
                    && (!str_contains($column['extra'], 'STORED GENERATED')
                        || preg_replace('/[\s`()]/', '', strtolower($column['generation_expression']))
                            !== 'casewhenretired_atisnullthenidentity_idelsenullend'))) {
                throw new RuntimeException('Unerwartete Historienspalte: ' . $key);
            }
        }
        $constraints = $database->query(
            "SELECT table_name, constraint_name, constraint_type, enforced FROM information_schema.table_constraints
             WHERE table_schema = DATABASE() AND table_name IN ('inventory_identities', 'inventory_number_history')"
        )->fetchAll();
        $found = [];
        foreach ($constraints as $constraint) {
            $constraint = array_change_key_case($constraint, CASE_LOWER);
            $found[$constraint['table_name'] . ':' . $constraint['constraint_name']] =
                [$constraint['constraint_type'], $constraint['enforced']];
        }
        foreach ([
            'inventory_identities:PRIMARY' => 'PRIMARY KEY',
            'inventory_identities:uq_inventory_identity_device' => 'UNIQUE',
            'inventory_identities:fk_inventory_identity_device' => 'FOREIGN KEY',
            'inventory_identities:ck_inventory_identity_state' => 'CHECK',
            'inventory_number_history:PRIMARY' => 'PRIMARY KEY',
            'inventory_number_history:uq_inventory_history_active' => 'UNIQUE',
            'inventory_number_history:fk_inventory_history_identity' => 'FOREIGN KEY',
        ] as $key => $type) {
            if (($found[$key] ?? null) !== [$type, 'YES']) {
                throw new RuntimeException('Fehlende oder ungültige Historienbedingung: ' . $key);
            }
            $check = $database->query(
                "SELECT check_clause FROM information_schema.check_constraints
                 WHERE constraint_schema = DATABASE() AND constraint_name = 'ck_inventory_identity_state'"
            )->fetchColumn();
            if (!is_string($check)
                || preg_replace('/[\s`()]/', '', strtolower($check))
                    !== 'device_idisnotnullanddeleted_atisnullordevice_idisnullanddeleted_atisnotnull') {
                throw new RuntimeException('Die Historien-Zustandsprüfung ist ungültig.');
            }
            $engines = $database->query(
                "SELECT engine FROM information_schema.tables WHERE table_schema = DATABASE()
                 AND table_name IN ('inventory_identities', 'inventory_number_history')"
            )->fetchAll(PDO::FETCH_COLUMN);
            if (count($engines) !== 2 || array_filter($engines, static fn (string $engine): bool => $engine !== 'InnoDB')) {
                throw new RuntimeException('Die Historientabellen müssen InnoDB verwenden.');
            }
        }
        $indexes = $database->query(
            "SELECT table_name, index_name, MAX(non_unique) AS non_unique,
                    GROUP_CONCAT(column_name ORDER BY seq_in_index SEPARATOR ',') AS columns_list
             FROM information_schema.statistics WHERE table_schema = DATABASE()
             AND table_name IN ('inventory_identities', 'inventory_number_history')
             GROUP BY table_name, index_name"
        )->fetchAll();
        $found = [];
        foreach ($indexes as $index) {
            $index = array_change_key_case($index, CASE_LOWER);
            $found[$index['table_name'] . ':' . $index['index_name']] = [(int) $index['non_unique'], $index['columns_list']];
        }
        foreach ([
            'inventory_identities:PRIMARY' => [0, 'id'],
            'inventory_identities:uq_inventory_identity_device' => [0, 'device_id'],
            'inventory_number_history:PRIMARY' => [0, 'inventory_number'],
            'inventory_number_history:uq_inventory_history_active' => [0, 'active_identity_id'],
        ] as $key => $definition) {
            if (($found[$key] ?? null) !== $definition) {
                throw new RuntimeException('Fehlender oder ungültiger Historienindex: ' . $key);
            }
        }
        $references = $database->query(
            "SELECT constraint_name, column_name, referenced_table_name, referenced_column_name
             FROM information_schema.key_column_usage
             WHERE table_schema = DATABASE() AND table_name IN ('inventory_identities', 'inventory_number_history')
             AND referenced_table_name IS NOT NULL"
        )->fetchAll();
        $found = [];
        foreach ($references as $reference) {
            $reference = array_change_key_case($reference, CASE_LOWER);
            $found[$reference['constraint_name']] =
                [$reference['column_name'], $reference['referenced_table_name'], $reference['referenced_column_name']];
        }
        foreach ([
            'fk_inventory_identity_device' => ['device_id', 'devices', 'id'],
            'fk_inventory_history_identity' => ['identity_id', 'inventory_identities', 'id'],
        ] as $key => $definition) {
            if (($found[$key] ?? null) !== $definition) {
                throw new RuntimeException('Ungültiger Historienbezug: ' . $key);
            }
        }
        echo "Die Tabellen für die Inventarnummernhistorie sind bereits vorhanden.\n";
    }
    $database->beginTransaction();
    try {
        $devices = $database->query('SELECT id, inventory_number FROM devices ORDER BY id FOR UPDATE')->fetchAll();
        $find = $database->prepare(
            'SELECT i.id, h.inventory_number FROM inventory_identities i
             LEFT JOIN inventory_number_history h ON h.active_identity_id = i.id WHERE i.device_id = ?'
        );
        $added = 0;
        foreach ($devices as $device) {
            $find->execute([$device['id']]);
            $identity = $find->fetch();
            if ($identity === false) {
                inventoryHistoryRegister($database, (int) $device['id']);
                $added++;
            } elseif ($identity['inventory_number'] !== $device['inventory_number']) {
                throw new RuntimeException('Gerät und Nummernhistorie sind nicht konsistent: Geräte-ID ' . $device['id']);
            }
        }
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
    echo "Aktuelle Nummern gesichert: " . $added . " neue Zuordnungen. Frühere, nicht gespeicherte Nummern sind nicht rekonstruierbar.\n";
} catch (PDOException|RuntimeException $exception) {
    fwrite(STDERR, "Migration fehlgeschlagen: " . $exception->getMessage() . "\n");
    fwrite(STDERR, "MySQL führt Schemaänderungen unmittelbar aus. Vor einem erneuten Versuch den Datenbankzustand prüfen.\n");
    exit(1);
}
