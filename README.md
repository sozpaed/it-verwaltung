# IT-Verwaltung – lokale Entwicklung

Ein erster Prototyp für Geräteinventar. **Nur für
lokale Entwicklung und Testdaten:** Die Anwendung ist nicht für Produktivbetrieb
oder den Einsatz mit echten personenbezogenen Daten freigegeben.

## Aktueller Umfang

- Das Dashboard ist die Startseite und bietet Einstiege in die vorhandenen
  Bereiche. Die Geräteübersicht ist eine eigene Seite. Eine spätere
  Personalisierung und Ticketnachrichten sind vorgesehen, aber noch nicht
  implementiert.
- Die Geräteübersicht durchsucht aktuelle und frühere Inventarnummern,
  Seriennummern, Produktnamen und Modelle. Bei gelöschten Geräten zeigt die
  Suche vorhandene minimierte Historieneinträge mit Nummer und Löschzeitpunkt.
  Dafür müssen die Tabellen der Nummernhistorie eingerichtet sein.
- Geräte mit Inventarnummer und den Feldern zusätzliche Bezeichnung, Produktname,
  Kategorie, Seriennummer, Modell, Hersteller, Standort, Kaufdatum, Kaufpreis,
  Grafikkarte, Prozessor, Speicher, RAM, OS und Bemerkung anlegen und bearbeiten.
  Der bisherige Zustand bleibt zusätzlich erhalten. Bei manueller Vergabe ist
  nur die Inventarnummer Pflicht; Speicher und RAM sind getrennte Freitextfelder. Der Kaufpreis wird
  inklusive Mehrwertsteuer ohne Währungsangabe mit bis zu zwei Nachkommastellen gespeichert. Der Standort
  ist der hinterlegte feste Standort. Ein Excel-Import ist noch nicht implementiert.
- Bereich, Typ, Gruppe und Kategorie werden in den Inventareinstellungen
  verwaltet und beim Gerät ausgewählt. Jede Kategorie ist einem Typ zugeordnet;
  dessen Auswahl wird anhand der Kategorie angezeigt. Die Gruppe dient der
  Zuordnung und beeinflusst die Inventarnummer nicht. Standardtypen und
  -kategorien sind bereits angelegt, Bereiche und Gruppen werden selbst
  ergänzt. Das Löschen erfordert eine Bestätigung und ist nur möglich, wenn
  der Eintrag nicht verwendet wird.
- Räume können nach Einrichtung der Raumtabellen separat verwaltet werden.
  Ihre dreistelligen Kürzel enthalten mindestens eine Ziffer und bleiben
  unveränderlich reserviert. Frühere Namen sind suchbar; nicht mehr genutzte
  Räume werden deaktiviert. Die Zuordnung zu Geräten und die Übernahme
  vorhandener Standortbezeichnungen sind noch nicht implementiert.
- Die Inventarnummer entspricht der eindeutigen Bezeichnung aus der
  Inventarisierung. Beim Anlegen kann sie manuell eingegeben oder automatisch
  aus dem Kürzel des ausgewählten Bereichs bzw. Raums, optionaler Charge,
  Typkürzel und laufender Nummer erzeugt werden, zum Beispiel `LNB1PC01` oder
  `E01PC01`. Bei automatischer Vergabe sind Bereich und Kategorie erforderlich;
  bei manueller Vergabe bleibt die Inventarnummer das einzige Pflichtfeld.
  Bereichskürzel bestehen aus 2 bis 12 Buchstaben oder Ziffern, Typkürzel aus
  zwei Buchstaben und die optionale Charge aus einer positiven Zahl mit
  höchstens drei Ziffern.
  Die laufende Nummer wird je Kombination aus Bereich/Raum, Charge und Typ von
  01 bis 99 vergeben. 00 wird nicht automatisch vergeben. Für Zubehör lässt
  sich ein vorhandener PC desselben Bereichs bzw. Raums und derselben Charge
  auswählen; seine Positionsnummer wird übernommen. Ist diese Nummer für den
  Zubehörtyp schon vergeben, wird das Speichern abgewiesen. Die Inventarnummer
  bleibt beim Bearbeiten eines Standorts unverändert.
  Typkürzel: PC (Laptop, Rechner, iMac), TB (iPad/Tablet), BE (Beamer),
  DK (Dokumentenkamera), MO (Monitor), KB (Tastatur), MA (Maus), TV (Fernseher).
  iMacs verwenden wie andere PCs das Raumkürzel und werden über ihre Kategorie
  als iMac erfasst. Bestehende abweichende Nummern können weiterhin manuell
  erfasst werden. Bisherige Freitextkategorien bleiben bei vorhandenen Geräten
  erhalten, bis sie ausdrücklich geändert werden. Änderungen an Einstellungen
  oder Standorten ändern bestehende Inventarnummern nicht.
