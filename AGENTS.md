# AGENTS.md

> Allgemeine WordPress-Sicherheits-/Coding-Regeln (Escaping, Nonces, WPCS, i18n, Hooks-only) sind in
> [`.github/instructions/wordpress.instructions.md`](.github/instructions/wordpress.instructions.md) definiert und
> greifen automatisch für alle Dateien in diesem Plugin (`applyTo: wp-content/plugins/**`). Dieses Dokument
> ergänzt sie um projektspezifisches Architektur- und Workflow-Wissen.

## Zweck & Architektur
Dieses WordPress-Plugin ergänzt **W3 Total Cache (W3TC)**: Sobald W3TC ImageService ein Bild erfolgreich zu WebP
konvertiert hat, schreibt dieses Plugin die Umstellung **dauerhaft in die Datenbank**, statt sie nur zur Laufzeit
per Content-Filter vorzutäuschen.

- `sev-webp-migrator-for-w3tc.php` – Bootstrap. Hookt sich nur ein, wenn `defined('W3TC')` (Laufzeit-Check statt
  `Requires Plugins`, wichtig für mu-plugins) via `plugins_loaded`.
- `includes/class-attachment-urls.php` – `Attachment_Urls`: baut aus `wp_get_attachment_metadata()` die Liste aller
  Dateien eines Attachments (Originalgröße + alle registrierten Zwischengrößen) und paart jede mit ihrer
  `.webp`-Variante – einmal als URL (`url_pairs()`), einmal als Dateisystempfad (`path_pairs()`).
- `includes/class-content-replacer.php` – `Content_Replacer::replace()`: sucht per `$wpdb`-LIKE-Query gezielt nach
  Posts, die eine alte URL enthalten, und ersetzt sie direkt in `post_content` (kein Hook auf `the_content`, echte
  DB-Schreiboperation). Prüft jede URL in drei Formen (absolut, root-relativ, protokoll-relativ) via
  `Attachment_Urls::url_variants()`, da z.B. „Zusätzliches CSS“ im Customizer oft root-relative Pfade enthält.
- `includes/class-options-replacer.php` – `Options_Replacer::replace()`: dasselbe wie `Content_Replacer`, aber für
  `wp_options`-Einträge mit Namen `widget_*` (Widget-Instanzen) und `theme_mods_*` (Customizer-Settings wie
  Hintergrundbild). Diese Werte sind serialisiert, daher **kein** Roh-String-Replace auf der DB-Spalte (würde die
  Serialisierung bei abweichender String-Länge korrumpieren) – stattdessen `get_option()`/`update_option()` mit
  rekursivem Ersetzen im entpackten Wert.
- `includes/class-attachment-migrator.php` – `Attachment_Migrator::migrate()`: aktualisiert das Attachment selbst
  (`_wp_attached_file`, `_wp_attachment_metadata`, `post_mime_type`), damit Mediathek/REST-API konsistent bleiben.
- `includes/class-source-cleaner.php` – `Source_Cleaner::delete_originals()`: löscht die alten Dateien nur, wenn
  das `.webp`-Gegenstück nachweislich existiert und der Pfad innerhalb des Uploads-Verzeichnisses liegt.
- `includes/class-cache-flusher.php` – `Cache_Flusher::flush()`: leert nach dem Ersetzen den W3TC-Seiten-Cache
  (die direkten DB-Schreibzugriffe umgehen W3TCs Purge-on-Save). Pro Post via `w3tc_flush_post()`; bei geänderten
  Options oder site-weiten Post-Typen (`custom_css`, `wp_template`, `wp_template_part`, `wp_global_styles`,
  `wp_navigation`) einmalig `w3tc_flush_posts()`. Die IDs liefert `Content_Replacer::last_updated_post_ids()`.
