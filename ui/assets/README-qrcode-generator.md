# qrcode-generator-1.4.4.js

QR-Code auf dem Notfallblatt des Passwort Tresors (Spec
`2026-10-21-backup-tresor-design.md`, Abschnitt 6). Der Code wird im Browser
gezeichnet und geht nie an den Server; deshalb lokal ausgeliefert, kein CDN.

- Quelle: npm `qrcode-generator` 1.4.4, Datei `qrcode.js` unverändert
  (sha256 des Pakets `ab6ed47d378877441deae95972e07b2716c26545a735a23aa6b9d442b33026ed`,
  der Datei `18ae399f81182bc9de916e9c77b195df20cc58d6f2d55a62b085a299f1bf1780`)
- Lizenz: MIT (Kazuhiko Arase 2009), Kopf der Datei
- Benutzt wird nur `qrcode(0, 'M')`, `addData()`, `make()`, `createSvgTag()`
  in `vault-wh.js`.
