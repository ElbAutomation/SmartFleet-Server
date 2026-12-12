<?php
// Servereinstellung der Chart-Grenzen (Enterprise, nur Inhaber): die
// Vorgabe fuer alle Standorte. Eine Ueberschreibung je Standort setzt
// ChartsApi::entscheiden() mit der Aktion "grenzen". Ist config.php[charts]
// gesetzt, ist beides gesperrt.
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
