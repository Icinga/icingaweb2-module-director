<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Web\Controller;

use Icinga\Application\Config;
use Icinga\Module\Director\Data\Db\DbObject;
use Icinga\Module\Director\Data\Db\DbObjectStore;
use Icinga\Module\Director\Db\Branch\Branch;
use Icinga\Module\Director\Db\DbUtil;
use Icinga\Module\Director\Objects\DirectorDatalist;
use Icinga\Module\Director\Objects\DirectorProperty;
use Icinga\Module\Director\Objects\IcingaHost;
use Icinga\Module\Director\Objects\IcingaService;
use Icinga\Module\Director\Test\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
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
            'datalist-non-strict' => ['Dev', 'dev', '5', 5],
        ];

        $provided = [];
        foreach ($cases as $type => $values) {
            foreach ($values as $value) {
                $provided[sprintf('%s row, %s value', $type, json_encode($value))] = [$type, $value];
            }
        }

        return $provided;
    }

    #[DataProvider('provideValues')]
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

    #[DataProvider('provideDatalistListTypes')]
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
            'choosing an entry with a numeric name'      => ['dev', '5', '5', '5'],
            'typing the label of an entry'               => ['dev', 'Test', 'Test', 'test'],
            'typing a label without the script'          => ['dev', '5', 'dev', '5'],
            'typing a text without the script of a page' => ['dev', 'other', 'dev', 'other'],
        ];
    }

    #[DataProvider('provideNonStrictDatalistEdits')]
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

    public function testChoosingTheEntryThatTheTextLabelsInAFixedDictionaryStoresTheEntry(): void
    {
        $this->storeFixedDictionary(['num' => 3, 'stage' => 'Dev']);
        $body = $this->collectFieldValues($this->tabForm(null)->render());
        foreach ($body['properties'][0]['var'] as $index => $field) {
            if (is_array($field) && ($field['name'] ?? null) === 'stage') {
                $body['properties'][0]['var'][$index]['var-search'] = 'dev';
            }
        }

        $this->tabForm($body + ['save' => 'Save Custom Variables']);

        $stored = IcingaHost::load($this->fx('h1'), $this->getDb())->getVars()->{$this->fx('port')};
        $this->assertEquals((object) ['num' => 3, 'stage' => 'dev'], $stored);
    }

    public function testASaveWithoutEditsKeepsAnEntryThatSharesItsLabelWithAnotherOne(): void
    {
        $port = $this->createFixtureRow('datalist-non-strict');
        $db = $this->getDb()->getDbAdapter();
        $db->insert('director_datalist_entry', [
            'list_id'     => DirectorDatalist::load($this->fx('list'), $this->getDb())->get('id'),
            'entry_name'  => 'dev-eu',
            'entry_value' => 'Dev',
            'format'      => 'string',
        ]);
        $this->createFixtureHost('base', 'template', [], [$port]);
        $host = $this->createFixtureHost('h1', 'object', ['base']);
        $this->storeFixtureValue($host, 'port', 'dev', $port);

        $this->saveWithoutEdits($this->tabForm(...), 'Save Custom Variables');

        $vars = IcingaHost::load($this->fx('h1'), $this->getDb())->getVars();
        $this->assertSame('dev', $vars->{$this->fx('port')});
    }

    public function testASaveWithoutEditsAddsNoFieldToAFixedDictionaryWithADatalistEntry(): void
    {
        $this->storeFixedDictionary(['stage' => 'dev']);

        [, $form] = $this->saveWithoutEdits($this->tabForm(...), 'Save Custom Variables');

        $stored = IcingaHost::load($this->fx('h1'), $this->getDb())->getVars()->{$this->fx('port')};
        $this->assertEquals((object) ['stage' => 'dev'], $stored);
        $this->assertFalse($form->varsHasBeenModified(), 'the save reports nothing to change');
    }

    /**
     * @return array<string, array{string, mixed}> The row type and a value that overrides the one of the service
     */
    public static function provideServiceOverrides(): array
    {
        return static::provideEmptyOverrides() + ['a number' => ['number', 5]];
    }

    #[DataProvider('provideServiceOverrides')]
    public function testTheServiceOverrideFormKeepsAValueAfterASaveWithoutEdits(string $type, mixed $value): void
    {
        $db = $this->getDb();
        $port = $this->createFixtureRow($type);
        $host = $this->createFixtureHost('h1');
        $service = IcingaService::create([
            'object_name'   => $this->fx('disk'),
            'object_type'   => 'apply',
            'assign_filter' => 'host.name="' . $this->fx('h1') . '"',
        ], $db);
        $service->store();
        try {
            $this->serviceId = (int) $service->get('id');
            $dba = $db->getDbAdapter();
            $dba->insert('icinga_service_property', [
                'service_uuid'  => DbUtil::quoteBinaryCompat($service->get('uuid'), $dba),
                'property_uuid' => DbUtil::quoteBinaryCompat($port->get('uuid'), $dba),
                'required'      => 'n',
            ]);
            $host->overrideServiceVars($this->fx('disk'), (object) [$this->fx('port') => $value]);
            $host->store();

            [, $form] = $this->saveWithoutEdits($this->overrideForm(...), 'Override Custom Variables');

            $stored = IcingaHost::load($this->fx('h1'), $db)->getOverriddenServiceVars($this->fx('disk'));
            $this->assertTrue(property_exists($stored, $this->fx('port')), 'the save deleted the override');
            $this->assertSame($value, $stored->{$this->fx('port')});
            $this->assertFalse($form->varsHasBeenModified(), 'the save reports nothing to change');
        } finally {
            $service->delete();
        }
    }

    public function testTheCompletionScriptFindsTheSearchFieldOfANonStrictDatalistRow(): void
    {
        $port = $this->createFixtureRow('datalist-non-strict');
        $this->createFixtureHost('base', 'template', [], [$port]);
        $this->createFixtureHost('h1', 'object', ['base']);

        $html = $this->tabForm(null)->render();

        // Completer.js writes the chosen entry to form['<name of the text input>-search'].
        $this->assertMatchesRegularExpression(
            '/<input(?=[^>]* name="properties\[0]\[var-search]")(?=[^>]* id="properties\[0]\[var]-search")/',
            $html,
        );
    }

    /**
     * @return array<string, array{string, mixed}> The row type and an empty value
     */
    public static function provideEmptyOverrides(): array
    {
        return [
            'empty text'          => ['string', ''],
            'empty list'          => ['dynamic-array', []],
            'empty datalist text' => ['datalist-non-strict', ''],
        ];
    }

    #[DataProvider('provideEmptyOverrides')]
    public function testAnEmptyValueThatOverridesAnInheritedOneSurvivesASaveOfAnotherValue(
        string $type,
        mixed $value,
    ): void {
        $port = $this->createFixtureRow($type);
        $note = $this->createFixtureProperty('note');
        $base = $this->createFixtureHost('base', 'template', [], [$port, $note]);
        $this->storeFixtureValue($base, 'port', $type === 'dynamic-array' ? ['x'] : 'x', $port);
        $host = $this->createFixtureHost('h1', 'object', ['base']);
        $this->storeFixtureValue($host, 'port', $value, $port);

        [, $form] = $this->saveWithoutEdits($this->tabForm(...), 'Save Custom Variables');
        $this->assertFalse($form->varsHasBeenModified(), 'the save reports nothing to change');

        $body = $this->collectFieldValues($this->tabForm(null)->render());
        foreach ($body['properties'] as $index => $row) {
            if (is_array($row) && ($row['name'] ?? null) === $this->fx('note')) {
                $body['properties'][$index]['var'] = 'Changed';
            }
        }

        $this->tabForm($body + ['save' => 'Save Custom Variables']);

        $stored = IcingaHost::load($this->fx('h1'), $this->getDb())->getVars();
        $this->assertSame('Changed', $stored->{$this->fx('note')});
        $this->assertTrue(property_exists($stored, $this->fx('port')), 'the save deleted the override');
        $this->assertSame($value, $stored->{$this->fx('port')});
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

    #[DataProvider('provideStoredJson')]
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
     * Store a value on the host h1 for a fixed dictionary with the number num and the non-strict datalist stage
     *
     * @param array<string, mixed> $value
     *
     * @return void
     */
    protected function storeFixedDictionary(array $value): void
    {
        $port = $this->createFixtureProperty('port', 'fixed-dictionary');
        $this->createFixtureDatalistProperty('stage', 'datalist-non-strict', $port);
        DirectorProperty::create([
            'uuid'        => Uuid::uuid4()->getBytes(),
            'key_name'    => 'num',
            'parent_uuid' => $port->get('uuid'),
            'value_type'  => 'number',
            'label'       => 'num',
        ], $this->getDb())->store();
        $this->createFixtureHost('base', 'template', [], [$port]);
        $host = $this->createFixtureHost('h1', 'object', ['base']);
        $this->storeFixtureValue($host, 'port', $value, $port);
    }

    /**
     * Create the property port with the given row type
     *
     * A datalist offers the entries dev, test and 5 and takes strings.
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
     * Create a property that offers the entries dev, labeled Dev, test, labeled Test, and 5, and takes strings or lists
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
            ['dev', 'test', '5'],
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