- Die geplante neue Nummerierung mit dreistelligem Bereichs- oder Raumkürzel,
  zweistelliger Charge und mindestens dreistelliger Position wird vorbereitet,
  ist aber noch nicht an die Geräteverwaltung angeschlossen. Die
  Nummernhistorie protokolliert nach Einrichtung der Historientabellen
  Geräteanlagen und Nummernänderungen über die Weboberfläche und verhindert
  dort die erneute Vergabe früherer Nummern. Automatische Erweiterung, Umzüge
  und Zubehörzuordnung fehlen. Bis zur
  vollständigen Integration gelten die obigen Prototypregeln.
- Eine interne, noch nicht in der Oberfläche nutzbare Erweiterungsvorschau
  berechnet die neuen Nummern aller Geräte und prüft sie gegen die gesamte
  Nummernhistorie. Die vorbereitete interne Erweiterung aktualisiert Nummern,
  Historie, Audit-Protokoll und eine dauerhafte Etiketten-Wiedervorlage
  gemeinsam in einer Transaktion. Eine automatische Auslösung in der
  Geräteoberfläche fehlt weiterhin.
  Ungültige oder uneinheitliche alte Nummern blockieren die Erweiterung.
- Die Etiketten-Wiedervorlage zeigt Erweiterungsschritte und aktuelle Nummern.
  Angemeldete Konten können Einträge einzeln als erledigt markieren; dies wird
  protokolliert. Einträge gelöschter Geräte bleiben sichtbar, können aber
  nicht als etikettiert markiert werden. Dies betrifft nur Positionserweiterungen,
  nicht die später vorgesehenen Etikettenhinweise bei jeder Geräteänderung.
- Ein interner, noch nicht in der Oberfläche verwendeter Baustein legt Geräte
  mit dem geplanten Nummernformat an. Er prüft aktuelle und frühere Nummern
  unter der Nummernsperre und erweitert bei einem erschöpften Block die
  Positionsbreite zusammen mit Geräteanlage, Historie und Audit. Er ersetzt
  noch nicht die Prototypvergabe; Geräteart, Bereich oder Raum und Charge
  müssen vom späteren Aufrufer fachlich geprüft und zugeordnet werden.
- Status, Zustände und tatsächliche Standorte können nach Einrichtung der
  erweiterten Inventareinstellungen separat verwaltet werden. Die neuen
  Einträge sind noch nicht mit Geräten verknüpft; die bisherigen Freitextfelder
  für Zustand und Standort bleiben unverändert.
- Bei vorhandener Sperrtabelle werden Geräteanlagen, Nummernänderungen und
  Nummernhistorie über eine gemeinsame Datenbanksperre serialisiert. Fehlt
  die Tabelle, läuft der bisherige Prototyp mit einem Hinweis weiter; die
  spätere Positionserweiterung darf dann nicht aktiviert werden. Direkte
  Datenbankänderungen und ältere Anwendungsversionen umgehen diese Sperre.
- Konten mit Inventarzugriff können Geräte anlegen und bearbeiten.
- Ausgabe, Rücknahme und Ausgabeverlauf sind für Version 1 ausgeblendet und
  serverseitig gesperrt. Vorhandene Ausgabedaten und Rechte bleiben unverändert
  gespeichert; das Ausgaberecht kann nicht neu vergeben werden. Eine spätere
  Umsetzung für Version 2 wird gesondert entwickelt.
