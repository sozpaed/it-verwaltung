<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';

if (($argv[1] ?? '') !== '--wartungsmodus-bestaetigt' || count($argv) !== 2) {
    fwrite(STDERR, "Vorher Datenbank sichern und Anwendung sowie alle weiteren Schreiber stoppen.\n");
    fwrite(STDERR, "Aufruf: php bin\\migrate-documentation-access.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $database = database();
    $engine = $database->query(
        "SELECT engine FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'app_users'"
    )->fetchColumn();
    if ($engine !== 'InnoDB') {
        throw new RuntimeException('Die Tabelle app_users muss InnoDB verwenden.');
    }

    $columns = $database->query(
        "SELECT column_name FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'app_users'
           AND column_name IN ('can_manage_documentation', 'can_read_restricted_documents')"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (count($columns) === 1) {
        throw new RuntimeException('Das Berechtigungsschema ist teilweise vorhanden; bitte manuell prüfen.');
    }
    if (count($columns) === 2) {
        $definitions = $database->query(
            "SELECT column_name, data_type, column_type, is_nullable, column_default
             FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'app_users'
               AND column_name IN ('can_manage_documentation', 'can_read_restricted_documents')"
        )->fetchAll(PDO::FETCH_UNIQUE);
        foreach (['can_manage_documentation', 'can_read_restricted_documents'] as $column) {
            $definition = $definitions[$column] ?? null;
            if (!is_array($definition) || $definition['data_type'] !== 'tinyint'
                || $definition['column_type'] !== 'tinyint(1)' || $definition['is_nullable'] !== 'NO'
                || (string) $definition['column_default'] !== '0') {
                throw new RuntimeException('Eine vorhandene Dokumentationsberechtigungsspalte hat ein unerwartetes Schema.');
            }
        }
    }

    $tables = $database->query(
        "SELECT table_name FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name IN ('documentation_groups', 'documentation_group_members')"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (count($tables) === 1) {
        throw new RuntimeException('Das Gruppenschema ist teilweise vorhanden; bitte manuell prüfen.');
    }
    if (count($tables) === 2) {
        $group = $database->prepare('SELECT label FROM documentation_groups WHERE group_key = ?');
        $group->execute(['it']);
        if ($group->fetchColumn() !== 'IT') {
            throw new RuntimeException('Die feste IT-Zielgruppe fehlt oder hat ein unerwartetes Schema.');
        }
        $engines = $database->query(
            "SELECT table_name, engine FROM information_schema.tables
             WHERE table_schema = DATABASE()
               AND table_name IN ('documentation_groups', 'documentation_group_members')"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        if (($engines['documentation_groups'] ?? null) !== 'InnoDB'
            || ($engines['documentation_group_members'] ?? null) !== 'InnoDB') {
            throw new RuntimeException('Dokumentationszielgruppen müssen InnoDB verwenden.');
        }
    }

    if (count($columns) === 0) {
        $database->exec(
            'ALTER TABLE app_users
             ADD COLUMN can_manage_documentation BOOLEAN NOT NULL DEFAULT FALSE,
             ADD COLUMN can_read_restricted_documents BOOLEAN NOT NULL DEFAULT FALSE'
        );
    }
    if (count($tables) === 0) {
        $database->exec(
            "CREATE TABLE documentation_groups (
                group_key VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
                label VARCHAR(60) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $database->exec("INSERT INTO documentation_groups (group_key, label) VALUES ('it', 'IT')");
        $database->exec(
            "CREATE TABLE documentation_group_members (
                group_key VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (group_key, user_id),
                INDEX ix_documentation_group_members_user (user_id),
                CONSTRAINT fk_documentation_group_members_group
                    FOREIGN KEY (group_key) REFERENCES documentation_groups(group_key) ON DELETE CASCADE,
                CONSTRAINT fk_documentation_group_members_user
                    FOREIGN KEY (user_id) REFERENCES app_users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
    echo "Dokumentationsrechte und die feste IT-Zielgruppe ergänzt. Bestehende Konten erhalten keine neuen Rechte oder Gruppenmitgliedschaften.\n";
} catch (PDOException|RuntimeException $exception) {
    fwrite(STDERR, "Migration fehlgeschlagen: " . $exception->getMessage()
        . "\nMySQL-DDL ist nicht transaktional; gegebenenfalls das Teilschema prüfen.\n");
    exit(1);
}
