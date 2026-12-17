<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Web\Controller;

use Icinga\Module\Director\Controllers\SuggestController;
use Icinga\Module\Director\DataType\DataTypeDatalist;
use Icinga\Module\Director\Objects\DirectorDatafield;
use Icinga\Module\Director\Objects\DirectorDatalist;
use Icinga\Module\Director\Objects\DirectorDatalistEntry;
use Icinga\Module\Director\Test\BaseTestCase;
use Icinga\Module\Director\Web\Controller\ActionController;
use ReflectionClass;
use ReflectionProperty;

class SuggestControllerTest extends BaseTestCase
{
    private const DATALIST = '___TEST___datacenters';
    private const DATAFIELD_VAR = '___TEST___datacenter';

    public function setUp(): void
    {
        parent::setUp();

        if ($this->hasDb()) {
            $this->cleanup();
        }
    }

    public function tearDown(): void
    {
        if ($this->hasDb()) {
            $this->cleanup();
        }

        parent::tearDown();
    }

    public function testDataListValuesOfAFieldAreSortedByTheirLabel(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $this->createDataListField();

        $controller = (new ReflectionClass(SuggestController::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(ActionController::class, 'db'))->setValue($controller, $this->getDb());

        $suggestions = self::callMethod($controller, 'suggestDataListValues', [self::DATAFIELD_VAR]);

        $this->assertSame(['ams1', 'fra1'], $suggestions);
    }

    private function createDataListField(): void
    {
        $db = $this->getDb();

        $list = DirectorDatalist::create([
            'list_name' => self::DATALIST,
            'owner'     => 'test',
        ], $db);
        $list->store();

        foreach (['fra1' => 'Frankfurt', 'ams1' => 'Amsterdam'] as $name => $label) {
            DirectorDatalistEntry::create([
                'list_id'     => $list->get('id'),
                'entry_name'  => $name,
                'entry_value' => $label,
                'format'      => 'string',
            ], $db)->store();
        }

        DirectorDatafield::create([
            'varname'     => self::DATAFIELD_VAR,
            'caption'     => 'Datacenter',
            'datatype'    => DataTypeDatalist::class,
            'datalist_id' => $list->get('id'),
        ], $db)->store();
    }

    private function cleanup(): void
    {
        $dba = $this->getDb()->getDbAdapter();

        // Field settings and list entries are removed along with their parent
        $dba->delete('director_datafield', $dba->quoteInto('varname = ?', self::DATAFIELD_VAR));
        $dba->delete('director_datalist', $dba->quoteInto('list_name = ?', self::DATALIST));
    }
}