- Administratorkonten können im Browser weitere Konten anlegen und dabei
  Administrator- und Inventareinstellungsrecht separat vergeben.
  Das Inventareinstellungsrecht kann auch bei bestehenden Konten angepasst
  werden; Administratorkonten haben unabhängig davon Zugang.
  Neben dem 2FA-Profil können andere Kontoeigenschaften noch nicht im Browser
  geändert und Konten noch nicht gelöscht werden.
- Über das Profilmenü oben rechts können angemeldete Benutzer ihr Passwort
  unter Angabe des bisherigen Passworts ändern oder sich abmelden. Nach einer
  Passwortänderung werden andere Sitzungen beim nächsten Aufruf abgemeldet.
  Nach fünf falschen Eingaben des bisherigen Passworts ist die Passwortänderung
  für 15 Minuten gesperrt; die Anmeldung bleibt davon unabhängig.
  Bereits bestehende Sitzungen müssen sich nach dieser Aktualisierung einmalig
  erneut anmelden.
- Für Administratorkonten ist die Zwei-Faktor-Anmeldung mit einer
  Authenticator-App verpflichtend. Andere Konten können sie freiwillig
  einrichten; pro 2FA-Profil kann sie verpflichtend gemacht werden. Die
  Profile ändern keine fachlichen Berechtigungen.

Nicht enthalten sind unter anderem eine Verbindung zur Schulverwaltung,
Tickets, Netzwerkscan, Lösch- und Aufbewahrungskonzept, Protokollierung von
allgemeinen Änderungen, umfassende Bearbeitung bestehender Benutzerkonten und
ein geprüftes Betriebskonzept. Vor einem produktiven Einsatz sind Sicherheit,
Datenschutz, Berechtigungen und Datensicherung gesondert zu prüfen.

## Voraussetzungen und Einrichtung

Benötigt werden PHP 8.3 mit `pdo_mysql` und OpenSSL, ein Browser mit JavaScript und eine lokale MySQL-8.4-Datenbank.
Der Prototyp ist ausdrücklich auf `127.0.0.1:3307`, Datenbank `itdoku_dev`
und den eingeschränkten Benutzer `itdoku_app` festgelegt. Diese Festlegung
verhindert eine versehentliche Verbindung zur Schulverwaltungsdatenbank.

Die Datenbank `itdoku_dev` und der Datenbankbenutzer `itdoku_app` müssen vorher
angelegt sein. Für die Einrichtung benötigt der Benutzer die Rechte `SELECT`,
`INSERT`, `UPDATE`, `DELETE`, `CREATE`, `ALTER`, `INDEX` und `REFERENCES` auf
diese Datenbank. Keine echten Zugangsdaten ins Repository schreiben.

### Neue Installation mit dem Assistenten

Der Assistent funktioniert nur für eine **leere** Datenbank und wenn noch
keine `config.php` vorhanden ist. Eine bestehende Installation einschließlich
Administratorkonto wird nicht verändert. Das Projektverzeichnis muss für den
lokalen PHP-Prozess beschreibbar sein. Nur `public` darf als Webverzeichnis
verwendet werden; Konfiguration und Token liegen außerhalb davon.
Vor dem Start des Assistenten die TOTP-Schlüsseldatei wie unten beschrieben
einrichten und ihre Zugriffsrechte prüfen.

```powershell
php bin\create-install-token.php
php -S 127.0.0.1:8000 -t public
```

Das einmalig angezeigte Token geheim halten und getrennt vom Serverstart
notieren. Unter `http://127.0.0.1:8000/setup.php` das Token, das Passwort des
Datenbankbenutzers und die Daten des ersten Administratorkontos eingeben.
Nicht das MySQL-Root-Passwort verwenden. Den QR-Code mit einer Authenticator-App
scannen oder den angezeigten Einrichtungsschlüssel manuell eingeben und den
aktuellen Code eingeben. Der QR-Code wird lokal im Browser erzeugt; Schlüssel
werden nicht an einen externen QR-Dienst übermittelt. Der
Assistent erstellt die Tabellen, das Administratorkonto mit 2FA und
`config.php`; anschließend entfernt er das Token. Die einmalig angezeigten
Wiederherstellungscodes sicher und getrennt vom Authenticator aufbewahren.
Passwörter werden nur als Hash, TOTP-Geheimnisse verschlüsselt und
Wiederherstellungscodes als Hash gespeichert. Das Audit-Protokoll enthält nur
notwendige Metadaten.

