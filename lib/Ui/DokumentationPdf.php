<?php
// PDF-Ausgabe der Anlagendokumentation (Phase 2, siehe
// docs/superpowers/specs/2026-09-15-dokumentation-phase2-pdf-design.md).
// Deckblatt, Kopf-/Fusszeile und Inhaltsverzeichnis sind natives TCPDF; der
// eigentliche Kapitelinhalt kommt unveraendert aus den bereits bestehenden,
// oeffentlichen HTML-Bausteinen in FM\Ui\Dokumentation (Task 2) - ueber
// TCPDF::writeHTML(), keine dritte Rendering-Implementierung.
declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/DokumentationTcpdf.php';
require_once __DIR__ . '/Dokumentation.php';
require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/../Lang.php';

final class DokumentationPdf
{
    /**
     * PDF-taugliche Entsprechung von Dokumentation::CSS - dieselben Werte
     * (Rahmen, Abstand, Kopfzeilen-Hintergrund), aber font-family auf die
     * vendorte Unicode-Schriftart dejavusans umgestellt (Arial/Helvetica
     * waere in TCPDFs Core-Font-Modus nur CP1252/WinAnsi-faehig) und mm
     * statt rem als Einheit (TCPDFs HTML/CSS-Parser stammt aus einer Zeit
     * vor CSS3-rem). .dk-mono nutzt bewusst den eingebauten Core-Font
     * "courier" statt einer dritten vendorten Schriftart - Adressen
     * (IP/MAC/Seriennummern) sind reines ASCII, dafuer reicht er.
     */
    private const CSS = '.dk-doc{font-family:dejavusans;color:#1a2330;font-size:10pt;}'
        . '.dk-doc h2{color:#143a66;}'
        . '.dk-doc h3{color:#0d2b4d;}'
        . '.dk-doc h4{color:#0d2b4d;}'
        . '.dk-doc h5{color:#0d2b4d;}'
        . '.dk-doc table{border-collapse:collapse;width:100%;}'
        . '.dk-doc th,.dk-doc td{border:0.2mm solid #e2e8f0;padding:1mm 2mm;text-align:left;}'
        . '.dk-doc th{background-color:#143a66;color:#ffffff;}'
        . '.dk-doc .dk-mono{font-family:courier;}';

    /**
     * TCPDFs writeHTML() wertet das externe <style>-CSS fuer Elemente
     * INNERHALB von <thead> nicht aus - eigener, von der normalen
     * DOM-CSS-Aufloesung getrennter Code-Pfad fuer wiederholte
     * Tabellenkoepfe ueber Seitenumbrueche hinweg (empirisch auf der
     * Testmaschine nachgewiesen: .dk-doc th{background-color:...} greift
     * ausserhalb von <thead> zuverlaessig, innerhalb nie - Nutzerbeleg
     * 2026-09-15: "Titelzeile ... kein Rand und auch kein dunkelblauer
     * Hintergrund"). Ein Inline-style="..." AUF dem <th> selbst wirkt
     * dagegen auch innerhalb <thead> zuverlaessig. Deshalb hier gezielt
     * nachgeruestet statt die mit Web-Ansicht/HTML-Download geteilte
     * Dokumentation.php anzufassen - <thead> bleibt dort unveraendert
     * richtig (echte Browser kennen diese TCPDF-Einschraenkung nicht).
     * Jede von Dokumentation.php erzeugte <th> ist immer attributlos
     * ('<th>...'), ein einfaches str_replace() genuegt.
     */
    private static function thStyleInline(string $html): string
    {
        return str_replace(
            '<th>',
            '<th style="background-color:#143a66;color:#ffffff;border:0.2mm solid #e2e8f0;padding:1mm 2mm;text-align:left;">',
            $html
        );
    }

