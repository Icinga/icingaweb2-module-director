<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Controllers;

use Icinga\Module\Director\Controllers\SuggestController;
use Icinga\Module\Director\DataType\DataTypeDatalist;
use Icinga\Module\Director\Objects\DirectorDatafield;
use Icinga\Module\Director\Objects\DirectorDatalist;
use Icinga\Module\Director\Test\BaseTestCase;
use ReflectionClass;

class SuggestControllerTest extends BaseTestCase
{
    private const PREFIX = '___TEST___suggest_';

    public function testSuggestsTheEntriesOfTheDatalistBehindADatafield(): void
    {
        $db = $this->getDb();

        $datalist = DirectorDatalist::create(['list_name' => self::PREFIX . 'list', 'owner' => 'test'], $db);
        $datalist->setEntries([
            (object) ['entry_name' => 'a', 'entry_value' => 'Alpha', 'allowed_roles' => null],
            (object) ['entry_name' => 'b', 'entry_value' => 'Beta', 'allowed_roles' => null],
        ]);
        $datalist->store();

        DirectorDatafield::create([
            'varname'  => self::PREFIX . 'field',
            'caption'  => 'Suggest test',
            'datatype' => DataTypeDatalist::class,
            'settings' => ['datalist_id' => $datalist->get('id'), 'behavior' => 'strict'],
        ], $db)->store();

        $this->assertSame(
            ['a', 'b'],
            $this->suggestDataListValues($db, self::PREFIX . 'field')
        );
    }

    public function testSuggestsNothingForAFieldWithoutADatalist(): void
    {
        $this->assertSame([], $this->suggestDataListValues($this->getDb(), self::PREFIX . 'unknown'));
    }

    protected function tearDown(): void
    {
        if ($this->hasDb()) {
            $dba = $this->getDb()->getDbAdapter();
            $dba->delete('director_datafield', $dba->quoteInto('varname LIKE ?', self::PREFIX . '%'));
            $dba->delete('director_datalist', $dba->quoteInto('list_name LIKE ?', self::PREFIX . '%'));
        }

        parent::tearDown();
    }

    private function suggestDataListValues($db, string $field): array
    {
        $controller = (new ReflectionClass(SuggestController::class))->newInstanceWithoutConstructor();
        $property = (new ReflectionClass(SuggestController::class))->getParentClass()->getProperty('db');
        $property->setValue($controller, $db);

        return self::callMethod($controller, 'suggestDataListValues', [$field]);
    }
}
