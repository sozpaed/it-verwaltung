# IT-Verwaltung – lokale Entwicklung

Ein erster Prototyp für Geräteinventar. **Nur für
lokale Entwicklung und Testdaten:** Die Anwendung ist nicht für Produktivbetrieb
oder den Einsatz mit echten personenbezogenen Daten freigegeben.

## Aktueller Umfang

- Das Dashboard ist die Startseite und bietet Einstiege in die vorhandenen
  Bereiche. Die Geräteübersicht ist eine eigene Seite. Eine spätere
  Personalisierung bleibt vorgesehen.
- Die Geräteübersicht durchsucht aktuelle und frühere Inventarnummern,
  Seriennummern, Produktnamen und Modelle. Bei gelöschten Geräten zeigt die
  Suche vorhandene minimierte Historieneinträge mit Nummer und Löschzeitpunkt.
  Dafür müssen die Tabellen der Nummernhistorie eingerichtet sein.
- Nach Einrichtung der geplanten Gerätefelder und Raumverwaltung lässt sich
  die Suche mit Filtern für Bereich oder Raum, Geräteart, Charge, tatsächlichen
  Standort und Status kombinieren. Der Standortfilter berücksichtigt auch
  vorhandene Standort-Freitexte. Die übrigen Filter berücksichtigen nur
  zugeordnete Stammdaten; ältere Geräte ohne Zuordnung erscheinen dabei nicht.
  Gelöschte Geräte erscheinen bei gesetzten
  Filtern nicht, da ihre früheren Merkmale nicht mehr gespeichert sind.
- Nach Einrichtung der Löschvormerkung lassen sich Geräte mit Inventar-Lese-
  und Änderungsrecht markieren und die Markierung wieder entfernen. Gerät,
  Tickets und Lizenzzuordnungen bleiben dabei unverändert; die Änderung wird
  protokolliert. Die Übersicht und der CSV-Export zeigen die Vormerkung und
  die Übersicht kann danach filtern. Ticketzahlen erscheinen nur mit
  Ticketbearbeitungsrecht; Lizenzzuordnungen sind mit Inventar-Leserecht sichtbar.
  Endgültiges Löschen und Verschieben nach WAR oder REB sind nicht umgesetzt.
  Zubehörzuordnungen und der dafür vorgesehene Austausch bleiben offen.
- Für bestehende Datenbanken ergänzt
  `php bin\migrate-inventory-deletion-mark.php --wartungsmodus-bestaetigt`
  die Löschvormerkung. Vorher ist ein aktuelles Backup erforderlich und alle
  Datenbankschreiber müssen gestoppt sein. Bestehende Geräte bleiben zunächst
  unmarkiert. Nach einem Fehler das Schema prüfen; die Migration ist nicht
  wiederholbar.
- Die gefilterte Geräteübersicht kann mit Inventar-Leserecht und abgeschlossener
  2FA als semikolongetrennte UTF-8-CSV exportiert werden. Der Export enthält
  die angezeigten Gerätefelder einschließlich Bemerkungen, aber keine
  Lizenzschlüssel, Ausgabedaten oder Historie gelöschter Geräte. Freitextfelder
  dürfen keine Zugangsdaten oder Lizenzschlüssel enthalten. Tabellenformeln
  werden geschützt; jeder erfolgreiche Export wird protokolliert. Eine
  Zubehör-Auswahl ist mangels Zubehörzuordnungen noch nicht verfügbar.
- Geräte mit Inventarnummer und den Feldern zusätzliche Bezeichnung, Produktname,
  Kategorie, Seriennummer, Modell, Hersteller, Standort, Kaufdatum, Kaufpreis,
  Grafikkarte, Prozessor, Speicher, RAM, OS und Bemerkung anlegen und bearbeiten.
  Nach Einrichtung der Migration für Kaufangaben sind Händler und Garantieende
  zusätzlich optional erfassbar und erscheinen auch in Übersicht und CSV-Export.
  Der bisherige Zustand bleibt zusätzlich erhalten. Bei manueller Vergabe ist
  nur die Inventarnummer Pflicht; Speicher und RAM sind getrennte Freitextfelder. Der Kaufpreis wird
  inklusive Mehrwertsteuer ohne Währungsangabe mit bis zu zwei Nachkommastellen gespeichert. Der Standort
  ist der hinterlegte feste Standort. Ein Excel-Import ist noch nicht implementiert.
- Für bestehende Datenbanken ergänzt
  `php bin\migrate-inventory-purchase-fields.php --wartungsmodus-bestaetigt`
  Händler und Garantieende. Vorher ist ein aktuelles Backup erforderlich und
  alle Datenbankschreiber müssen gestoppt sein. Bestehende Geräte erhalten
  zunächst einen leeren Händler und kein Garantieende. Nach einem Fehler das
  Schema prüfen; die Migration ist nicht wiederholbar.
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
  Räume werden deaktiviert. Nach Einrichtung der vorgesehenen Migrationen
  lassen sich Bereich oder Raum einem Gerät zuordnen. Die Umstellung
  vorhandener Standort-Freitexte erfolgt weiterhin manuell.
- Vor Einrichtung der Migration für geplante Gerätefelder gilt die bisherige
  Prototypnummerierung: Inventarnummern können manuell eingegeben oder aus
  Bereich, optionaler Charge, Typ und Position erzeugt werden. Der neue
  Anlage- und Bearbeitungspfad wird erst mit den Status-/Zustands-/
  Standort- und Raummigrationen sowie
  `php bin\migrate-inventory-device-fields.php --wartungsmodus-bestaetigt`
  freigeschaltet.
