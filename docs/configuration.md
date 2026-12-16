# Konfiguration

Wichtige Einstellungen und Eigenheiten im laufenden Betrieb. Alle Werte stehen in `.env` (Vorlage: `.env.example`).

## Allgemein

- Die Datenbank wird über die Variablen `DB_*` gewählt (SQLite, MySQL, PostgreSQL). SQLite läuft im WAL-Modus mit 5 s Wartezeit bei gleichzeitigen Schreibzugriffen (`DB_JOURNAL_MODE`, `DB_BUSY_TIMEOUT`, `DB_SYNCHRONOUS`); neben der Datenbankdatei liegen deshalb `-wal`- und `-shm`-Dateien, die zur Datenbank gehören
- Sitzungen, Cache und Queue nutzen standardmäßig die Datenbank (`SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION`); für die Queue läuft im Betrieb ein Worker: `php artisan queue:work`
- Der Scheduler schreibt jede Minute einen Herzschlag, den die [Gesundheitsprüfung](maintenance.md#gesundheitsprüfung) auswertet; morgens um 08:00 legt er Erinnerungen für Aufgaben in den Posteingang, die am nächsten Tag fällig sind (`php artisan reminders:send`, Uhrzeit per `SPRINT_REMINDER_TIME`), nachts um 03:30 schreibt er ein [Backup](maintenance.md#backup-und-wiederherstellung) (`php artisan sprint:backup`) und um 03:15 entfernt er gelesene Meldungen im Posteingang, die älter als 90 Tage sind (`php artisan notifications:prune`, Frist in `config/sprint.php`) und um 03:20 abgelaufene Einträge im Cache der Datenbank (`php artisan cache:prune-expired`)

## E-Mail und Tageszusammenfassung

Ohne funktionierenden Mailversand (`MAIL_*`) kommen weder Benachrichtigungen noch die Mail an neue Personen noch der Link für „Passwort vergessen“ an; dann setzt ein Administrator das Passwort unter *Personen* zurück.

- Der Posteingang liegt in der Tabelle `notifications` und wird über dieselbe Queue befüllt wie die Mails (Worker nötig)
- E-Mails brauchen einen Mailer: `MAIL_MAILER` und die übrigen `MAIL_*`-Variablen in `.env` (lokal reicht `log`, dann landen die Mails in `storage/logs`); `MAIL_FROM_ADDRESS` und `MAIL_FROM_NAME` bestimmen den Absender. Versendet wird über die Queue, ohne laufenden Worker kommt nichts an
- Das **Einhorn** beim Erledigen von Aufgaben (siehe [Funktionen](features.md)) erscheint mit der Wahrscheinlichkeit `SPRINT_CELEBRATION_CHANCE` (Standard `0.06`, also etwa jede sechzehnte Aufgabe; `0` schaltet es für alle ab).
- Die **Tageszusammenfassung** (werktags 07:30, einstellbar mit `SPRINT_DIGEST_TIME`) braucht den Scheduler: ein Cron-Eintrag, der jede Minute `php artisan schedule:run` startet, z. B. `* * * * * cd /pfad/zu/sprint && php artisan schedule:run >> /dev/null 2>&1`. Die Uhrzeit gilt in der Zeitzone der Anwendung (`APP_TIMEZONE`, in `.env.example` `Europe/Berlin`); sie bestimmt auch, was für die Tageszusammenfassung und die Erinnerungen „heute“ und „morgen“ heißt. In den Ansichten (Fälligkeits-Chip, Filter „Überfällig“ und „Diese Woche“, Zahlen der Projektkarten) zählt der Tag der Person, also ihre Zeitzone aus dem Profil, sonst `APP_TIMEZONE`; das gilt auch für *Bitte nicht stören* und Abwesenheiten. Zum Ausprobieren: `php artisan digest:send --user=anna@example.com`
- **Sommer- und Winterzeit:** Fälligkeiten und Abwesenheiten sind Kalendertage und bleiben an Umstellungstagen richtig; Kalender, Zeitleiste und Wiederholungen zählen ganze Tage. Geplante Befehle laufen pro Tag genau einmal (siehe [Backup](maintenance.md#backup-und-wiederherstellung)); Uhrzeiten zwischen 01:00 und 03:00 solltest du bei `SPRINT_DIGEST_TIME`, `SPRINT_REMINDER_TIME` und `BACKUP_TIME` vermeiden, und eine Uhrzeit, die keine ist (etwa `8.30`), ersetzt Sprint durch den Standard.
- **Zeitzone und Zeitstempel:** Zeiten mit Uhrzeit (Kommentare, Verlauf, Anhänge, Token, Passkeys) erscheinen in der Zeitzone der Person (Profil), sonst in `APP_TIMEZONE`; Daten ohne Uhrzeit (Fälligkeit, Beginn) sind Kalendertage und verschieben sich nie. Laravel speichert Zeitstempel allerdings als Uhrzeit der Anwendungs-Zeitzone ohne Offset. Mit einer Zone mit Sommerzeit wie `Europe/Berlin` ist deshalb ein Zeitstempel in der einen doppelten Stunde der Umstellung im Herbst (02:00 bis 03:00) nicht eindeutig und erscheint bis zu eine Stunde zu früh; nichts geht dabei verloren oder läuft doppelt. Wer das ausschließen will, setzt `APP_TIMEZONE=UTC` (dann müssen alle im Profil ihre Zeitzone wählen, sonst sehen sie UTC, und die Uhrzeiten der Tageszusammenfassung und der Erinnerungen zählen in UTC); eine bestehende Installation sollte nur mit umgerechneten Daten umstellen.

## Push-Benachrichtigungen

Neue Einträge im Posteingang erscheinen auf Wunsch auch als Benachrichtigung des Browsers bzw. Handys (Web Push), auch wenn Sprint geschlossen ist. Jede Person schaltet sie im Profil pro Gerät ein. Ohne Einrichtung zeigt das Profil nur einen Hinweis; alles andere läuft wie bisher.

- **Schlüssel (VAPID) erzeugen**, einmal pro Installation: `php artisan webpush:vapid --show` und die beiden Zeilen als `VAPID_PUBLIC_KEY` und `VAPID_PRIVATE_KEY` in `.env` (bzw. die Umgebung in Dokploy) eintragen. Sie weisen Sprint gegenüber den Push-Diensten von Google, Apple, Mozilla und Microsoft aus; ein Konto dort braucht es nicht. Der private Schlüssel ist geheim wie `APP_KEY`, und beide dürfen sich nicht ändern: Mit neuen Schlüsseln muss jede Person Push auf ihren Geräten neu einschalten. Optional `VAPID_SUBJECT` (eine `mailto:`-Adresse oder URL für die Push-Dienste, sonst `APP_URL`)
- **PHP-Erweiterung `gmp` oder `bcmath`** für die Verschlüsselung (im Docker-Image enthalten); fehlen beide, bleibt Push aus
- **HTTPS** (lokal genügt `localhost`) und der **Queue-Worker**: Push wird wie die Mails über die Queue verschickt
- Der Server sendet nur an die Push-Dienste der Browser (Google, Mozilla, Apple, Microsoft), nie an andere Adressen
- **iPhone und iPad** erlauben Push nur, wenn Sprint zum Home-Bildschirm hinzugefügt ist (ab iOS 16.4)
- Nachrichten gehen mit hoher Dringlichkeit (`Urgency: high`) und einem Tag Haltbarkeit raus: Android stellt sie auch zu, wenn das Handy ruht, statt sie bis zum nächsten Aufwecken zurückzuhalten. Kommen sie auf Android trotzdem erst beim Entsperren, sind meist die Benachrichtigungen des Browsers (Chrome) für die Sprint-Seite bzw. die installierte App gedrosselt, oder für den Browser ist der Akku auf „Eingeschränkt“ gestellt (Einstellungen → Apps → Chrome → Akkunutzung → „Uneingeschränkt“ oder „Optimiert“)

## Live-Updates (Reverb)

Mit [Laravel Reverb](https://laravel.com/docs/reverb) aktualisieren sich die Seiten ohne Neuladen, wenn jemand anderes etwas ändert. Ohne Reverb läuft Sprint wie bisher; es wird dann nichts gesendet und der Browser öffnet keine Verbindung.

Was live ist:

- **Liste, Board, Kalender, Zeitleiste und Statistik** eines Projekts laden neu, sobald eine Aufgabe, ein Kommentar oder ein Anhang im Projekt geändert wird (bei Massenaktionen und CSV-Import eine einzige Meldung statt einer je Aufgabe)
- **Aufgabenseite:** neue Kommentare, Anhänge und Unteraufgaben erscheinen sofort; speichert jemand anderes die Aufgabe, erscheint ein Hinweis mit „Neu laden“, ohne dass deine ungespeicherten Eingaben überschrieben werden
- **Wer ist gerade da:** Avatare im Projekt-Kopf und ein Hinweis an der Aufgabe („Anna sieht sich diese Aufgabe auch gerade an“)
- **Posteingang:** der Zähler am Posteingang in der Seitenleiste zählt sofort hoch und zeigt eine Meldung

Über den Socket gehen nur Kennungen (Projekt, Aufgabe, Art der Änderung), nie Inhalte; die Seiten holen sich die Daten selbst, mit den Rechten der jeweiligen Person. Wer ein Projekt nicht sehen darf, kann seinen Kanal nicht abonnieren.

Einrichten:

1. In `.env` eintragen (Beispielwerte stehen in `.env.example`):
   ```ini
   BROADCAST_CONNECTION=reverb
   REVERB_APP_ID=sprint
   REVERB_APP_KEY=<zufälliger Schlüssel>
   REVERB_APP_SECRET=<zufälliges Geheimnis>
   REVERB_HOST=sprint.example.com   # Adresse, unter der der Browser den Socket erreicht
   REVERB_PORT=443                  # 443 hinter einem Proxy mit TLS, lokal 8080
   REVERB_SCHEME=https              # lokal http
   REVERB_SERVER_HOST=0.0.0.0       # wo der Reverb-Prozess lauscht
   REVERB_SERVER_PORT=8080
   ```
2. Den Reverb-Server dauerhaft laufen lassen: `php artisan reverb:start` (Forge: Daemon, sonst Supervisor oder systemd; nach jedem Deployment mit `php artisan reverb:restart` neu starten)
3. Den Queue-Worker laufen lassen: die Meldungen gehen über die Queue (`queue:work`), ohne Worker kommt nichts an
4. Nach `.env`-Änderungen `php artisan config:clear` (bzw. `optimize`) und die Assets müssen nicht neu gebaut werden, die Verbindungsdaten liefert der Server zur Laufzeit

Hinter Nginx leitest du den Pfad `/app` (WebSocket) und `/apps` (Meldungen) an den Reverb-Port weiter und terminierst TLS am Proxy. Erreicht die App den Reverb-Server intern auf anderem Weg als der Browser (z. B. in Docker), stehen Host, Port und Schema dafür in `REVERB_INTERNAL_HOST`, `REVERB_INTERNAL_PORT` und `REVERB_INTERNAL_SCHEME`; die `REVERB_*`-Werte oben gelten dann nur für den Browser, ein leerer `REVERB_HOST` heißt Host der Seite ([Docker Compose](deployment-docker.md#live-updates) setzt das schon); Laravel Forge und Laravel Cloud (eigener *WebSocket-Cluster*) richten das ein. Mehrere Anwendungsserver brauchen `REVERB_SCALING_ENABLED=true` und Redis. Verbindungen nimmt Reverb nur von Seiten des Hosts aus `APP_URL` an; weitere Hosts trägst du kommagetrennt in `REVERB_ALLOWED_ORIGINS` ein.

Wenn der Reverb-Server nicht erreichbar ist, laufen die Seiten normal weiter, sie aktualisieren sich nur nicht von selbst; fehlgeschlagene Meldungen landen in `failed_jobs`.

## Anhänge

- Anhänge liegen privat auf der Standard-Disk von Laravel (`FILESYSTEM_DISK`): lokal `storage/app/private`, mit `FILESYSTEM_DISK=s3` in einem Bucket (Zugangsdaten über `AWS_*`; der S3-Adapter ist installiert). Sie müssen mit gesichert werden. Für große Dateien müssen `upload_max_filesize` und `post_max_size` in der PHP-Konfiguration (und ggf. das Limit des Webservers) mindestens 20 MB erlauben

## Anmeldung mit Google

Mit Google lassen sich Konten anmelden, registrieren und nachträglich verbinden. Die Zugangsdaten gehören in die Umgebung des Servers (`.env`, bei Dokploy die Umgebungsvariablen), ob es an ist und welche Domains sich registrieren dürfen, stellen Administratoren in der App unter **Single Sign-on** ein.

**In der Google Cloud Console** ([console.cloud.google.com](https://console.cloud.google.com)):

1. Oben ein Projekt wählen oder anlegen (Auswahl neben dem Google-Cloud-Logo → „Neues Projekt“).
2. **APIs & Dienste → OAuth-Zustimmungsbildschirm** (in der neuen Oberfläche „Google Auth Platform“ mit den Bereichen Branding, Zielgruppe, Clients und Datenzugriff; die alten Menüpfade führen dorthin): App-Name, E-Mail für Support und Entwicklerkontakt eintragen. Als Nutzertyp bei einem Google Workspace **Intern** wählen (dann kommen nur Konten der eigenen Organisation durch), sonst **Extern** und die App später **in Produktion veröffentlichen** (im Testmodus dürfen nur eingetragene Testnutzer). Die Berechtigungen `openid`, `email` und `profile` genügen, es ist nichts Sensibles dabei.
3. **APIs & Dienste → Anmeldedaten → Anmeldedaten erstellen → OAuth-Client-ID**: Anwendungstyp **Webanwendung**, einen Namen geben und unter **Autorisierte Weiterleitungs-URIs** die Adresse eintragen, die die Seite Single Sign-on in Sprint anzeigt, also `https://<deine-domain>/auth/google/callback` (genau so, mit https und ohne Schrägstrich am Ende; Sprint bildet sie aus der Adresse der Anfrage, hinter einem Proxy, der TLS beendet, braucht es also `TRUSTED_PROXIES`, sonst entsteht `http://…` und Google meldet `redirect_uri_mismatch`). „Autorisierte JavaScript-Quellen“ bleibt leer.
4. **Client-ID** und **Clientschlüssel** kopieren (Google zeigt den Clientschlüssel nur direkt nach dem Erstellen, also sofort kopieren oder herunterladen; sonst später einen neuen anlegen) und im Server als `GOOGLE_CLIENT_ID` und `GOOGLE_CLIENT_SECRET` eintragen, dann den Container neu starten. Änderungen bei Google brauchen manchmal ein paar Minuten.
5. In Sprint als Administrator **Single Sign-on** öffnen, den Schalter einschalten und unter **Erlaubte Domains** eintragen, wessen Google-Konto sich selbst registrieren darf (zum Beispiel `jaimo-solutions.com`).

Wer schon ein Konto hat, meldet sich mit Google an, wenn die Google-Adresse die seines Kontos ist und Google für diese Adresse maßgeblich ist (Konto im Workspace der Domain oder gmail.com); das Konto wird dabei verbunden. Alle anderen verbinden es im Profil unter Sicherheit, nachdem sie sich mit dem Passwort angemeldet haben, ebenso wer einen Passkey, aber keine Authenticator-App eingerichtet hat. Setzt ein Administrator ein Passwort oder die zweiten Faktoren zurück, wird auch die Verbindung zu Google gelöscht. Steht `gmail.com` auf der Liste, kann sich jede Person mit einem Gmail-Konto registrieren. Google ersetzt das Passwort, nicht den zweiten Faktor: Wer eine Authenticator-App eingerichtet hat, gibt nach Google wie nach dem Passwort ihren Code ein. Wer sich neu registriert, bekommt ein Konto ohne Administratorrechte, das kein Projekt sieht; alle Administratoren erhalten eine E-Mail, um Rechte und Projekte zu vergeben. Für die Registrierung muss die Adresse bei Google bestätigt sein, ihre Domain auf der Liste stehen und das Konto bei einer Workspace-Domain auch zu diesem Workspace gehören (ein persönliches Google-Konto mit einer Firmenadresse zählt nicht). Ohne Domain auf der Liste kann sich niemand selbst registrieren.

## MCP-Server und Passkeys

- **Sicherheits-Header** setzt die App selbst (`App\Http\Middleware\SecurityHeaders`): Einbetten nur von der eigenen Seite, Bilder nur vom eigenen Server (Bilder fremder Adressen in Markdown werden nicht geladen, damit Dritte nicht sehen, wer eine Aufgabe liest), HSTS sobald die Seite über HTTPS läuft. Hochgeladene Dateien werden in einer Sandbox ausgeliefert
- Der **MCP-Server** läuft unter `https://<host>/mcp` (Tools: `list-projects`, `list-tasks`, `get-task`, `create-task`, `update-task`, `add-comment`, `add-attachment`) und braucht kein weiteres Setup außer `php artisan migrate`. Anbinden in der Claude-App über die *Konnektoren* (eigenen Konnektor hinzufügen, Adresse `https://<host>/mcp`, keine Anmeldung wählen und den Request-Header `Authorization` mit dem Wert `Bearer <token>` senden; das ist dort eine Beta-Funktion, in Team-Tarifen gilt der Konnektor für die ganze Organisation, und Claude muss Sprint aus dem Internet erreichen) oder in Claude Code mit `claude mcp add --transport http sprint https://<host>/mcp --header "Authorization: Bearer <token>"` (beides erklärt Sprint im Profil unter *API-Zugang*; die Adresse dort baut Sprint aus der Anfrage, hinter einem Proxy, der TLS beendet, braucht es also `TRUSTED_PROXIES`, sonst steht dort `http://…`); lokal testen mit `php artisan mcp:inspector mcp`. Dateien lädt `add-attachment` hoch: bis 1 MB als Base64 im Aufruf, größere (bis 20 MB, wie in der App) über einen einmaligen, 10 Minuten gültigen Upload-Link, an den der Agent die Datei per `PUT` schickt; der Link enthält nur einen Zufallsschlüssel (Aufgabe, Person, Token und Dateiname liegen auf dem Server), gilt nur, solange die Person die Aufgabe ändern darf und der Token noch lebt, und ein misslungener Upload verbraucht ihn nicht; gesendet werden die Rohdaten im Body (`curl -T datei -H "Content-Type: application/octet-stream" "<Link>"`, nicht `-F` oder `--data`, das lehnt der Server mit 415 ab); der Token braucht Schreibrecht. Der Link nutzt die Adresse der Anfrage, hinter einem Proxy, der TLS beendet, braucht es also `TRUSTED_PROXIES`, sonst beginnt er mit `http://`. Es gelten nur API-Tokens (keine Browser-Sitzung), 120 Anfragen pro Minute und Token; beim Deaktivieren einer Person und bei jedem Passwortwechsel werden ihre Tokens gelöscht. Im Betrieb nur über HTTPS erreichbar machen, da der Token im Header übertragen wird
- **Passkeys** brauchen HTTPS (lokal reicht `localhost`) und eine korrekte `APP_URL` in `.env`: Host und Schema der Adresse, unter der die App im Browser aufgerufen wird, bestimmen, wo ein Passkey gilt. Wer die Adresse später ändert, kann bestehende Passkeys nicht mehr nutzen (Passwort und 2FA funktionieren weiter). Wer sich aussperrt, wird von einem Administrator zurückgesetzt (*Personen*); API-Tokens für den MCP-Server sind davon unabhängig

## Suche

- Der Suchindex (SQLite/FTS5) wird von der Anwendung gepflegt und von der Migration aufgebaut. Nach einem Restore oder bei Unstimmigkeiten: `php artisan search:rebuild`. Ohne FTS5 (z. B. MySQL/PostgreSQL) läuft die Suche automatisch über LIKE und braucht keinen Index

## Sprachen

- jede Person hat in ihrem Profil eine Sprache (Spalte `users.locale`, zweistelliges Kürzel wie `de`, `en`); sie bestimmt Oberfläche, E-Mails, Meldungen und Datumsformate. Besucher:innen bekommen die Sprache ihres Browsers oder wählen sie auf der Anmeldeseite. `APP_LOCALE` (Standard `en`, in `.env.example` gesetzt) ist die Voreinstellung für neue Personen und für Browser mit einer anderen Sprache. Die Konsolenbefehle (`php artisan user:create` usw.) sprechen Englisch. Mails liegen pro Sprache als eigene Vorlagen unter `resources/views/mail/<kürzel>/` (Inhalt) und `…/subjects/` (Betreff); fehlt eine Sprache, gilt Englisch. Der gemeinsame Kopf aller Mails mit Logo steht in `resources/views/vendor/mail/html/header.blade.php`; das Logo (`resources/images/mail-logo.png`) reist als eingebettetes Bild in der Mail mit, wird also auch ohne öffentlich erreichbare `APP_URL` angezeigt. Die Oberfläche nutzt englische Ausgangstexte als Schlüssel (`__('New task')`), die Übersetzungen stehen in `lang/<kürzel>.json` (für Deutsch `lang/de.json`; `lang/en.json` bleibt leer). Standard-Status und das Feld „Priorität“ neuer Projekte entstehen in der Sprache der Person, die das Projekt anlegt; bereits gespeicherte Daten (Projekt-, Status-, Tag- und Feldnamen, Aufgabentexte) werden nicht übersetzt. Eine neue Sprache braucht `lang/<kürzel>.json`, den Ordner `lang/<kürzel>/` (Laravel-Texte für Validierung, Anmeldung …), die Mail-Vorlagen und einen Eintrag in `config/sprint.php`
