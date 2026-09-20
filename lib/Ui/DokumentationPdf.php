<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/DokumentationTcpdf.php';
require_once __DIR__ . '/Dokumentation.php';
require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/../Lang.php';

final class DokumentationPdf
{

    private const CSS = '.dk-doc{font-family:dejavusans;color:#1a2330;font-size:10pt;}'
        . '.dk-doc h2{color:#143a66;}'
        . '.dk-doc h3{color:#0d2b4d;}'
        . '.dk-doc h4{color:#0d2b4d;}'
        . '.dk-doc h5{color:#0d2b4d;}'
        . '.dk-doc table{border-collapse:collapse;width:100%;}'
        . '.dk-doc th,.dk-doc td{border:0.2mm solid #e2e8f0;padding:1mm 2mm;text-align:left;}'
        . '.dk-doc th{background-color:#143a66;color:#ffffff;}'
        . '.dk-doc .dk-mono{font-family:courier;}';

    private static function thStyleInline(string $html): string
    {
        return str_replace(
            '<th>',
            '<th style="background-color:#143a66;color:#ffffff;border:0.2mm solid #e2e8f0;padding:1mm 2mm;text-align:left;">',
            $html
        );
    }

    private static function useHrefFuerTcpdf(string $svg): string
    {
        return preg_replace('/(?<!xlink:)\bhref="#/', 'xlink:href="#', $svg);
    }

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

    private const BILD_BREITE_MM = 150;

    private const BILD_HOEHE_MM = self::BILD_BREITE_MM * 360 / 700;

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

            self::seitenumbruchFallsNoetig($pdf, $stueckeDesTeils, 0);
            if ($index > 0 && preg_match('/^<h([34])[^>]*>(.*?)<\/h\1>/is', $teil, $treffer)) {
                $ebene = ((int)$treffer[1]) - 2;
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

    private const BILD_MINDESTHOEHE_MM = 85;

    private const UEBERSCHRIFT_RESERVE_MM = 15;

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

    private const DECKBLATT_BILD_BREITE_MM = 100;

    private const DECKBLATT_BILD_HOEHE_MM = self::DECKBLATT_BILD_BREITE_MM * 360 / 700;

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

            $svg = Layout::assetSvgRoh($miniserverBildDatei);
            if ($svg !== '') {
                $svg = self::symboleAufloesenFuerTcpdf($svg);
                $svg = self::useHrefFuerTcpdf($svg);
                $pdf->Ln(10);

                $pdf->ImageSVG('@' . $svg, null, null, self::DECKBLATT_BILD_BREITE_MM, self::DECKBLATT_BILD_HOEHE_MM, '', '', 'C');
            }
        }
    }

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

        $miniserverBildDatei = !empty($modell['miniserver'])
            ? Dokumentation::bildFuerMiniserverModell($modell['miniserver'][0]['modell'])
            : null;
        self::deckblatt($pdf, $titel, $dokuTitel, $k, $miniserverBildDatei);

        $pdf->endPage();

        $pdf->setPrintHeader(true);
        $pdf->setPrintFooter(true);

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

        self::kapitel($pdf, \FM\Lang::t('doku.uebersicht_objekte'), Dokumentation::objekteAlsHtml($modell['objekte'], $optionen));

        $pdf->addTOCPage();
        $pdf->SetFont('dejavusans', 'B', 14);
        $pdf->Cell(0, 10, \FM\Lang::t('doku.inhaltsverzeichnis'), 0, 1, 'L');
        $pdf->Ln(4);

        $pdf->SetFont('dejavusans', '', 10);
        $pdf->addTOC($tocSeite, 'dejavusans', '.', \FM\Lang::t('doku.inhaltsverzeichnis'), '', array(20, 40, 70));
        $pdf->endTOCPage();

        return (string)$pdf->Output('', 'S');
    }
}
