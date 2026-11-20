<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Web\Controller;

use Icinga\Application\Config;
use Icinga\Module\Director\Data\Db\DbObject;
use Icinga\Module\Director\Data\Db\DbObjectStore;
use Icinga\Module\Director\Db\Branch\Branch;
use Icinga\Module\Director\Objects\DirectorProperty;
use Icinga\Module\Director\Objects\IcingaHost;
use Icinga\Module\Director\Test\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use ReflectionProperty;
use Tests\Icinga\Module\Director\Lib\Web\CustomVariablesFixture;
use Tests\Icinga\Module\Director\Lib\Web\CustomVariablesFormSubmit;

/**
 * Custom Variables tab with array and dictionary values in rows of these types
 *
 * The fields of a dictionary or fixed-array row are given as `name => type`.
 */
class ObjectControllerContainerValuesTest extends BaseTestCase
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
     * @return array<string, array{string, array<array-key, string>, mixed}> The row type, its fields and a value that
     *   the row shows
     */
    public static function provideValues(): array
    {
        $number = ['warn' => 'number'];
        $tags = ['tags' => 'dynamic-array'];
        $ports = ['ports' => 'dynamic-array'];
        $numbered = ['0' => 'number', '1' => 'number'];

        $cases = [
            'dynamic-array' => [
                'numbers'            => [[], [1, 2.5]],
                'a bool'             => [[], [true]],
                'a comma and quotes' => [[], ['a,b', 'say "hi"']],
                'a final zero'       => [[], ['a', '0']],
                'only a zero'        => [[], ['0']],
            ],
            'fixed-dictionary' => [
                'a number'       => [$number, ['warn' => 20]],
                'an empty field' => [['note' => 'string'], ['note' => '']],
                'an array field' => [$tags, ['tags' => [1, 'a']]],
            ],
            'fixed-array' => [
                'a text and a number' => [['0' => 'string', '1' => 'number'], ['a', 5]],
            ],
            'dynamic-dictionary' => [
                'a number'             => [$number, ['root' => ['warn' => 20]]],
                'numbers in an array'  => [$ports, ['root' => ['ports' => [80, 443]]]],
                'an empty entry'       => [[], ['root' => (object) []]],
                'numbered entry names' => [$number, (object) ['1' => ['warn' => 20]]],
                'numbered fields'      => [$numbered, ['root' => (object) ['0' => 1, '1' => 2]]],
            ],
        ];

        $provided = [];
        foreach ($cases as $type => $values) {
            foreach ($values as $label => [$fields, $value]) {
                $provided[sprintf('%s row, %s', $type, $label)] = [$type, $fields, $value];
            }
        }

        return $provided;
    }

    /**
     * @return array<string, array{string, array<array-key, string>, mixed, bool}> The cases of {@see provideValues()}
     *   and whether the browser runs JavaScript
     */
    public static function provideValuesForEachClient(): array
    {
        return static::forEachClient(static::provideValues());
    }

    /**
     * @param array<array-key, string> $fields
     */
    #[DataProvider('provideValuesForEachClient')]
    public function testATemplateRowKeepsAValueAfterASaveWithoutEdits(
        string $type,
        array $fields,
        mixed $value,
        bool $withScript,
    ): void {
        $port = $this->createFixtureRow($type, $fields);
        $this->createFixtureHost('base', 'template', [], [$port]);
        $host = $this->createFixtureHost('h1', 'object', ['base']);
        $this->storeFixtureValue($host, 'port', $value, $port);
        $before = $this->storedJson();

        [, $form] = $this->saveWithoutEdits($this->tabForm(...), 'Save Custom Variables', $withScript);

        $this->assertSame($before, $this->storedJson());
        $this->assertFalse($form->varsHasBeenModified(), 'the save reports nothing to change');
    }

    public function testRemovingEveryTermWithJavaScriptRemovesTheList(): void
    {
        $port = $this->createFixtureRow('dynamic-array', []);
        $this->createFixtureHost('base', 'template', [], [$port]);
        $host = $this->createFixtureHost('h1', 'object', ['base']);
        $this->storeFixtureValue($host, 'port', ['a', 'b'], $port);

        $body = $this->collectFieldValues($this->tabForm(null)->render());
        $this->assertSame('a,b', $body['properties'][0]['var']['value'], 'the script submits the terms');
        // The script submits no terms once the user removed them all.
        $body['properties'][0]['var']['value'] = '';
        $this->tabForm($body + ['save' => 'Save Custom Variables']);

        $vars = IcingaHost::load($this->fx('h1'), $this->getDb())->vars();
        $this->assertFalse(isset($vars->{$this->fx('port')}), 'the save removes the value');
    }

    public function testATermTypedWithoutJavaScriptIsAddedToTheShownTerms(): void
    {
        $port = $this->createFixtureRow('dynamic-array', []);
        $this->createFixtureHost('base', 'template', [], [$port]);
        $host = $this->createFixtureHost('h1', 'object', ['base']);
        $this->storeFixtureValue($host, 'port', ['a', 'b,c'], $port);

        $body = $this->collectFieldValues($this->tabForm(null)->render(), false);
        $this->assertSame('', $body['properties'][0]['var']['value'], 'the term input renders empty');
        $body['properties'][0]['var']['value'] = 'd,0';
        $this->tabForm($body + ['save' => 'Save Custom Variables']);

        $this->assertSame('["a","b,c","d","0"]', $this->storedJson());
    }

    public function testEditingAFieldKeepsTheFractionOfAWholeFloatInAnotherOne(): void
    {
        $port = $this->createFixtureRow('fixed-dictionary', ['unit' => 'string', 'warn' => 'number']);
        $this->createFixtureHost('base', 'template', [], [$port]);
        $host = $this->createFixtureHost('h1', 'object', ['base']);
        $this->storeFixtureValue($host, 'port', (object) ['unit' => 'ms', 'warn' => 20.0], $port);

        $body = $this->collectFieldValues($this->tabForm(null)->render());
        $fields = &$body['properties'][0]['var'];
        foreach ($fields as $index => $field) {
            if (is_array($field) && ($field['name'] ?? null) === 'unit') {
                $fields[$index]['var'] = 's';
            }
        }

        unset($fields);
        $this->tabForm($body + ['save' => 'Save Custom Variables']);

        $this->assertSame('{"unit":"s","warn":20.0}', $this->storedJson());
    }

    public function testEditingAFieldKeepsADictionaryWithNumberedFieldsADictionary(): void
    {
        $port = $this->createFixtureRow('fixed-dictionary', ['0' => 'string', '1' => 'number']);
        $this->createFixtureHost('base', 'template', [], [$port]);
        $host = $this->createFixtureHost('h1', 'object', ['base']);
        $this->storeFixtureValue($host, 'port', (object) ['0' => 'a', '1' => 5], $port);

        $body = $this->collectFieldValues($this->tabForm(null)->render());
        $fields = &$body['properties'][0]['var'];
        foreach ($fields as $index => $field) {
            if (is_array($field) && ($field['name'] ?? null) === '1') {
                $fields[$index]['var'] = '6';
            }
        }

        unset($fields);
        $this->tabForm($body + ['save' => 'Save Custom Variables']);

        $this->assertSame('{"0":"a","1":"6"}', $this->storedJson());
    }

    public function testEditingAnEntryFieldKeepsTheOtherFieldsOfTheEntry(): void
    {
        $port = $this->createFixtureRow('dynamic-dictionary', ['warn' => 'number', 'crit' => 'number', 'on' => 'bool']);
        $this->createFixtureHost('base', 'template', [], [$port]);
        $host = $this->createFixtureHost('h1', 'object', ['base']);
        $this->storeFixtureValue($host, 'port', ['root' => ['warn' => 20, 'crit' => 10, 'on' => true]], $port);

        $body = $this->collectFieldValues($this->tabForm(null)->render());
        $entry = &$body['properties'][0]['var'][0]['var'];
        foreach ($entry as $index => $field) {
            if (is_array($field) && ($field['name'] ?? null) === 'crit') {
                $entry[$index]['var'] = '15';
            }
        }

        unset($entry);
        $this->tabForm($body + ['save' => 'Save Custom Variables']);

        $this->assertSame(
            '{"root":{"crit":"15","on":true,"warn":20}}',
            $this->storedJson(),
            'only the edited field changes',
        );
    }

    public function tearDown(): void
    {
        // The public setter cannot restore the default null store.
        (new ReflectionProperty(DbObject::class, 'dbObjectStore'))->setValue(null, $this->originalObjectStore);
        $this->removeFixtures();
        parent::tearDown();
    }

    /**
     * Get the stored value of the variable port of the host h1, with its dictionary keys sorted
     *
     * @return string The value as JSON
     */
    protected function storedJson(): string
    {
        $vars = IcingaHost::load($this->fx('h1'), $this->getDb())->vars();
        $this->assertTrue(isset($vars->{$this->fx('port')}), 'the host has a value');

        return $vars->get($this->fx('port'))->getDbValue();
    }

    /**
     * Create the property port of the given type with the given fields
     *
     * @param string $type
     * @param array<array-key, string> $fields
     *
     * @return DirectorProperty
     */
    protected function createFixtureRow(string $type, array $fields): DirectorProperty
    {
        $property = $this->createFixtureProperty('port', $type);
        foreach ($fields as $name => $fieldType) {
            DirectorProperty::create([
                'uuid'        => Uuid::uuid4()->getBytes(),
                'parent_uuid' => $property->get('uuid'),
                'key_name'    => (string) $name,
                'value_type'  => $fieldType,
                'label'       => (string) $name,
            ], $this->getDb())->store();
        }

        return $property;
    }
}