- Im geplanten Nummernformat besteht die Inventarnummer aus einem drei Zeichen
  langen Bereichs- oder Raumkürzel, einer zweistelligen Charge (`01` bis `99`),
  einem zweibuchstabigen Typkennzeichen und einer mindestens dreistelligen,
  automatisch vergebenen Position. Die Position wird bei Änderungen an
  Bereich/Raum, Charge oder Geräteart möglichst beibehalten; wenn die
  Zielnummer aktuell belegt oder historisch verwendet wurde, wird eine freie
  Position vergeben. Geräteanlage, Änderung und Nummernhistorie werden
  transaktional gespeichert; frühere Nummern werden nicht erneut vergeben.
  Die Oberfläche ermöglicht für geplante Geräte die Zuordnung von Bereich oder
  Raum, Kategorie, Charge und Pflichtstatus sowie die optionale Zuordnung von
  Zustand und tatsächlichem Standort. Vorhandene Freitextwerte bleiben erhalten,
  solange kein Stammdatum ausgewählt wird.
- Bei der Neuanlage wird ein erschöpfter Positionsblock unter derselben
  Nummernsperre global erweitert; Gerätenummern, Historie, Audit-Protokoll und
  Etiketten-Wiedervorlage werden gemeinsam aktualisiert. Ungültige oder
  uneinheitliche alte Nummern blockieren die Erweiterung.
- Die Etiketten-Wiedervorlage zeigt Erweiterungsschritte und aktuelle Nummern.
  Angemeldete Konten können Einträge einzeln als erledigt markieren; dies wird
  protokolliert. Einträge gelöschter Geräte bleiben sichtbar, können aber
  nicht als etikettiert markiert werden. Das betrifft Positionserweiterungen;
  Etikettenhinweise bei jeder späteren Geräteänderung sind nicht umgesetzt.
- Zugeordnetes Zubehör wird derzeit noch nicht als Geräteverknüpfung gespeichert
  und daher bei Umzügen oder Umnummerierungen nicht mitgeführt. Diese Schritte
  bleiben aus, bis die separate Zubehörzuordnung umgesetzt ist.
- Bei vorhandener Sperrtabelle werden Geräteanlagen, Nummernänderungen und
  Nummernhistorie über eine gemeinsame Datenbanksperre serialisiert. Fehlt
  die Tabelle, läuft der bisherige Prototyp mit einem Hinweis weiter; die
  spätere Positionserweiterung darf dann nicht aktiviert werden. Direkte
  Datenbankänderungen und ältere Anwendungsversionen umgehen diese Sperre.
- Konten mit Inventar-Änderungsrecht können Geräte anlegen und bearbeiten.
- Das Inventar-Leserecht erlaubt Geräteübersicht, Suche und Gerätedetails.
  Das Änderungsrecht umfasst zusätzlich Geräteanlage, Bearbeitung und das
  Erledigen von Etiketteneinträgen; es schließt das Leserecht ein. Neue Konten
  erhalten standardmäßig keinen Inventarzugriff. Auch Administratoren benötigen
  eine ausdrücklich vergebene Inventarberechtigung.
- Ausgabe, Rücknahme und Ausgabeverlauf sind für Version 1 ausgeblendet und
  serverseitig gesperrt. Vorhandene Ausgabedaten und Rechte bleiben unverändert
  gespeichert; das Ausgaberecht kann nicht neu vergeben werden. Eine spätere
  Umsetzung für Version 2 wird gesondert entwickelt.
- Administratorkonten können im Browser weitere Konten anlegen und dabei
  Administrator- und Inventareinstellungsrecht separat vergeben.
  Das Inventareinstellungsrecht kann auch bei bestehenden Konten angepasst
  werden; Administratoren haben unabhängig davon Zugang. Inventar-Lese- und
  Änderungsrechte lassen sich ebenfalls vergeben.
  Nach Einrichtung der Lizenzberechtigungen können Administratoren das Recht
  zur Lizenzverwaltung und das Klartext-Anzeigerecht für Lizenzschlüssel
  getrennt vergeben. Auch Administratoren erhalten diese Rechte nicht
  automatisch; für eine spätere Schlüsselanzeige ist eine abgeschlossene 2FA
  erforderlich. Die Lizenzübersicht ist auf Konten mit Inventar-Leserecht
  begrenzt; Änderungen benötigen zusätzlich das Lizenzverwaltungsrecht.
  Aktive Administratorkonten können andere Konten deaktivieren; dabei werden
  alle derzeitigen Rechte entzogen und bestehende Sitzungen ungültig gemacht.
  Das eigene Konto kann nicht deaktiviert werden. Reaktivierung und endgültige
  Kontolöschung sind noch nicht verfügbar.
- Interne Tickets können nur Konten mit separat vergebenem Ticketrecht
  einsehen und bearbeiten. Jedes Ticket ist mit einem Inventarobjekt verknüpft;
  Tickets lassen sich kategorisieren, zuweisen, im Status ändern und mit
  internen Notizen ergänzen. Die Ticketübersicht zeigt die Treffer tabellarisch;
  Details und Bearbeitung werden pro Ticket über die Aktionsschaltfläche geöffnet.
  Kategorien können Ticketberechtigte pflegen. Die
  interne Liste unterstützt Suche nach Ticketnummer, Betreff, Beschreibung
  und Inventarnummer sowie Filter nach Status, Kategorie, Dringlichkeit,
  zuständiger Person, Erstellungszeitraum und Inventarobjekt; die Ergebnisse
  sind seitenweise mit 50 Tickets abrufbar. Öffentliche
  Meldungen, E-Mail, Anhänge und automatische Archivierung sind noch nicht
  umgesetzt. Deaktivierte oder archivierte Tickets sind bis zur Freigabe der
  Aufbewahrungsregeln nur lesbar.
