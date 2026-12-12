<?php
// PDO-Erweiterung, die den Tabellen-Prefix "fm_" gegen den konfigurierten
// Prefix austauscht, bevor SQL an die Datenbank geht. Wird ausschliesslich
// von Db::connect() gebaut - siehe dort fuer den Grund, warum das an dieser
// einen Stelle passiert und nicht an jeder der rund 175 Stellen im Server,
// die einen Tabellennamen wie "fm_site" schreiben.
declare(strict_types=1);

namespace FM;

use PDO;
use PDOStatement;

final class PrefixedPdo extends PDO
{
    /** @var string */
    private $prefix;

    public function __construct(string $dsn, string $user, string $pass, array $optionen, string $prefix)
    {
        parent::__construct($dsn, $user, $pass, $optionen);
        $this->prefix = $prefix;
    }

    /**
     * Wortgrenze im Muster: nur "fm_" als eigenstaendiger Bezeichnerteil
     * wird ersetzt, nichts, das die Buchstabenfolge nur zufaellig enthaelt.
     * Im gesamten SQL-Text dieses Projekts steht "fm_" ausschliesslich als
     * Tabellennamen-Prefix (gemessen, siehe CLAUDE.md) - eine dynamisch
     * gebaute GET_LOCK-Kennung ("fm_bg_" in Metrics.php) wird nicht
     * getroffen, weil sie als gebundener Parameter uebergeben wird, nie als
     * Teil des SQL-Textes selbst.
     */
    private function ersetzen(string $sql): string
    {
        if ($this->prefix === 'fm_') {
            return $sql;
        }
        return preg_replace('/\bfm_/', $this->prefix, $sql);
    }

    /**
     * @param string $statement
     * @return int|false
     */
    public function exec($statement)
    {
        return parent::exec($this->ersetzen($statement));
    }

    /**
     * @param string $statement
     * @param int|null $modus
     * @return PDOStatement|false
     */
    public function query($statement, $modus = null, ...$rest)
    {
        $statement = $this->ersetzen($statement);
        if ($modus === null) {
            return parent::query($statement);
        }
        return parent::query($statement, $modus, ...$rest);
    }

    /**
     * @param string $statement
     * @param array $optionen
     * @return PDOStatement|false
     */
    public function prepare($statement, $optionen = array())
    {
        return parent::prepare($this->ersetzen($statement), $optionen);
    }
}
