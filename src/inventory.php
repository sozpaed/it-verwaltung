<?php

declare(strict_types=1);

require_once __DIR__ . '/inventory-settings.php';
require_once __DIR__ . '/inventory-history.php';
require_once __DIR__ . '/inventory-rooms.php';

function field(array $input, string $key, int $max, bool $required = true): string
{
    $value = array_key_exists($key, $input) ? $input[$key] : ($required ? null : '');
    if (!is_string($value) || preg_match('//u', $value) !== 1) {
        throw new InvalidArgumentException('Ungültiger Wert für ' . $key . '.');
    }
    $value = trim($value);
    if (($required && $value === '') || preg_match_all('/./us', $value) > $max) {
        throw new InvalidArgumentException('Bitte das Feld ' . $key . ' prüfen.');
    }
    return $value;
}

function dateField(array $input, string $key, bool $required = true): ?string
{
    $value = field($input, $key, 10, $required);
    if ($value === '') {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if ($date === false || $date->format('Y-m-d') !== $value) {
        throw new InvalidArgumentException('Ungültiges Datum: ' . $key . '.');
    }
    return $value;
}

function inventoryFilterValues(array $input): array
{
    $areaRoom = field($input, 'bereich_raum', 30, false);
    if ($areaRoom !== '' && !preg_match('/\A(?:area|room):[1-9][0-9]*\z/', $areaRoom)) {
        throw new InvalidArgumentException('Ungültiger Bereich oder Raum.');
    }
    if ($areaRoom !== '') {
        [, $id] = explode(':', $areaRoom, 2);
        settingId($id, true);
    }
    $batch = field($input, 'charge', 2, false);
    if ($batch !== '' && !preg_match('/\A(?:0[1-9]|[1-9][0-9])\z/', $batch)) {
        throw new InvalidArgumentException('Ungültige Charge.');
    }
    $deletionMark = field($input, 'loeschvormerkung', 4, false);
    if (!in_array($deletionMark, ['', 'ja', 'nein'], true)) {
        throw new InvalidArgumentException('Ungültiger Filter für die Löschvormerkung.');
    }
    return [
        'area_room' => $areaRoom,
        'type_id' => settingId($input['geraeteart'] ?? null),
        'batch' => $batch,
        'location' => field($input, 'standort', 150, false),
        'status_id' => settingId($input['status'] ?? null),
        'deletion_mark' => $deletionMark,
    ];
}

function inventoryDeletionMarkingAvailable(PDO $database): bool
{
    $count = (int) $database->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'devices' AND column_name = 'deletion_marked'"
    )->fetchColumn();
    return $count === 1;
}

function setDeviceDeletionMark(PDO $database, int $actorId, int $deviceId, bool $expected, bool $marked): void
{
    if (!inventoryDeletionMarkingAvailable($database)) {
        throw new RuntimeException('Die Löschvormerkung ist noch nicht eingerichtet.');
    }
    auditTransaction($database, function () use ($database, $deviceId, $expected, $marked): bool {
        $query = $database->prepare('SELECT deletion_marked FROM devices WHERE id = ? FOR UPDATE');
        $query->execute([$deviceId]);
        $current = $query->fetchColumn();
        if ($current === false) {
            throw new InvalidArgumentException('Das Gerät existiert nicht.');
        }
        if ((bool) $current !== $expected) {
            throw new InvalidArgumentException('Die Löschvormerkung wurde zwischenzeitlich geändert. Bitte die Seite neu laden.');
        }
        if ((bool) $current === $marked) {
            return false;
        }
        $database->prepare('UPDATE devices SET deletion_marked = ? WHERE id = ?')->execute([(int) $marked, $deviceId]);
        return true;
    }, function (bool $changed) use ($database, $actorId, $deviceId, $marked): void {
        if ($changed) {
            auditAppendEvent($database, $actorId, 'device_deletion_mark_changed',
                ['marked' => $marked], null, 'device', (string) $deviceId);
        }
    });
}

function inventoryPurchaseFieldsAvailable(PDO $database): bool
{
    $count = (int) $database->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'devices'
           AND column_name IN ('dealer', 'warranty_ends_on')"
    )->fetchColumn();
    if ($count !== 0 && $count !== 2) {
        throw new RuntimeException('Das Schema für Händler und Garantieende ist unvollständig.');
    }
    return $count === 2;
}

