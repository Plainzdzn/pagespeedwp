# CLAUDE.md – WebP-Umwandler

WordPress-Plugin, das PNG/JPG in der Mediathek **1:1 durch WebP ersetzt, mit derselben Attachment-ID**, alle Verweise in der Datenbank mitzieht und danach ohne Rückstände entfernt werden kann. Für PageSpeed-Optimierung von Elementor-Seiten (Niovo Web Studios, Hosting meist Raidboxes). Vollständige Anforderungen: [`docs/BRIEFING.md`](docs/BRIEFING.md).

## Jede Sitzung so beginnen

1. Diese Datei lesen.
2. Die obersten 3 Einträge in [`docs/HANDOFF.md`](docs/HANDOFF.md) lesen. Einträge „(Claude Chat)“ sind Vorgaben aus der Planung und gelten.
3. Bei Architekturfragen [`docs/DECISIONS.md`](docs/DECISIONS.md) prüfen.

Nach jeder Sitzung: neuen Eintrag **oben** in `docs/HANDOFF.md` (Format steht dort), Uhrzeit in Europe/Berlin. Nach jedem Meilenstein: Pull Request, CI grün, selbst nach `main` mergen und weitermachen (ADR-014, Felix 2026-10-09).

## Kennungen

| Was | Wert |
|---|---|
| Plugin-Slug / Text-Domain | `akuma-webp-umwandler` |
| Prefix (Funktionen, Optionen, Hooks) | `akwu_` |
| PHP-Namespace | `Akuma\WebpUmwandler` |
| Log-Tabelle | `{$wpdb->prefix}akwu_log` |
| Capability | `manage_options` |
| WP-CLI | `wp akwu scan\|convert\|report\|rollback\|purge-originals` |

## Architektur (Stand 1.2.2)

- `akuma-webp-umwandler.php` – Bootstrap, Konstanten (`AKWU_VERSION`, `AKWU_DIR`, `AKWU_URL`), eigener Autoloader (keine Composer-Laufzeitabhängigkeit).
- `includes/` – Kernklassen:
  - `Scanner` (Phasen inventory → usage → theme → estimate → finalize, Stand in Option `akwu_scan`), `Inventory`, `Usage_Finder`, `Estimator`, `Scan_Result` (Lesezugriff für UI und CLI).
  - `Url_Matcher` (URLs finden und ersetzen, ADR-015), `Attachment_Files` (Dateien eines Anhangs), `Encoder` + `Imagick_Webp_Editor` (WebP erzeugen), `Png_Info`, `Settings` (Option `akwu_settings`), `Lock` (Sperre `akwu_lock`).
  - Eingänge: `Admin` (Menü, neun Seiten, Assets), `Rest_Controller` (`akwu/v1`), `Cli` (`wp akwu …`). Admin-UI und WP-CLI rufen **dieselben** Kernklassen auf, keine Logik in Controllern.
  - `System_Check`, `Conflict_Detector`, `Format` (deutsche Zahlen), `View`, `Icons`, `Plugin`.
  - Umwandlung: `Conversion` (Lauf in Option `akwu_run`, Phasen convert → finalize → verify → done, ADR-020/021), `Converter` (ein Anhang, gleiche ID, ADR-018), `Url_Map` (alte → neue Pfade je Größenname), `Replacer` (Verweise in Posts, Postmeta, Termmeta, Optionen), `Value_Replacer` (Text, serialisiert, JSON, ADR-019), `Cache_Purger`, `Rollback`, `Log_Table` (`{prefix}akwu_log`), `Run_Presenter` (Texte und HTML für Seite, REST und Admin-Leiste).
  - Nach der Umwandlung: `Report` (Bericht über alle Läufe, CSV, ADR-022), `Job` (Rückgängig und Originale löschen in Schritten, Option `akwu_job`, ADR-023), `Originals` (alte Dateien löschen, auch beim Löschen eines Bilds, ADR-024), `Verifier` (Gegenprobe nach der Umwandlung und vor dem Löschen).
  - `PageSpeed` (optional, PageSpeed Insights API, ADR-025).
  - Ab 1.2.2: `Estimator::loses_lcp()` (fast leere Overlays nicht umwandeln) und `Estimator::compare_sizes()` (Ersparnis nur über vorhandene Größen), ADR-042.
  - Ab 1.2.0: `Header_Images` (Bilder der Kopfzeilen-Vorlagen sofort laden, Option `akwu_header_images`) und `Fix_File` (eigene Datei `mu-plugins/akuma-pagespeed-fixes.php`, wirkt ohne das Plugin weiter, ADR-040). Einzige Stelle mit Laufzeitlogik, nur auf Knopfdruck unter „Ladeverhalten“.
  - Ab 1.1.5: Auch das erste Speichern nur in eine neue eigene Zieldatei, Formatfilter vorab geprüft, Ergebnis über `Webp_Info` geprüft (ADR-039).
  - Ab 1.1.4: `Webp_Info` (Kopf und Chunks einer WebP-Datei prüfen), `Encoder::save_webp()` hält die gewählte Qualität für genau ein `save()` fest, die zweite PNG-Fassung kommt nur aus einer eigenen Zwischendatei (ADR-038). Ab 1.1.3: `Png_Info::imagick_opaque()`, Einstellung `png_transparent` (ADR-037).
  - Ab 1.1.2: Fingerabdruck je erzeugter Datei in `new_hashes` (Tabelle Version 2, ADR-035), Löschschutz ohne Zeitfenster (ADR-036).
  - Ab 1.1.1: `Aliases::before_delete()` / `keep_shared()` (Löschschutz gemeinsamer Dateien, ADR-031), `Rollback::drift()` (Rückgängig nur aus dem erwarteten Zustand, ADR-032).
  - Ab 1.1.0: `Aliases` (Anhänge mit gemeinsamer Datei gehen als Gruppe, ADR-028), `Attachment_Files::real_kind()` und `Inventory::real()` (HEIC-Einträge nach Dateiinhalt, ADR-027), `Embeds` (Matterport-Tour erst bei Bedarf laden, Option `akwu_embeds`, ADR-029).
