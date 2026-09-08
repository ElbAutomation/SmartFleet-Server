<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;
use PDOStatement;

final class PrefixedPdo extends PDO
{

    private $prefix;

    public function __construct(string $dsn, string $user, string $pass, array $optionen, string $prefix)
    {
        parent::__construct($dsn, $user, $pass, $optionen);
        $this->prefix = $prefix;
    }

    private function ersetzen(string $sql): string
    {
        if ($this->prefix === 'fm_') {
            return $sql;
        }
        return preg_replace('/\bfm_/', $this->prefix, $sql);
    }

    public function exec($statement)
    {
        return parent::exec($this->ersetzen($statement));
    }

    public function query($statement, $modus = null, ...$rest)
    {
        $statement = $this->ersetzen($statement);
        if ($modus === null) {
            return parent::query($statement);
        }
        return parent::query($statement, $modus, ...$rest);
    }

    public function prepare($statement, $optionen = array())
    {
        return parent::prepare($this->ersetzen($statement), $optionen);
    }
}