function inventoryOverviewFields(bool $purchaseFieldsAvailable = false, bool $deletionMarkingAvailable = false): array
{
    return [
        'Inventarnummer' => 'inventory_number', 'Bereich / Raum' => 'area_name',
        'Typ' => 'type_name', 'Gruppe' => 'group_name', 'Kategorie' => 'category',
        'Status' => 'status_name', 'Zusätzliche Bezeichnung' => 'designation',
        ...($deletionMarkingAvailable ? ['Löschvormerkung' => 'deletion_mark_display'] : []),
        'Produktname' => 'product_name', 'Seriennummer' => 'serial_number', 'Modell' => 'model',
        'Hersteller' => 'manufacturer', 'Standort' => 'location', 'Kaufdatum' => 'purchase_date',
        'Kaufpreis' => 'purchase_price',
        ...($purchaseFieldsAvailable ? ['Händler' => 'dealer', 'Garantieende' => 'warranty_ends_on'] : []),
        'Grafikkarte' => 'graphics_card', 'Prozessor' => 'processor',
        'Speicher' => 'storage_capacity', 'RAM' => 'ram', 'OS' => 'operating_system',
        'Bemerkung' => 'notes', 'Zustand' => 'device_condition',
    ];
}

function exportCsv(array $rows, array $columns): string
{
    $stream = fopen('php://temp', 'w+');
    if ($stream === false) {
        throw new RuntimeException('CSV-Ausgabe konnte nicht erstellt werden.');
    }
    try {
        if (fwrite($stream, "\xEF\xBB\xBF") !== 3
            || fputcsv($stream, array_values($columns), ';', '"', '') === false) {
            throw new RuntimeException('CSV-Ausgabe konnte nicht geschrieben werden.');
        }
        foreach ($rows as $row) {
            $values = [];
            foreach (array_keys($columns) as $column) {
                if (!array_key_exists($column, $row)) {
                    throw new RuntimeException('Daten für den CSV-Export sind unvollständig.');
                }
                $value = (string) ($row[$column] ?? '');
                if (preg_match('/\A(?:[\t\r\n]|[\x00-\x20]*[=+\-@])/', $value) === 1) {
                    $value = "'" . $value;
                }
                $values[] = $value;
            }
            if (fputcsv($stream, $values, ';', '"', '') === false) {
                throw new RuntimeException('CSV-Ausgabe konnte nicht geschrieben werden.');
            }
        }
        if (!rewind($stream) || ($csv = stream_get_contents($stream)) === false) {
            throw new RuntimeException('CSV-Ausgabe konnte nicht gelesen werden.');
        }
        return $csv;
    } finally {
        fclose($stream);
    }
}

function deviceValues(array $input): array
{
    $price = field($input, 'Kaufpreis', 13, false);
    if ($price !== '' && !preg_match('/\A[0-9]{1,10}(?:[.,][0-9]{1,2})?\z/', $price)) {
        throw new InvalidArgumentException('Der Kaufpreis muss eine nicht negative Zahl mit höchstens zwei Nachkommastellen sein.');
    }

    $values = [
        'inventory_number' => field($input, 'Inventarnummer', 100),
        'designation' => field($input, 'Bezeichnung', 150, false),
        'product_name' => field($input, 'Produktname', 150, false),
        'category' => field($input, 'Kategorie', 100, false),
        'inventory_area_id' => settingId($input['inventory_area_id'] ?? null),
        'inventory_room_id' => settingId($input['inventory_room_id'] ?? null),
        'inventory_group_id' => settingId($input['inventory_group_id'] ?? null),
        'inventory_category_id' => settingId($input['inventory_category_id'] ?? null),
        'inventory_batch' => field($input, 'inventory_batch', 2, false) ?: null,
        'inventory_status_id' => settingId($input['inventory_status_id'] ?? null),
        'inventory_condition_id' => settingId($input['inventory_condition_id'] ?? null),
        'inventory_location_id' => settingId($input['inventory_location_id'] ?? null),
        'serial_number' => field($input, 'Seriennummer', 150, false),
        'model' => field($input, 'Modell', 150, false),
        'manufacturer' => field($input, 'Hersteller', 150, false),
        'location' => field($input, 'Standort', 150, false),
        'purchase_date' => dateField($input, 'Kaufdatum', false),
        'purchase_price' => $price === '' ? null : str_replace(',', '.', $price),
        'graphics_card' => field($input, 'Grafikkarte', 150, false),
        'processor' => field($input, 'Prozessor', 150, false),
        'storage_capacity' => field($input, 'Speicher', 150, false),
        'ram' => field($input, 'RAM', 150, false),
        'operating_system' => field($input, 'OS', 150, false),
        'notes' => field($input, 'Bemerkung', 2000, false),
        'device_condition' => field($input, 'Zustand', 100, false),
    ];
    if (array_key_exists('Händler', $input)) {
        $values['dealer'] = field($input, 'Händler', 150, false);
    }
    if (array_key_exists('Garantieende', $input)) {
        $values['warranty_ends_on'] = dateField($input, 'Garantieende', false);
    }
    return $values;
}