Die Datei `install.token` und `config.php` sind durch `.gitignore` ausgeschlossen.
Die lokalen Dateizugriffsrechte müssen so gesetzt werden, dass Unbefugte diese
Dateien nicht lesen können. Schlägt die Einrichtung fehl, können wegen MySQLs
sofortiger Schemaänderungen bereits Tabellen vorhanden sein. Vor einem erneuten
Versuch den Zustand prüfen; der Assistent löscht keine Tabellen. Falls das
Token nach erfolgreicher Installation nicht entfernt wurde, muss es manuell
gelöscht werden.

Bestehende Konfigurationen können mit `php bin\check-database.php` geprüft
werden. Alternativ ist weiterhin die manuelle Einrichtung über
`config.example.php` und `php bin\initialize.php` möglich.

### Bestehende Entwicklungsdatenbank aktualisieren

Vor der Nutzung der Zwei-Faktor-Anmeldung die Datenbank sichern, die
TOTP-Schlüsseldatei wie unten beschrieben einrichten und anschließend die
additive Migration ausführen:

```powershell
php bin\migrate-two-factor.php
php bin\migrate-audit-log.php
```

Bestehende Konten erhalten das Profil **IT-Team**; ihre fachlichen Rechte
bleiben unverändert. Administratoren werden bei ihrer nächsten Anmeldung zur
Einrichtung geleitet. Die Migration ist wiederholbar; bei einem unvollständigen
oder unerwarteten Schema bricht sie ab. MySQL führt Schemaänderungen unmittelbar
aus. Nach einem Fehler den Zustand und die Sicherung prüfen, statt Tabellen
oder Schlüsseldateien zu überschreiben.

Das Sicherheitsprotokoll zeichnet Anmeldungsergebnisse, Konto- und
Berechtigungsänderungen, 2FA-Ereignisse sowie Inventar- und
Inventareinstellungsänderungen auf. Login-Namen bei Fehlversuchen werden nur
als Schlüssel-HMAC gespeichert; Passwörter, TOTP- und Wiederherstellungscodes
sowie Lizenzschlüssel gehören nicht ins Protokoll. Die Anzeige ist aktiven
Administratoren mit abgeschlossener 2FA vorbehalten. Änderungen an
Geschäftsdaten und ihre Protokolleinträge werden gemeinsam gespeichert.

Die Ereignisse sind mit einem HMAC verkettet; eine Veränderung oder Lücke in
der gespeicherten Kette wird bei der nächsten Anzeige oder beim nächsten
Eintrag erkannt. Das ist **kein vollständiger Schutz gegen Datenbank- oder
Serveradministratoren**: Insbesondere ein abgeschnittenes letztes Stück kann
ohne einen extern gesicherten Prüfstand unentdeckt bleiben. Die Audit-Prüfung
verwendet einen aus der TOTP-Schlüsseldatei abgeleiteten Schlüssel; deren
Verlust oder Austausch verhindert auch die Prüfung älterer Protokolle.
Externe Anker, Schlüsselrotation, revisionssichere Speicherung und eine von
der Schule freigegebene Aufbewahrungs-/Löschfrist sind noch nicht umgesetzt.
Das Protokoll ist daher vorerst nur für synthetische lokale Testdaten geeignet
und keine Produktivfreigabe.

Für Inventareinstellungen und das zugehörige separate Recht vorab die Daten
sichern und die folgenden additiven Migrationen ausführen:

```powershell
php bin\migrate-inventory-settings-permission.php
php bin\migrate-inventory-settings.php
```