- Die IT-Dokumentation ist auf aktive Mitglieder der festen IT-Zielgruppe
  beschränkt. Ein separates Recht steuert Erstellen und Bearbeiten;
  eingeschränkte Dokumente erfordern zusätzlich ein Leserecht und eine
  abgeschlossene 2FA. Dokumente werden als Markdown mit Typ, verantwortlicher
  Person und nächstem Prüfdatum geführt. Änderungen und Wiederherstellungen
  erzeugen unveränderliche Fassungen; frühere Inhalte werden nur nach
  derselben Dokument- und Einstufungsprüfung angezeigt. Markdown wird derzeit
  sicher als Text ausgegeben, nicht als HTML gerendert. Zugriffe auf
  eingeschränkte Dokumente und Fassungen werden protokolliert.
  Verantwortliche sehen ab 14 Tagen vor dem Prüftermin und bei Überfälligkeit
  einen Dashboard-Hinweis. Nur sie können die Prüfung bestätigen; der nächste
  Termin ist zunächst auf zwölf Monate vorgeschlagen und bleibt änderbar.
  Die Bestätigung erzeugt eine nachvollziehbare Fassung ohne Inhaltsänderung.
  Verantwortliche eingeschränkter Dokumente benötigen selbst das Leserecht;
  ihr Recht, ihre IT-Mitgliedschaft oder ihr Konto können erst nach
  Neuzuweisung aktiver Dokumente entzogen werden. Die Übersicht durchsucht
  Titel und Markdown-Inhalt und filtert nach Dokumenttyp, Prüffälligkeit und
  Archivstatus. Berechtigte können Dokumente reversibel archivieren und
  wiederherstellen; Fassungen bleiben erhalten und archivierte Dokumente sind
  schreibgeschützt. Für einzelne Fassungen gibt es eine Druckansicht, in der
  der Browser auch „Als PDF speichern“ anbieten kann. Sie erfordert
  abgeschlossene 2FA und wird protokolliert; Markdown erscheint wie in der
  Anwendung als Text. Ein Protokolleintrag belegt das Öffnen der Druckansicht,
  nicht die tatsächliche Ausgabe. Gespeicherte PDFs und Ausdrucke müssen
  entsprechend der Dokumenteinstufung geschützt werden. Dokumente können mit
  Geräten und Zubehör verknüpft werden; Anzeige und Änderung benötigen auch
  Inventar-Leserecht. In der Geräteansicht erscheinen nur Dokumente, die das
  Konto lesen darf; archivierte Dokumente sind gekennzeichnet und behalten ihre
  Verknüpfungen. Dokumente können außerdem mit internen Tickets verknüpft
  werden; dafür ist zusätzlich das Ticketrecht erforderlich. Die Ticketansicht
  zeigt nur zugängliche Dokumente. Archivierte Dokumente sowie deaktivierte
  und archivierte Tickets behalten ihre Verknüpfungen unverändert.
  Dokumente können außerdem gegenseitig verknüpft werden; angezeigt werden nur
  zugängliche Ziele. Archivierte Dokumente behalten ihre Verknüpfungen und
  verhindern Änderungen daran. Die Zielgruppe ist derzeit fest auf IT begrenzt.
  Beziehungen zu Lizenzen, eine eigenständige serverseitige
  PDF-Erzeugung und endgültige Löschung sind noch nicht umgesetzt.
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
allgemeinen Änderungen, vollständige Kontenverwaltung und ein geprüftes
Betriebskonzept. Vor einem produktiven Einsatz sind Sicherheit,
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

### Inventarzugriff für Benutzerkonten

Bei einer bereits eingerichteten Datenbank vor der Nutzung der
Inventarverwaltung die Daten sichern, die Anwendung und alle weiteren Schreiber
stoppen und die Berechtigungsmigration einmalig ausführen:

```powershell
php bin\migrate-inventory-access-permissions.php --wartungsmodus-bestaetigt
```

Bestehende Konten erhalten aus Sicherheitsgründen zunächst weder Lese- noch
Änderungsrecht. Aktive Administratorkonten vergeben beide Rechte in der
Benutzerverwaltung einzeln; das Änderungsrecht schließt das Leserecht ein.
Ohne Migration ist der Inventarzugriff serverseitig gesperrt. Neue
Installationen enthalten die Berechtigungsspalten bereits und benötigen diese
Migration nicht.

### Lizenzberechtigungen

Für bestehende Datenbanken nach Sicherung und Stilllegen der Anwendung sowie
aller weiteren Schreiber die beiden Lizenzrechte ergänzen:

```powershell
php bin\migrate-license-permissions.php --wartungsmodus-bestaetigt
```

Bestehende Konten erhalten weder Lizenzverwaltungs- noch
Lizenzschlüssel-Anzeigerecht. Administratoren vergeben die Rechte getrennt in
der Benutzerverwaltung. Die Migration ändert keine Lizenzdaten.

### Lizenzkatalog

Für eine bestehende Datenbank nach Sicherung und im Wartungsmodus die
Lizenzberechtigungen zuerst einrichten. Danach die Anwendung und alle weiteren
Datenbankschreiber stoppen und die Tabellenmigration ausführen:

```powershell
php bin\migrate-license-catalog.php --wartungsmodus-bestaetigt
```

Die Migration prüft, ob die Lizenzberechtigungen bereits vorhanden sind, und
legt Tabellen für Softwareprodukte, Lizenzbestände und Laufzeiten an. Sie
verändert keine Geräte, Benutzer oder vorhandenen Lizenzdaten. Die Migration
ist nicht wiederholbar; nach einem Fehler mit Teilschema den Datenbankzustand
prüfen, bevor ein weiterer Versuch erfolgt. Neue Datenbanken enthalten die
Tabellen bereits im initialen Schema.