    /**
     * TCPDFs vendorter SVG-Parser (server/vendor/tecnickcom/tcpdf/tcpdf.php,
     * startSVGElementHandler(), case 'use':) liest AUSSCHLIESSLICH
     * $attribs['xlink:href'], nie das unpraefigierte href, das moderne
     * Browser fuer <use> akzeptieren (SVG2). Alle fuenf Anschlussskizzen
     * unter server/icons/ zeichnen ihre Anschluss-/Klemmensymbole
     * durchgehend ueber <use href="#..."> ohne xlink:-Praefix (belegt:
     * grep -c xlink:href liefert 0, grep -c '<use ' liefert 7-14 je Datei) -
     * ohne diese Normalisierung faellt TCPDFs case 'use': mangels
     * xlink:href sofort auf break durch, und die eigentlichen
     * Anschlusssymbole fehlen im PDF vollstaendig, obwohl die Vorschau im
     * Browser sie zeigt. Wirkt NUR auf den fuer TCPDF bestimmten SVG-Text
     * in dieser Datei - die Dateien unter server/icons/ selbst bleiben
     * byte-identisch zum Kundenmaterial (ausdruecklicher Nutzerwunsch: "die
     * SVG sollen nicht veraendert werden").
     */
    private static function useHrefFuerTcpdf(string $svg): string
    {
        return preg_replace('/(?<!xlink:)\bhref="#/', 'xlink:href="#', $svg);
    }

    /**
     * Loest jedes <use xlink:href="#typical-..." x=".." y=".." width=".."
     * height="..">-Element SELBST zu einer <g transform="translate(..)
     * scale(..)">-Gruppe mit dem Inhalt des referenzierten <symbol> auf,
     * statt TCPDF die <symbol>/<use>-Aufloesung zu ueberlassen.
     *
     * Grund (Nutzerbeleg 2026-09-16, Screenshot: alle Anschluss-Terminals
     * sitzen winzig in der oberen linken Ecke statt an ihrer Position):
     * TCPDFs vendorter SVG-Parser (tcpdf.php, startSVGElementHandler())
     * kennt KEINEN eigenen 'symbol'-case (grep 'case .symbol.' liefert
     * nichts) - beim 'use'-case wird lediglich der gespeicherte
     * <symbol>-Knoten mit den <use>-Attributen (u.a. x/y/width/height)
     * gemergt und REKURSIV mit dem symbol-eigenen Tag-Namen 'symbol'
     * aufgerufen; da 'symbol' im switch() auf 'default: break;' faellt,
     * werden diese gemergten x/y/width/height NIRGENDS als Transform
     * angewendet - es folgt nur der generische "process child elements"-
     * Zweig, der die inneren <rect>/<path> mit ihren ROHEN, kleinen
     * Symbol-internen Koordinaten (z.B. 0-40 statt der beabsichtigten
     * Position im 700x360-Gesamtbild) zeichnet. Jede <use>-Instanz landet
     * dadurch an derselben Stelle nahe des Koordinatenursprungs, egal wo
     * sie im SVG platziert war - exakt das Bild aus dem Screenshot.
     *
     * Diese Methode rechnet die SVG-Standardaufloesung (die ein Browser
     * intern vornimmt) selbst nach: transform = translate(ux - vx*sx,
     * uy - vy*sy) scale(sx, sy) mit sx = uw/vw, sy = uh/vh (vx/vy/vw/vh
     * aus der viewBox des <symbol>). Alle Typicals in server/icons/ tragen
     * preserveAspectRatio="none" (siehe docs/svg-geraeteskizzen.md) - eine
     * nicht-uniforme Skalierung ist also ausdruecklich vorgesehen, kein
     * zusaetzlicher Seitenverhaeltnis-Ausgleich noetig. Wirkt NUR auf den
     * fuer TCPDF bestimmten SVG-Text - die Originaldateien unter
     * server/icons/ bleiben unveraendert (Nutzerwunsch: "die SVG sollen
     * nicht veraendert werden").
     */
    private static function symboleAufloesenFuerTcpdf(string $svg): string
    {
        if (!preg_match_all('/<symbol\s+([^>]*)>(.*?)<\/symbol>/s', $svg, $symbolTreffer, PREG_SET_ORDER)) {
            return $svg;
        }
        $symbole = array();
        foreach ($symbolTreffer as $t) {
            $attribute = self::svgAttribute($t[1]);
            if (!isset($attribute['id']) || !isset($attribute['viewBox'])) {
                continue;
            }
            $vb = preg_split('/\s+/', trim($attribute['viewBox']));
            if (count($vb) !== 4) {
                continue;
            }
            $symbole[$attribute['id']] = array(
                'vx' => (float)$vb[0], 'vy' => (float)$vb[1],
                'vw' => (float)$vb[2], 'vh' => (float)$vb[3],
                'inhalt' => $t[2],
            );
        }
        if (empty($symbole)) {
            return $svg;
        }
        return preg_replace_callback(
            '/<use\s+([^>]*?)\/?>/s',
            static function (array $m) use ($symbole): string {
                $attribute = self::svgAttribute($m[1]);
                $href = $attribute['xlink:href'] ?? $attribute['href'] ?? '';
                $id = ltrim($href, '#');
                if ($id === '' || !isset($symbole[$id])) {
                    return $m[0];
                }
                $s = $symbole[$id];
                $ux = isset($attribute['x']) ? (float)$attribute['x'] : 0.0;
                $uy = isset($attribute['y']) ? (float)$attribute['y'] : 0.0;
                $uw = isset($attribute['width']) ? (float)$attribute['width'] : $s['vw'];
                $uh = isset($attribute['height']) ? (float)$attribute['height'] : $s['vh'];
                $sx = $s['vw'] !== 0.0 ? $uw / $s['vw'] : 1.0;
                $sy = $s['vh'] !== 0.0 ? $uh / $s['vh'] : 1.0;
                $tx = $ux - ($s['vx'] * $sx);
                $ty = $uy - ($s['vy'] * $sy);
                return sprintf('<g transform="translate(%F,%F) scale(%F,%F)">%s</g>', $tx, $ty, $sx, $sy, $s['inhalt']);
            },
            $svg
        ) ?? $svg;
    }