- `includes/views/` – Templates, eingebunden über `View::render( $name, $data )`. Im Template steht nur `$data` bereit. Variablen dort nicht wie WP-Globals benennen (`$page`, `$pages`, `$paged`, `$title`, `$status`, `$link`, `$totals`, `$per_page` …), PHPCS meldet das.
- `assets/` – `admin.css` (Design-Tokens als CSS-Variablen unter `.akwu`), `admin.js` (Vanilla JS, REST mit Nonce), `fonts/` (Outfit 500, Inter 400/500/600, WOFF2, OFL).
- `uninstall.php` – löscht nur `akwu_*`-Optionen, Transients und die Log-Tabelle, nie Bilder.
- `languages/` – POT-Datei. Die Texte im Code sind deutsch (ADR-010).
- `design/` – Referenz-Mockups, siehe `design/README.md`.
- `tests/unit/` – PHPUnit ohne WordPress, `tests/seed/seed.php` – Testdaten, `tests/integration/` – Rundlauf, Originale löschen, HEIC und gemeinsame Dateien, Einbettungen, Bilder der Kopfzeile in der Testinstallation (läuft auch mit SQLite).
- `bin/setup-env.sh` – Testinstallation in der Cloud-Sitzung, `bin/screenshots.cjs` – Screenshots aller Seiten und Mockups, `bin/build-zip.sh` – installierbare ZIP.

## Harte Regeln

- Nie Dateien überschreiben oder löschen, bevor der Rollback-Zustand gesichert ist.
- Kein Rewrite-/`.htaccess`-Ansatz, keine dauerhafte Auslieferungslogik. Nach Deinstallation bleibt der Zustand. Ausnahme nur über die Fix-Datei (ADR-040, Fixer-Briefing §5): auf Knopfdruck, eigene Datei, zurücknehmbar.
- Fundstellen, die das Briefing als Warnung führt (Theme-Dateien, Code-Snippets-Tabelle, Customizer-CSS, Custom CSS in Elementor), nur listen, nie ändern, auch wenn sie technisch in der Datenbank liegen.
- `guid` nie anfassen. Serialisierte Daten nie per SQL-`REPLACE()`, `_elementor_data` nur als JSON.
- Keine erfundenen Plugin-APIs. Was nicht im Quellcode des Fremd-Plugins verifiziert ist: TODO in `docs/HANDOFF.md` und Rückfrage.
- Keine externen Requests aus dem Admin außer der optionalen PageSpeed-API. Kein Google-Fonts-CDN.
- Multisite: sauber abbrechen mit Hinweis.
- Vor Abweichungen von Anforderungen nachfragen.