Die Lizenzübersicht zeigt Metadaten nur Benutzern mit Inventar-Leserecht.
Änderungen sind aktiven Konten mit separat vergebenem Lizenzverwaltungsrecht
vorbehalten und werden im Sicherheitsprotokoll festgehalten. Lizenzschlüssel
werden im nächsten Abschnitt behandelt. Geplante und abgelaufene Laufzeiten
werden aus dem jeweils neuesten Zeitraum abgeleitet. Konfigurierte
Ablaufhinweise erscheinen im Dashboard ausgewählter Konten; E-Mail und
automatische Hintergrundaufgaben sind nicht eingerichtet.
Die Suche lässt sich mit Filtern nach Lizenzmodell, Status und Ablaufdatum
kombinieren. Beim Ablaufzeitraum sind beide Grenzen einschließlich; Bestände
ohne Ablaufdatum der neuesten Laufzeit erscheinen nur ohne Datumsfilter.
„Ablauf innerhalb von Tagen“ findet Abläufe von heute bis einschließlich des
angegebenen Tages (0 bis 9999 Tage); abgelaufene Bestände sind ausgeschlossen.
Der Filter gilt für alle Status und wird mit den anderen Filtern kombiniert.
Er versendet keine Hinweise und ersetzt keine Dashboard-Erinnerung.
„Aktiv“ umfasst auch aktive Bestände ohne erfasste Laufzeit; stillgelegte und
archivierte Bestände behalten unabhängig von der Laufzeit ihren Status.
Der Belegungsfilter zeigt bei Geräte- und Benutzerlizenzen Bestände mit
freien Plätzen, mindestens einer aktiven Zuordnung oder überschrittener
Platzzahl. Standortlizenzen sind unbegrenzt und erscheinen nur unter
„Mindestens eine Zuordnung“. Die Kategorien können sich überschneiden.
Concurrent-Lizenzen werden anhand der zuletzt manuell erfassten Belegung
ausgewertet. Ohne erfassten Wert ist die Belegung unbekannt und wird nicht
gefiltert. Installationslizenzen sowie Bestände mit noch nicht eingerichteter
Zuordnungstabelle werden nicht ausgewertet; die Übersicht weist darauf hin.

Inventar-Leseberechtigte können die mit den aktuellen Formularwerten gefilterten
Bestände als UTF-8-CSV exportieren. Enthalten sind Bestandsmetadaten, die
dauerhafte Bestands-Import-ID (nach deren Migration) und die neueste Laufzeit;
Schlüssel, Zuordnungen, Bemerkungen und frühere Laufzeiten fehlen. Der Export
erfordert eine abgeschlossene 2FA und wird protokolliert. Er ist keine
Datensicherung und keine Importvorlage.
Formelähnliche Zellwerte erhalten zum Schutz beim Öffnen in
Tabellenprogrammen ein vorangestelltes Apostroph.

### Lizenzablaufhinweise

Lizenzverwalter können für jeden nicht archivierten Bestand eine Vorlaufzeit
von 0 bis 9999 Tagen einstellen (Vorgabe 30) und aktive Anwendungskonten mit
Inventar-Leserecht als Empfänger auswählen. Hinweise erscheinen nur diesen
Konten im Dashboard. Sie berücksichtigen die neueste Laufzeit, sobald sie
begonnen hat; abgelaufene Bestände bleiben bis zur Verlängerung, Stilllegung
oder Archivierung sichtbar. E-Mail und automatische Hintergrundaufgaben sind
nicht eingerichtet.

Neue Datenbanken enthalten die beiden Reminder-Tabellen. Bei bestehenden
Datenbanken Lizenzberechtigungen und Inventarrechte migrieren, eine Sicherung
erstellen und Anwendung sowie alle weiteren Schreiber stoppen; danach einmalig:

```powershell
php bin\migrate-license-expiry-reminders.php --wartungsmodus-bestaetigt
```

Die additive Migration erstellt die Reminder- und Empfängertabellen und
verweigert Wiederholung. Nach einem Fehler den Tabellenzustand prüfen.

### Lizenzmetadaten-Erstimport

Ein Lizenzverwalter mit Inventar-Leserecht kann Produkte und Bestände über zwei
UTF-8-CSV-Dateien mit Semikolon importieren. Der Katalog muss bei der Vorschau
und beim Speichern leer sein. Wiederholungen und Ergänzungsimporte sind nicht
möglich. Nach vollständiger Prüfung zeigt die Anwendung alle Angaben zur
Bestätigung; beim Speichern werden die Dateien erneut geprüft und alle Daten
einschließlich Protokollierung gemeinsam übernommen oder zurückgerollt.
Die Vorschau ist 30 Minuten gültig. Je Datei sind höchstens 512 KiB und 250
Datensätze zulässig. Keine Lizenzschlüssel in die Dateien aufnehmen.

Neue Datenbanken enthalten je eine optionale, eindeutige und
groß-/kleinschreibungssensitive Import-ID für Produkte und Lizenzbestände.
Bei bestehenden Datenbanken vor dem Erstimport Sicherung und Wartungsmodus
sicherstellen und danach einmalig ausführen:

```powershell
php bin\migrate-license-import-ids.php --wartungsmodus-bestaetigt
```

Die Migration ergänzt nullable Spalten und eindeutige Indizes; vorhandene
Datensätze bleiben unverändert und erhalten keine automatisch erfundenen IDs.
Die IDs aus den beiden Importdateien werden dauerhaft gespeichert und stehen
für spätere Schlüsselpakete bereit. Nach Fehlern oder bei bereits teilweise
ausgeführter Migration das Schema prüfen, bevor erneut migriert wird.

Die erste Datei enthält aktive Produkte:
```csv
import_id;name;publisher
p1;Beispielsoftware;Beispielhersteller
```

