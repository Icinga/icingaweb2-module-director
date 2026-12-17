<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Web\Controller;

use Icinga\Application\Config;
use Icinga\Module\Director\Data\Db\DbObject;
use Icinga\Module\Director\Data\Db\DbObjectStore;
use Icinga\Module\Director\Db\Branch\Branch;
use Icinga\Module\Director\Objects\DirectorDatalist;
use Icinga\Module\Director\Objects\DirectorProperty;
use Icinga\Module\Director\Objects\IcingaHost;
use Icinga\Module\Director\Test\BaseTestCase;
use Ramsey\Uuid\Uuid;
use ReflectionProperty;
use stdClass;
use Tests\Icinga\Module\Director\Lib\Web\CustomVariablesFixture;
use Tests\Icinga\Module\Director\Lib\Web\CustomVariablesFormSubmit;

/**
 * Custom Variables tab and service override form with scalar values of every type in rows of every scalar type
 */
class ObjectControllerScalarValuesTest extends BaseTestCase
{
    use CustomVariablesFixture;
    use CustomVariablesFormSubmit;

    private ?DbObjectStore $originalObjectStore = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->skipForMissingDb();

        // The dictionary items open their own connection. Point it at the resource BaseTestCase
        // uses.
        Config::module('director')->setSection('db', ['resource' => static::getDbResourceName()]);
        // The tab loads the templates of an object by id, which only the object store of the web UI
        // resolves.
        $this->originalObjectStore = (new ReflectionProperty(DbObject::class, 'dbObjectStore'))->getValue();
        DbObject::setDbObjectStore(new DbObjectStore($this->getDb(), new Branch()));
    }

    /**
     * @return array<string, array{string, mixed}> The row type and a value that the row shows
     */
    public static function provideValues(): array
    {
        $cases = [
            'number'              => [5, 0, -2.5, '5'],
            'sensitive'           => [5],
            'datalist-non-strict' => ['Dev'],
        ];

        $provided = [];
        foreach ($cases as $type => $values) {
            foreach ($values as $value) {
                $provided[sprintf('%s row, %s value', $type, json_encode($value))] = [$type, $value];
            }
        }

        return $provided;
    }

    /**
     * @dataProvider provideValues
     */
    public function testATemplateRowKeepsAValueAfterASaveWithoutEdits(string $type, mixed $value): void
    {
        $port = $this->createFixtureRow($type);
        $this->createFixtureHost('base', 'template', [], [$port]);
        $host = $this->createFixtureHost('h1', 'object', ['base']);
        $this->storeFixtureValue($host, 'port', $value, $port);

        [, $form] = $this->saveWithoutEdits($this->tabForm(...), 'Save Custom Variables');

        $stored = IcingaHost::load($this->fx('h1'), $this->getDb())->getVars();
        $this->assertTrue(property_exists($stored, $this->fx('port')), 'the save deleted the value');
        $this->assertSame($value, $stored->{$this->fx('port')});
        $this->assertFalse($form->varsHasBeenModified(), 'the save reports nothing to change');
    }

    /**
     * @return array<string, array{string}> The type of a datalist row that takes lists
     */
    public static function provideDatalistListTypes(): array
    {
        return ['strict' => ['datalist-strict'], 'non-strict' => ['datalist-non-strict']];
    }

    /**
     * @dataProvider provideDatalistListTypes
     */
    public function testADatalistListRowKeepsItsItemsAfterASaveWithoutEditsWithoutJavaScript(string $type): void
    {
        $port = $this->createFixtureDatalistProperty($this->fx('port'), $type, null, true);
        $this->createFixtureHost('base', 'template', [], [$port]);
        $host = $this->createFixtureHost('h1', 'object', ['base']);
        $this->storeFixtureValue($host, 'port', ['test', 'dev'], $port);

        [, $form] = $this->saveWithoutEdits($this->tabForm(...), 'Save Custom Variables', false);

        $stored = IcingaHost::load($this->fx('h1'), $this->getDb())->getVars();
        $this->assertTrue(property_exists($stored, $this->fx('port')), 'the save deleted the value');
        $this->assertSame(['test', 'dev'], $stored->{$this->fx('port')});
        $this->assertFalse($form->varsHasBeenModified(), 'the save reports nothing to change');
    }

    public function testANonStrictDatalistFieldKeepsTheLabelOfAnEntryAsTextAfterASaveWithoutEdits(): void
    {
        $disks = $this->createFixtureProperty('port', 'dynamic-dictionary');
        $this->createFixtureDatalistProperty('stage', 'datalist-non-strict', $disks);
        $this->createFixtureHost('base', 'template', [], [$disks]);
        $host = $this->createFixtureHost('h1', 'object', ['base']);
        $this->storeFixtureValue($host, 'port', ['root' => ['stage' => 'Dev']], $disks);

        [, $form] = $this->saveWithoutEdits($this->tabForm(...), 'Save Custom Variables');

        $stored = IcingaHost::load($this->fx('h1'), $this->getDb())->vars()->get($this->fx('port'));
        $this->assertSame(json_encode(['root' => ['stage' => 'Dev']]), $stored->getDbValue());
        $this->assertFalse($form->varsHasBeenModified(), 'the save reports nothing to change');
    }

    /**
     * @return array<string, array{string, string, string, string}> The stored value, the text and the search value the
     *   field submits, and the value the save stores
     */
    public static function provideNonStrictDatalistEdits(): array
    {
        return [
            'choosing the entry that the text labels'    => ['Dev', 'Dev', 'dev', 'dev'],
            'typing a text without the script of a page' => ['dev', 'other', 'dev', 'other'],
        ];
    }

    /**
     * @dataProvider provideNonStrictDatalistEdits
     */
    public function testANonStrictDatalistRowStoresTheEditedValue(
        string $stored,
        string $text,
        string $search,
        string $expected,
    ): void {
        $port = $this->createFixtureRow('datalist-non-strict');
        $this->createFixtureHost('base', 'template', [], [$port]);
        $host = $this->createFixtureHost('h1', 'object', ['base']);
        $this->storeFixtureValue($host, 'port', $stored, $port);
        $body = $this->collectFieldValues($this->tabForm(null)->render());
        $body['properties'][0]['var'] = $text;
        $this->assertArrayHasKey('var-search', $body['properties'][0]);
        $body['properties'][0]['var-search'] = $search;

        $this->tabForm($body + ['save' => 'Save Custom Variables']);

        $vars = IcingaHost::load($this->fx('h1'), $this->getDb())->getVars();
        $this->assertSame($expected, $vars->{$this->fx('port')});
    }

    /**
     * @return array<string, array{string, string}> The row type and the stored JSON
     */
    public static function provideStoredJson(): array
    {
        return [
            'a whole float'             => ['number', '3.0'],
            'a float with an exponent'  => ['number', '1.0e3'],
            'a whole float in an entry' => ['dynamic-dictionary', '{"root":{"crit":90.0}}'],
        ];
    }

    /**
     * @dataProvider provideStoredJson
     */
    public function testASaveWithoutEditsKeepsTheStoredJson(string $type, string $json): void
    {
        $port = $this->createFixtureProperty('port', $type);
        if ($type === 'dynamic-dictionary') {
            DirectorProperty::create([
                'uuid'        => Uuid::uuid4()->getBytes(),
                'key_name'    => 'crit',
                'parent_uuid' => $port->get('uuid'),
                'value_type'  => 'number',
                'label'       => 'crit',
            ], $this->getDb())->store();
        }

        $this->createFixtureHost('base', 'template', [], [$port]);
        $host = $this->createFixtureHost('h1', 'object', ['base']);
        $this->storeFixtureValue($host, 'port', json_decode($json), $port);
        $dba = $this->getDb()->getDbAdapter();
        $where = ['host_id = ?' => (int) $host->get('id'), 'varname = ?' => $this->fx('port')];
        $dba->update('icinga_host_var', ['varvalue' => $json, 'format' => 'json'], $where);

        $this->saveWithoutEdits($this->tabForm(...), 'Save Custom Variables');

        $select = $dba->select()->from('icinga_host_var', ['varvalue'])
            ->where('host_id = ?', (int) $host->get('id'))
            ->where('varname = ?', $this->fx('port'));
        $this->assertSame($json, $dba->fetchOne($select));
    }

    public function tearDown(): void
    {
        if ($this->hasDb()) {
            $this->getDb()->getDbAdapter()->delete('director_datalist', ['list_name = ?' => $this->fx('list')]);
        }

        // The public setter cannot restore the default null store.
        (new ReflectionProperty(DbObject::class, 'dbObjectStore'))->setValue(null, $this->originalObjectStore);
        $this->removeFixtures();
        parent::tearDown();
    }

    /**
     * Create the property port with the given row type
     *
     * A datalist offers the entries dev and test and takes strings.
     *
     * @param string $type
     *
     * @return DirectorProperty
     */
    protected function createFixtureRow(string $type): DirectorProperty
    {
        if (! str_starts_with($type, 'datalist-')) {
            return $this->createFixtureProperty('port', $type);
        }

        return $this->createFixtureDatalistProperty($this->fx('port'), $type);
    }

    /**
     * Create a property that offers the entries dev, labeled Dev, and test, labeled Test, and takes strings or lists
     *
     * @param string $keyName
     * @param string $type datalist-strict or datalist-non-strict
     * @param ?DirectorProperty $parent The property whose field it is, null for a root property
     * @param bool $list Whether the item type is a dynamic-array instead of a string
     *
     * @return DirectorProperty
     */
    protected function createFixtureDatalistProperty(
        string $keyName,
        string $type,
        ?DirectorProperty $parent = null,
        bool $list = false,
    ): DirectorProperty {
        $db = $this->getDb();
        $db->getDbAdapter()->delete('director_datalist', ['list_name = ?' => $this->fx('list')]);
        $datalist = DirectorDatalist::create(['list_name' => $this->fx('list'), 'owner' => 'test'], $db);
        $datalist->setEntries(array_map(
            fn(string $name): stdClass => (object) ['entry_name' => $name, 'entry_value' => ucfirst($name)],
            ['dev', 'test'],
        ));
        $datalist->store();

        $property = DirectorProperty::import((object) [
            'uuid'        => Uuid::uuid4()->toString(),
            'key_name'    => $keyName,
            'value_type'  => $type,
            'label'       => $keyName,
            'parent_uuid' => $parent?->get('uuid'),
            'category'    => null,
            'description' => null,
            'datalist'    => $this->fx('list'),
            'items'       => [],
        ], $db);
        $property->store();
        DirectorProperty::create([
            'uuid'        => Uuid::uuid4()->getBytes(),
            'key_name'    => '0',
            'parent_uuid' => $property->get('uuid'),
            'value_type'  => $list ? 'dynamic-array' : 'string',
        ], $db)->store();

        return $property;
    }
}