- `includes/class-processor.php` – `Processor::process()`: orchestriert obige Klassen für ein Attachment in der
  Reihenfolge Content ersetzen → Options (Widgets/Theme-Mods) ersetzen → Attachment migrieren → Cache leeren →
  optional Quelldateien löschen. `already_processed()` prüft `post_mime_type === 'image/webp'` als Idempotenz-Marker (kein
  zusätzliches Postmeta nötig). Ist das Attachment jünger als die Gnadenfrist (Filter
  `sevwmfw3tc_deletion_grace_period`, Standard 15 Minuten), wird das Löschen der Originaldateien statt sofort per
  `wp_schedule_single_event()` auf `Processor::DEFERRED_DELETION_HOOK` verschoben (siehe `handle_deferred_deletion()`)
  – verhindert, dass ein frisch hochgeladenes, gerade im Editor eingefügtes Bild als kaputt angezeigt wird, während
  der Browser es noch von der alten URL lädt. Die Pfade im Cron-Event werden **relativ zum Uploads-Verzeichnis** gespeichert
  (`to_relative_pairs()`/`to_absolute_pairs()`), weil das Event in einem anderen Kontext laufen kann (WP-CLI,
  Cron-Container, umgezogene Site), in dem absolute Pfade nicht existieren. Alte Events mit absoluten Pfaden werden
  unverändert verarbeitet.
- `includes/class-conversion-listener.php` – hookt `added_post_meta`/`updated_post_meta`, reagiert nur auf
  `meta_key === 'w3tc_imageservice'` mit `status === 'converted'` und ruft dann `Processor::process()` auf.
- `includes/class-save-listener.php` – `Save_Listener`: hookt `content_save_pre`, schließt eine Race Condition
  (Bild wird im Editor eingefügt, während W3TC es im Hintergrund fertig konvertiert und das Attachment schon
  `image/webp` markiert, *bevor* der Beitrag gespeichert wird – `Content_Replacer` findet dann beim Konvertierungs-
  Event nichts zu ersetzen, und danach greift `already_processed()`, sodass die Referenz nie mehr korrigiert würde).
  Korrigiert dazu gezielt nur `<img class="wp-image-{ID}">`-Tags bereits migrierter Attachments beim Speichern,
  ohne DB-Scan über alle Posts. Löst jede gefundene URL über die **bereits migrierten** Metadaten des Attachments
  auf (Breite×Höhe → aktuelle Datei), statt die Endung naiv zu tauschen – ein blinder Tausch wäre bei per
  `-scaled`-Konvention benannten Zwischengrößen (siehe `Attachment_Urls::to_webp_for_size()`) falsch.
- `includes/class-admin-settings.php` – Einstellungsseite unter **Settings → WebP Migrator for W3TC**: Checkbox
  „Quellbilder löschen“ (Option `sevwmfw3tc_delete_originals`, Default aus) sowie ein manueller Batch-Trigger
  (`admin-post.php?action=sevwmfw3tc_process_batch`) für Bilder, die W3TC vor Plugin-Aktivierung konvertiert hat.

**Datenfluss:** W3TC konvertiert ein Bild → Postmeta-Hook feuert → `Processor` ersetzt URLs in allen Posts →
migriert das Attachment → löscht optional die Originaldateien.

**Wichtig:** Das Plugin konvertiert keine Bilder selbst – es reagiert ausschließlich auf bereits von W3TC erzeugte
`.webp`-Dateien. Der Ersetzungsschritt in Posts ist eine einmalige, permanente DB-Schreiboperation; das Löschen der
Quellbilder ist standardmäßig deaktiviert und unwiderruflich.

## Namespace & Konventionen
- Alle Klassen liegen im Namespace `SevWebPMigratorForW3TC` (kein globaler Namespace, keine Prefixe nötig).
- Jede Datei beginnt mit `if ( ! defined( 'ABSPATH' ) ) { die(); }`.
- Strikte Typisierung, Scalar-Type-Hints und Return-Types überall in `includes/`.
- Reihenfolge in `Processor::process()` ist absichtlich fix: `path_pairs()` **muss** vor `migrate()` erfasst werden,
  da `get_attached_file()` nach der Migration bereits den neuen `.webp`-Pfad zurückgibt.
