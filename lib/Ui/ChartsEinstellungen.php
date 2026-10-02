<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use FM\Audit;
use FM\Chart;
use FM\Lizenz;
use FM\Rollen;
use PDO;

require_once __DIR__ . '/../Chart.php';

final class ChartsEinstellungen
{
    public static function globalSpeichern(PDO $pdo, array $chk, array $wer, array $cfg, array $werte, int $now, ?string $stufe = null): array
    {
        if (!Layout::sessionOk($chk)) {
            return array('ok' => false, 'code' => 'sitzung');
        }
        if (!Rollen::darf($wer, 'inhaber')) {
            return array('ok' => false, 'code' => 'berechtigung');
        }
        $tier = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
        if ($tier !== 'enterprise') {
            return array('ok' => false, 'code' => 'lizenz');
        }
        if (Chart::locked($cfg)) {
            return array('ok' => false, 'code' => 'gesperrt');
        }
        if (!Chart::gueltig($werte)) {
            return array('ok' => false, 'code' => 'ungueltig');
        }
        Audit::log($pdo, $wer, 'chart_grenzen_global', '', json_encode($werte), $now);
        Chart::inhaberSetzen($pdo, $werte);
        return array('ok' => true, 'code' => '');
    }
}
