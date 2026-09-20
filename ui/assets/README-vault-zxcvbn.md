# vault-zxcvbn.js

Passwortstaerkepruefung fuer das Tresor-Masterpasswort (Spec Passwort-Tresor, Abschnitt 3).
Gepflegtes Paket statt Eigenbau, lokal ausgeliefert (kein CDN).

- Quelle: npm `@zxcvbn-ts/core` 4.2.0, `@zxcvbn-ts/language-common` 4.1.3,
  `@zxcvbn-ts/language-de` 4.1.1, `@zxcvbn-ts/language-en` 4.1.1
- Lizenz: MIT (Dan Wheeler/Dropbox 2012-2016, zxcvbn-ts-Mitwirkende 2021)
- Schwelle im Formular: 45 Bit, also `guessesLog10 * log2(10) >= 45`
  (`guessesLog10 >= 13,6`), wie `FM::TunnelPw::pruefen` im Client.

## Bauen (einmalig, nicht Teil des Produktivbaums)

```sh
mkdir /tmp/zx && cd /tmp/zx && npm init -y
npm i @zxcvbn-ts/core @zxcvbn-ts/language-common @zxcvbn-ts/language-de @zxcvbn-ts/language-en esbuild
```

`entry.js`:

```js
import { ZxcvbnFactory } from '@zxcvbn-ts/core';
import * as common from '@zxcvbn-ts/language-common';
import * as de from '@zxcvbn-ts/language-de';
import * as en from '@zxcvbn-ts/language-en';
var z = new ZxcvbnFactory({
  translations: en.translations,
  graphs: common.adjacencyGraphs,
  dictionary: Object.assign({}, common.dictionary, de.dictionary, en.dictionary)
});
window.FMZxcvbn = { bewerten: function (pw) { return z.check(String(pw)); } };
```

```sh
npx esbuild entry.js --bundle --minify --format=iife --target=es2018 --outfile=out.js
```

`out.js` steht hinter dem Kommentarkopf in `vault-zxcvbn.js`.
Die Messung mit Schwach- und Sechs-Wort-Passwoertern: `tests/js/vault-staerke.test.mjs`.