Bestehende Konten, Rechte und Geräte bleiben erhalten. Die Migrationen sind
wiederholbar; bei einem unvollständigen Schema nach einem Fehler den Zustand
vor einem erneuten Versuch prüfen. Bei Neuinstallationen sind die Strukturen
bereits enthalten. Der Zugriff auf die Inventareinstellungen ist für
Administratoren oder Konten mit dem entsprechenden separaten Recht möglich.

Vor der Bereitstellung der erweiterten Gerätefelder bestehende Daten sichern
und die additive Migration einmalig ausführen:

```powershell
php bin\migrate-device-fields.php
```

Bestehende Geräte bleiben erhalten; neue Felder sind zunächst leer. Bei einer
neuen Installation sind sie bereits im Schema enthalten. MySQL führt die
Schemaänderung unmittelbar aus. Wenn nur einige neue Spalten gefunden werden,
bricht das Skript ab; in diesem Fall den Datenbankzustand prüfen.

Bei einer bereits initialisierten Datenbank vor der Nutzung der
Benutzerverwaltung die Daten sichern und einmalig ausführen:

```powershell
php bin\migrate-add-admin.php
```

Die Migration ergänzt das Administratorrecht ohne bestehende Rechte zu ändern.
Neue Datenbanken erhalten die Spalte direkt bei der Initialisierung. MySQL führt
die Schemaänderung unmittelbar aus; nach einem Fehler den Zustand prüfen.

## Benutzerkonten

Das Administratorkonto darf weitere Konten unter **Benutzerkonten** anlegen.
Bei bestehenden Konten kann das Recht für die
Inventareinstellungen und das 2FA-Profil geändert werden; weitere
Kontoeigenschaften noch nicht.
Benutzernamen dürfen Buchstaben, Ziffern, Punkt, Unterstrich und
Bindestrich enthalten. Passwörter benötigen 12 bis 72 Bytes. Zugangsdaten nicht
ins Repository oder in den Chat schreiben.

### Zwei-Faktor-Anmeldung

Nach dem Passwort wird bei eingerichteter oder verpflichtender 2FA ein
Authenticator-Code verlangt; vorher besteht kein Zugriff auf die Anwendung.
Alternativ kann ein einmaliger Wiederherstellungscode verwendet werden.
Nach fünf fehlgeschlagenen 2FA-Versuchen ist die Codeprüfung für 15 Minuten
gesperrt. Ein bereits verwendeter Authenticator-Code kann nicht erneut benutzt
werden; nach der Einrichtung gegebenenfalls den nächsten Code abwarten.
Bei der Einrichtung kann der lokal erzeugte QR-Code gescannt oder der
Schlüssel manuell eingegeben werden; der aktuelle App-Code bestätigt die
Einrichtung.

Administratoren können die 2FA-Pflicht für die Profile **IT-Team** und
**Lesend** einstellen und Konten einem Profil zuordnen. Eine neue Profilpflicht
greift bei der nächsten Anmeldung. Administratoren benötigen unabhängig vom
Profil immer 2FA. Konten ohne 2FA sehen einen dauerhaften Hinweis mit Link zur
Einrichtung. Die Benutzerübersicht zeigt den 2FA-Status aller Konten und warnt,
solange weniger als zwei aktive Administratorkonten 2FA eingerichtet haben.

Nach persönlicher Identitätsprüfung kann ein anderes angemeldetes
Administratorkonto die 2FA zurücksetzen. Der Reset wird mit handelndem und
betroffenem Konto sowie Zeitpunkt protokolliert, entwertet bestehende
Sitzungen und Wiederherstellungscodes und erzwingt die erneute Einrichtung.
Ein Selbst-Reset ist nicht möglich. Ein Wiederherstellungsverfahren für den
Verlust **aller** Administratorkonten beziehungsweise des Anwendungsschlüssels
ist noch nicht implementiert und muss vor Produktivbetrieb geklärt und
praktisch geprüft werden.

PowerShell-Dateien (`*.ps1`) sind durch `.gitignore` ausgeschlossen und werden
nicht mit Git übertragen. Der Installationsassistent benötigt keine solche Datei.

## Start und Tests

