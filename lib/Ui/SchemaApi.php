<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use FM\Audit;
use FM\Chart;
use FM\Dashboard;
use FM\DashboardDaten;
use FM\Lang;
use FM\Lizenz;
use FM\Rollen;
use FM\Schema;
use FM\SchemaDaten;
use FM\SchemaIconKatalog;
use FM\Store;
use FM\Systemmetriken;
use PDO;

require_once __DIR__ . '/../Audit.php';
require_once __DIR__ . '/../BackupStore.php';
require_once __DIR__ . '/../Chart.php';
require_once __DIR__ . '/../Dashboard.php';
require_once __DIR__ . '/../DashboardDaten.php';
require_once __DIR__ . '/../Lang.php';
require_once __DIR__ . '/../Lizenz.php';
require_once __DIR__ . '/../Rollen.php';
require_once __DIR__ . '/../Schema.php';
require_once __DIR__ . '/../SchemaIconKatalog.php';
require_once __DIR__ . '/../SchemaBild.php';
require_once __DIR__ . '/../SchemaDaten.php';
require_once __DIR__ . '/../Storage.php';
require_once __DIR__ . '/../Store.php';
require_once __DIR__ . '/../Systemmetriken.php';
require_once __DIR__ . '/../Nummern.php';
require_once __DIR__ . '/Layout.php';

final class SchemaApi
{

    const MIN = array(
        'liste' => 'betrachter', 'lesen' => 'betrachter', 'daten' => 'betrachter',
        'verlauf' => 'betrachter',
        'quellen' => 'administrator', 'quelle_wert' => 'administrator', 'icons' => 'administrator',
        'anlegen' => 'administrator', 'umbenennen' => 'administrator', 'loeschen' => 'administrator',
        'elemente_speichern' => 'administrator', 'bild_loeschen' => 'administrator',
        'bild_modus' => 'administrator',
    );

    const MIT_ID = array('lesen', 'daten', 'verlauf', 'quelle_wert', 'umbenennen', 'loeschen',
                         'elemente_speichern', 'bild_loeschen', 'bild_modus');

