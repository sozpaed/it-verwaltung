<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';
require_once dirname(__DIR__) . '/src/users.php';

if (($argv[1] ?? '') !== '--wartungsmodus-bestaetigt' || count($argv) !== 2) {
    fwrite(STDERR, "Vorher Datenbank sichern und Anwendung sowie alle weiteren Schreiber stoppen.\n");
    fwrite(STDERR, "Aufruf: php bin\\migrate-documentation-module.php --wartungsmodus-bestaetigt\n");
    exit(1);
}

try {
    $database = database();
    if (!documentationAccessAvailable($database)) {
        throw new RuntimeException('Zuerst die Migration für Dokumentationsrechte und Zielgruppen ausführen.');
    }

    $tables = $database->query(
        "SELECT table_name FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name IN ('documents', 'document_versions', 'document_target_groups')"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (count($tables) !== 0 && count($tables) !== 3) {
        throw new RuntimeException('Das Dokumentationsschema ist teilweise vorhanden; bitte manuell prüfen.');
    }
    if (count($tables) === 3) {
        $engines = $database->query(
            "SELECT table_name, engine FROM information_schema.tables
             WHERE table_schema = DATABASE()
               AND table_name IN ('documents', 'document_versions', 'document_target_groups')"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (['documents', 'document_versions', 'document_target_groups'] as $table) {
            if (($engines[$table] ?? null) !== 'InnoDB') {
                throw new RuntimeException('Die Dokumentationstabellen müssen InnoDB verwenden.');
            }
        }
        echo "Das Dokumentationsmodul ist bereits eingerichtet.\n";
        exit;
    }

    $database->exec(
        "CREATE TABLE documents (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            document_type ENUM('work_instruction', 'service_overview', 'infrastructure_overview') NOT NULL,
            title VARCHAR(180) NOT NULL,
            is_restricted BOOLEAN NOT NULL DEFAULT FALSE,
            responsible_id BIGINT UNSIGNED NOT NULL,
            next_review_on DATE NOT NULL,
            created_by BIGINT UNSIGNED NULL,
            current_version INT UNSIGNED NOT NULL DEFAULT 1,
            archived_at DATETIME(6) NULL,
            created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
            INDEX ix_documents_review (archived_at, next_review_on),
            INDEX ix_documents_type (document_type, archived_at),
            CONSTRAINT fk_documents_responsible FOREIGN KEY (responsible_id) REFERENCES app_users(id),
            CONSTRAINT fk_documents_creator FOREIGN KEY (created_by) REFERENCES app_users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $database->exec(
        "CREATE TABLE document_versions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            document_id BIGINT UNSIGNED NOT NULL,
            version_number INT UNSIGNED NOT NULL,
            title VARCHAR(180) NOT NULL,
            document_type ENUM('work_instruction', 'service_overview', 'infrastructure_overview') NOT NULL,
            is_restricted BOOLEAN NOT NULL,
            responsible_id BIGINT UNSIGNED NULL,
            next_review_on DATE NOT NULL,
            markdown_content MEDIUMTEXT NOT NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            UNIQUE KEY uq_document_versions_number (document_id, version_number),
            INDEX ix_document_versions_created (document_id, created_at),
            CONSTRAINT fk_document_versions_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
            CONSTRAINT fk_document_versions_responsible FOREIGN KEY (responsible_id) REFERENCES app_users(id) ON DELETE SET NULL,
            CONSTRAINT fk_document_versions_creator FOREIGN KEY (created_by) REFERENCES app_users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $database->exec(
        "CREATE TABLE document_target_groups (
            document_id BIGINT UNSIGNED NOT NULL,
            group_key VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            PRIMARY KEY (document_id, group_key),
            INDEX ix_document_target_groups_group (group_key, document_id),
            CONSTRAINT fk_document_target_groups_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
            CONSTRAINT fk_document_target_groups_group FOREIGN KEY (group_key) REFERENCES documentation_groups(group_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    echo "Dokumente, Markdown-Versionen und IT-Zielgruppenverknüpfungen ergänzt.\n";
} catch (PDOException|RuntimeException $exception) {
    fwrite(STDERR, "Migration fehlgeschlagen: " . $exception->getMessage()
        . "\nMySQL-DDL ist nicht transaktional; gegebenenfalls das Teilschema prüfen.\n");
    exit(1);
}
