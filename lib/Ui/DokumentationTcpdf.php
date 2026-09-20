<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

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

    public function Header()
    {
        $this->SetFont('dejavusans', '', 8);
        $this->SetTextColor(120, 120, 120);
        $this->SetY(8);
        $this->Cell(0, 6, $this->kopfzeilenTitel, 0, 0, 'L');
        $this->SetTextColor(0, 0, 0);
    }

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