    public static function entscheiden(
        PDO $pdo, array $chk, array $wer, string $siteId, string $aktion, array $daten, int $now,
        ?string $stufe = null, ?string $matrixPfad = null, ?string $signerPub32 = null,
        array $cfg = array(), ?callable $bildWeg = null
    ): array {
        $fehl = function (string $code): array { return array('ok' => false, 'code' => $code, 'data' => array()); };
        $gut  = function (array $data = array()): array { return array('ok' => true, 'code' => '', 'data' => $data); };

        if (!Layout::sessionOk($chk)) {
            return $fehl('sitzung');
        }
        if (!isset(self::MIN[$aktion])) {
            return $fehl('ungueltig');
        }
        $store = new Store($pdo);
        $site  = $store->siteById($siteId);

        if (empty($site) || !isset($site['state']) || $site['state'] !== 'active'
            || !Rollen::darfAmStandort($wer, $siteId, 'betrachter', $pdo)) {
            return $fehl('unbekannt');
        }
        if (!Rollen::darfAmStandort($wer, $siteId, self::MIN[$aktion], $pdo)) {
            return $fehl('berechtigung');
        }
        $tier = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
        $pfad = $matrixPfad !== null ? $matrixPfad : Lizenz::STANDARD_PFAD;
        if (!Schema::erlaubt($tier, $pfad, $signerPub32)) {
            return $fehl('lizenz');
        }

        $msno = null;
        if (isset($daten['msno'])) {
            if (!is_int($daten['msno']) || $daten['msno'] < 0 || $daten['msno'] > 999) {
                return $fehl('ungueltig');
            }
            $msno = $daten['msno'];
        }

        $schema = null;
        if (in_array($aktion, self::MIT_ID, true)) {
            if (!isset($daten['id']) || !is_string($daten['id'])) {
                return $fehl('ungueltig');
            }
            $schema = Schema::lesen($pdo, $daten['id']);
            if ($schema === null || $schema['site_id'] !== $siteId) {
                return $fehl('unbekannt');
            }
        }

        switch ($aktion) {
            case 'liste':
                $grenze = Schema::wirksam($cfg, $tier, $pfad, $signerPub32);
                return $gut(array(
                    'zeilen' => self::mitFreigabe($pdo, $siteId, Schema::liste($pdo, $siteId, $msno)),
                    'anzahl' => Schema::anzahl($pdo, $siteId),
                    'max'    => $grenze['max_schemas'],
                ));

            case 'lesen':
                return $gut(array(
                    'schema'   => $schema,
                    'elemente' => Schema::elemente($pdo, $schema['id']),
                ));

            case 'daten':

                return $gut(array('elemente' => SchemaDaten::alle(
                    $pdo, $schema, Schema::elemente($pdo, $schema['id']), $now, $tier, $cfg,
                    $pfad, $signerPub32
                )));

            case 'verlauf':

                if (!isset($daten['element']) || !is_string($daten['element'])) {
                    return $fehl('ungueltig');
                }

                $ansicht = null;
                if (isset($daten['ansicht'])) {
                    if (!is_string($daten['ansicht']) || !in_array($daten['ansicht'], \FM\ChartFreigabe::STUFEN, true)) {
                        return $fehl('ungueltig');
                    }
                    $ansicht = $daten['ansicht'];
                }
                foreach (Schema::elemente($pdo, $schema['id']) as $e) {
                    if ($e['id'] !== $daten['element']) {
                        continue;
                    }
                    if ($ansicht !== null) {
                        $e['stufe'] = $ansicht;
                    }
                    $voll = SchemaDaten::eineVoll($pdo, $schema, $e, $now, $tier, $cfg, $pfad, $signerPub32);
                    if ($voll === null) {
                        return $fehl('ungueltig');
                    }

                    $an = SchemaDaten::anzeige($e, null, isset($voll['einheit']) ? (string)$voll['einheit'] : '');
                    $voll['einheit'] = $an['einheit'];
                    if ($e['beschriftung'] !== null && $e['beschriftung'] !== '') {
                        $voll['label'] = (string)$e['beschriftung'];
                    }
                    return $gut(array('element' => $voll));
                }
                return $fehl('unbekannt');

            case 'quelle_wert':

                $pseudo = array(
                    'id' => 'vorschau',
                    'art' => isset($daten['art']) && is_string($daten['art']) ? $daten['art'] : '',
                    'msno' => isset($daten['msno_quelle']) && is_int($daten['msno_quelle'])
                        ? $daten['msno_quelle'] : 0,
                    'ziel' => isset($daten['ziel']) && is_string($daten['ziel']) ? $daten['ziel'] : '',
                    'stufe' => isset($daten['stufe']) && is_string($daten['stufe'])
                        ? $daten['stufe'] : 'fein',
                    'zoom' => isset($daten['zoom']) && is_string($daten['zoom']) && $daten['zoom'] !== ''
                        ? $daten['zoom'] : null,
                    'einheit' => (isset($daten['einheit']) && is_string($daten['einheit']))
                        ? $daten['einheit'] : null,
                    'zu_0' => (isset($daten['zu_0']) && is_string($daten['zu_0']) && $daten['zu_0'] !== '')
                        ? $daten['zu_0'] : null,
                    'zu_1' => (isset($daten['zu_1']) && is_string($daten['zu_1']) && $daten['zu_1'] !== '')
                        ? $daten['zu_1'] : null,
                );
                if (!in_array($pseudo['art'], Schema::DATEN_ARTEN, true)) {
                    return $fehl('ungueltig');
                }

                $pseudoAuto = array_merge($pseudo, array(
                    'id' => 'vorschau_auto', 'einheit' => null, 'zu_0' => null, 'zu_1' => null,
                ));
                $liste = SchemaDaten::alle(
                    $pdo, $schema, array($pseudo, $pseudoAuto), $now, $tier, $cfg, $pfad, $signerPub32
                );
                return $gut(array(
                    'wert' => $liste[0],
                    'einheit_auto' => isset($liste[1]['einheit']) ? (string)$liste[1]['einheit'] : '',
                ));

            case 'icons':
                return $gut(self::icons());

            case 'quellen':
                return $gut(self::quellen(
                    $pdo, $siteId, $msno, $tier, $pfad, $signerPub32,
                    isset($daten['id']) && is_string($daten['id']) ? $daten['id'] : ''
                ));

            case 'anlegen':
                if (!isset($daten['name']) || !is_string($daten['name'])) {
                    return $fehl('ungueltig');
                }

                if ($msno !== null && !self::geraetGibtEs($pdo, $store, $siteId, $msno)) {
                    return $fehl('ungueltig');
                }
                $grenze = Schema::wirksam($cfg, $tier, $pfad, $signerPub32);
                Audit::log($pdo, $wer, 'schema_anlegen', $siteId,
                    ($msno === null ? 'standort' : 'ms' . $msno) . ': ' . $daten['name'], $now);
                $erg = Schema::anlegen($pdo, $siteId, $msno, $daten['name'],
                    isset($wer['id']) ? (int)$wer['id'] : null, $now, $grenze['max_schemas']);
                return $erg['ok'] ? $gut(array('id' => $erg['id'])) : $fehl($erg['code']);

            case 'umbenennen':
                if (!isset($daten['name']) || !is_string($daten['name'])) {
                    return $fehl('ungueltig');
                }
                Audit::log($pdo, $wer, 'schema_umbenennen', $siteId, $schema['id'], $now);
                return Schema::umbenennen($pdo, $schema['id'], $daten['name'], $now)
                    ? $gut() : $fehl('name');

            case 'loeschen':
                Audit::log($pdo, $wer, 'schema_loeschen', $siteId,
                    $schema['id'] . ': ' . $schema['name'], $now);
                return Schema::loeschen($pdo, $schema['id'], $bildWeg) ? $gut() : $fehl('unbekannt');

            case 'elemente_speichern':
                if (!isset($daten['elemente']) || !is_array($daten['elemente'])) {
                    return $fehl('ungueltig');
                }

                Audit::log($pdo, $wer, 'schema_elemente', $siteId,
                    $schema['id'] . ': ' . count($daten['elemente']), $now);
                $erg = Schema::elementeSpeichern($pdo, $schema, $daten['elemente'], $now);

                return $erg['ok'] ? $gut(array('ids' => $erg['ids'])) : $fehl($erg['code']);

            case 'bild_modus':

                if (!isset($daten['modus']) || !is_string($daten['modus'])) {
                    return $fehl('ungueltig');
                }
                Audit::log($pdo, $wer, 'schema_bild_modus', $siteId,
                    $schema['id'] . ': ' . $daten['modus'], $now);
                return Schema::bildModusSetzen($pdo, $schema['id'], $daten['modus'], $now)
                    ? $gut() : $fehl('ungueltig');

            case 'bild_loeschen':
                Audit::log($pdo, $wer, 'schema_bild_weg', $siteId, $schema['id'], $now);
                if ($schema['bild_datei'] !== null && $schema['bild_datei'] !== '' && $bildWeg !== null) {
                    $bildWeg((string)$schema['site_id'], (string)$schema['bild_datei']);
                }
                $pdo->prepare('UPDATE fm_schema SET bild_datei = NULL, bild_typ = NULL,'
                    . ' bild_w = NULL, bild_h = NULL, bild_bytes = NULL, updated_at = ? WHERE id = ?')
                    ->execute(array($now, $schema['id']));
                return $gut();
        }
        return $fehl('ungueltig');
    }

