# Gridstack 12.4.0 — lokal ausgeliefert

Raster mit Ziehen und Größe-Ändern für die Dashboards
(Spec 2026-09-23-dashboards, Abschnitt 6).

| Datei | Herkunft |
|---|---|
| `gridstack-12.4.0.min.js` | `https://cdn.jsdelivr.net/npm/gridstack@12.4.0/dist/gridstack-all.js` |
| `gridstack-12.4.0.min.css` | `https://cdn.jsdelivr.net/npm/gridstack@12.4.0/dist/gridstack.min.css` |
| `gridstack-12.4.0.LICENSE.txt` | MIT-Text aus `https://raw.githubusercontent.com/gridstack/gridstack.js/master/LICENSE`, darunter Kopfkommentar aus `…/dist/gridstack-all.js.LICENSE.txt` |

**Lizenz:** MIT. Der vollständige Lizenztext steht in `gridstack-12.4.0.LICENSE.txt`. Der MIT-Text stammt vom `master`-Branch — für Version 12.4.0 gibt es keinen Git-Tag — und ist unabhängig vom Branch identisch.

**Warum das `-all`-Bundle:** Es enthält die Zieh- und Größen-Engine. Ohne sie ist das Raster statisch,
und genau das Bearbeiten wäre weg.

**Kein CDN** — dieselbe Regel wie bei `echarts-5.6.0.min.js`, `leaflet-1.9.4.*` und `vault-zxcvbn.js`:
Der Server läuft bei beliebigen Hostern, teils ohne ausgehende Verbindung, und eine Fremdadresse im
Markup ist eine Abhängigkeit, die niemand pflegt.

**Version wechseln** ist eine bewusste Handlung: neue Dateien unter neuem Namen ablegen (der Dateiname
trägt die Version, damit ein Browser-Cache nie eine alte Fassung hält), `ui/dashboard.php` und
`share.php` umhängen, diese Datei nachziehen.
