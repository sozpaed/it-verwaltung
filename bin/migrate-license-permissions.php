<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';

if (($argv[1] ?? '') !== '--wartungsmodus-bestaetigt' || count($argv) !== 2) {
    fwrite(STDERR, "Vorher Datenbank sichern und Anwendung sowie alle weiteren Schreiber stoppen.\n");
    fwrite(STDERR, "Aufruf: php bin\\migrate-license-permissions.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $database = database();
    $table = $database->query(
        "SELECT engine FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'app_users'"
    )->fetchColumn();
    if ($table !== 'InnoDB') {
        throw new RuntimeException('Die Benutzerkontentabelle fehlt oder verwendet nicht InnoDB.');
    }

    $query = $database->query(
        "SELECT column_name, data_type, column_type, is_nullable, column_default
         FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'app_users'
           AND column_name IN ('can_manage_licenses', 'can_view_license_keys')"
    );
    $columns = $query->fetchAll(PDO::FETCH_UNIQUE);
    if (count($columns) === 2) {
        foreach (['can_manage_licenses', 'can_view_license_keys'] as $name) {
            $column = $columns[$name];
            if ($column['data_type'] !== 'tinyint' || $column['column_type'] !== 'tinyint(1)'
                || $column['is_nullable'] !== 'NO' || (string) $column['column_default'] !== '0') {
                throw new RuntimeException('Eine vorhandene Lizenzberechtigungsspalte hat ein unerwartetes Schema.');
            }
        }
        echo "Die Lizenzberechtigungen sind bereits eingerichtet.\n";
        exit;
    }
    if (count($columns) !== 0) {
        throw new RuntimeException('Das Schema für Lizenzberechtigungen ist teilweise vorhanden; bitte manuell prüfen.');
    }

    $database->exec(
        'ALTER TABLE app_users
         ADD COLUMN can_manage_licenses BOOLEAN NOT NULL DEFAULT FALSE,
         ADD COLUMN can_view_license_keys BOOLEAN NOT NULL DEFAULT FALSE'
    );
    echo "Lizenzverwaltungs- und Lizenzschlüssel-Anzeigerechte ergänzt. Bestehende Konten erhalten keine neuen Rechte.\n";
} catch (PDOException|RuntimeException $exception) {
    fwrite(STDERR, "Migration der Lizenzberechtigungen fehlgeschlagen: " . $exception->getMessage()
        . "\nMySQL-DDL ist nicht transaktional; gegebenenfalls das Teilschema prüfen.\n");
    exit(1);
}
