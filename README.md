# ClaudyCMS

Ein dateibasiertes Website-CMS in PHP: ohne Datenbank, ohne Build-Schritt, ohne Composer. Inhalte liegen als Markdown-Dateien im Ordner `content/`, die Installation besteht aus einem FTP-Upload und einem Formular.

ClaudyCMS ist Open Source (MIT). Es gibt keine Bezahlvariante und kein Lizenz-Gating, die KI-Anbindung ist Teil des Kerns.

## Für wen

Für Portfolio-Seiten, kleine Unternehmens- und Freelancer-Websites und alle Projekte, bei denen Einfachheit und Kontrolle über den eigenen Content wichtiger sind als ein großer Plugin-Baukasten. Das System läuft auf klassischem Shared Hosting.

## Funktionen

- **Markdown mit Frontmatter.** Seiten sind `.md`-Dateien mit Metadaten (Titel, Beschreibung, Slug, Navigation, Robots, Canonical, Open Graph). Der Markdown-Parser ist eingebaut.
- **Hierarchische Navigation.** Unterordner in `content/` erzeugen verschachtelte URLs und Dropdown-Menüs.
- **Admin-Backend** unter `/admin.php`: Seiten anlegen, bearbeiten, veröffentlichen, als Entwurf speichern und löschen, Seitenliste mit Sortierung und Filter, Medienverwaltung, Live-Vorschau.
- **Kategorien** für Seiten, mit dem Shortcode `[category-list category="slug"]`, der alle Seiten einer Kategorie verlinkt.
- **Landingpages** mit eigenem HTML statt Markdown.
- **Design** über Design-Tokens (Farben, Schriften, Layout) und freies CSS, ohne Dateien zu bearbeiten.
- **Redirects** (301) mit Schutz davor, bestehende Seiten zu verdecken.
- **SEO:** Sitemap, `robots.txt`, Canonical, Open Graph und Twitter Cards, Search-Console-Verifizierung, Lazy Loading für Bilder, eigene 404-Seite.
- **Benutzer und Rollen:** Admin und Content Creator, Einladung per Mail, Passwort-Reset, Zwei-Faktor-Anmeldung per App.
- **Kontaktformular** mit SMTP-Versand (PHPMailer).
- **Eigene Schriften:** Im Admin die ZIP von Google Fonts oder einzelne `.woff2`- und `.ttf`-Dateien hochladen und für Überschriften, Fließtext und Seitenname auswählen.
- **Datenschutz:** selbst gehostete Schriftarten, kein externes Tracking.
- **KI-Anbindung (MCP).** Über `mcp.php` kann ein MCP-fähiger Client wie Claude Seiten, Kategorien, Bilder, Design und Redirects pflegen. SVG-Grafiken aus dem Chat speichert er als Datei und bindet sie in Artikel ein. Der Zugang läuft über einen personengebundenen Connector-Token. Änderungen der KI landen standardmäßig als Entwurf, die Vorversion wird unter `content/.history/` gesichert, Schreibzugriffe sind ratenbegrenzt.
- **REST-API** unter `api.php` für externe Clients (Bearer-Token).
- **Erweiterungen:** Eigener Code kann sich über `extensions/<name>/bootstrap.php` an zwei Haken (`before_routing`, `page_content`) einhängen.

## Sicherheit

Passwort-Hashing mit bcrypt, CSRF-Schutz auf allen Formularen, Schutz vor Session Fixation, Brute-Force-Schutz (je Sitzung, IP und Konto), Zwei-Faktor-Anmeldung, erneute Bestätigung vor kritischen Admin-Aktionen, Protokoll und Info-Mails bei Änderungen an Zugängen, Path-Traversal-Schutz, Dateiendungs-Whitelist, Bildprüfung über den tatsächlichen Dateiinhalt, Positivliste für SVG und ein Admin-Bereich ohne `'unsafe-inline'` in der Content-Security-Policy. Schwachstellen bitte wie in [SECURITY.md](SECURITY.md) beschrieben melden.

## Installation

Voraussetzungen: PHP 8.1 oder neuer, Apache mit `mod_rewrite` (nginx mit entsprechender Konfiguration geht auch), keine Datenbank. Für den ZIP-Import von Schriften und das Update per ZIP zusätzlich die PHP-Erweiterung `zip`, alles andere läuft ohne sie.

1. Alle Dateien auf den Webserver hochladen. Die Ordner `config/`, `content/`, `assets/images/` und `assets/user-fonts/` müssen für PHP beschreibbar sein.
2. `https://deine-domain.tld/install.php` aufrufen. Das Formular legt `config/config.php` und den ersten Admin-Account an.
3. `install.php` vom Server löschen. Der Abschlussbildschirm weist darauf hin.
4. Unter `/admin.php` anmelden.

Wer lieber von Hand konfiguriert: `config/config.example.php` nach `config/config.php` kopieren und die Werte anpassen. Die Datei `config/config.php` enthält Zugangsdaten und gehört nie ins Repository.