Im Projektverzeichnis ausführen:

```powershell
php -S 127.0.0.1:8000 -t public
```

Anschließend `http://127.0.0.1:8000/` öffnen. Das Terminal für den Server
geöffnet lassen; `Strg+C` beendet ihn. Der Prototyp verweigert Anfragen, die
nicht über den lokalen PHP-Entwicklungsserver auf Port 8000 erfolgen. Der
Entwicklungsserver darf nicht öffentlich erreichbar gemacht werden.

Die folgenden Tests prüfen den Prototyp. Der Inventartest legt ein zufällig
benanntes Testgerät und Testausgaben in `itdoku_dev` an und entfernt diese im
Anschluss:

```powershell
php tests\inventory.php
php tests\users.php
php tests\setup.php
php tests\totp.php
php tests\inventory-number.php
```

Der TOTP-Test prüft Berechnungen, Verschlüsselung und Schlüsseldatei.
Der Inventarnummerntest prüft die vorbereiteten Format- und Vergaberegeln
unabhängig von der Datenbank.
Zusätzliche Datenbanktests in `tests\two-factor.php` und `tests\audit.php`
sowie `tests\inventory-history.php` und HTTP-Integrationstests in
`tests\two-factor-http.php` und `tests\inventory-expansion.php` verlangen ausdrücklich eine separat
bereitgestellte Testdatenbank `itdoku_2fa_test` auf einem anderen lokalen Port
als 3307 und einen eigenen Benutzer `itdoku_test`. Für Datenbanktests muss das
Schema initialisiert und die Audit-Migration ausgeführt sein. Die Audit-Kette
ist an den Anwendungsschlüssel der jeweiligen Projektkopie gebunden; DB-Tests
müssen mit der Kopie ausgeführt werden, deren Schlüssel die vorhandenen
Protokolle signiert hat.
Das aktuelle Schema enthält Tabellen für die Nummernhistorie. Bei bestehenden
Datenbanken vor der Migration ein Backup erstellen und die Anwendung sowie alle
anderen Datenbankschreiber stoppen. Anschließend ergänzt
`php bin\migrate-inventory-history.php --wartungsmodus-bestaetigt` die Tabellen
und übernimmt die aktuellen Nummern bestehender Geräte. Nicht gespeicherte
frühere Nummern können nicht rekonstruiert werden. Bei einem Fehler wegen
MySQL-Schemaänderungen den Zustand vor einem erneuten Versuch prüfen.
Fehlen die Tabellen, arbeitet die bisherige Geräteverwaltung weiter, warnt
aber, dass frühere Nummern nicht geschützt sind. Die Historie erfasst derzeit
Webänderungen, nicht direkte Datenbankänderungen; direkte Änderungen vermeiden.
Für die Raumverwaltung enthält das aktuelle Schema zwei weitere Tabellen.
Bei bestehenden Datenbanken nach Backup und Stilllegen sämtlicher Schreiber
`php bin\migrate-inventory-rooms.php --wartungsmodus-bestaetigt` ausführen.
Die Migration legt nur die neuen Tabellen an und ordnet keine vorhandenen
Standorte zu. Sie verweigert einen erneuten Aufruf, wenn bereits eine der
Tabellen existiert. Da MySQL-DDL nicht transaktional ist, nach einem Fehler
ein mögliches Teilschema vor einem weiteren Versuch prüfen. Ohne Migration
bleibt die bisherige Geräteverwaltung nutzbar; Räume lassen sich noch nicht
verwalten.
Für die gemeinsame Nummernsperre nach Backup und Stilllegen sämtlicher
Schreiber `php bin\migrate-inventory-lock.php --wartungsmodus-bestaetigt`
ausführen. Eine vorhandene Sperrtabelle wird nicht überschrieben; nach einem
Fehler sind Tabelle und Sperrzeile vor einem weiteren Versuch zu prüfen.
Für die vorbereitete Positionserweiterung nach Backup und Stilllegen aller
Schreiber `php bin\migrate-inventory-expansion.php --wartungsmodus-bestaetigt`
ausführen. Nummernsperre und Historie müssen bereits eingerichtet sein. Die
Migration legt nur Tabellen an und ändert keine Gerätenummern. Bestehende
Erweiterungstabellen verhindern einen erneuten Aufruf; nach einem Fehler
wegen nicht transaktionaler MySQL-DDL ein mögliches Teilschema prüfen.
Für Status-, Zustands- und Standorteinstellungen nach Backup und Stilllegen
aller Schreiber `php bin\migrate-inventory-additional-settings.php
--wartungsmodus-bestaetigt` ausführen. Die Migration erweitert nur die
zulässigen Einstellungsarten; sie erstellt keine Einträge und verändert keine
Gerätezuordnungen. Ohne Migration bleibt die bisherige Geräteverwaltung
nutzbar. Ein unbekanntes Schema oder eine bereits ausgeführte Migration wird
abgewiesen; nach einem Fehler den Schemazustand prüfen.
`ITDOKU_2FA_TEST_CONFIG`
muss auf eine JSON-Datei mit `port` und `password` zeigen. Der Datenbanktest
benötigt das initialisierte Schema; der HTTP-Test benötigt dagegen eine leere
Datenbank, eine isolierte Projektkopie mit entsprechender Testverbindung,
Testschlüssel und Installationstoken sowie einen lokalen PHP-Testserver.
`ITDOKU_2FA_TEST_COPY` bezeichnet diese Testkopie. Der HTTP-Test verwendet
standardmäßig Port 8000; ein anderer Port kann mit `ITDOKU_2FA_TEST_PORT`
angegeben werden, wenn die lokale Portprüfung ausschließlich in der
Testkopie entsprechend angepasst wird. Diese Tests nicht gegen die
Entwicklungsdatenbank oder mit echten Zugangsdaten ausführen.
Die Tests `tests\inventory-expansion.php`, `tests\inventory-expansion-commit.php`
und `tests\inventory-lock.php` benötigen ein initialisiertes Schema und ein
leeres Inventar in der isolierten Testdatenbank. Der Commit-Test benötigt
zusätzlich ein leeres Audit-Protokoll und eine eigene Schlüsseldatei in der
Testkopie.

