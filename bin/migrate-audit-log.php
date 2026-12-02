<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';

try {
    $database = database();
    $tables = $database->query(
        "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()
         AND table_name IN ('audit_log_state', 'audit_events')"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (count($tables) === 2) {
        $columns = $database->query(
            "SELECT table_name, column_name, column_type, is_nullable, collation_name
             FROM information_schema.columns WHERE table_schema = DATABASE()
             AND ((table_name = 'audit_log_state' AND column_name IN ('id', 'last_sequence', 'last_hash'))
               OR (table_name = 'audit_events' AND column_name IN
                    ('sequence', 'occurred_at', 'actor_id', 'target_id', 'event_type', 'entity_type',
                     'entity_id', 'details', 'previous_hash', 'event_hash')))"
        )->fetchAll();
        $expected = [
            'audit_log_state:id' => ['tinyint unsigned', 'NO', null],
            'audit_log_state:last_sequence' => ['bigint unsigned', 'NO', null],
            'audit_log_state:last_hash' => ['char(64)', 'NO', 'ascii_bin'],
            'audit_events:sequence' => ['bigint unsigned', 'NO', null],
            'audit_events:occurred_at' => ['datetime(6)', 'NO', null],
            'audit_events:actor_id' => ['bigint unsigned', 'YES', null],
            'audit_events:target_id' => ['bigint unsigned', 'YES', null],
            'audit_events:event_type' => ['varchar(50)', 'NO', 'ascii_bin'],
            'audit_events:entity_type' => ['varchar(30)', 'YES', 'ascii_bin'],
            'audit_events:entity_id' => ['varchar(100)', 'YES', null],
            'audit_events:details' => ['longtext', 'NO', null],
            'audit_events:previous_hash' => ['char(64)', 'NO', 'ascii_bin'],
            'audit_events:event_hash' => ['char(64)', 'NO', 'ascii_bin'],
        ];
        if (count($columns) !== count($expected)) {
            throw new RuntimeException('Die vorhandenen Protokolltabellen sind unvollständig.');
        }
        foreach ($columns as $column) {
            $column = array_change_key_case($column, CASE_LOWER);
            $key = $column['table_name'] . ':' . $column['column_name'];
            if (!isset($expected[$key]) || $column['column_type'] !== $expected[$key][0]
                || $column['is_nullable'] !== $expected[$key][1]
                || ($expected[$key][2] !== null && $column['collation_name'] !== $expected[$key][2])) {
                throw new RuntimeException('Unerwartete Protokollspalte: ' . $key);
            }
        }
        foreach (['audit_log_state', 'audit_events'] as $table) {
            $check = $database->prepare(
                'SELECT engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
            );
            $check->execute([$table]);
            if ($check->fetchColumn() !== 'InnoDB') {
                throw new RuntimeException('Die Tabelle ' . $table . ' verwendet nicht InnoDB.');
            }
        }
        $state = $database->query('SELECT id, last_sequence, last_hash FROM audit_log_state')->fetchAll();
        if (count($state) !== 1 || (int) $state[0]['id'] !== 1
            || !preg_match('/\A[a-f0-9]{64}\z/', $state[0]['last_hash'])) {
            throw new RuntimeException('Der Protokollkopf fehlt oder ist ungültig.');
        }
        $database->query(
            'SELECT sequence, occurred_at, actor_id, target_id, event_type, entity_type, entity_id,
                    details, previous_hash, event_hash FROM audit_events LIMIT 0'
        );
        echo "Die Protokolltabellen sind bereits vorhanden.\n";
        exit;
    }
    if ($tables !== []) {
        throw new RuntimeException('Unvollständige Protokolltabellen gefunden. Datenbankzustand und Sicherung vor erneutem Versuch prüfen.');
    }
    $database->exec(
        "CREATE TABLE audit_log_state (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            last_sequence BIGINT UNSIGNED NOT NULL,
            last_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            CONSTRAINT ck_audit_log_state_id CHECK (id = 1)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $database->exec(
        "INSERT INTO audit_log_state (id, last_sequence, last_hash)
         VALUES (1, 0, '0000000000000000000000000000000000000000000000000000000000000000')"
    );
    $database->exec(
        "CREATE TABLE audit_events (
            sequence BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            occurred_at DATETIME(6) NOT NULL,
            actor_id BIGINT UNSIGNED NULL,
            target_id BIGINT UNSIGNED NULL,
            event_type VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            entity_type VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NULL,
            entity_id VARCHAR(100) NULL,
            details LONGTEXT NOT NULL,
            previous_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            event_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            INDEX ix_audit_events_occurred_at (occurred_at),
            CONSTRAINT ck_audit_events_details_json CHECK (JSON_VALID(details))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    echo "Sicherheits- und Änderungsprotokoll ergänzt. Die Ereigniskette beginnt leer.\n";
} catch (PDOException|RuntimeException $exception) {
    fwrite(STDERR, "Migration fehlgeschlagen: " . $exception->getMessage() . "\n");
    fwrite(STDERR, "MySQL führt Schemaänderungen unmittelbar aus. Bei einem Fehler den Datenbankzustand prüfen.\n");
    exit(1);
}