## Updates

ClaudyCMS aktualisiert sich nicht selbst und lädt nichts herunter. Neue Versionen erscheinen als [GitHub-Releases](../../releases). Vor jedem Update ein Backup anlegen. Es gibt zwei Wege.

**Per FTP:** Die Dateien des Releases über die bestehende Installation kopieren und dabei `config/`, `content/`, `assets/images/`, `assets/user-fonts/`, `assets/branding/`, `assets/avatars/` und `extensions/` weder überschreiben noch löschen. `install.php` nicht wieder hochladen. Manche Programme ersetzen beim Kopieren ganze Ordner: Dann gingen eigene Schriften verloren. Ältere Dateien, die in einer neuen Version weggefallen sind, bleiben liegen und können von Hand gelöscht werden.

**Per ZIP im Admin:** Unter „Einstellungen“ → „Update“ die Release-ZIP hochladen. Das CMS prüft sie, sichert die Dateien, die es ersetzt, und tauscht nur Programmdateien aus. Inhalte, Einstellungen, Bilder, eigene Schriften, Design und Erweiterungen bleiben unverändert. Schlägt das Kopieren fehl, spielt es die Sicherung automatisch zurück. Die Sicherung des letzten Updates lässt sich dort auch von Hand wiederherstellen.

Mit diesem Weg ließe sich PHP-Code auf den Server bringen. Deshalb ist er aus, bis in `config/config.php` diese Zeile steht:

```php
'update_upload_enabled' => true,
```

Die Zeile lässt sich nur per FTP setzen, nicht im Admin und nicht über die KI-Anbindung. Ein übernommener Admin-Zugang allein reicht also nicht. Zum Einspielen ist außerdem das aktuelle Passwort nötig, bei eingeschalteter Zwei-Faktor-Anmeldung auch ein Code. Gebraucht wird die PHP-Erweiterung `zip`.

**Hinweis auf neue Versionen:** Höchstens einmal am Tag fragt das CMS beim Aufruf des Admins bei der GitHub-API nach dem neuesten Release. Ist es neuer als die installierte Version, sehen Admins oben einen Hinweis mit Link zu den Änderungen, bei Sicherheitsupdates rot. Content Creator sehen nichts. Dabei erfährt GitHub die IP-Adresse des Servers und den Zeitpunkt der Anfrage, sonst nichts: keine Domain, keine Version, keine Daten über Inhalte oder Besucher. Heruntergeladen wird nichts. Ist GitHub nicht erreichbar, gibt es keinen Hinweis, und der nächste Versuch kommt nach einer Stunde. Wer nicht warten will, klickt unter „Einstellungen“ → „Update“ auf „Jetzt prüfen“. Abschalten lässt sich die Prüfung unter „Einstellungen“ → „Update-Prüfung“. Sie braucht `allow_url_fopen` und die PHP-Erweiterung `openssl`, fehlt eines davon, bleibt der Hinweis einfach aus.

## Eigene Schriften

Unter „Website & SEO“ → „Schriften“ (nur Admin):

