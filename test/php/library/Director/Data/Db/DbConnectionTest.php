<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Data\Db;

use Icinga\Data\ConfigObject;
use Icinga\Module\Director\Db;
use Icinga\Module\Director\Test\BaseTestCase;

class DbConnectionTest extends BaseTestCase
{
    public function testColumnIsLeftAloneOnMysql(): void
    {
        $this->assertSame('s.setting_value', $this->connectionTo('mysql')->castColToInteger('s.setting_value'));
    }

    public function testColumnIsCastOnPostgres(): void
    {
        $this->assertSame(
            'CAST(s.setting_value AS INTEGER)',
            $this->connectionTo('pgsql')->castColToInteger('s.setting_value')
        );
    }

    private function connectionTo(string $type): Db
    {
        // Nothing connects until a query runs, so no server is needed
        return new Db(new ConfigObject(['db' => $type, 'host' => 'nowhere.invalid', 'dbname' => 'director']));
    }
}
