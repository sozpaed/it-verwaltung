CREATE TABLE app_users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    can_manage_handover BOOLEAN NOT NULL DEFAULT FALSE,
    can_manage_users BOOLEAN NOT NULL DEFAULT FALSE,
    can_manage_inventory_settings BOOLEAN NOT NULL DEFAULT FALSE,
    can_read_inventory BOOLEAN NOT NULL DEFAULT FALSE,
    can_edit_inventory BOOLEAN NOT NULL DEFAULT FALSE,
    can_manage_licenses BOOLEAN NOT NULL DEFAULT FALSE,
    can_view_license_keys BOOLEAN NOT NULL DEFAULT FALSE,
    can_manage_tickets BOOLEAN NOT NULL DEFAULT FALSE,
    can_manage_documentation BOOLEAN NOT NULL DEFAULT FALSE,
    can_read_restricted_documents BOOLEAN NOT NULL DEFAULT FALSE,
    two_factor_profile ENUM('it_team', 'read_only') NOT NULL DEFAULT 'it_team',
    totp_secret TEXT NULL,
    totp_last_counter BIGINT NULL,
    totp_enrollment_required BOOLEAN NOT NULL DEFAULT FALSE,
    auth_version BIGINT UNSIGNED NOT NULL DEFAULT 0,
    active BOOLEAN NOT NULL DEFAULT TRUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE documentation_groups (
    group_key VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    label VARCHAR(60) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO documentation_groups (group_key, label) VALUES ('it', 'IT');

CREATE TABLE documentation_group_members (
    group_key VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (group_key, user_id),
    INDEX ix_documentation_group_members_user (user_id),
    CONSTRAINT fk_documentation_group_members_group
        FOREIGN KEY (group_key) REFERENCES documentation_groups(group_key) ON DELETE CASCADE,
    CONSTRAINT fk_documentation_group_members_user
        FOREIGN KEY (user_id) REFERENCES app_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE documents (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_versions (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_target_groups (
    document_id BIGINT UNSIGNED NOT NULL,
    group_key VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (document_id, group_key),
    INDEX ix_document_target_groups_group (group_key, document_id),
    CONSTRAINT fk_document_target_groups_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
    CONSTRAINT fk_document_target_groups_group FOREIGN KEY (group_key) REFERENCES documentation_groups(group_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_relations (
    document_low_id BIGINT UNSIGNED NOT NULL,
    document_high_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (document_low_id, document_high_id),
    INDEX ix_document_relations_high (document_high_id, document_low_id),
    CONSTRAINT ck_document_relations_order CHECK (document_low_id < document_high_id),
    CONSTRAINT fk_document_relations_low FOREIGN KEY (document_low_id) REFERENCES documents(id),
    CONSTRAINT fk_document_relations_high FOREIGN KEY (document_high_id) REFERENCES documents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE two_factor_profiles (
    profile ENUM('it_team', 'read_only') NOT NULL PRIMARY KEY,
    required BOOLEAN NOT NULL DEFAULT FALSE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO two_factor_profiles (profile, required) VALUES ('it_team', FALSE), ('read_only', FALSE);

CREATE TABLE two_factor_recovery_codes (
    user_id BIGINT UNSIGNED NOT NULL,
    code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (user_id, code_hash),
    CONSTRAINT fk_recovery_codes_user FOREIGN KEY (user_id) REFERENCES app_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE two_factor_reset_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    actor_id BIGINT UNSIGNED NOT NULL,
    target_id BIGINT UNSIGNED NOT NULL,
    reset_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_2fa_reset_actor FOREIGN KEY (actor_id) REFERENCES app_users(id),
    CONSTRAINT fk_2fa_reset_target FOREIGN KEY (target_id) REFERENCES app_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_log_state (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    last_sequence BIGINT UNSIGNED NOT NULL,
    last_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    CONSTRAINT ck_audit_log_state_id CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO audit_log_state (id, last_sequence, last_hash)
VALUES (1, 0, '0000000000000000000000000000000000000000000000000000000000000000');

CREATE TABLE audit_events (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX ix_login_attempts (username, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventory_settings (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind ENUM('area', 'type', 'group', 'category', 'status', 'condition', 'location') NOT NULL,
    name VARCHAR(100) NOT NULL,
    code VARCHAR(12) NULL,
    type_id BIGINT UNSIGNED NULL,
    UNIQUE KEY uq_inventory_settings_name (kind, name),
    UNIQUE KEY uq_inventory_settings_code (kind, code),
    CONSTRAINT fk_inventory_settings_type FOREIGN KEY (type_id) REFERENCES inventory_settings(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO inventory_settings (kind, name, code) VALUES
    ('type', 'Personal Computer', 'PC'), ('type', 'Tablet', 'TB'),
    ('type', 'Beamer', 'BE'), ('type', 'Dokumentenkamera', 'DK'),
    ('type', 'Monitor', 'MO'), ('type', 'Tastatur', 'KB'),
    ('type', 'Maus', 'MA'), ('type', 'Fernseher', 'TV');

INSERT INTO inventory_settings (kind, name, type_id)
SELECT 'category', categories.name, types.id
FROM (
    SELECT 'iPad' AS name, 'TB' AS type_code UNION ALL SELECT 'Laptop', 'PC'
    UNION ALL SELECT 'Rechner', 'PC' UNION ALL SELECT 'iMac', 'PC'
    UNION ALL SELECT 'Dokumentenkamera', 'DK' UNION ALL SELECT 'Beamer', 'BE'
    UNION ALL SELECT 'Fernseher', 'TV' UNION ALL SELECT 'Monitor', 'MO'
    UNION ALL SELECT 'Tastatur', 'KB' UNION ALL SELECT 'Maus', 'MA'
) categories JOIN inventory_settings types ON types.kind = 'type' AND types.code = categories.type_code;

CREATE TABLE inventory_rooms (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    name VARCHAR(100) NOT NULL,
    active BOOLEAN NOT NULL DEFAULT TRUE,
    UNIQUE KEY uq_inventory_rooms_code (code),
    UNIQUE KEY uq_inventory_rooms_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventory_room_aliases (
    room_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    PRIMARY KEY (room_id, name),
    CONSTRAINT fk_inventory_room_alias_room FOREIGN KEY (room_id) REFERENCES inventory_rooms(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE software_products (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    import_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    name VARCHAR(150) NOT NULL,
    publisher VARCHAR(150) NOT NULL DEFAULT '',
    notes TEXT NOT NULL,
    active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_software_product_import_id (import_id),
    UNIQUE KEY uq_software_product_identity (name, publisher)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_software_product_links (
    document_id BIGINT UNSIGNED NOT NULL,
    software_product_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (document_id, software_product_id),
    INDEX ix_document_software_product_links_product (software_product_id, document_id),
    CONSTRAINT fk_document_software_product_links_document FOREIGN KEY (document_id) REFERENCES documents(id),
    CONSTRAINT fk_document_software_product_links_product FOREIGN KEY (software_product_id) REFERENCES software_products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE license_pools (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    import_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    license_model ENUM('device', 'installation', 'user', 'concurrent', 'site') NOT NULL,
    purchased_quantity INT UNSIGNED NULL,
    supplier VARCHAR(150) NOT NULL DEFAULT '',
    purchase_date DATE NULL,
    purchase_price DECIMAL(12,2) NULL,
    contract_reference VARCHAR(100) NOT NULL DEFAULT '',
    notes TEXT NOT NULL,
    status ENUM('active', 'disabled', 'archived') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX ix_license_pools_product (product_id),
    INDEX ix_license_pools_status (status),
    UNIQUE KEY uq_license_pool_import_id (import_id),
    CONSTRAINT fk_license_pools_product FOREIGN KEY (product_id) REFERENCES software_products(id),
    CONSTRAINT ck_license_pools_quantity CHECK (
        (license_model = 'site' AND purchased_quantity IS NULL)
        OR (license_model <> 'site' AND purchased_quantity IS NOT NULL AND purchased_quantity > 0)
    ),
    CONSTRAINT ck_license_pools_price CHECK (purchase_price IS NULL OR purchase_price >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_license_pool_links (
    document_id BIGINT UNSIGNED NOT NULL,
    license_pool_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (document_id, license_pool_id),
    INDEX ix_document_license_pool_links_pool (license_pool_id, document_id),
    CONSTRAINT fk_document_license_pool_links_document FOREIGN KEY (document_id) REFERENCES documents(id),
    CONSTRAINT fk_document_license_pool_links_pool FOREIGN KEY (license_pool_id) REFERENCES license_pools(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE license_periods (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    license_pool_id BIGINT UNSIGNED NOT NULL,
    valid_from DATE NOT NULL,
    expires_on DATE NULL,
    renewal_cycle ENUM('manual', 'monthly', 'annual', 'other') NOT NULL DEFAULT 'manual',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_license_period_start (license_pool_id, valid_from),
    INDEX ix_license_period_expiry (expires_on),
    CONSTRAINT fk_license_period_pool FOREIGN KEY (license_pool_id) REFERENCES license_pools(id),
    CONSTRAINT ck_license_period_dates CHECK (expires_on IS NULL OR expires_on >= valid_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE license_expiry_reminders (
    license_pool_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    lead_days SMALLINT UNSIGNED NOT NULL,
    updated_by BIGINT UNSIGNED NOT NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT fk_license_expiry_reminder_pool FOREIGN KEY (license_pool_id) REFERENCES license_pools(id),
    CONSTRAINT fk_license_expiry_reminder_user FOREIGN KEY (updated_by) REFERENCES app_users(id),
    CONSTRAINT ck_license_expiry_reminder_days CHECK (lead_days <= 9999)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE license_expiry_reminder_recipients (
    license_pool_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (license_pool_id, user_id),
    CONSTRAINT fk_license_expiry_recipient_reminder FOREIGN KEY (license_pool_id) REFERENCES license_expiry_reminders(license_pool_id),
    CONSTRAINT fk_license_expiry_recipient_user FOREIGN KEY (user_id) REFERENCES app_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE license_concurrent_usage (
    license_pool_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    usage_count INT UNSIGNED NOT NULL,
    updated_by BIGINT UNSIGNED NOT NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT fk_license_concurrent_pool FOREIGN KEY (license_pool_id) REFERENCES license_pools(id),
    CONSTRAINT fk_license_concurrent_user FOREIGN KEY (updated_by) REFERENCES app_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE license_keys (
    id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    license_pool_id BIGINT UNSIGNED NOT NULL,
    key_version TINYINT UNSIGNED NOT NULL,
    encrypted_value TEXT NOT NULL,
    status ENUM('active', 'revoked') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at DATETIME NULL,
    INDEX ix_license_keys_pool_status (license_pool_id, status),
    CONSTRAINT fk_license_keys_pool FOREIGN KEY (license_pool_id) REFERENCES license_pools(id),
    CONSTRAINT ck_license_keys_revocation CHECK (
        (status = 'active' AND revoked_at IS NULL)
        OR (status = 'revoked' AND revoked_at IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE devices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    inventory_number VARCHAR(100) NOT NULL UNIQUE,
    designation VARCHAR(150) NOT NULL DEFAULT '',
    product_name VARCHAR(150) NOT NULL DEFAULT '',
    category VARCHAR(100) NOT NULL,
    inventory_area_id BIGINT UNSIGNED NULL,
    inventory_room_id BIGINT UNSIGNED NULL,
    inventory_group_id BIGINT UNSIGNED NULL,
    inventory_category_id BIGINT UNSIGNED NULL,
    inventory_batch CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL,
    inventory_status_id BIGINT UNSIGNED NULL,
    inventory_condition_id BIGINT UNSIGNED NULL,
    inventory_location_id BIGINT UNSIGNED NULL,
    model VARCHAR(150) NOT NULL,
    serial_number VARCHAR(150) NOT NULL DEFAULT '',
    manufacturer VARCHAR(150) NOT NULL DEFAULT '',
    location VARCHAR(150) NOT NULL,
    purchase_date DATE NULL,
    purchase_price DECIMAL(12,2) NULL,
    dealer VARCHAR(150) NOT NULL DEFAULT '',
    warranty_ends_on DATE NULL,
    deletion_marked TINYINT UNSIGNED NOT NULL DEFAULT 0,
    graphics_card VARCHAR(150) NOT NULL DEFAULT '',
    processor VARCHAR(150) NOT NULL DEFAULT '',
    storage_capacity VARCHAR(150) NOT NULL DEFAULT '',
    ram VARCHAR(150) NOT NULL DEFAULT '',
    operating_system VARCHAR(150) NOT NULL DEFAULT '',
    device_condition VARCHAR(100) NOT NULL,
    notes TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_devices_area FOREIGN KEY (inventory_area_id) REFERENCES inventory_settings(id),
    CONSTRAINT fk_devices_room FOREIGN KEY (inventory_room_id) REFERENCES inventory_rooms(id),
    CONSTRAINT fk_devices_group FOREIGN KEY (inventory_group_id) REFERENCES inventory_settings(id),
    CONSTRAINT fk_devices_category FOREIGN KEY (inventory_category_id) REFERENCES inventory_settings(id),
    CONSTRAINT fk_devices_status FOREIGN KEY (inventory_status_id) REFERENCES inventory_settings(id),
    CONSTRAINT fk_devices_condition FOREIGN KEY (inventory_condition_id) REFERENCES inventory_settings(id),
    CONSTRAINT fk_devices_location FOREIGN KEY (inventory_location_id) REFERENCES inventory_settings(id),
    CONSTRAINT ck_devices_inventory_location CHECK (
        inventory_area_id IS NULL OR inventory_room_id IS NULL
    ),
    CONSTRAINT ck_devices_inventory_batch CHECK (
        inventory_batch IS NULL OR inventory_batch REGEXP '^(0[1-9]|[1-9][0-9])$'
    ),
    CONSTRAINT ck_devices_deletion_marked CHECK (deletion_marked IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_device_links (
    document_id BIGINT UNSIGNED NOT NULL,
    device_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (document_id, device_id),
    INDEX ix_document_device_links_device (device_id, document_id),
    CONSTRAINT fk_document_device_links_document FOREIGN KEY (document_id) REFERENCES documents(id),
    CONSTRAINT fk_document_device_links_device FOREIGN KEY (device_id) REFERENCES devices(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE license_device_assignments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    license_pool_id BIGINT UNSIGNED NOT NULL,
    device_id BIGINT UNSIGNED NOT NULL,
    assigned_by BIGINT UNSIGNED NOT NULL,
    assigned_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    removed_by BIGINT UNSIGNED NULL,
    removed_at DATETIME(6) NULL,
    active_device_id BIGINT UNSIGNED GENERATED ALWAYS AS
        (CASE WHEN removed_at IS NULL THEN device_id ELSE NULL END) STORED,
    UNIQUE KEY uq_license_device_active (license_pool_id, active_device_id),
    INDEX ix_license_device_device (device_id, removed_at),
    CONSTRAINT fk_license_device_pool FOREIGN KEY (license_pool_id) REFERENCES license_pools(id),
    CONSTRAINT fk_license_device_device FOREIGN KEY (device_id) REFERENCES devices(id),
    CONSTRAINT fk_license_device_assigned_by FOREIGN KEY (assigned_by) REFERENCES app_users(id),
    CONSTRAINT fk_license_device_removed_by FOREIGN KEY (removed_by) REFERENCES app_users(id),
    CONSTRAINT ck_license_device_removal CHECK (
        (removed_at IS NULL AND removed_by IS NULL)
        OR (removed_at IS NOT NULL AND removed_by IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE license_user_assignments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    license_pool_id BIGINT UNSIGNED NOT NULL,
    user_name VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_as_ci NOT NULL,
    assigned_by BIGINT UNSIGNED NOT NULL,
    assigned_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    removed_by BIGINT UNSIGNED NULL,
    removed_at DATETIME(6) NULL,
    active_user_name VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_as_ci
        GENERATED ALWAYS AS (CASE WHEN removed_at IS NULL THEN user_name ELSE NULL END) STORED,
    UNIQUE KEY uq_license_user_active (license_pool_id, active_user_name),
    CONSTRAINT fk_license_user_pool FOREIGN KEY (license_pool_id) REFERENCES license_pools(id),
    CONSTRAINT fk_license_user_assigned_by FOREIGN KEY (assigned_by) REFERENCES app_users(id),
    CONSTRAINT fk_license_user_removed_by FOREIGN KEY (removed_by) REFERENCES app_users(id),
    CONSTRAINT ck_license_user_removal CHECK (
        (removed_at IS NULL AND removed_by IS NULL)
        OR (removed_at IS NOT NULL AND removed_by IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventory_identities (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    device_id BIGINT UNSIGNED NULL,
    deleted_at DATETIME(6) NULL,
    UNIQUE KEY uq_inventory_identity_device (device_id),
    CONSTRAINT fk_inventory_identity_device FOREIGN KEY (device_id) REFERENCES devices(id),
    CONSTRAINT ck_inventory_identity_state CHECK (
        (device_id IS NOT NULL AND deleted_at IS NULL)
        OR (device_id IS NULL AND deleted_at IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventory_number_history (
    inventory_number VARCHAR(100) NOT NULL PRIMARY KEY,
    identity_id BIGINT UNSIGNED NOT NULL,
    assigned_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    retired_at DATETIME(6) NULL,
    active_identity_id BIGINT UNSIGNED GENERATED ALWAYS AS
        (CASE WHEN retired_at IS NULL THEN identity_id ELSE NULL END) STORED,
    UNIQUE KEY uq_inventory_history_active (active_identity_id),
    INDEX ix_inventory_history_identity (identity_id),
    CONSTRAINT fk_inventory_history_identity FOREIGN KEY (identity_id) REFERENCES inventory_identities(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventory_numbering_lock (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    CONSTRAINT ck_inventory_numbering_lock_id CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO inventory_numbering_lock (id) VALUES (1);

CREATE TABLE inventory_position_state (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    position_width TINYINT UNSIGNED NOT NULL,
    CONSTRAINT ck_inventory_position_state CHECK (id = 1 AND position_width BETWEEN 3 AND 93)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO inventory_position_state (id, position_width) VALUES (1, 3);

CREATE TABLE inventory_position_expansions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    previous_width TINYINT UNSIGNED NOT NULL,
    new_width TINYINT UNSIGNED NOT NULL,
    expanded_at DATETIME(6) NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    CONSTRAINT ck_inventory_position_expansion_width CHECK (
        previous_width BETWEEN 3 AND 92 AND new_width = previous_width + 1
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventory_position_expansion_items (
    expansion_id BIGINT UNSIGNED NOT NULL,
    identity_id BIGINT UNSIGNED NOT NULL,
    previous_number VARCHAR(100) NOT NULL,
    new_number VARCHAR(100) NOT NULL,
    relabeled_at DATETIME(6) NULL,
    PRIMARY KEY (expansion_id, identity_id),
    CONSTRAINT fk_position_item_expansion FOREIGN KEY (expansion_id) REFERENCES inventory_position_expansions(id),
    CONSTRAINT fk_position_item_identity FOREIGN KEY (identity_id) REFERENCES inventory_identities(id),
    CONSTRAINT fk_position_item_previous FOREIGN KEY (previous_number) REFERENCES inventory_number_history(inventory_number),
    CONSTRAINT fk_position_item_new FOREIGN KEY (new_number) REFERENCES inventory_number_history(inventory_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE handovers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    device_id BIGINT UNSIGNED NOT NULL,
    recipient_id VARCHAR(100) NOT NULL,
    recipient_class VARCHAR(50) NOT NULL,
    kind ENUM('loan', 'permanent') NOT NULL,
    handed_over_on DATE NOT NULL,
    due_on DATE NULL,
    returned_on DATE NULL,
    return_condition VARCHAR(100) NULL,
    active_device_id BIGINT UNSIGNED GENERATED ALWAYS AS
        (CASE WHEN returned_on IS NULL THEN device_id ELSE NULL END) STORED,
    UNIQUE KEY uq_active_handover (active_device_id),
    INDEX ix_handovers_device (device_id, handed_over_on),
    CONSTRAINT fk_handovers_device FOREIGN KEY (device_id) REFERENCES devices(id),
    CONSTRAINT ck_handover_dates CHECK (
        (due_on IS NULL OR (kind = 'loan' AND due_on >= handed_over_on))
        AND (returned_on IS NULL OR returned_on >= handed_over_on)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE tickets (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_ticket_links (
    document_id BIGINT UNSIGNED NOT NULL,
    ticket_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (document_id, ticket_id),
    INDEX ix_document_ticket_links_ticket (ticket_id, document_id),
    CONSTRAINT fk_document_ticket_links_document FOREIGN KEY (document_id) REFERENCES documents(id),
    CONSTRAINT fk_document_ticket_links_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ticket_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ticket_id BIGINT UNSIGNED NOT NULL,
    author_id BIGINT UNSIGNED NULL,
    body TEXT NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    INDEX ix_ticket_messages_ticket (ticket_id, id),
    CONSTRAINT fk_ticket_messages_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_ticket_messages_author FOREIGN KEY (author_id) REFERENCES app_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ticket_categories (
    category_key VARCHAR(30) NOT NULL PRIMARY KEY,
    label VARCHAR(60) NOT NULL,
    active BOOLEAN NOT NULL DEFAULT TRUE,
    INDEX ix_ticket_categories_active_label (active, label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO ticket_categories (category_key, label) VALUES
    ('device', 'Gerät/Zubehör'),
    ('software', 'Software'),
    ('network', 'Netzwerk'),
    ('access', 'Zugang');
