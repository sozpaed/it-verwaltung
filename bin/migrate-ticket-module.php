<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';

if (($argv[1] ?? '') !== '--wartungsmodus-bestaetigt' || count($argv) !== 2) {
    fwrite(STDERR, "Vorher Datenbank sichern und Anwendung sowie alle weiteren Schreiber stoppen.\n");
    fwrite(STDERR, "Aufruf: php bin\\migrate-ticket-module.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $database = database();
    $engines = $database->query(
        "SELECT table_name, engine FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name IN ('app_users', 'devices')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    if (($engines['app_users'] ?? null) !== 'InnoDB' || ($engines['devices'] ?? null) !== 'InnoDB') {
        throw new RuntimeException('Die Tabellen app_users und devices müssen InnoDB verwenden.');
    }

    $permission = $database->query(
        "SELECT data_type, column_type, is_nullable, column_default
         FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'app_users'
           AND column_name = 'can_manage_tickets'"
    )->fetch();
    if ($permission !== false
        && ($permission['data_type'] !== 'tinyint' || $permission['column_type'] !== 'tinyint(1)'
            || $permission['is_nullable'] !== 'NO' || (string) $permission['column_default'] !== '0')) {
        throw new RuntimeException('Die vorhandene Ticketberechtigungsspalte hat ein unerwartetes Schema.');
    }

    $ticketTables = $database->query(
        "SELECT table_name FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name IN ('tickets', 'ticket_messages', 'ticket_categories')"
    )->fetchAll(PDO::FETCH_COLUMN);
    $baseTables = array_values(array_intersect($ticketTables, ['tickets', 'ticket_messages']));
    if (count($baseTables) === 1 || ($baseTables === [] && in_array('ticket_categories', $ticketTables, true))) {
        throw new RuntimeException('Das Ticketschema ist teilweise vorhanden; bitte vor einer Migration manuell prüfen.');
    }
    if ($permission !== false && count($baseTables) === 2 && in_array('ticket_categories', $ticketTables, true)) {
        echo "Ticketberechtigung und Ticketmodul sind bereits eingerichtet.\n";
        exit;
    }

    if ($permission === false) {
        $database->exec(
            'ALTER TABLE app_users ADD COLUMN can_manage_tickets BOOLEAN NOT NULL DEFAULT FALSE'
        );
    }
    if ($baseTables === []) {
        $database->exec(
            "CREATE TABLE tickets (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                device_id BIGINT UNSIGNED NOT NULL,
                created_by BIGINT UNSIGNED NULL,
                assigned_to BIGINT UNSIGNED NULL,
                inventory_number_snapshot VARCHAR(100) NOT NULL,
                subject VARCHAR(150) NOT NULL,
                category VARCHAR(30) NOT NULL,
                description TEXT NOT NULL,
                priority ENUM('normal', 'urgent') NOT NULL DEFAULT 'normal',
                status ENUM('new', 'in_progress', 'waiting', 'resolved', 'deactivated', 'archived') NOT NULL DEFAULT 'new',
                created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
                INDEX ix_tickets_status_updated (status, updated_at),
                INDEX ix_tickets_device (device_id, status),
                INDEX ix_tickets_assignee (assigned_to, status),
                CONSTRAINT fk_tickets_device FOREIGN KEY (device_id) REFERENCES devices(id),
                CONSTRAINT fk_tickets_creator FOREIGN KEY (created_by) REFERENCES app_users(id) ON DELETE SET NULL,
                CONSTRAINT fk_tickets_assignee FOREIGN KEY (assigned_to) REFERENCES app_users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $database->exec(
            "CREATE TABLE ticket_messages (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                ticket_id BIGINT UNSIGNED NOT NULL,
                author_id BIGINT UNSIGNED NULL,
                body TEXT NOT NULL,
                created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                INDEX ix_ticket_messages_ticket (ticket_id, id),
                CONSTRAINT fk_ticket_messages_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
                CONSTRAINT fk_ticket_messages_author FOREIGN KEY (author_id) REFERENCES app_users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
    if (!in_array('ticket_categories', $ticketTables, true)) {
        $database->exec(
            "CREATE TABLE ticket_categories (
                category_key VARCHAR(30) NOT NULL PRIMARY KEY,
                label VARCHAR(60) NOT NULL,
                active BOOLEAN NOT NULL DEFAULT TRUE,
                INDEX ix_ticket_categories_active_label (active, label)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $database->exec(
            "INSERT INTO ticket_categories (category_key, label) VALUES
                ('device', 'Gerät/Zubehör'),
                ('software', 'Software'),
                ('network', 'Netzwerk'),
                ('access', 'Zugang')"
        );
    }
    echo "Ticketberechtigung und interne Tickets ergänzt. Bestehende Konten erhalten kein Ticketrecht.\n";
} catch (PDOException|RuntimeException $exception) {
    fwrite(STDERR, "Ticketmigration fehlgeschlagen: " . $exception->getMessage()
        . "\nMySQL-DDL ist nicht transaktional; gegebenenfalls das Teilschema prüfen.\n");
    exit(1);
}
