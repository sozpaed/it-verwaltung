<?php

declare(strict_types=1);

function inventoryNumber(string $locationKind, string $locationCode, string $batch, string $typeCode, string $position): string
{
    if ($locationKind === 'area') {
        $validLocation = preg_match('/\A[A-Z]{3}\z/', $locationCode) === 1;
    } elseif ($locationKind === 'room') {
        $validLocation = preg_match('/\A(?=[A-Z0-9]{3}\z)(?=[A-Z0-9]*[0-9])[A-Z0-9]{3}\z/', $locationCode) === 1;
    } else {
        throw new InvalidArgumentException('Ungültige Art für Bereich oder Raum.');
    }
    if (!$validLocation) {
        throw new InvalidArgumentException('Ungültiges Bereichs- oder Raumkürzel.');
    }
    if (!preg_match('/\A(?:0[1-9]|[1-9][0-9])\z/', $batch)) {
        throw new InvalidArgumentException('Die Charge muss zweistellig zwischen 01 und 99 liegen.');
    }
    if (!preg_match('/\A[A-Z]{2}\z/', $typeCode)) {
        throw new InvalidArgumentException('Das Nummernkennzeichen muss aus zwei Buchstaben bestehen.');
    }
    if (!preg_match('/\A[0-9]{3,93}\z/', $position) || trim($position, '0') === '') {
        throw new InvalidArgumentException('Die Position muss mindestens dreistellig und größer als null sein.');
    }
    return $locationCode . $batch . $typeCode . $position;
}

function nextInventoryNumber(
    string $locationKind,
    string $locationCode,
    string $batch,
    string $typeCode,
    int $positionWidth,
    array $usedNumbers
): ?string {
    if ($positionWidth < 3 || $positionWidth > 93) {
        throw new InvalidArgumentException('Die Positionsbreite muss zwischen drei und 93 Stellen liegen.');
    }
    foreach ($usedNumbers as $number) {
        if (!is_string($number)) {
            throw new InvalidArgumentException('Eine verwendete Inventarnummer ist ungültig.');
        }
    }
    $used = array_fill_keys($usedNumbers, true);
    for ($position = 1; $position <= count($used) + 1; $position++) {
        if (strlen((string) $position) > $positionWidth) {
            return null;
        }
        $number = inventoryNumber(
            $locationKind,
            $locationCode,
            $batch,
            $typeCode,
            str_pad((string) $position, $positionWidth, '0', STR_PAD_LEFT)
        );
        if (!isset($used[$number])) {
            return $number;
        }
    }
    throw new LogicException('Eine freie Inventarnummer konnte nicht ermittelt werden.');
}
