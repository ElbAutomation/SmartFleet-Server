<?php
// TCPDF-Unterklasse fuer die Anlagendokumentation als PDF (Phase 2, siehe
// docs/superpowers/specs/2026-09-15-dokumentation-phase2-pdf-design.md,
// Abschnitt 3.4) - ueberschreibt nur Header()/Footer() fuer die laufende
// Kopf-/Fusszeile auf jeder Inhaltsseite. Deckblatt und Inhaltsverzeichnis
// bleiben in FM\Ui\DokumentationPdf, die dort setPrintHeader(false) fuer
// das Deckblatt setzt.
declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/../../vendor/tecnickcom/tcpdf/tcpdf.php';
require_once __DIR__ . '/../Lang.php';

final class DokumentationTcpdf extends \TCPDF
{
    private string $kopfzeilenTitel = '';

    public function setKopfzeilenTitel(string $titel): void
    {
        $this->kopfzeilenTitel = $titel;
    }

    /** @see \TCPDF::Header() */
    public function Header()
    {
        $this->SetFont('dejavusans', '', 8);
        $this->SetTextColor(120, 120, 120);
        $this->SetY(8);
        $this->Cell(0, 6, $this->kopfzeilenTitel, 0, 0, 'L');
        $this->SetTextColor(0, 0, 0);
    }

    /**
     * @see \TCPDF::Footer()
     * getAliasNumPage()/getAliasNbPages() liefern zur Aufrufzeit noch KEINE
     * Zahlen, sondern TCPDF-interne Text-Platzhalter (z.B. "{nb}") - TCPDF
     * ersetzt sie erst beim finalen Output() global im ganzen Dokument.
     * doku.seite_von ist deshalb bewusst mit %s statt %d angelegt (siehe
     * Task 3) - ein %d wuerde den Platzhalter sofort zu "0" zwingen.
     */
    public function Footer()
    {
        $this->SetFont('dejavusans', '', 8);
        $this->SetTextColor(120, 120, 120);
        $this->SetY(-15);
        $text = \FM\Lang::t('doku.seite_von', $this->getAliasNumPage(), $this->getAliasNbPages());
        $this->Cell(0, 10, $text, 0, 0, 'C');
        $this->SetTextColor(0, 0, 0);
    }
}
