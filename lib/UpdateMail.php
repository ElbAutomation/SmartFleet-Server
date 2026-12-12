<?php
// Mails zu Server-Updates an ALLE aktiven Inhaber (Spec
// 2026-09-28-server-updates, Abschnitt 11) - nicht an admin_mail aus
// config.php: Updates betreffen die ganze Installation, und die Rolle
// "Inhaber" ist genau die, die sie verantwortet.
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/MailConfig.php';
require_once __DIR__ . '/Ui/MailLayout.php';

final class UpdateMail
{
    /** Adressen aller aktiven Inhaber. */
    public static function empfaenger(PDO $pdo): array
    {
        $st = $pdo->query("SELECT email FROM fm_puser WHERE rolle = 'inhaber' AND state = 'active' ORDER BY id");
        $out = array();
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $m) {
            $m = trim((string)$m);
            if ($m !== '' && filter_var($m, FILTER_VALIDATE_EMAIL) !== false) {
                $out[] = $m;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * $inhalt: function(): array{0: string Betreff, 1: string[] Absaetze} -
     * wird fuer JEDEN Empfaenger in dessen Sprache aufgerufen (Lang::t()
     * darin liefert dann seine Sprache). Die Absaetze werden mit Leerzeile
     * verbunden und fuer HTML einzeln maskiert.
     */
    public static function senden(PDO $pdo, array $cfg, callable $inhalt, ?callable $sender = null): array
    {
        $erg = array('gesendet' => 0, 'fehler' => 0);
        $an = self::empfaenger($pdo);
        if (count($an) === 0) {
            return $erg;
        }
        $baseUrl = isset($cfg['base_url']) ? (string)$cfg['base_url'] : '';
        $partner = MailConfig::partnerName($pdo);
        $mailerCfg = MailConfig::effective($pdo, $cfg);
        $versand = ($sender !== null) ? $sender : array('FM\\Mailer', 'send');
        foreach ($an as $m) {
            list($betreff, $text, $html) = Lang::mitSprache(Lang::fuerAdresse($pdo, $m), function () use ($inhalt, $baseUrl, $partner) {
                list($betreff, $absaetze) = $inhalt();
                $html = '';
                foreach ($absaetze as $a) {
                    $html .= '<p>' . nl2br(htmlspecialchars((string)$a, ENT_QUOTES, 'UTF-8')) . '</p>';
                }
                return array($betreff, implode("\n\n", $absaetze), \FM\Ui\MailLayout::render($betreff, $html, $baseUrl, $partner));
            });
            $r = call_user_func($versand, $mailerCfg, $m, $betreff, $text, $html);
            if (!empty($r['ok'])) {
                $erg['gesendet']++;
            } else {
                $erg['fehler']++;
                error_log('fm update: Mail an einen Inhaber gescheitert: ' . (isset($r['error']) ? (string)$r['error'] : ''));
            }
        }
        return $erg;
    }
}