    /** Zerlegt die Attribute eines SVG-Start-Tag-Inhalts (ohne <> ) in ein Name=>Wert-Array. */
    private static function svgAttribute(string $tagInhalt): array
    {
        $out = array();
        if (preg_match_all('/([A-Za-z0-9:_-]+)\s*=\s*"([^"]*)"/', $tagInhalt, $m, PREG_SET_ORDER)) {
            foreach ($m as $mm) {
                $out[$mm[1]] = $mm[2];
            }
        }
        return $out;
    }

    /**
     * PDF-seitige Entsprechung des <div class="dk-hardware-bild"
     * data-bild="...">-Bausteins aus Dokumentation.php (Phase 4) -
     * dasselbe Muster wie thStyleInline(). TCPDFs writeHTML()-Parser
     * versteht ein rohes, eingebettetes <svg>...</svg> NICHT (es
     * verschwaende stillschweigend).
     *
     * Verstanden wird stattdessen <img src="@<base64>">: TCPDFs eigener
     * writeHTML()-<img>-Handler dekodiert ein Base64-Prae fix von '@' und
     * PRUEFT DEN INHALT per Sniffing (Regex auf <svg ...>...</svg>) auf
     * SVG, um erst DANACH an ImageSVG() zu reichen (tcpdf.php ~Zeile
     * 19146-19150 der vendorten Fassung). **Nicht** verwendbar ist die
     * naheliegendere Standard-Data-URI-Form
     * <img src="data:image/svg+xml;base64,...">: Deren eigener Zweig
     * (~Zeile 19150) uebernimmt den MIME-Subtyp UNGEPRUEFT als $type -
     * das ist wortwoertlich "svg+xml", nie "svg" - der anschliessende
     * Vergleich $type=='svg' schlaegt fehl, TCPDF faellt auf den
     * Raster-Image()-Pfad zurueck, findet dort keine Bildgroesse fuer
     * SVG-Bytes und bricht mit "Unable to get the size of the image"
     * fatal ab (Error() -> die(), je nach K_TCPDF_THROW_EXCEPTION_ERROR
     * bzw. eine Exception - reisst in jedem Fall den kompletten PHP-
     * Testlauf mit, nicht nur diese eine Zusicherung). Empirisch auf der
     * Testmaschine gefunden, nicht nur am Quelltext abgelesen: Der erste
     * Anlauf mit der Data-URI-Form endete genau so.
     *
     * Nur der Dateiname aus data-bild zaehlt, der eingebettete Inhalt des
     * Divs selbst wird ignoriert (einfacher, robuster regulaerer Ausdruck
     * statt eines erneuten XML-Parse-Versuchs). Liefert
     * Layout::assetSvgRoh() einen leeren String (Datei fehlt), wird das
     * Div komplett entfernt - ein <img> mit leerer Base64-Nutzlast waere
     * fuer TCPDF sinnlos.
     *
     * Das <img> traegt IMMER eine explizite height MIT, nicht nur width -
     * empirisch auf der Testmaschine gefunden (Nutzerbeleg 2026-09-16,
     * Screenshot eines bei 6400% gezoomten, winzigen PDF-Bildes): TCPDFs
     * ImageSVG() initialisiert seine eigene "Originalgroesse" $ow/$oh VOR
     * dem Parsen der viewBox mit $ow=$w, $oh=$h (vendorte tcpdf.php,
     * ImageSVG(), Zeile ~23074/23075) - wird wie hier NUR width uebergeben
     * (height=0 fuer "automatisch"), rechnet TCPDF die Hoehe deshalb als
     * $h = $w * $oh/$ow = $w * 0/$w = 0, danach durch den eigenen
     * $oh<=0-Fallback auf 1 gehoben: $h = $w * 1/$w = 1mm - UNABHAENGIG
     * von der tatsaechlichen viewBox. Die (korrekt aus der viewBox
     * berechnete) 700:360-Seitenverhaeltnispruefung "preserveAspectRatio
     * meet" (TCPDF-Standard) sieht danach eine Zielhoehe von 1mm bei
     * 150mm Breite und staucht das GESAMTE Bild gleichfoermig auf den
     * kleineren der beiden Skalierungsfaktoren (~1/127) - das Bild
     * erscheint dadurch komplett, aber auf Briefmarkengroesse
     * geschrumpft. Mit expliziter Hoehe (BILD_HOEHE_MM) faengt der
     * $h<=0-Zweig in ImageSVG() gar nicht erst an zu rechnen, der Bug
     * greift nicht.
     */
    private static function bildDivZuImg(string $html): string
    {
        return preg_replace_callback(
            '/<div class="dk-hardware-bild" data-bild="([^"]*)">.*?<\/div>/s',
            static function (array $treffer): string {
                $svg = Layout::assetSvgRoh($treffer[1]);
                if ($svg === '') {
                    return '';
                }
                $svg = self::symboleAufloesenFuerTcpdf($svg);
                $svg = self::useHrefFuerTcpdf($svg);
                return '<div style="text-align:center;margin:2mm 0;"><img src="@'
                    . base64_encode($svg) . '" width="' . self::BILD_BREITE_MM . 'mm" height="'
                    . self::BILD_HOEHE_MM . 'mm"></div>';
            },
            $html
        ) ?? $html;
    }

