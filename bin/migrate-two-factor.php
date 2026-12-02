<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';

try {
    $database = database();
    $columns = $database->query(
        "SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE()
         AND table_name = 'app_users'
         AND column_name IN ('two_factor_profile', 'totp_secret', 'totp_last_counter', 'totp_enrollment_required', 'auth_version')"
    )->fetchAll(PDO::FETCH_COLUMN);
    $tables = $database->query(
        "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()
         AND table_name IN ('two_factor_profiles', 'two_factor_recovery_codes', 'two_factor_reset_log')"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (count($columns) === 5 && count($tables) === 3) {
        $checkColumn = $database->prepare(
            'SELECT column_type AS column_type, is_nullable AS is_nullable, column_default AS column_default,
                    collation_name AS collation_name FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
        );
        foreach ([
            ['app_users', 'two_factor_profile', "enum('it_team','read_only')", 'NO', 'it_team', null],
            ['app_users', 'totp_secret', 'text', 'YES', null, null],
            ['app_users', 'totp_last_counter', 'bigint', 'YES', null, null],
            ['app_users', 'totp_enrollment_required', 'tinyint(1)', 'NO', '0', null],
            ['app_users', 'auth_version', 'bigint unsigned', 'NO', '0', null],
            ['two_factor_profiles', 'profile', "enum('it_team','read_only')", 'NO', null, null],
            ['two_factor_profiles', 'required', 'tinyint(1)', 'NO', '0', null],
            ['two_factor_recovery_codes', 'user_id', 'bigint unsigned', 'NO', null, null],
            ['two_factor_recovery_codes', 'code_hash', 'char(64)', 'NO', null, 'ascii_bin'],
            ['two_factor_reset_log', 'id', 'bigint unsigned', 'NO', null, null],
            ['two_factor_reset_log', 'actor_id', 'bigint unsigned', 'NO', null, null],
            ['two_factor_reset_log', 'target_id', 'bigint unsigned', 'NO', null, null],
            ['two_factor_reset_log', 'reset_at', 'datetime', 'NO', 'CURRENT_TIMESTAMP', null],
        ] as [$table, $name, $type, $nullable, $default, $collation]) {
            $checkColumn->execute([$table, $name]);
            $column = $checkColumn->fetch();
            if ($column === false || $column['column_type'] !== $type || $column['is_nullable'] !== $nullable
                || ($default !== null && strcasecmp((string) $column['column_default'], $default) !== 0)
                || ($collation !== null && $column['collation_name'] !== $collation)) {
                throw new RuntimeException('Unerwartete 2FA-Spaltendefinition: ' . $table . '.' . $name);
            }
        }
        $checkEngine = $database->prepare(
            'SELECT engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? AND table_type = ?'
        );
        foreach (['app_users', 'two_factor_profiles', 'two_factor_recovery_codes', 'two_factor_reset_log'] as $table) {
            $checkEngine->execute([$table, 'BASE TABLE']);
            if ($checkEngine->fetchColumn() !== 'InnoDB') {
                throw new RuntimeException('Eine 2FA-Tabelle verwendet nicht InnoDB: ' . $table);
            }
        }
        $checkKey = $database->prepare(
            "SELECT column_name FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = ? AND index_name = 'PRIMARY' ORDER BY seq_in_index"
        );
        foreach ([
            'two_factor_profiles' => ['profile'],
            'two_factor_recovery_codes' => ['user_id', 'code_hash'],
            'two_factor_reset_log' => ['id'],
        ] as $table => $expected) {
            $checkKey->execute([$table]);
            if ($checkKey->fetchAll(PDO::FETCH_COLUMN) !== $expected) {
                throw new RuntimeException('Unerwarteter 2FA-Primärschlüssel: ' . $table);
            }
        }
        $checkForeign = $database->prepare(
            "SELECT COUNT(*) FROM information_schema.key_column_usage
             WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?
             AND referenced_table_name = 'app_users' AND referenced_column_name = 'id'"
        );
        foreach ([['two_factor_recovery_codes', 'user_id'], ['two_factor_reset_log', 'actor_id'], ['two_factor_reset_log', 'target_id']] as [$table, $name]) {
            $checkForeign->execute([$table, $name]);
            if ((int) $checkForeign->fetchColumn() !== 1) {
                throw new RuntimeException('Fehlender 2FA-Fremdschlüssel: ' . $table . '.' . $name);
            }
        }
        $profiles = $database->query('SELECT profile, required FROM two_factor_profiles ORDER BY profile')->fetchAll();
        $database->query('SELECT user_id, code_hash FROM two_factor_recovery_codes LIMIT 0');
        $database->query('SELECT id, actor_id, target_id, reset_at FROM two_factor_reset_log LIMIT 0');
        if (array_column($profiles, 'profile') !== ['it_team', 'read_only']) {
            throw new RuntimeException('Die vorhandenen 2FA-Profile sind unvollständig oder unerwartet.');
        }
        echo "Die 2FA-Strukturen sind bereits vorhanden.\n";
        exit;
    }
    if ($columns !== [] || $tables !== []) {
        throw new RuntimeException('Unvollständige 2FA-Strukturen gefunden. Datenbankzustand und Sicherung vor erneutem Versuch prüfen.');
    }
    $database->exec(
        "ALTER TABLE app_users
         ADD COLUMN two_factor_profile ENUM('it_team', 'read_only') NOT NULL DEFAULT 'it_team',
         ADD COLUMN totp_secret TEXT NULL,
         ADD COLUMN totp_last_counter BIGINT NULL,
         ADD COLUMN totp_enrollment_required BOOLEAN NOT NULL DEFAULT FALSE,
         ADD COLUMN auth_version BIGINT UNSIGNED NOT NULL DEFAULT 0"
    );
    $database->exec(
        "CREATE TABLE two_factor_profiles (
            profile ENUM('it_team', 'read_only') NOT NULL PRIMARY KEY,
            required BOOLEAN NOT NULL DEFAULT FALSE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $database->exec("INSERT INTO two_factor_profiles (profile, required) VALUES ('it_team', FALSE), ('read_only', FALSE)");
    $database->exec(
        "CREATE TABLE two_factor_recovery_codes (
            user_id BIGINT UNSIGNED NOT NULL,
            code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            PRIMARY KEY (user_id, code_hash),
            CONSTRAINT fk_recovery_codes_user FOREIGN KEY (user_id) REFERENCES app_users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $database->exec(
        "CREATE TABLE two_factor_reset_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            actor_id BIGINT UNSIGNED NOT NULL,
            target_id BIGINT UNSIGNED NOT NULL,
            reset_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_2fa_reset_actor FOREIGN KEY (actor_id) REFERENCES app_users(id),
            CONSTRAINT fk_2fa_reset_target FOREIGN KEY (target_id) REFERENCES app_users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    echo "2FA-Strukturen ergänzt. Bestehende Konten haben das Profil IT-Team; ihre Rechte bleiben unverändert.\n";
} catch (PDOException|RuntimeException $exception) {
    fwrite(STDERR, "Migration fehlgeschlagen: " . $exception->getMessage() . "\n");
    fwrite(STDERR, "MySQL führt Schemaänderungen unmittelbar aus. Bei einem Fehler den Datenbankzustand prüfen.\n");
    exit(1);
}
