<?php

// SPDX-FileCopyrightText: 2018 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Icinga\Module\Director\Data\Db;

use Icinga\Data\Db\DbConnection as IcingaDbConnection;
use Icinga\Module\Director\Db\DbUtil;
use RuntimeException;
use Zend_Db_Expr;

class DbConnection extends IcingaDbConnection
{
    public function isMysql()
    {
        return $this->getDbType() === 'mysql';
    }

    public function isPgsql()
    {
        return $this->getDbType() === 'pgsql';
    }

    /**
     * @deprecated
     * @param ?string $binary
     * @return Zend_Db_Expr|Zend_Db_Expr[]|null
     */
    public function quoteBinary($binary)
    {
        return DbUtil::quoteBinaryLegacy($binary, $this->getDbAdapter());
    }

    public function binaryDbResult($value)
    {
        if (is_resource($value)) {
            return stream_get_contents($value);
        }

        return $value;
    }

    /**
     * Prepare a text column of numbers for comparison with an integer column
     *
     * @param string $col
     *
     * @return string
     */
    public function castColToInteger(string $col): string
    {
        if (! $this->isPgsql()) {
            return $col;
        }

        return "CAST($col AS INTEGER)";
    }
}