function saveDevice(PDO $database, array $input, ?int $id): int
{
    $values = deviceValues($input);
    $plannedFieldsAvailable = inventoryPlannedDeviceFieldsAvailable($database);
    if (!$plannedFieldsAvailable) {
        unset(
            $values['inventory_room_id'], $values['inventory_batch'], $values['inventory_status_id'],
            $values['inventory_condition_id'], $values['inventory_location_id']
        );
    }
    if (!inventoryPurchaseFieldsAvailable($database)
        && (array_key_exists('dealer', $values) || array_key_exists('warranty_ends_on', $values))) {
        throw new RuntimeException('Händler und Garantieende sind noch nicht eingerichtet.');
    }
    $columns = array_keys($values);
    if ($id === null) {
        $sql = 'INSERT INTO devices (' . implode(', ', $columns) . ') VALUES (:'
            . implode(', :', $columns) . ')';
    } else {
        $assignments = array_map(static fn (string $column): string => $column . ' = :' . $column, $columns);
        $sql = 'UPDATE devices SET ' . implode(', ', $assignments) . ' WHERE id = :id';
        $values['id'] = $id;
    }
    return inventoryNumberingTransaction($database, function () use ($database, $sql, $values, $id): int {
        $database->prepare($sql)->execute($values);
        return $id ?? (int) $database->lastInsertId();
    });
}

function saveDeviceWithGeneratedNumber(PDO $database, array $input, bool $historyAvailable = false): string
{
    return inventoryNumberingTransaction($database, function () use ($database, $input, $historyAvailable): string {
        $area = inventorySetting($database, 'area', settingId($input['inventory_area_id'] ?? null, true), true);
        $category = inventorySetting($database, 'category', settingId($input['inventory_category_id'] ?? null, true), true);
        $type = inventorySetting($database, 'type', settingId($category['type_id'], true), true);
        $prefix = $area['code'];
        $batch = field($input, 'Charge', 3, false);
        if ($batch !== '' && !preg_match('/\A[1-9][0-9]{0,2}\z/', $batch)) {
            throw new InvalidArgumentException('Die Charge muss eine positive Zahl ohne führende Null sein.');
        }
        $base = $prefix . $batch;
        $reference = strtoupper(field($input, 'Arbeitsplatz', 100, false));
        $positions = range(1, 99);
        if ($reference !== '') {
            if ($type['code'] === 'PC' || !preg_match('/\A' . preg_quote($base, '/') . 'PC([0-9]{2})\z/', $reference, $matches)
                || $matches[1] === '00') {
                throw new InvalidArgumentException('Bitte einen vorhandenen PC desselben Bereichs oder Raums und derselben Charge mit einer Nummer von 01 bis 99 angeben.');
            }
            $check = $database->prepare('SELECT id FROM devices WHERE inventory_number = ? FOR UPDATE');
            $check->execute([$reference]);
            if ($check->fetchColumn() === false) {
                throw new InvalidArgumentException('Der ausgewählte Arbeitsplatz wurde nicht gefunden.');
            }
            $positions = [(int) $matches[1]];
        }

        foreach ($positions as $position) {
            $number = $base . $type['code'] . sprintf('%02d', $position);
            $check = $database->prepare('SELECT id FROM devices WHERE inventory_number = ? FOR UPDATE');
            $check->execute([$number]);
            if ($check->fetchColumn() !== false) {
                continue;
            }
            if ($historyAvailable && inventoryHistoryFind($database, $number, true) !== null) {
                continue;
            }
            try {
                saveDevice($database, array_replace($input, ['Inventarnummer' => $number]), null);
                return $number;
            } catch (PDOException $exception) {
                if (($exception->errorInfo[1] ?? null) !== 1062) {
                    throw $exception;
                }
            }
        }
        throw new InvalidArgumentException($reference !== ''
            ? 'Für diesen Arbeitsplatz ist bereits ein Gerät dieses Typs vorhanden.'
            : 'Für diesen Bereich oder Raum, die Charge und den Gerätetyp sind alle Nummern von 01 bis 99 vergeben.');
    });
}

