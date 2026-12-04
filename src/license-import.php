<?php

declare(strict_types=1);

require_once __DIR__ . '/licenses.php';
require_once __DIR__ . '/audit.php';

function licenseImportRows(string $csv, array $columns, string $label): array
{
    if (strlen($csv) > 524288 || str_contains($csv, "\0") || preg_match('//u', $csv) !== 1) {
        throw new InvalidArgumentException($label . ': Datei ist zu groß oder kein gültiges UTF-8-CSV.');
    }
    $quoted = false;
    $closed = false;
    $atStart = true;
    $text = str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv;
    for ($i = 0, $length = strlen($text); $i < $length; $i++) {
        $char = $text[$i];
        if ($quoted) {
            if ($char === '"' && ($text[$i + 1] ?? '') === '"') {
                $i++;
            } elseif ($char === '"') {
                $quoted = false;
                $closed = true;
            }
        } elseif ($char === ';' || $char === "\r" || $char === "\n") {
            $atStart = true;
            $closed = false;
        } elseif ($char === '"' && $atStart) {
            $quoted = true;
            $atStart = false;
        } elseif ($char === '"' || $closed) {
            throw new InvalidArgumentException($label . ': Ungültige CSV-Anführungszeichen.');
        } else {
            $atStart = false;
        }
    }
    if ($quoted) {
        throw new InvalidArgumentException($label . ': Nicht geschlossenes CSV-Feld.');
    }
    $stream = fopen('php://temp', 'w+');
    if ($stream === false) {
        throw new RuntimeException('CSV-Datei konnte nicht geprüft werden.');
    }
    try {
        if (fwrite($stream, $csv) !== strlen($csv) || !rewind($stream)) {
            throw new RuntimeException('CSV-Datei konnte nicht geprüft werden.');
        }
        $header = fgetcsv($stream, 0, ';', '"', '');
        if (is_array($header) && isset($header[0])) {
            $header[0] = preg_replace('/\A\xEF\xBB\xBF/', '', $header[0]);
        }
        if ($header !== $columns) {
            throw new InvalidArgumentException($label . ': Spaltenüberschriften entsprechen nicht der Vorlage.');
        }
        $rows = [];
        while (($row = fgetcsv($stream, 0, ';', '"', '')) !== false) {
            if (count($row) !== count($columns) || in_array(null, $row, true)) {
                throw new InvalidArgumentException($label . ': Ungültige Spaltenzahl in Datensatz ' . (count($rows) + 1) . '.');
            }
            if (count($rows) >= 250) {
                throw new InvalidArgumentException($label . ': Höchstens 250 Datensätze sind erlaubt.');
            }
            $rows[] = array_combine($columns, $row);
        }
        if ($rows === []) {
            throw new InvalidArgumentException($label . ': Mindestens ein Datensatz ist erforderlich.');
        }
        return $rows;
    } finally {
        fclose($stream);
    }
}

function licenseImportId(string $value): string
{
    if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/', $value)) {
        throw new InvalidArgumentException('Ungültige Import-ID.');
    }
    return $value;
}