- `Attachment_Migrator::migrate()` nimmt die bereits von `Processor::resolve_webp_case()` aufgelösten `$path_pairs`
  entgegen und leitet die WebP-Pfade **nicht** mehr selbst her (früher eigene, unabhängige Vorhersage-Logik – konnte
  von der in `resolve_webp_case()` abweichen, u.a. beim W3TC-Kind-Attachment-Fallback, und lieferte dann `false`
  zurück, obwohl der Content bereits korrekt umgeschrieben war).
- Löschoperationen (`Source_Cleaner`) prüfen immer zuerst, dass die `.webp`-Zieldatei ein gültiges, nicht-leeres
  Bild ist (`filesize()`, `wp_getimagesize()`) und dass Original und Ziel im Uploads-Verzeichnis liegen, bevor eine
  Originaldatei angefasst wird.

## Tests (kein WP-Testsuite/wp-env!)
- `tests/bootstrap.php` definiert eigene, minimale Stubs für WP-Funktionen, lädt dann das echte Plugin und feuert
  `plugins_loaded`.
- Getestet wird primär reine Logik ohne Dateisystem-/DB-Interaktion: `Attachment_Urls` (URL-/Pfad-Paarbildung,
  Endungs-Erkennung) sowie `Content_Replacer` über einen minimalen In-Memory-`$wpdb`-Stub.
- `Attachment_Migrator` und `Source_Cleaner` greifen auf echtes Dateisystem/`$wpdb` zu und werden **nicht** durch
  Unit-Tests abgedeckt – bei Änderungen dort manuell gegen eine echte WP-Installation mit W3TC testen.
- Ausführen: `composer test` bzw. `vendor/bin/phpunit` (kein Docker/wp-env erforderlich).

## Weitere Dev-Workflows
- `composer lint:php` / `composer fix:php` – PHPCS/PHPCBF (WPCS).
- Text-Domain `sev-webp-migrator-for-w3tc`. `languages/sev-webp-migrator-for-w3tc.pot` nach Änderungen an
  übersetzbaren Strings neu erzeugen mit
  `wp i18n make-pot . languages/sev-webp-migrator-for-w3tc.pot --slug=sev-webp-migrator-for-w3tc --domain=sev-webp-migrator-for-w3tc --exclude=tests,vendor,build,scripts,.git,.github`
  (`--slug` explizit, weil `make-pot` den Slug sonst aus dem Ordnernamen ableitet; im GitHub-Klon `wp-sev-…`).
  Übersetzungen werden auf translate.wordpress.org gepflegt; zum lokalen Bearbeiten gibt es
  `composer translations:download` / `translations:merge` / `translations:upload` (Doku in
  [`scripts/translations/README.md`](scripts/translations/README.md), Konfiguration in `composer.json` unter
  `extra.translations`). `scripts/translations/` wird aus `HFranz/wporg-scripts` synchronisiert und hier nicht
  bearbeitet. Beim Übersetzen ins Deutsche gelten die Regeln in [`TRANSLATION-de.md`](TRANSLATION-de.md)
  (Referenzübersetzungen, Anrede je Locale, „ss“ für de-ch, Terminologie).
- Keine Build-Pipeline für JS/CSS – das Plugin enthält keine Assets.
- `uninstall.php` entfernt nur die Plugin-Option `sevwmfw3tc_delete_originals`. Bereits ersetzte Posts/Attachments
  bleiben bewusst unverändert (die Umstellung ist dauerhaft und unabhängig vom Plugin-Status).

## Beim Ändern von Code beachten
- Neue Hooks/Filter nur im `plugins_loaded`-Guard in `sev-webp-migrator-for-w3tc.php` registrieren, damit sie
  inaktiv bleiben, wenn W3TC fehlt.
- Änderungen an `Attachment_Urls` (Endungs-Regex, Größen-Handling) immer mit Tests in
  `tests/AttachmentUrlsTest.php` absichern.
- Jede neue destruktive Operation (Datei-/DB-Löschung) muss vor der Ausführung prüfen, dass das Ziel der Operation
  bereits erfolgreich migriert wurde – niemals Originaldateien löschen, bevor der Ersatz bestätigt auf der Platte
  liegt.