function createDeviceWithPlannedNumber(
    PDO $database,
    array $input,
    string $locationKind,
    string $locationCode,
    string $batch,
    string $typeCode,
    int $actorId
): array {
    if ($actorId <= 0) {
        throw new InvalidArgumentException('Ungültiges Benutzerkonto für die Geräteanlage.');
    }
    inventoryNumber($locationKind, $locationCode, $batch, $typeCode, '001');
    $savepoint = $database->inTransaction() ? 'inventory_create_' . bin2hex(random_bytes(8)) : null;
    if ($savepoint !== null) {
        $database->exec('SAVEPOINT ' . $savepoint);
    }
    try {
        $result = auditTransaction($database, function () use (
            $database, $input, $locationKind, $locationCode, $batch, $typeCode, $actorId
        ): array {
            if (!inventoryNumberingLock($database)) {
                throw new RuntimeException('Die Sperre für Inventarnummern ist nicht eingerichtet.');
            }
            if (!inventoryHistoryAvailable($database)) {
                throw new RuntimeException('Die Inventarnummernhistorie ist nicht eingerichtet.');
            }
            $width = $database->query('SELECT position_width FROM inventory_position_state WHERE id = 1 FOR UPDATE')->fetchColumn();
            if ($width === false || (int) $width < 3 || (int) $width > 93) {
                throw new RuntimeException('Der Zustand der Positionsbreite fehlt oder ist ungültig.');
            }
            $width = (int) $width;
            $deviceCheck = $database->prepare('SELECT id FROM devices WHERE inventory_number = ? FOR UPDATE');
            $expansions = 0;
            while (true) {
                for ($position = 1; strlen((string) $position) <= $width; $position++) {
                    $number = inventoryNumber(
                        $locationKind, $locationCode, $batch, $typeCode,
                        str_pad((string) $position, $width, '0', STR_PAD_LEFT)
                    );
                    $deviceCheck->execute([$number]);
                    if ($deviceCheck->fetchColumn() !== false || inventoryHistoryFind($database, $number, true) !== null) {
                        continue;
                    }
                    $deviceInput = array_replace($input, ['Inventarnummer' => $number]);
                    $id = saveDevice($database, $deviceInput, null);
                    inventoryHistoryRegister($database, $id);
                    return ['id' => $id, 'number' => $number, 'expansions' => $expansions,
                        'fields' => array_keys(deviceValues($deviceInput))];
                }
                if ($width === 93) {
                    throw new RuntimeException('Die maximale Positionsbreite ist erreicht.');
                }
                $expanded = inventoryHistoryExpandPositions($database, $actorId);
                $width = $expanded['new_width'];
                $expansions++;
            }
        }, fn (array $created) => auditAppendEvent(
            $database, $actorId, 'device_created', ['changed_fields' => $created['fields']],
            null, 'device', (string) $created['id']
        ));
        if ($savepoint !== null) {
            $database->exec('RELEASE SAVEPOINT ' . $savepoint);
        }
        unset($result['fields']);
        return $result;
    } catch (Throwable $exception) {
        if ($savepoint !== null && $database->inTransaction()) {
            try {
                $database->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $database->exec('RELEASE SAVEPOINT ' . $savepoint);
            } catch (Throwable $rollbackException) {
                throw new RuntimeException('Die Geräteanlage konnte nicht zum Sicherungspunkt zurückgesetzt werden: '
                    . $rollbackException->getMessage(), 0, $exception);
            }
        }
        throw $exception;
    }
}

function createConfiguredDeviceWithPlannedNumber(PDO $database, array $input, int $actorId): array
{
    return inventoryNumberingTransaction($database, function () use ($database, $input, $actorId): array {
        if (!inventoryNumberingLock($database)) {
            throw new RuntimeException('Die Sperre für Inventarnummern ist nicht eingerichtet.');
        }
        $planned = configuredPlannedDeviceInput($database, $input);
        return createDeviceWithPlannedNumber(
            $database,
            $planned['device_input'],
            $planned['location_kind'],
            $planned['location_code'],
            $planned['batch'],
            $planned['type_code'],
            $actorId
        );
    });
}