### Vorbereitung der TOTP-Schlüsseldatei

Diese Vorbereitung erstellt eine zufällige Schlüsseldatei außerhalb des Webverzeichnisses; der
Schlüssel wird nicht auf der Konsole ausgegeben. Zuerst das Verzeichnis
`storage` anlegen und dessen Zugriffsrechte so einschränken, dass nur der
Anwendungsdienst und berechtigte Betriebspersonen Zugriff haben. Erst nach
dieser Prüfung das zweite Kommando ausführen; die Option bestätigt die
manuelle Prüfung, das Skript prüft die ACLs nicht selbst:

```powershell
New-Item -ItemType Directory -Path storage
php bin\create-totp-key.php --zugriffsrechte-geprueft
```

Das Skript überschreibt keine vorhandene Datei. Unter Windows reichen PHPs
Dateirechte nicht aus: Die ACLs des Verzeichnisses und der Datei müssen
gesondert geprüft und eingeschränkt werden. Der Schlüssel muss getrennt von der
Datenbank geschützt gesichert werden. Ein Verlust oder Ersetzen macht damit
verschlüsselte TOTP-Geheimnisse ohne passende Sicherung unlesbar. Eine Rotation
ist noch nicht implementiert; eine vorhandene Schlüsseldatei daher nicht
einfach austauschen. `storage` ist von Git ausgeschlossen. Vor einem
Produktivbetrieb sind ein geeignetes Hosting-Secret, Zugriffsrechte, Sicherung
und Wiederherstellung praktisch zu prüfen.

Für die lokale QR-Erzeugung wird `qrcode-generator` 2.0.4 von Kazuhiko
Arase verwendet. Die mitgelieferte Bibliothek steht unter der MIT-Lizenz;
der Lizenztext liegt in `public\vendor\qrcode-generator.LICENSE.txt`.

Ein erfolgreicher Test ersetzt keine Prüfung für den Produktivbetrieb.