    /** Breite des PDF-Bild-Divs, siehe bildDivZuImg(). */
    private const BILD_BREITE_MM = 150;

    /**
     * Explizite Hoehe des PDF-Bild-Divs - 150mm Breite mal das
     * Seitenverhaeltnis der gemeinsamen viewBox aller Anschlussskizzen
     * (700x360, siehe Spec Phase 4, Abschnitt 5 und docs/
     * svg-geraeteskizzen.md). MUSS an bildDivZuImg() uebergeben werden,
     * siehe dortigen Kommentar zum TCPDF-Hoehenberechnungs-Bug.
     */
    private const BILD_HOEHE_MM = self::BILD_BREITE_MM * 360 / 700;

    /**
     * Schreibt EIN Kapitel: neue Seite, Bookmark auf Kapitelebene (Ebene 0 -
     * liefert gleichzeitig Inhaltsverzeichnis-Eintrag UND PDF-Lesezeichen),
     * dann der HTML-Fragment-Inhalt. $titel ist REINER Text (Bookmark() ist
     * kein HTML-Kontext) - die Ueberschrift IM Fliesstext (falls
     * $htmlInhalt keine eigene <h2> mitbringt) muss der Aufrufer selbst
     * escapen und mitliefern, siehe alsPdf().
     *
     * Nutzerwunsch 2026-09-15 (zwei Runden: erst "eine Ebene tiefer", dann
     * "noch eine Ebene tiefer"): Der HTML-Text wird an JEDER <h3>- UND
     * <h4>-Grenze aufgeteilt (Ebene 1 bzw. 2), je Teilstueck ein
     * zusaetzlicher Bookmark, dessen Seitenanker (Bookmark($y=0)) exakt an
     * der Stelle sitzt, an der dieses Teilstueck tatsaechlich geschrieben
     * wird - nicht vorab fuer das ganze Kapitel auf einmal, sonst zeigten
     * alle Unterebenen-Eintraege auf dieselbe Stelle (den Kapitelanfang).
     * <h5> (einzelne virtuelle Ein-/Ausgaenge) bleibt bewusst aussen vor -
     * das waere eine dritte Ebene, nicht angefragt. Kapitel ohne <h3>/<h4>
     * (Objekte) erzeugen dadurch automatisch keine weiteren Eintraege.
     */
    private static function kapitel(DokumentationTcpdf $pdf, string $titel, string $htmlInhalt): void
    {
        $pdf->AddPage();
        $pdf->Bookmark($titel, 0, 0);
        $htmlInhalt = self::thStyleInline($htmlInhalt);
        $htmlInhalt = self::bildDivZuImg($htmlInhalt);
        $teile = preg_split('/(?=<h[34]\b)/i', $htmlInhalt);
        foreach ($teile as $index => $teil) {
            if ($teil === '') {
                continue;
            }
            $stueckeDesTeils = self::stuecke($teil);
            // Nutzerbeleg 2026-09-16: "manchmal sitzt die Ueberschrift noch
            // auf einer Seite und die Skizze springt dann auf die
            // naechste". Die Ueberschrift (z.B. "<h4>Titel</h4>") ist per
            // hardwareEintraegeAlsHtml() IMMER das erste, bildlose Stueck
            // dieses Teils, direkt vor dem Bild-Div - der Umbruch dafuer
            // MUSS deshalb schon HIER, VOR dem folgenden Bookmark()-Aufruf,
            // entschieden sein: Bookmark() haelt beim Aufruf die AKTUELLE
            // Seite fest (TCPDFs eigenes $this->outlines[]['p'] = $this->
            // PageNo()) - kaeme der Seitenumbruch wie zuvor erst SPAETER
            // (in der stueck-Schleife unten), zeigte das Lesezeichen/der
            // Inhaltsverzeichnis-Eintrag noch auf die alte Seite, obwohl
            // der Text bereits auf der naechsten landet.
            self::seitenumbruchFallsNoetig($pdf, $stueckeDesTeils, 0);
            if ($index > 0 && preg_match('/^<h([34])[^>]*>(.*?)<\/h\1>/is', $teil, $treffer)) {
                $ebene = ((int)$treffer[1]) - 2; // h3 -> 1, h4 -> 2
                $unterTitel = html_entity_decode(strip_tags($treffer[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($unterTitel !== '') {
                    $pdf->Bookmark($unterTitel, $ebene, 0);
                }
            }
            foreach ($stueckeDesTeils as $stueckIndex => $stueck) {
                self::seitenumbruchFallsNoetig($pdf, $stueckeDesTeils, $stueckIndex);
                $pdf->writeHTML('<style>' . self::CSS . '</style><div class="dk-doc">' . $stueck . '</div>', true, false, true, false, '');
            }
        }
    }

    /**
     * Loest bei Bedarf VOR dem Schreiben von $stuecke[$index] einen
     * Seitenumbruch aus - zweifach genutzt in kapitel(): einmal vorab fuer
     * Stueck 0 (vor dem Bookmark(), siehe dortigen Kommentar), einmal je
     * Stueck in der eigentlichen Schreibschleife (dort fuer Stueck 0 ein
     * zweites Mal aufgerufen, aber wirkungslos, da nach einem bereits
     * ausgeloesten Umbruch reichlich Platz uebrig ist).
     *
     * Ein Bild-Stueck, das genau an der Seitengrenze beginnt, liess TCPDFs
     * eigenen automatischen Seitenumbruch mitten im Bild greifen - dabei
     * ging der bereits gezeichnete ImageSVG()-Seiteninhalt verloren
     * (empirisch belegt, siehe stuecke()-Kommentar: derselbe Bild-Aufruf
     * lieferte auf einer neuen, fast leeren Seite nur noch einen Bruchteil
     * des erwarteten Seitenpuffer-Zuwachses). Ein Stueck OHNE Bild, dem
     * aber unmittelbar ein Bild-Stueck folgt (die Ueberschrift), bekommt
     * zusaetzlich UEBERSCHRIFT_RESERVE_MM reserviert, damit beide
     * gemeinsam umbrechen statt die Ueberschrift allein auf der alten
     * Seite zurueckzulassen.
     */
    private static function seitenumbruchFallsNoetig(DokumentationTcpdf $pdf, array $stuecke, int $index): void
    {
        $hatBild = isset($stuecke[$index]) && strpos($stuecke[$index], '<img src="@') !== false;
        $naechstesHatBild = isset($stuecke[$index + 1]) && strpos($stuecke[$index + 1], '<img src="@') !== false;
        if (!$hatBild && !$naechstesHatBild) {
            return;
        }
        $benoetigt = self::BILD_MINDESTHOEHE_MM + ($naechstesHatBild && !$hatBild ? self::UEBERSCHRIFT_RESERVE_MM : 0);
        $verbleibend = $pdf->getPageHeight() - $pdf->GetY() - $pdf->getBreakMargin();
        if ($verbleibend < $benoetigt) {
            $pdf->AddPage();
        }
    }

    /**
     * Mindesthoehe (mm) fuer ein Bild-Stueck aus bildDivZuImg(): 150mm
     * Breite (siehe dort) mal das Seitenverhaeltnis der gemeinsamen
     * viewBox aller Anschlussskizzen (700x360, siehe Spec Phase 4,
     * Abschnitt 5) plus das Div-Margin von 2mm oben UND unten - grosszuegig
     * aufgerundet, weil eine zu knapp bemessene Schaetzung genau das
     * Problem wieder herstellen wuerde, das dieser Wert verhindern soll.
     */
    private const BILD_MINDESTHOEHE_MM = 85;

    /**
     * Zusaetzliche Platzreserve (mm) fuer eine einzelne <h3>/<h4>-
     * Ueberschriftzeile, die unmittelbar vor einem Bild-Stueck steht (siehe
     * kapitel()) - deckt Zeilenhoehe UND den von writeHTML() automatisch
     * eingefuegten Ueberschriften-Abstand grosszuegig ab, damit die
     * Ueberschrift nie knapper bemessen ist als der Platz, den sie beim
     * tatsaechlichen Schreiben braucht (Nutzerbeleg 2026-09-16: "die
     * Ueberschrift sitzt noch auf einer Seite und die Skizze springt dann
     * auf die naechste").
     */
    private const UEBERSCHRIFT_RESERVE_MM = 15;

    /**
     * Zerlegt ein Kapitel-Teilstueck (bereits an <h3>/<h4>-Grenzen
     * aufgeteilt) weiter an jeder eingebetteten Bild-<div> aus
     * bildDivZuImg() - EMPIRISCH auf der Testmaschine belegt, an einem
     * echten Kundenprojekt (loxforum.Loxone) gefunden, nicht am Quelltext
     * vorhergesagt: TCPDFs writeHTML() zeichnet ein per "@"-Base64
     * eingebettetes SVG-Bild NICHT mehr, sobald ihm in DEMSELBEN Aufruf
     * noch sehr viel weiterer HTML-Inhalt folgt (Seitenpuffer-Zuwachs bei
     * einem isolierten Bild oder einem Bild am Aufrufende entspricht der
     * Erwartung von rund 20 KB; ein Bild gefolgt von z.B. der KNX-
     * Gruppenadressen-Tabelle mit ueber 100 Zeilen in DEMSELBEN Aufruf
     * liefert dagegen nur einen Bruchteil davon - das Bild verschwindet
     * praktisch vollstaendig). Vermutlich TCPDFs interner Transaktions-/
     * Rollback-Mechanismus fuer automatische Seitenumbrueche bei grossen
     * HTML-Bloecken, der die direkt in den Seitenpuffer gezeichneten
     * ImageSVG()-Pfade beim Zuruecksetzen verwirft, waehrend regulaerer
     * (transaktionssicherer) Tabelleninhalt ueberlebt. Jedes Bild bekommt
     * deshalb seinen EIGENEN, isolierten writeHTML()-Aufruf, getrennt vom
     * Text davor UND danach - PREG_SPLIT_DELIM_CAPTURE haelt das Bild-Div
     * selbst als eigenes Array-Element, unabhaengig von seiner (durch die
     * Base64-Nutzlast variablen) Laenge.
     */
    private static function stuecke(string $teil): array
    {
        $stuecke = preg_split(
            '/(<div style="text-align:center;margin:2mm 0;"><img[^>]*><\/div>)/',
            $teil,
            -1,
            PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY
        );
        return $stuecke === false ? array($teil) : $stuecke;
    }

    /** Breite des Deckblatt-Miniserver-Bilds, siehe deckblatt(). */
    private const DECKBLATT_BILD_BREITE_MM = 100;

    /**
     * Explizite Hoehe des Deckblatt-Bilds - dieselbe 700:360-
     * Seitenverhaeltnisrechnung wie BILD_HOEHE_MM, nur mit der kleineren
     * Deckblatt-Breite. MUSS an ImageSVG() in deckblatt() uebergeben
     * werden, sonst greift derselbe TCPDF-Hoehenberechnungs-Bug.
     */
    private const DECKBLATT_BILD_HOEHE_MM = self::DECKBLATT_BILD_BREITE_MM * 360 / 700;

    /**
     * Deckblatt: native TCPDF-Aufrufe, kein HTML - Anlagentitel, Partner-
     * Dokumenttitel, darunter Ersteller/Kunde/Firmware/Programmdatum/Ort,
     * jeweils nur wenn vorhanden. Dieselbe Feldreihenfolge wie am Anfang
     * von Dokumentation::alsMarkdown()/alsHtml().
     */
    /**
     * $miniserverBildDatei: bereits aufgeloester Dateiname (Dokumentation::
     * bildFuerMiniserverModell()) oder null, wenn das Modell des ersten
     * Miniservers keine Bildzuordnung hat - von alsPdf() ermittelt, damit
     * diese Methode reines natives TCPDF bleibt und nicht selbst im
     * Modell-Array navigieren muss.
     */
    private static function deckblatt(DokumentationTcpdf $pdf, string $titel, string $dokuTitel, array $kopf, ?string $miniserverBildDatei): void
    {
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->AddPage();
        $pdf->SetY(70);
        $pdf->SetFont('dejavusans', 'B', 20);
        $pdf->MultiCell(0, 10, $titel, 0, 'C', false, 1);
        $pdf->SetFont('dejavusans', '', 13);
        $pdf->MultiCell(0, 8, $dokuTitel, 0, 'C', false, 1);
        $pdf->Ln(16);
        $pdf->SetFont('dejavusans', '', 11);
        $felder = array(
            'doku.feld_ersteller'      => $kopf['ersteller'],
            'doku.feld_kunde'          => $kopf['kunde'],
            'doku.feld_firmware'       => $kopf['firmware_ziel'],
            'doku.feld_programmdatum'  => $kopf['datum'],
            'doku.feld_ort'            => $kopf['ort'],
        );
        foreach ($felder as $schluessel => $wert) {
            if ($wert === null) {
                continue;
            }
            $pdf->Cell(0, 7, \FM\Lang::t($schluessel) . ': ' . $wert, 0, 1, 'C');
        }
        if ($miniserverBildDatei !== null) {
            // ImageSVG()s eigene '@'-Konvention erwartet den ROHEN SVG-Text
            // direkt nach dem '@'-Zeichen, KEIN Base64 - anders als die
            // <img src="@...">-Konvention innerhalb writeHTML() (siehe
            // bildDivZuImg() oben), die Base64 erwartet. Zwei
            // unterschiedliche Konventionen derselben Bibliothek.
            $svg = Layout::assetSvgRoh($miniserverBildDatei);
            if ($svg !== '') {
                $svg = self::symboleAufloesenFuerTcpdf($svg);
                $svg = self::useHrefFuerTcpdf($svg);
                $pdf->Ln(10);
                // height NIE 0/auto lassen - derselbe TCPDF-Hoehenberechnungs-
                // Bug wie bei bildDivZuImg() (siehe dortigen Kommentar)
                // greift auch hier: ImageSVG() seedet $ow=$w intern VOR dem
                // Parsen der viewBox, ein uebergebenes height=0 wuerde auf
                // 1mm statt der beabsichtigten ~51mm fallen und das gesamte
                // Titelseiten-Bild auf Briefmarkengroesse stauchen
                // (Nutzerbeleg 2026-09-16: "das Bild auf der Titelseite ist
                // immer noch mini").
                $pdf->ImageSVG('@' . $svg, null, null, self::DECKBLATT_BILD_BREITE_MM, self::DECKBLATT_BILD_HOEHE_MM, '', '', 'C');
            }
        }
    }

    /** $modell/$optionen/$partnerName: siehe Dokumentation::alsMarkdown(). */
    public static function alsPdf(array $modell, array $optionen, string $partnerName): string
    {
        $k = $modell['kopf'];
        $titel = ($k['titel'] !== null && $k['titel'] !== '') ? $k['titel'] : \FM\Lang::t('doku.titel_fallback');
        $dokuTitel = trim($partnerName . ' ' . \FM\Lang::t('doku.anlagendokumentation'));

        $vollTitel = $titel . " \xe2\x80\x93 " . $dokuTitel;

        $pdf = new DokumentationTcpdf('P', 'mm', 'A4', true, 'UTF-8');
        $pdf->SetCreator('SmartFleet');
        $pdf->SetAuthor($partnerName !== '' ? $partnerName : 'SmartFleet');
        $pdf->SetTitle($vollTitel);
        $pdf->setKopfzeilenTitel($vollTitel);
        $pdf->SetMargins(15, 20, 15);
        $pdf->SetAutoPageBreak(true, 20);
        $pdf->SetFont('dejavusans', '', 10);

        // Bild des ERSTEN Miniservers der Datei (Dokumentreihenfolge, also
        // der Haupt-Miniserver/Gateway bei mehreren vernetzten
        // Miniservern) - nur wenn eine Zuordnung existiert.
        $miniserverBildDatei = !empty($modell['miniserver'])
            ? Dokumentation::bildFuerMiniserverModell($modell['miniserver'][0]['modell'])
            : null;
        self::deckblatt($pdf, $titel, $dokuTitel, $k, $miniserverBildDatei);
        // Deckblatt-Seite jetzt ABSCHLIESSEN, waehrend printHeader/printFooter
        // noch false sind - TCPDF schreibt die Fusszeile einer Seite erst
        // beim NAECHSTEN AddPage() (lazy), zu dem Zeitpunkt waeren die Flags
        // schon wieder auf true. endPage() ist gegen doppelten Aufruf
        // abgesichert (prueft !$this->pageopen[$this->page]) - die spaetere
        // AddPage() ruft intern nochmal endPage() auf, die aber dann sofort
        // zurueckkehrt.
        $pdf->endPage();

        $pdf->setPrintHeader(true);
        $pdf->setPrintFooter(true);
        // Seite des Inhaltsverzeichnisses steht schon fest (direkt nach dem
        // Deckblatt) - KEINE fruehe addTOCPage()-Reservierung mehr: TCPDFs
        // addTOC() navigiert NICHT zu einer vorreservierten Seite, sondern
        // schreibt an der AKTUELLEN Cursor-Position und verschiebt die dabei
        // neu entstandenen Seiten per movePage() erst danach an $page. Eine
        // frueh reservierte Seite bliebe deshalb permanent leer.
        $tocSeite = $pdf->getPage() + 1;

        if (!empty($optionen['hardware']) && !empty($modell['hardware_anlagenweit'])) {
            $htitel = \FM\Lang::t('doku.uebersicht_hardware_anlagenweit');
            self::kapitel(
                $pdf,
                $htitel,
                '<h2>' . Layout::esc($htitel) . '</h2>' . Dokumentation::hardwareEintraegeAlsHtml($modell['hardware_anlagenweit'], 'h3')
            );
        }

        $nutzerHtml = Dokumentation::nutzerAlsHtml($modell['nutzer'], $modell['nutzergruppen']);
        if ($nutzerHtml !== '') {
            self::kapitel($pdf, \FM\Lang::t('doku.uebersicht_nutzer'), $nutzerHtml);
        }

        foreach ($modell['miniserver'] as $ms) {
            self::kapitel($pdf, $ms['name'] . ' (' . $ms['modell'] . ')', Dokumentation::miniserverAlsHtml($ms, $optionen));
        }

        // Objekte sind anlagenweit und werden IMMER gerendert (auch leer) -
        // dieselbe unbedingte Reihenfolge wie am Ende von
        // Dokumentation::alsMarkdown()/alsHtml().
        self::kapitel($pdf, \FM\Lang::t('doku.uebersicht_objekte'), Dokumentation::objekteAlsHtml($modell['objekte'], $optionen));

        // Jetzt erst das Inhaltsverzeichnis bauen - genau dem TCPDF-Vertrag
        // folgend: addTOCPage() oeffnet die Seite, DANN wird geschrieben,
        // DANN schliesst endTOCPage() sie. addTOC() verschiebt diese neu
        // geschriebene(n) Seite(n) intern an $tocSeite.
        $pdf->addTOCPage();
        $pdf->SetFont('dejavusans', 'B', 14);
        $pdf->Cell(0, 10, \FM\Lang::t('doku.inhaltsverzeichnis'), 0, 1, 'L');
        $pdf->Ln(4);
        // addTOC() schreibt die Eintraege in der zuletzt gesetzten Schrift -
        // ohne diesen Reset blieben sie in der fetten 14pt-Ueberschriftschrift
        // (Review-Befund 2).
        $pdf->SetFont('dejavusans', '', 10);
        $pdf->addTOC($tocSeite, 'dejavusans', '.', \FM\Lang::t('doku.inhaltsverzeichnis'), '', array(20, 40, 70));
        $pdf->endTOCPage();

        return (string)$pdf->Output('', 'S');
    }
}