function updateConfiguredDeviceWithPlannedNumber(PDO $database, array $input, int $deviceId, int $actorId): array
{
    if ($deviceId <= 0 || $actorId <= 0) {
        throw new InvalidArgumentException('Ungültige Geräte-ID oder Benutzerkonto.');
    }

    return auditTransaction($database, function () use ($database, $input, $deviceId): array {
        if (!inventoryNumberingLock($database) || !inventoryHistoryAvailable($database)
            || !inventoryPlannedDeviceFieldsAvailable($database) || !inventoryRoomsAvailable($database)) {
            throw new RuntimeException('Die geplante Gerätebearbeitung benötigt Nummernsperre, Historie und vollständige Stammdaten.');
        }
        $query = $database->prepare('SELECT * FROM devices WHERE id = ? FOR UPDATE');
        $query->execute([$deviceId]);
        $existing = $query->fetch(PDO::FETCH_ASSOC);
        if ($existing === false) {
            throw new InvalidArgumentException('Das Gerät existiert nicht.');
        }
        $planned = configuredPlannedDeviceInput($database, $input, $existing);
        $positionWidth = $database->query(
            'SELECT position_width FROM inventory_position_state WHERE id = 1 FOR UPDATE'
        )->fetchColumn();
        if ($positionWidth === false || (int) $positionWidth < 3 || (int) $positionWidth > 93) {
            throw new RuntimeException('Die globale Positionsbreite fehlt oder ist ungültig.');
        }
        $positionWidth = (int) $positionWidth;
        $previousNumber = (string) $existing['inventory_number'];
        $position = null;
        if (preg_match('/\A([A-Z0-9]{3})(0[1-9]|[1-9][0-9])([A-Z]{2})([0-9]{3,93})\z/', strtoupper($previousNumber), $parts)
            && trim($parts[4], '0') !== '') {
            $previousKind = preg_match('/[0-9]/', $parts[1]) ? 'room' : 'area';
            try {
                inventoryNumber($previousKind, $parts[1], $parts[2], $parts[3], $parts[4]);
                $significantPosition = ltrim($parts[4], '0');
                if (strlen($significantPosition) > $positionWidth) {
                    throw new RuntimeException('Die Geräteposition überschreitet die globale Positionsbreite.');
                }
                $position = str_pad($significantPosition, $positionWidth, '0', STR_PAD_LEFT);
            } catch (InvalidArgumentException) {
                $position = null;
            }
        }

        $number = $position === null ? null : inventoryNumber(
            $planned['location_kind'], $planned['location_code'], $planned['batch'], $planned['type_code'], $position
        );
        $numberConflict = false;
        if ($number !== null && strcasecmp($number, $previousNumber) !== 0) {
            $activeNumber = $database->prepare('SELECT id FROM devices WHERE inventory_number = ? FOR UPDATE');
            $activeNumber->execute([$number]);
            $activeDeviceId = $activeNumber->fetchColumn();
            $history = inventoryHistoryFind($database, $number, true);
            $numberConflict = ($activeDeviceId !== false && (int) $activeDeviceId !== $deviceId)
                || $history !== null;
        }
        if ($number === null || $numberConflict) {
            $prefix = $planned['location_code'] . $planned['batch'] . $planned['type_code'];
            $usedNumbers = [];
            foreach ([
                'SELECT inventory_number FROM devices WHERE inventory_number LIKE ? FOR UPDATE',
                'SELECT inventory_number FROM inventory_number_history WHERE inventory_number LIKE ? FOR UPDATE',
            ] as $sql) {
                $usedQuery = $database->prepare($sql);
                $usedQuery->execute([$prefix . '%']);
                foreach ($usedQuery->fetchAll(PDO::FETCH_COLUMN) as $usedNumber) {
                    $usedNumber = strtoupper((string) $usedNumber);
                    $suffix = substr($usedNumber, strlen($prefix));
                    if (preg_match('/\A[0-9]{3,93}\z/', $suffix) && trim($suffix, '0') !== '') {
                        $usedNumbers[] = $usedNumber;
                    }
                }
            }
            $number = nextInventoryNumber(
                $planned['location_kind'], $planned['location_code'], $planned['batch'], $planned['type_code'],
                $positionWidth, array_values(array_unique($usedNumbers))
            );
            if ($number === null) {
                throw new InvalidArgumentException(
                    'Für Bereich oder Raum, Charge und Typ ist keine freie Position vorhanden. Die Änderung wurde nicht gespeichert.'
                );
            }
        } elseif (strcasecmp($number, $previousNumber) === 0) {
            $number = $previousNumber;
        }

        $deviceInput = array_replace($planned['device_input'], ['Inventarnummer' => $number]);
        saveDevice($database, $deviceInput, $deviceId);
        $numberChanged = strcasecmp($number, $previousNumber) !== 0;
        if ($numberChanged) {
            inventoryHistorySynchronize($database, $deviceId, $previousNumber);
        }
        $notice = null;
        if ($numberChanged) {
            $notice = $numberConflict
                ? 'Die bisherige Position war bereits vergeben oder früher verwendet. Das Gerät erhielt die freie Nummer ' . $number . '.'
                : ($position === null
                    ? 'Die bisherige Inventarnummer entsprach nicht dem geplanten Format. Das Gerät erhielt die freie Nummer ' . $number . '.'
                    : 'Die Inventarnummer wurde automatisch angepasst: ' . $number . '.');
        }
        return [
            'id' => $deviceId,
            'fields' => array_keys(deviceValues($deviceInput)),
            'number' => $number,
            'number_changed' => $numberChanged,
            'notice' => $notice,
        ];
    }, fn (array $saved) => auditAppendEvent(
        $database, $actorId, 'device_updated',
        ['changed_fields' => $saved['fields'], 'number_reassigned' => $saved['number_changed']],
        null, 'device', (string) $deviceId
    ));
}