1. **ZIP importieren:** Die ZIP von [Google Fonts](https://fonts.google.com) unverändert hochladen, auch mit mehreren Familien. Name, Stärke und Stil kommen aus den Dateien, der Lizenztext wird mitgespeichert. Gibt es variable Dateien, ersetzen sie die passenden Einzelschnitte.
2. **Oder einzeln hochladen:** `.woff2` oder `.ttf` mit Name, Stärke und Stil.
3. **Auswählen:** für Überschriften (gilt auch für die Navigation), Fließtext und Seitenname. Regeln in `custom.css` haben Vorrang.

Wie groß ein Upload sein darf, bestimmen `upload_max_filesize` und `post_max_size` des Servers. Der Admin zeigt den Wert an. Je Schriftdatei gilt zusätzlich eine Grenze von 2 MB. Die Dateien liefert dein eigener Server aus, beim Seitenaufruf entsteht keine Verbindung zu Google. Prüfe, ob die Lizenz einer Schrift diese Nutzung erlaubt.

Die KI-Anbindung kann installierte Schriften für Überschriften und Fließtext auswählen, aber keine installieren oder löschen.

## Zwei-Faktor-Anmeldung

Jeder Benutzer kann sie für sich unter „Mein Profil“ einschalten. Danach fragt das CMS beim Anmelden zusätzlich nach einem Code aus einer Authenticator-App (TOTP, zum Beispiel Google Authenticator oder 1Password). Den QR-Code erzeugt der eigene Server, es ist kein fremder Dienst beteiligt. Auf Wunsch merkt sich das CMS ein Gerät für 30 Tage. Auch nach „Passwort vergessen“ ist der Code nötig. Die Uhr des Servers muss stimmen, sonst passen die Codes nicht.

**Handy verloren:**

1. Bei der Einrichtung zeigt das CMS zehn Notfallcodes. Jeder gilt einmal anstelle des App-Codes.
2. Ein anderer Admin kann die Zwei-Faktor-Anmeldung unter „Benutzer“ zurücksetzen.
3. Geht beides nicht, per FTP diese Zeile in `config/config.php` eintragen:

```php
'two_factor_bypass' => true,
```

Damit reicht für alle Benutzer wieder das Passwort. Anmelden, unter „Mein Profil“ die Zwei-Faktor-Anmeldung ausschalten und die Zeile wieder entfernen. Solange sie gesetzt ist, sehen Admins eine Warnung.

Die KI-Anbindung und die REST-API nutzen eigene Token und fragen nicht nach einem Code.

## KI-Anbindung einrichten

1. Im Admin unter „Mein Profil" die eigene Connector-URL erzeugen. Der Token gehört zu deinem Benutzerkonto, die Rolle bestimmt, was die KI darf.
2. Die angezeigte Connector-URL in den MCP-Client eintragen. Bei Claude: Einstellungen, Connectors, benutzerdefinierten Connector hinzufügen.
3. Mit „Liste alle Seiten meiner Website auf." testen.

Unter „KI-Anbindung" findest du außerdem die Schritt-für-Schritt-Anleitung und stellst ein, ob Änderungen der KI als Entwurf gespeichert (Standard) oder sofort veröffentlicht werden. Ein Token lässt sich jederzeit neu erzeugen, die alte URL ist dann sofort ungültig.

## Projektstruktur

```
ClaudyCMS/
├── index.php          Frontend: Routing, Markdown, HTML-Ausgabe, Kontaktformular
├── admin.php          Admin-Backend (Bootstrap, Dispatch, Views)
├── api.php            REST-API
├── mcp.php            MCP-Server für die KI-Anbindung
├── install.php        Installationsroutine (nach der Installation löschen)
├── lib/
│   ├── content.php    Frontmatter, Pfad-Validierung, Seiten-CRUD, Historie
│   ├── security.php   Session, CSRF, Rate-Limiting, Security-Header
│   ├── users.php      Benutzer, Rollen, Token
│   ├── two-factor.php, qr.php   Zwei-Faktor-Anmeldung und QR-Code
│   ├── media.php, styles.php, redirects.php, categories.php, branding.php
│   ├── fonts.php, font-zip.php   Eigene Schriften und ZIP-Import
│   ├── update.php     Update per ZIP-Upload im Admin
│   ├── update-check.php   Hinweis auf neue Versionen
│   ├── enums.php      Rollen, Status und weitere feste Wertebereiche
│   ├── admin/         POST-Handler des Admin-Backends
│   ├── views/         Templates (Admin und Anmeldung)
│   └── phpmailer/     SMTP-Versand
├── config/            config.example.php, zur Laufzeit config.php, users.json und audit.jsonl (Protokoll)
├── content/           Markdown-Seiten
├── assets/            style.css, core.css, admin.css, Schriftarten, Bilder
├── extensions/        optionale Erweiterungen
└── tests/             Testskripte
```

## Inhalte

Für eine neue Seite genügt eine `.md`-Datei in `content/`. Unterordner erzeugen verschachtelte URLs: `content/work/projekt.md` ergibt `/work/projekt`.

```yaml
---
title: "Seitentitel"           # <title>-Tag
description: "Beschreibung"    # Meta-Description
slug: "about"                  # URL-Pfad
navLabel: "Über uns"           # Text im Menü (weglassen = nicht im Menü)
order: 1                       # Reihenfolge im Menü
heading: "Über uns"            # sichtbare H1
robots: "index, follow"
categories: "seo, wordpress"   # Kategorie-Slugs, kommagetrennt
---
```

## Tests

Es gibt keinen Composer und kein Testframework. Die Testskripte starten einen eigenen PHP-Server mit einer Wegwerf-Kopie und lassen deine Inhalte unberührt:

```
for t in tests/*.php; do php "$t" || exit 1; done
```

Jedes Skript beendet sich mit Exit-Code 0 (grün) oder 1.

## Mitmachen

Siehe [CONTRIBUTING.md](CONTRIBUTING.md). Fehler und Wünsche gehören in die Issues.

## Drittkomponenten

- [PHPMailer](https://github.com/PHPMailer/PHPMailer) (`lib/phpmailer/`) unter der LGPL 2.1, siehe [lib/phpmailer/LICENSE](lib/phpmailer/LICENSE).
- Die Schriften League Spartan und Quicksand (`assets/fonts/`) unter der SIL Open Font License 1.1, siehe [assets/fonts/LICENSE.md](assets/fonts/LICENSE.md).

## Hinweis

ClaudyCMS ist ein eigenständiges Projekt und steht in keiner Verbindung zu Anthropic oder Claude. „Claude" ist eine Marke von Anthropic und wird hier nur beschreibend für die MCP-Kompatibilität genannt.

## Lizenz

[MIT](LICENSE)
