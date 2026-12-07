# Übersetzungsregeln Deutsch

Gilt für alle deutschen Locales auf translate.wordpress.org (Plugin- und Readme-Projekt) und wird bei jedem
Übersetzungslauf (`composer translations:merge` → Bearbeiten in `build/translations/merged/`) angewendet, siehe
[`scripts/translations/README.md`](scripts/translations/README.md).

## Referenzübersetzungen

Diese Strings werden bis auf Weiteres **wörtlich** so übersetzt und nicht neu formuliert. Weicht die Übersetzung auf
translate.wordpress.org davon ab, wird sie beim nächsten Lauf auf die Referenz zurückgesetzt.

### Readme, erster Absatz der Beschreibung

Original (`readme.txt`, so wie GlotPress ihn als msgid führt):

```
<strong>WebP Migrator for W3TC</strong> turns the WebP images <a href="https://wordpress.org/plugins/w3-total-cache/">W3 Total Cache</a> creates into real speed gains by making sure your visitors actually get them everywhere on your site, and it frees up storage by removing the old originals if you want.
```

| Locale | Übersetzung |
|---|---|
| `de/default`, `de-ch/informal` | `<strong>WebP-Migrator für W3TC</strong> stellt deine Website vollständig und automatisch auf die von <a href="https://wordpress.org/plugins/w3-total-cache/">W3 Total Cache</a> erzeugten WebP-Bilder um: schnellere Ladezeiten und auf Wunsch mehr freier Speicherplatz.` |
| `de/formal`, `de-at/default`, `de-ch/default` | `<strong>WebP-Migrator für W3TC</strong> stellt Ihre Website vollständig und automatisch auf die von <a href="https://wordpress.org/plugins/w3-total-cache/">W3 Total Cache</a> erzeugten WebP-Bilder um: schnellere Ladezeiten und auf Wunsch mehr freier Speicherplatz.` |

Ändert sich der englische Absatz, gilt die Referenz nicht automatisch weiter: Eintrag hier anpassen oder entfernen.

## Anrede

| Locale | Anrede |
|---|---|
| `de/default` | du |
| `de/formal` | Sie |
| `de-at/default` | Sie |
| `de-ch/default` | Sie |
| `de-ch/informal` | du |

Imperative und Possessivpronomen entsprechend („Aktiviere …“ / „Aktivieren Sie …“, „deine“ / „Ihre“).

## Schweiz (`de-ch/*`)

Kein „ß“, immer „ss“ (z. B. „ausschliesslich“, „Grösse“, „standardmässig“).

## Terminologie

| Englisch | Deutsch |
|---|---|
| WebP Migrator for W3TC (Plugin-Name, auch in Menüpfaden) | WebP-Migrator für W3TC |
| Settings → WebP Migrator for W3TC | Einstellungen → WebP-Migrator für W3TC |
| Delete source images (Einstellung) | „Originalbilder löschen“ |
| "process now" tool | Werkzeug „Jetzt verarbeiten“ |
| attachment | Anhang (nicht „Attachment“); W3TC child attachment → untergeordneter Anhang |
| purge (cache) | (Cache) leeren |
| page cache | Seiten-Cache |
| theme mod | Theme-Mod |
| Additional CSS | „Zusätzliches CSS“ |
| grace period | Gnadenfrist |
| Media → Total Cache Image Converter | Medien → Total Cache Image Converter |

Code-Bezeichner (`Attachment_Migrator`, `post_content`, Filter- und Funktionsnamen) und wörtlich zitierte
Log-Meldungen bleiben unübersetzt. Anführungszeichen: „…“.