function createHandover(PDO $database, int $deviceId, array $input): void
{
    $recipient = field($input, 'Schülerinnenkennung', 100);
    $class = field($input, 'Klasse', 50);
    $kind = field($input, 'Art', 20);
    if (!in_array($kind, ['loan', 'permanent'], true)) {
        throw new InvalidArgumentException('Ungültige Ausgabeart.');
    }
    $date = dateField($input, 'Ausgabedatum');
    $due = dateField($input, 'Rückgabefrist', false);
    if ($due !== null && ($kind !== 'loan' || $due < $date)) {
        throw new InvalidArgumentException('Die Rückgabefrist ist ungültig.');
    }
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $lock = $database->prepare('SELECT id FROM devices WHERE id = ? FOR UPDATE');
        $lock->execute([$deviceId]);
        if ($lock->fetchColumn() === false) {
            throw new InvalidArgumentException('Das Gerät existiert nicht.');
        }
        $active = $database->prepare('SELECT id FROM handovers WHERE device_id = ? AND returned_on IS NULL');
        $active->execute([$deviceId]);
        if ($active->fetchColumn() !== false) {
            throw new InvalidArgumentException('Das Gerät ist bereits ausgegeben.');
        }
        $database->prepare(
            'INSERT INTO handovers (device_id, recipient_id, recipient_class, kind, handed_over_on, due_on)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$deviceId, $recipient, $class, $kind, $date, $due]);
        if ($ownsTransaction) {
            $database->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function returnHandover(PDO $database, int $deviceId, array $input): void
{
    $returned = dateField($input, 'Rückgabedatum');
    $condition = field($input, 'Rückgabezustand', 100);
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $statement = $database->prepare(
            'SELECT id, handed_over_on FROM handovers WHERE device_id = ? AND returned_on IS NULL FOR UPDATE'
        );
        $statement->execute([$deviceId]);
        $handover = $statement->fetch();
        if ($handover === false) {
            throw new InvalidArgumentException('Für dieses Gerät gibt es keine offene Ausgabe.');
        }
        if ($returned < $handover['handed_over_on']) {
            throw new InvalidArgumentException('Die Rückgabe liegt vor der Ausgabe.');
        }
        $database->prepare('UPDATE handovers SET returned_on = ?, return_condition = ? WHERE id = ?')
            ->execute([$returned, $condition, $handover['id']]);
        $database->prepare('UPDATE devices SET device_condition = ? WHERE id = ?')->execute([$condition, $deviceId]);
        if ($ownsTransaction) {
            $database->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}