Die zweite Datei referenziert die Produkt-Import-ID:
```csv
import_id;product_import_id;license_model;purchased_quantity;supplier;purchase_date;purchase_price;contract_reference;status;valid_from;expires_on;renewal_cycle
l1;p1;device;10;;;;;active;2026-01-01;2026-12-31;annual
```
Import-IDs werden dauerhaft gespeichert und sind je Datei eindeutig, 1 bis 64
Zeichen lang. Erlaubt sind Buchstaben, Ziffern, Punkt, Unterstrich und
Bindestrich; das erste Zeichen muss ein Buchstabe oder eine Ziffer sein.
Lizenzmodelle sind `device`,
`installation`, `user`, `concurrent` oder `site`; bei `site` bleibt die
Platzzahl leer, sonst ist sie eine positive ganze Zahl. Status ist `active`
oder `disabled`. Lieferant, Kaufdatum, Kaufpreis und Vertragsreferenz sind
optional. Datumsangaben verwenden `JJJJ-MM-TT`. Für eine Laufzeit sind
`valid_from` und `renewal_cycle` erforderlich; `expires_on` ist optional.
Verlängerung ist `manual`, `monthly`, `annual` oder `other`. Ohne Laufzeit
bleiben alle drei Laufzeitfelder leer. Es wird höchstens eine Laufzeit pro
Bestand importiert; Zuordnungen, Schlüssel und Bemerkungen bleiben außen vor.

### Manuelle Concurrent-Belegung

Neue Datenbanken enthalten die Tabelle bereits. Bei bestehenden Datenbanken
Lizenzberechtigungen und Katalog migrieren, eine Sicherung erstellen und
Anwendung sowie alle weiteren Schreiber stoppen; danach einmalig ausführen:

```powershell
php bin\migrate-license-concurrent-usage.php --wartungsmodus-bestaetigt
```

Die additive Migration erstellt eine Tabelle und verweigert Wiederholung.
Nach einem Fehler den Tabellenzustand prüfen. Ohne Tabelle bleibt der
Lizenzkatalog nutzbar, die Concurrent-Belegung ist nicht verfügbar.

Ein Lizenzverwalter mit Inventar-Leserecht kann eine Zahl manuell erfassen.
Ohne Eingabe ist die Belegung unbekannt, nicht null. Das ist keine
Live-Nutzungsüberwachung; der Zeitpunkt der letzten Erfassung wird angezeigt.
Überschreitungen müssen bestätigt werden; bei Änderungen des bisherigen Werts
oder der Platzzahl erfolgt eine erneute Warnung. Änderungen und das Entfernen
werden mit altem und neuem Wert im Sicherheitsprotokoll erfasst. Entfernen
setzt den Wert auf unbekannt und ist auch bei stillgelegten oder archivierten
Beständen möglich. Produkt oder Modell können bei erfasster Belegung erst nach
deren Entfernung geändert werden. Eine Reduzierung der gekauften Menge kann
nachträglich eine Überschreitung erzeugen.

### Geräte-Lizenzzuordnungen

Neue Datenbanken enthalten die Zuordnungstabelle bereits. Bei bestehenden
Datenbanken zuerst Lizenzberechtigungen und Katalog migrieren, eine Sicherung
erstellen und die Anwendung sowie alle weiteren Datenbankschreiber stoppen.
Danach einmalig ausführen:

```powershell
php bin\migrate-license-device-assignments.php --wartungsmodus-bestaetigt
```

Die additive Migration erstellt die Tabelle ohne bestehende Daten zu ändern.
Sie verweigert einen erneuten Aufruf; nach einem Fehler den Tabellenzustand
prüfen, bevor sie erneut ausgeführt wird. Ohne Migration bleibt der
Lizenzkatalog nutzbar, Gerätezuordnungen stehen noch nicht zur Verfügung.

Geräte- und Standortlizenzen werden hier unterstützt; Installations- und
Concurrent-Lizenzen folgen später. Inventar-Leseberechtigte
sehen Zuordnungen in Lizenzübersicht und Gerätedetails. Für Änderungen sind
zusätzlich Lizenzverwaltungsrechte nötig. Je Gerät und Bestand ist eine aktive
Zuordnung möglich. Die Lizenzsuche findet aktive Gerätezuordnungen anhand von
Inventarnummer oder Bezeichnung; entfernte Zuordnungen werden nicht gefunden.
Bei Gerätelizenzen wird eine überschrittene Platzzahl
vorher angezeigt und muss bestätigt werden; bei Änderungen während der
Bestätigung erfolgt eine erneute Prüfung. Standortlizenzen haben keine
begrenzte Platzzahl. Stillgelegten und archivierten Beständen können keine
Geräte neu zugeordnet werden; bestehende Zuordnungen können entfernt werden.
Geplante oder abgelaufene Laufzeiten allein verhindern die Zuordnung derzeit
nicht. Entfernte Zuordnungen bleiben mit Zeitpunkt und Benutzer historisiert;
Änderungen werden auch im Sicherheitsprotokoll festgehalten. Produkt oder
Lizenzmodell lassen sich erst nach Entfernen aller aktiven Gerätezuordnungen
ändern. Werden gekaufte Plätze nachträglich verringert, zeigt die Übersicht
eine daraus entstehende Überschreitung an.

Die Tabelle verweist auf Geräte und verhindert deren direkte Datenbanklöschung.
Ein späterer Löschablauf muss die Aufhebung der Zuordnungen und den Umgang mit
der Historie berücksichtigen; Geräte nicht direkt in der Datenbank löschen.

### Benutzer-Lizenzzuordnungen

Neue Datenbanken enthalten die Zuordnungstabelle bereits. Bei bestehenden
Datenbanken zuerst Lizenzberechtigungen und Katalog migrieren, eine Sicherung
erstellen und die Anwendung sowie alle weiteren Schreiber stoppen:

```powershell
php bin\migrate-license-user-assignments.php --wartungsmodus-bestaetigt
```

Die additive Migration legt eine Tabelle an und verweigert eine Wiederholung.
Nach einem Fehler den Tabellenzustand prüfen. Ohne Migration bleibt der
Lizenzkatalog nutzbar; Benutzerzuordnungen sind noch nicht verfügbar.

Für benutzergebundene Lizenzen werden schulische Anmeldenamen unabhängig von
Anwendungskonten gespeichert. Groß- und Kleinschreibung werden beim Vergleich
ignoriert; Akzente bleiben unterscheidbar. Aktive Zuordnungen sind suchbar,
zählen als Plätze und dürfen je Bestand nicht doppelt vorkommen. Vor einer
Überschreitung ist eine Bestätigung erforderlich; bei geänderter Platzzahl
oder Belegung wird erneut gewarnt. Stillgelegten und archivierten Beständen
können keine Benutzerkennungen neu zugeordnet werden. Entfernen bleibt möglich;
die Kennung und der Vorgang bleiben in der Historie erhalten. Änderungen werden
ohne Kennung im Sicherheitsprotokoll erfasst. Produkt und Lizenzmodell lassen
sich mit aktiven Zuordnungen nicht ändern.

Inventar-Leseberechtigte sehen die Kennungen; Änderungen erfordern zusätzlich
das Lizenzverwaltungsrecht. Kennungen können personenbezogen sein. Ein
freigegebenes Lösch- und Aufbewahrungskonzept für diese Historie fehlt noch;
bis zur Produktivfreigabe nur synthetische Testdaten verwenden.

### Lizenzschlüssel

Neue Datenbanken enthalten die Schlüsseltabelle bereits. Bei einer bestehenden
Datenbank zuerst den Lizenzkatalog migrieren, dann Anwendung und weitere
Datenbankschreiber stoppen und die additive Migration ausführen:

```powershell
php bin\migrate-license-key-storage.php --wartungsmodus-bestaetigt
```

Zum Speichern und Anzeigen müssen `ITDOKU_LICENSE_KEY_ACTIVE_VERSION` und das
passende `ITDOKU_LICENSE_KEY_V<n>` als zugriffsbeschränkte Umgebungsvariablen
beziehungsweise Hosting-Secrets gesetzt sein. Der aktive Schlüssel muss 32
Bytes (64 Hex-Zeichen) enthalten. Alte Schlüsselversionen müssen verfügbar
bleiben, solange Datensätze mit dieser Version noch entschlüsselt werden
müssen. Ohne gültige Konfiguration werden Speicherung und Anzeige mit einem
Fehler abgebrochen.

Für **lokale Tests ausschließlich mit synthetischen Daten** kann alternativ
die unten beschriebene Test-Schlüsseldatei gewählt werden. Sie ist keine
freigegebene Lösung für echte Schlüssel oder einen Hostingbetrieb.