function validateLicenseImport(string $productsCsv, string $poolsCsv): array
{
    $products = licenseImportRows($productsCsv, ['import_id', 'name', 'publisher'], 'Produkte');
    $pools = licenseImportRows($poolsCsv, [
        'import_id', 'product_import_id', 'license_model', 'purchased_quantity', 'supplier',
        'purchase_date', 'purchase_price', 'contract_reference', 'status', 'valid_from', 'expires_on', 'renewal_cycle',
    ], 'Lizenzbestände');
    $productIds = [];
    foreach ($products as $index => $product) {
        try {
            $id = licenseImportId($product['import_id']);
            if (isset($productIds[$id])) {
                throw new InvalidArgumentException('Doppelte Produkt-Import-ID.');
            }
            licenseProductValues([
                'product_name' => $product['name'], 'publisher' => $product['publisher'], 'active' => '1',
            ]);
            $productIds[$id] = true;
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Produkte, Datensatz ' . ($index + 1) . ': ' . $exception->getMessage());
        }
    }
    $poolIds = [];
    foreach ($pools as $index => $pool) {
        try {
            $id = licenseImportId($pool['import_id']);
            if (isset($poolIds[$id])) {
                throw new InvalidArgumentException('Doppelte Bestands-Import-ID.');
            }
            if (!isset($productIds[licenseImportId($pool['product_import_id'])])) {
                throw new InvalidArgumentException('Produkt-Import-ID wurde nicht gefunden.');
            }
            licensePoolValues(['product_id' => '1'] + $pool);
            if ($pool['valid_from'] !== '' || $pool['expires_on'] !== '' || $pool['renewal_cycle'] !== '') {
                licensePeriodValues($pool);
            }
            $poolIds[$id] = true;
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Lizenzbestände, Datensatz ' . ($index + 1) . ': ' . $exception->getMessage());
        }
    }
    return ['products' => $products, 'pools' => $pools];
}

function validateLicenseImportProductIdentities(PDO $database, array $products): void
{
    $selects = [];
    $parameters = [];
    foreach ($products as $product) {
        $values = licenseProductValues([
            'product_name' => $product['name'], 'publisher' => $product['publisher'], 'active' => '1',
        ]);
        $selects[] = 'SELECT CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS name, '
            . 'CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS publisher';
        array_push($parameters, $values['name'], $values['publisher']);
    }
    $query = $database->prepare('SELECT name FROM (' . implode(' UNION ALL ', $selects)
        . ') identities GROUP BY name, publisher HAVING COUNT(*) > 1 LIMIT 1');
    $query->execute($parameters);
    if ($query->fetch() !== false) {
        throw new InvalidArgumentException('Ein Produkt mit demselben Namen und Hersteller ist mehrfach vorhanden.');
    }
}

function importInitialLicenseMetadata(PDO $database, int $actorId, string $productsCsv, string $poolsCsv): array
{
    $data = validateLicenseImport($productsCsv, $poolsCsv);
    requireLicenseManager($database, $actorId);
    if (!licenseImportIdsAvailable($database)) {
        throw new RuntimeException('Die Migration für stabile Lizenz-Import-IDs muss zuerst ausgeführt werden.');
    }
    validateLicenseImportProductIdentities($database, $data['products']);
    if ($database->inTransaction()) {
        throw new LogicException('Lizenz-Erstimport benötigt eine eigene Transaktion.');
    }
    $database->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    return auditTransaction($database, function () use ($database, $actorId, $data): array {
        if ($database->query('SELECT id FROM software_products FOR UPDATE')->fetch() !== false
            || $database->query('SELECT id FROM license_pools FOR UPDATE')->fetch() !== false) {
            throw new InvalidArgumentException('Der Lizenzkatalog muss für den Erstimport leer sein.');
        }
        $productIds = [];
        foreach ($data['products'] as $product) {
            $productId = saveLicenseProduct($database, [
                'product_name' => $product['name'], 'publisher' => $product['publisher'], 'active' => '1',
            ], $actorId);
            $database->prepare('UPDATE software_products SET import_id = ? WHERE id = ?')
                ->execute([$product['import_id'], $productId]);
            $productIds[$product['import_id']] = $productId;
        }
        foreach ($data['pools'] as $pool) {
            $poolId = saveLicensePool($database, ['product_id' => (string) $productIds[$pool['product_import_id']]] + $pool, $actorId);
            $database->prepare('UPDATE license_pools SET import_id = ? WHERE id = ?')
                ->execute([$pool['import_id'], $poolId]);
            if ($pool['valid_from'] !== '' || $pool['expires_on'] !== '' || $pool['renewal_cycle'] !== '') {
                appendLicensePeriod($database, $actorId, $poolId, $pool);
            }
        }
        return ['products' => count($data['products']), 'pools' => count($data['pools'])];
    }, fn (array $counts) => auditAppendEvent($database, $actorId, 'license_metadata_imported', $counts));
}
