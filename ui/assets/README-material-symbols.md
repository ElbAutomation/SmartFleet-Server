# Material Symbols 0.47.5 (Rounded) — lokal ausgeliefert

Symbole an Elementen des Systemschemas (Spec 2026-09-30-schema-symbole).

| Datei | Herkunft |
|---|---|
| `server/lib/SchemaIconKatalog.php` | **erzeugt** von `tools/schema-icons/bauen.mjs` aus `tools/schema-icons/auswahl.txt`; Pfade aus `https://cdn.jsdelivr.net/npm/@material-symbols/svg-400@0.47.5/rounded/<name>.svg` und `…/<name>-fill.svg` |
| `material-symbols-0.47.5.LICENSE.txt` | `https://cdn.jsdelivr.net/npm/@material-symbols/svg-400@0.47.5/LICENSE` |

**Lizenz:** Apache License 2.0 (Google). Der vollständige Text steht in
`material-symbols-0.47.5.LICENSE.txt`. Übernommen werden nur die SVG-Pfade,
unverändert.

**Als Pfade, nicht als Schrift und nicht vom CDN:** Die variable Schrift ist
mehrere MB groß und zeichnet über Ligaturen (fällt sie aus, steht das Wort
„thermostat“ in der Box). Ein Abruf bei Google Fonts aus der öffentlichen
Freigabe-Seite wäre außerdem ein Datenschutzthema, und der Server läuft teils
ohne ausgehende Verbindung.

**Auswahl ändern:** `tools/schema-icons/auswahl.txt` bearbeiten, dann
`node tools/schema-icons/bauen.mjs`. Das Skript schreibt den Katalog und den
Namensblock in `server/lang/de.ini` und `en.ini` und bricht ab, ohne etwas zu
schreiben, wenn ein Name in der Paketversion fehlt. Ein Symbol wird nie
wieder entfernt — ein gespeichertes Element verlöre es sonst stumm.

**Version wechseln** ist eine bewusste Handlung: `PAKET_VERSION` im Skript,
Lizenzdatei unter neuem Namen, diese Datei nachziehen. Material hat zwischen
Versionen Symbole umbenannt (`smartphone` → `mobile`); das Skript meldet jeden
fehlenden Namen.