Schlüssel werden mit AES-256-GCM verschlüsselt; der Authentifizierungskontext
bindet sie an ihren Datensatz und Lizenzbestand. Der Schlüsselwert liegt in der
Datenbank nur als Chiffretext mit Versionsnummer. Lizenzmanager dürfen Schlüssel
hinzufügen und widerrufen; Klartext wird separat nur mit Schlüsselanzeigerecht,
Inventar-Leserecht und abgeschlossener 2FA über eine nicht zwischenspeicherbare
Textantwort ausgegeben. Die exakte Schlüsselsuche benötigt dieselben Rechte,
sendet den Suchwert per POST und zeigt nur die zugehörigen Lizenzbestände, nie
den Schlüssel selbst. Erfolgreiche Anzeige, Speicherung und Widerruf werden
ohne Schlüsselwerte protokolliert. Widerruf löscht den Datensatz nicht.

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
Bei bestehenden Konten können Inventar-Lese- und Änderungsrechte, das Recht
für die Inventareinstellungen und das 2FA-Profil geändert werden; weitere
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
php tests\tickets.php
php tests\setup.php
php tests\totp.php
php tests\license-secrets.php
php tests\license-secret-file.php
php tests\licenses.php
php tests\license-catalog.php
php tests\inventory-number.php
```

Der TOTP-Test prüft Berechnungen, Verschlüsselung und Schlüsseldatei.
`tests\license-secrets.php` prüft die vorbereitete Verschlüsselung von
Lizenzschlüsseln; `tests\license-secret-file.php` prüft die Dateiquelle in
einer temporären isolierten Testkopie. `tests\licenses.php` prüft die Validierung von
Produkt-, Bestands- und Laufzeitangaben. `tests\license-catalog.php` prüft
verschlüsselte Speicherung, berechtigte Klartextanzeige, Widerruf, Suche,
Laufzeitverlauf, Berechtigungen und Archivierung in einer Transaktion. Es
benötigt die ausgeführten Lizenzberechtigungs-, Katalog- und
Schlüsseltabellenmigrationen. Bei vorhandener Zuordnungstabelle prüft es auch
die Gerätesuche. Der isolierte HTTP-Test prüft außerdem exakte
Lizenzschlüsselsuche, deren Rechte- und 2FA-Sperren sowie den protokollierten,
2FA-geschützten CSV-Export.
Die Tests `tests\license-device-assignments.php` und
`tests\license-device-race.php` benötigen ein initialisiertes Schema und die
separat bereitgestellte Testdatenbank wie unten beschrieben. Sie prüfen
Gerätezuordnungen, Warnungen und gleichzeitige Zugriffe; der Paralleltest
legt kurzzeitig eigene synthetische Daten an und entfernt sie anschließend.
`tests\license-user-assignments.php` prüft Benutzerzuordnungen transaktional;
`php tests\license-device-race.php --user` prüft parallele Benutzerzuordnungen
in derselben isolierten Testdatenbank.
Der interne Ticketbereich setzt die additive Ticketmigration und die explizite
Vergabe des Ticketrechts voraus. Für bestehende Datenbanken nach Backup und
Stilllegen aller Schreiber `php bin\migrate-ticket-module.php
--wartungsmodus-bestaetigt` ausführen. Bestehende Konten erhalten dabei kein
Ticketrecht. Die Migration wurde in der lokalen Entwicklungsdatenbank
`itdoku_dev` ausgeführt, nicht auf dem Hosting oder in einer Produktivdatenbank.
Die Vorbereitung der IT-Dokumentation ergänzt getrennte Rechte zum Bearbeiten
und zum Lesen eingeschränkter Dokumente sowie die feste Zielgruppe „IT“.
Bestehende Konten erhalten weder neue Rechte noch Gruppenmitgliedschaften.
Nach Backup und Stilllegen aller Schreiber
`php bin\migrate-documentation-access.php --wartungsmodus-bestaetigt`
ausführen. Danach ergänzt
`php bin\migrate-documentation-module.php --wartungsmodus-bestaetigt` die
Dokument-, Versions- und Zielgruppenverknüpfungstabellen. Beide Migrationen
wurden in `itdoku_dev` ausgeführt, nicht auf dem Hosting oder in einer
Produktivdatenbank. Die Modulmigration ist nicht transaktional. Die bestehende
Dokumententabelle enthält bereits den Archivzeitpunkt; für die reversible
Dokumentarchivierung ist keine zusätzliche Migration erforderlich.
Die Dokumentansichten, Markdown-Verwaltung, geschützte Versionshistorie,
Prüfhinweise, Suche/Filter sowie Archivierung und Wiederherstellung sind
implementiert. Die Druckansicht ermöglicht über den Browser auch das Speichern
als PDF; serverseitige PDF-Erzeugung und endgültige Löschung bleiben offen.
Geräteverknüpfungen sind vorbereitet; für bestehende Datenbanken nach Backup
und Stilllegen aller Schreiber
`php bin\migrate-document-device-links.php --wartungsmodus-bestaetigt`
ausführen. Ohne die Migration bleibt nur diese Funktion deaktiviert.
Für Ticketverknüpfungen nach Backup und Stilllegen aller Schreiber
`php bin\migrate-document-ticket-links.php --wartungsmodus-bestaetigt`
ausführen; Dokumentations- und Ticketmodul müssen bereits eingerichtet sein.
Die Migration wurde in `itdoku_dev` ausgeführt, nicht auf dem Hosting oder
in einer Produktivdatenbank.
Beim endgültigen Löschen eines Tickets entfernt der Fremdschlüssel dessen
Dokumentverknüpfungen; automatische Ticketlöschung ist nicht implementiert.
Für gegenseitige Dokumentverknüpfungen nach Backup und Stilllegen aller
Schreiber `php bin\migrate-document-relations.php --wartungsmodus-bestaetigt`
ausführen. Diese Migration wurde in `itdoku_dev` ausgeführt, nicht auf dem
Hosting oder in einer Produktivdatenbank.
Für Verknüpfungen zu Lizenzbeständen nach aktuellem Backup und Stilllegen
aller Schreiber `php bin\migrate-document-license-pool-links.php
--wartungsmodus-bestaetigt` ausführen. Dokumentationsmodul und Lizenzkatalog
müssen bereits eingerichtet sein. Die Migration wurde in `itdoku_dev`
ausgeführt, nicht auf dem Hosting oder in einer Produktivdatenbank.
Die Anzeige benötigt Dokument- und Inventar-Leserechte,
Änderungen zusätzlich das Dokumentationsbearbeitungsrecht; bei eingeschränkten
Dokumenten gelten das separate Leserecht und 2FA. Archivierte Dokumente und
Bestände behalten ihre Verknüpfungen schreibgeschützt; stillgelegte Bestände
bleiben verknüpfbar. Lizenzschlüssel werden nicht angezeigt. Direkte
Verknüpfungen zu Softwareprodukten benötigen nach aktuellem Backup und
Stilllegen aller Schreiber zusätzlich
`php bin\migrate-document-software-product-links.php --wartungsmodus-bestaetigt`.
Diese Migration wurde in `itdoku_dev` ausgeführt, nicht auf dem Hosting oder
in einer Produktivdatenbank. Es gelten dieselben
Dokument- und Lizenzmetadaten-Leserechte; Änderungen erfordern das
Dokumentationsbearbeitungsrecht. Auch inaktive Softwareprodukte bleiben
verknüpfbar und werden entsprechend gekennzeichnet. Bei archivierten
Dokumenten bleiben Verknüpfungen erhalten und sind schreibgeschützt.
Die Fremdschlüssel verhindern eine ungeregelte Löschung verknüpfter Geräte
oder Dokumente; ein abgestimmter Löschablauf ist noch nicht umgesetzt.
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
`tests\tickets-database.php` verwendet dieselbe isolierte Testdatenbank und
prüft Ticketanlage, Berechtigung, Suche/Filter, Status-/Zuständigkeitsänderung,
Wiedereröffnung abgeschlossener Tickets, Notizen sowie den Schreibschutz
archivierter Tickets. Es benötigt die
Ticketmigration; alle Testdaten werden transaktional zurückgerollt. Aufruf:
`php tests\tickets-database.php`.
`tests\documentation.php` prüft die Eingabevalidierung ohne Datenbank;
`tests\documentation-database.php` prüft Berechtigungsgrenzen, Versionshistorie,
Wiederherstellung, Archivierung und erneute Aktivierung, 14-Tage-Prüfhinweise
und die Bestätigung durch die verantwortliche Person in derselben isolierten
Testdatenbank. Geräteverknüpfungen werden geprüft, wenn ihre Migration
vorhanden ist. Der DB-Test benötigt beide Dokumentationsmigrationen und rollt
alle Testdaten zurück.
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
Für die Zuordnung dieser Stammdaten zu Geräten sowie die geplante automatische
Inventarnummer nach Bereich oder Raum, Charge und Typ müssen zuerst die
Status-/Zustands-/Standort- und Raummigrationen eingerichtet sein. Danach
`php bin\migrate-inventory-device-fields.php --wartungsmodus-bestaetigt`
ausführen. Bestehende Geräte und Freitextwerte bleiben erhalten; neue
Zuordnungsfelder bleiben für Altgeräte leer. Erst danach wird die neue
Geräteanlage mit Pflichtstatus, Charge `01` bis `99` und automatisch
vergebener Nummer freigeschaltet. Bei der Bearbeitung lassen sich Bereich oder
Raum, Kategorie, Charge, Pflichtstatus und optionale Zustand-/Standort-Stammdaten
zuordnen. Änderungen an Bereich oder Raum, Charge oder Typ passen die Nummer
automatisch an; die Position bleibt möglichst erhalten und Konflikte werden
durch eine freie Position gelöst und angezeigt. Altgeräte ohne Stammdaten
müssen zunächst passend zugeordnet werden. Zubehörverknüpfungen und deren
gekoppelte Umnummerierung sind noch nicht umgesetzt.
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
Den HTTP-Test aus der Testkopie ausführen, damit direkte Datenbankzugriffe
denselben Audit-Schlüssel wie der Testserver verwenden. Für die
Lizenzschlüsseltests benötigt der Testserver zusätzlich eine eigene,
zufällig erzeugte Testkonfiguration für `ITDOKU_LICENSE_KEY_ACTIVE_VERSION`
und `ITDOKU_LICENSE_KEY_V1`. Der Test prüft Speicherung, Zugriffsschutz,
Antwort-Header, Widerruf und Protokollierung über HTTP. Er prüft außerdem
Zugriffsschutz, Fassungswahl und Protokollierung der Dokument-Druckansicht
sowie Geräte-, Ticket- und Dokumentverknüpfungen und deren Berechtigungen
und Archivierung, einschließlich Lizenzbestands- und Softwareproduktverknüpfungen.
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

### Verschlüsselung und Schlüsselkonfiguration

AES-256-GCM ist für die Speicherung von Lizenzschlüsseln implementiert. Das
Verschlüsselungsmaterial wird nicht in der Datenbank oder im Repository
gespeichert: Die Verschlüsselungsfunktion liest eine aktive Schlüsselversion
aus `ITDOKU_LICENSE_KEY_ACTIVE_VERSION` und den passenden
32-Byte-Schlüssel als 64-stellige Hex-Zeichenfolge aus
`ITDOKU_LICENSE_KEY_V<n>`, zum Beispiel Version `1` aus
`ITDOKU_LICENSE_KEY_V1`. Diese Werte müssen als zugriffsgeschützte
Umgebungsvariablen beziehungsweise Hosting-Secrets bereitgestellt werden. Ohne
gültigen aktiven Schlüssel schlagen Speicherung und Anzeige ausdrücklich fehl.
Rotation und Wiederherstellung sind noch nicht automatisiert. Schlüssel
niemals in Git, Datenbank-Konfiguration, Protokolle oder Sammel-Exporte
schreiben.

#### Testweise Schlüsseldatei

Für lokale Tests mit ausschließlich synthetischen Lizenzdaten kann im
zurückgegebenen Array der lokalen `config.php` zusätzlich
`'LICENSE_KEY_SOURCE' => 'test_file'` gesetzt werden. Dann liest die Anwendung
statt der Umgebungsvariablen `storage/license-keys-test.json` außerhalb von
`public`. Die Auswahl ist ausdrücklich: Bei fehlender oder fehlerhafter Datei
erfolgt kein Rückfall auf Umgebungsvariablen. Ohne diese Einstellung bleibt das
bisherige Verhalten unverändert. Die Testquelle ist auf PHP-CLI und den
lokalen PHP-Entwicklungsserver beschränkt.

Beispiel für **Testdaten**, nicht für echte Schlüssel:

```json
{"active_version":1,"keys":{"1":"0000000000000000000000000000000000000000000000000000000000000000"}}
```

In einer isolierten Testkopie lässt sich die Datei mit diesem Beispiel unter
`storage/license-keys-test.json` anlegen. Die aktive Version und alle zum
Entschlüsseln benötigten früheren Versionen müssen vorhanden sein. Das Beispiel
ist öffentlich bekannt und darf niemals für echte Lizenzdaten verwendet
werden. `php tests\license-secret-file.php` erzeugt und entfernt seine eigene
isolierte Testkopie und verändert keine vorhandene Konfiguration.

Für den Produktivbetrieb sind insbesondere das tatsächliche Webverzeichnis,
PHP-Benutzer und Dateirechte, mögliche Zugriffe anderer Anwendungen und
Hosting-Backups sowie getrennte Sicherung und Wiederherstellung ungeklärt.
Eine `.htaccess` kann nur HTTP-Zugriffe beschränken, soweit der Webserver sie
berücksichtigt; sie schützt nicht vor Dateizugriffen anderer Prozesse. Echte
Lizenzschlüssel deshalb nicht mit der Testdatei speichern.

Für die lokale QR-Erzeugung wird `qrcode-generator` 2.0.4 von Kazuhiko
Arase verwendet. Die mitgelieferte Bibliothek steht unter der MIT-Lizenz;
der Lizenztext liegt in `public\vendor\qrcode-generator.LICENSE.txt`.

Ein erfolgreicher Test ersetzt keine Prüfung für den Produktivbetrieb.