    public static function bildSetzen(
        PDO $pdo, array $chk, array $wer, string $siteId, string $schemaId, array $datei,
        \FM\BackupStore $bs, array $cfg, int $now,
        ?string $stufe = null, ?string $matrixPfad = null, ?string $signerPub32 = null
    ): array {
        $fehl = function (string $code): array { return array('ok' => false, 'code' => $code, 'data' => array()); };

        if (!Layout::sessionOk($chk)) {
            return $fehl('sitzung');
        }
        $store = new Store($pdo);
        $site  = $store->siteById($siteId);
        if (empty($site) || !isset($site['state']) || $site['state'] !== 'active'
            || !Rollen::darfAmStandort($wer, $siteId, 'betrachter', $pdo)) {
            return $fehl('unbekannt');
        }
        if (!Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
            return $fehl('berechtigung');
        }
        $tier = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
        $pfad = $matrixPfad !== null ? $matrixPfad : Lizenz::STANDARD_PFAD;
        if (!Schema::erlaubt($tier, $pfad, $signerPub32)) {
            return $fehl('lizenz');
        }
        $schema = Schema::lesen($pdo, $schemaId);
        if ($schema === null || $schema['site_id'] !== $siteId) {
            return $fehl('unbekannt');
        }

        if (!isset($datei['error']) || (int)$datei['error'] !== UPLOAD_ERR_OK
            || !isset($datei['tmp_name']) || !is_string($datei['tmp_name'])) {

            $zuGross = isset($datei['error'])
                && in_array((int)$datei['error'], array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE), true);
            return $fehl($zuGross ? 'gross' : 'upload');
        }
        $groesse = isset($datei['size']) ? (int)$datei['size'] : 0;
        $gepruef = \FM\SchemaBild::pruefen((string)$datei['tmp_name'], $groesse);
        if (!$gepruef['ok']) {
            return $fehl($gepruef['code']);
        }