## Konventionen

- WordPress Coding Standards (PHPCS, WPCS 3), keine Fehler. Dateinamen nach WPCS: `Akuma\WebpUmwandler\Scanner` → `includes/class-scanner.php`, `Cache_Purger` → `class-cache-purger.php` (WP-Klassennamen mit Unterstrich).
- PHP-Syntax kompatibel zu 7.4 (keine `match`, Enums, Union-Types, Named Arguments, `readonly`), muss auf 8.1–8.3 laufen. WordPress ≥ 6.0.
- Alle Strings deutsch direkt in `__()` und Co. mit Text-Domain `akuma-webp-umwandler`, keine .po-Dateien (ADR-010). Ruhig und kurz, keine Ausrufezeichen, keine Emojis. Zahlen und Größen über `Format`.
- Jeder AJAX-/REST-Aufruf: Capability-Prüfung und Nonce.
- Plugin-CSS nur innerhalb des Plugin-Wrappers, Assets nur auf Plugin-Seiten laden. WP-Rahmen bleibt Standard.
- Farben: Grün `#1c805d`, dunkel `#176247`, Headline-Akzent `#408062`, Überschriften `#263730`, Text `#53615a`, Linien `#dde0de` / `#e1e4e2`, Flächen `#f8f9f9`. Outfit 500 (letter-spacing −0.03em) für Überschriften, Inter für Text.

## Testen

```bash
composer install                 # Dev-Tools (PHPUnit, PHPCS). Composer-Plugins dürfen fehlen, das Ruleset setzt die Pfade selbst.
composer lint                    # PHPCS, muss ohne Fehler und Warnungen durchlaufen
composer test                    # PHPUnit (Unit-Tests ohne WordPress)
bin/build-zip.sh                 # ZIP aus dem letzten Commit nach dist/
php ~/akwu-env/wp-cli.phar --allow-root i18n make-pot . languages/akuma-webp-umwandler.pot --exclude=vendor,tests,design,docs,bin,dist,node_modules   # POT nach Textänderungen neu erzeugen

bin/setup-env.sh --serve         # MariaDB, WordPress de_DE, Elementor, Testdaten; Server auf http://localhost:8080 (admin/admin)
php ~/akwu-env/wp-cli.phar --path=$HOME/akwu-env/wordpress --allow-root eval-file tests/integration/roundtrip.php   # Umwandeln und Rückgängig, Vergleich Byte für Byte (legt Seed neu an)
php ~/akwu-env/wp-cli.phar --path=$HOME/akwu-env/wordpress --allow-root eval-file tests/integration/purge.php       # Originale löschen (legt Seed neu an)
NODE_PATH="$(npm root -g)" node bin/screenshots.cjs <ordner>   # Screenshots aller Plugin-Seiten und Mockups
php ~/akwu-env/wp-cli.phar --path=$HOME/akwu-env/wordpress --allow-root <befehl>   # WP-CLI in der Testinstallation, z. B. akwu scan
```

- Die Testumgebung liegt außerhalb des Repos in `~/akwu-env` und geht mit der Cloud-Sitzung verloren. Bei jeder Sitzung neu einrichten, das Script ist wiederholbar.
- Das Plugin ist per Symlink eingebunden. `wp plugin uninstall` nur mit `--skip-delete`, sonst löscht WordPress das Repo.
- Imagick gibt es in der Cloud-Sitzung nicht, getestet wird mit GD.
- Ohne Datenbankserver: `bin/integration-sqlite.sh` setzt ein Wegwerf-WordPress mit SQLite auf und lässt alle Integrationstests laufen (auch `alias-guards.php`: Löschen und Ersetzen bei gemeinsamen Dateien, nur mit eigenen Testbildern).
- CI: GitHub Actions (`.github/workflows/ci.yml`) mit PHPCS, PHPUnit auf PHP 7.4, 8.1 und 8.3 und den Integrationstests auf WordPress mit SQLite.

## Git und Release

`main` ist der stabile Stand. Jede Sitzung arbeitet auf ihrem Branch, öffnet einen Pull Request nach `main` und merged selbst, sobald CI grün ist (ADR-014). Bei jedem Merge baut `.github/workflows/release.yml` die ZIP und legt sie als Release zur Version im Plugin-Header ab. Version deshalb pro Meilenstein erhöhen (Header und `AKWU_VERSION`).
