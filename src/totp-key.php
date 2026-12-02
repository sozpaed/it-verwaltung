<?php

declare(strict_types=1);

function createTotpKeyFile(string $path): void
{
    $directory = dirname($path);
    if (!is_dir($directory) || is_link($directory)) {
        throw new RuntimeException('Das Schlüsselverzeichnis fehlt oder ist ein symbolischer Link.');
    }

    $contents = bin2hex(random_bytes(32));
    $previousUmask = umask(0077);
    try {
        $file = @fopen($path, 'x');
    } finally {
        umask($previousUmask);
    }
    if ($file === false) {
        throw new RuntimeException('Die Schlüsseldatei konnte nicht neu angelegt werden; vorhandene Dateien werden nicht überschrieben.');
    }

    if (PHP_OS_FAMILY !== 'Windows' && !chmod($path, 0600)) {
        fclose($file);
        throw new RuntimeException('Die Dateirechte konnten nicht eingeschränkt werden. Die angelegte Datei bitte manuell prüfen.');
    }
    $written = fwrite($file, $contents);
    $flushed = fflush($file);
    $closed = fclose($file);
    if ($written !== strlen($contents) || !$flushed || !$closed) {
        throw new RuntimeException('Die Schlüsseldatei konnte nicht vollständig geschrieben werden. Die angelegte Datei bitte manuell prüfen.');
    }
}

function loadTotpKeyFile(string $path): string
{
    if (is_link(dirname($path)) || !is_file($path) || is_link($path)) {
        throw new RuntimeException('Die TOTP-Schlüsseldatei fehlt oder ist kein reguläres Dokument.');
    }
    $contents = @file_get_contents($path, false, null, 0, 65);
    if (!is_string($contents) || !preg_match('/\A[0-9a-f]{64}\z/', $contents)) {
        throw new RuntimeException('Die TOTP-Schlüsseldatei kann nicht gelesen werden oder ist ungültig.');
    }
    $key = hex2bin($contents);
    if ($key === false) {
        throw new RuntimeException('Die TOTP-Schlüsseldatei ist ungültig.');
    }
    return $key;
}