        $siteConfig = $store->config($siteId);
        if (!\FM\Storage::hatPlatz($bs, $siteId, $groesse, $siteConfig, $cfg)) {
            \FM\Storage::meldeAbgelehnt($pdo, $siteId, 'Hintergrundbild abgelehnt', $now);
            return $fehl('speicher');
        }

        Audit::log($pdo, $wer, 'schema_bild', $siteId,
            $schema['id'] . ': ' . $gepruef['w'] . 'x' . $gepruef['h'], $now);

        $name = \FM\SchemaBild::ablegen($bs, $siteId, (string)$datei['tmp_name'], (string)$gepruef['typ']);
        if ($name === null) {
            return $fehl('ablage');
        }
        $alt = $schema['bild_datei'];
        $pdo->prepare('UPDATE fm_schema SET bild_datei = ?, bild_typ = ?, bild_w = ?, bild_h = ?,'
            . ' bild_bytes = ?, updated_at = ? WHERE id = ?')
            ->execute(array($name, $gepruef['typ'], $gepruef['w'], $gepruef['h'],
                            $groesse, $now, $schema['id']));

        if ($alt !== null && $alt !== '' && $alt !== $name) {
            \FM\SchemaBild::loeschen($bs, $siteId, (string)$alt);
        }
        return array('ok' => true, 'code' => '', 'data' => array(
            'datei' => $name, 'w' => $gepruef['w'], 'h' => $gepruef['h'],
        ));
    }

    private static function geraetGibtEs(PDO $pdo, Store $store, string $siteId, int $msno): bool
    {

        if (\FM\Nummern::istGeraet($pdo, $siteId, $msno)) {
            return true;
        }
        foreach ($store->miniservers($siteId) as $m) {
            if ((int)$m['msno'] === $msno) {
                return true;
            }
        }
        return false;
    }

    private static function icons(): array
    {
        $sprache = Lang::aktuell();
        $andere  = ($sprache === 'de') ? 'en' : 'de';
        $alt = Lang::mitSprache($andere, function (): array {
            $n = array();
            foreach (array_keys(SchemaIconKatalog::ICONS) as $name) {
                $n[$name] = Lang::t('schemaicon.' . $name);
            }
            return $n;
        });
        $gruppen = array();
        foreach (SchemaIconKatalog::GRUPPEN as $g) {
            $gruppen[] = array('key' => $g, 'name' => Lang::t('schemaicon_gruppe.' . $g));
        }
        $icons = array();
        foreach (SchemaIconKatalog::ICONS as $name => $e) {
            $icons[] = array(
                'n' => $name, 'g' => $e[0], 'name' => Lang::t('schemaicon.' . $name),
                'alt' => $alt[$name], 'p' => $e[1], 'pf' => $e[2],
            );
        }
        return array(
            'version' => SchemaIconKatalog::VERSION, 'viewbox' => SchemaIconKatalog::VIEWBOX,
            'gruppen' => $gruppen, 'icons' => $icons,
        );
    }

    private static function quellen(
        PDO $pdo, string $siteId, ?int $msno, string $tier, string $pfad, ?string $signer,
        string $eigeneId = ''
    ): array {
        $chartsOk = Chart::erlaubt($tier, $pfad, $signer);
        $geraete  = array();
        foreach (DashboardDaten::geraete($pdo, $siteId) as $g) {
            $nr = (int)$g['msno'];
            if ($msno !== null && $nr !== $msno) {
                continue;
            }
            $werte = array();
            if ($chartsOk && empty($g['ist_loxberry'])) {
                foreach (Chart::darstellungListe($pdo, $siteId, $nr) as $z) {
                    $werte[] = array(
                        'ziel'  => (string)$z['block_uuid'] . '|' . (string)$z['out_name'],
                        'label' => (string)$z['label'],
                    );
                }
            }
            $system = array();
            foreach (Systemmetriken::katalog(!empty($g['ist_loxberry']), isset($g['agent_typ']) && $g['agent_typ'] === 'esp32') as $k => $def) {
                $system[] = array('ziel' => $k, 'label' => \FM\Lang::t($def['label']));
            }
            $geraete[] = array(
                'msno' => $nr, 'name' => (string)$g['name'],
                'wert' => $werte, 'system' => $system,
            );
        }

        $schemata = array();
        $st = $pdo->prepare('SELECT id, name, msno FROM fm_schema WHERE site_id = ? ORDER BY name ASC');
        $st->execute(array($siteId));
        foreach ($st->fetchAll() as $r) {
            if ((string)$r['id'] === $eigeneId) {
                continue;
            }
            $schemata[] = array(
                'ziel' => (string)$r['id'], 'label' => (string)$r['name'],
                'msno' => $r['msno'] === null ? null : (int)$r['msno'],
            );
        }

        $dashboards = array();
        $st = $pdo->prepare('SELECT id, name, msno FROM fm_dashboard WHERE site_id = ? ORDER BY name ASC');
        $st->execute(array($siteId));
        foreach ($st->fetchAll() as $r) {
            $dashboards[] = array(
                'ziel' => (string)$r['id'], 'label' => (string)$r['name'],
                'msno' => $r['msno'] === null ? null : (int)$r['msno'],
            );
        }

        return array(
            'geraete' => $geraete, 'charts_lizenz' => $chartsOk,
            'schemata' => $schemata, 'dashboards' => $dashboards,
        );
    }

    private static function mitFreigabe(PDO $pdo, string $siteId, array $zeilen): array
    {
        $aktiv = \FM\ChartFreigabe::aktiveZiele($pdo, $siteId, 0, 'schema');
        foreach ($zeilen as &$z) {
            $z['freigabe_aktiv'] = isset($aktiv['0|' . \FM\ChartFreigabe::ziel('schema', (string)$z['id'])]);
        }
        unset($z);
        return $zeilen;
    }
}
