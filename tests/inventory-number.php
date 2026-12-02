<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/inventory-number.php';

function expectNumber(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectInvalidNumber(callable $action): void
{
    try {
        $action();
    } catch (InvalidArgumentException $exception) {
        return;
    }
    throw new RuntimeException('Ungültige Inventarnummer wurde akzeptiert.');
}

expectNumber(inventoryNumber('area', 'LNB', '01', 'PC', '001') === 'LNB01PC001',
    'Bereichsnummer oder führende Nullen fehlerhaft.');
expectNumber(inventoryNumber('room', 'E01', '99', 'MO', '999') === 'E0199MO999',
    'Raumnummer oder obere Grenzen fehlerhaft.');
expectNumber(inventoryNumber('room', 'E01', '01', 'PC', '1000') === 'E0101PC1000',
    'Erweiterte Positionsbreite wird nicht unterstützt.');

foreach ([
    ['area', 'E01', '01', 'PC', '001'],
    ['room', 'LNB', '01', 'PC', '001'],
    ['room', 'E-1', '01', 'PC', '001'],
    ['other', 'LNB', '01', 'PC', '001'],
    ['area', 'LNB', '00', 'PC', '001'],
    ['area', 'LNB', '1', 'PC', '001'],
    ['area', 'LNB', '01', 'P1', '001'],
    ['area', 'LNB', '01', 'PC', '000'],
    ['area', 'LNB', '01', 'PC', '01'],
] as $parts) {
    expectInvalidNumber(fn () => inventoryNumber(...$parts));
}
expectInvalidNumber(fn () => nextInventoryNumber('area', 'LNB', '01', 'PC', 2, []));

$used = ['LNB01PC001', 'LNB01PC002', 'E0101PC003'];
expectNumber(nextInventoryNumber('area', 'LNB', '01', 'PC', 3, $used) === 'LNB01PC003',
    'Bereits verwendete Nummern wurden nicht übersprungen.');
$used = [];
for ($position = 1; $position <= 999; $position++) {
    $used[] = inventoryNumber('area', 'LNB', '01', 'PC', str_pad((string) $position, 3, '0', STR_PAD_LEFT));
}
expectNumber(nextInventoryNumber('area', 'LNB', '01', 'PC', 3, $used) === null,
    'Erschöpfter Positionsblock wurde nicht erkannt.');
expectNumber(nextInventoryNumber('area', 'LNB', '01', 'PC', 4, ['LNB01PC0001']) === 'LNB01PC0002',
    'Verwendete Nummer mit erweiterter Positionsbreite wurde nicht übersprungen.');
expectNumber(nextInventoryNumber('area', 'LNB', '01', 'PC', 7, []) === 'LNB01PC0000001',
    'Wiederholt erweiterte Positionsbreite wird nicht unterstützt.');
expectInvalidNumber(fn () => nextInventoryNumber('area', 'LNB', '01', 'PC', 94, []));

echo "Inventarnummern-Grundlagen erfolgreich getestet.\n";
