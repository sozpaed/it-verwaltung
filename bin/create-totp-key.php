<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/totp-key.php';

if ($argc !== 2 || $argv[1] !== '--zugriffsrechte-geprueft') {
    fwrite(STDERR, "Zuerst die Zugriffsrechte von storage prüfen und einschränken. Danach mit --zugriffsrechte-geprueft bestätigen.\n");
    exit(1);
}

try {
    createTotpKeyFile(dirname(__DIR__) . '/storage/totp.key');
    echo "TOTP-Schlüsseldatei angelegt. Inhalt nicht ausgeben oder weitergeben.\n";
    echo "Datei und Verzeichnis vor unbefugtem Zugriff schützen und den Schlüssel getrennt von der Datenbank sichern.\n";
    if (PHP_OS_FAMILY === 'Windows') {
        echo "Unter Windows müssen die Zugriffsrechte über die Datei- und Verzeichnis-ACLs geprüft und eingeschränkt werden.\n";
    }
} catch (RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
