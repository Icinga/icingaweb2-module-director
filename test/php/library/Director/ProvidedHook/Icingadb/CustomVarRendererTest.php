<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\ProvidedHook\Icingadb;

use Icinga\Application\Config;
use Icinga\Module\Director\CustomVariable\CustomVariable;
use Icinga\Module\Director\Daemon\Logger;
use Icinga\Module\Director\DataType\DataTypeDatalist;
use Icinga\Module\Director\Db\DbUtil;
use Icinga\Module\Director\Objects\DirectorDatafield;
use Icinga\Module\Director\Objects\DirectorDatafieldCategory;
use Icinga\Module\Director\Objects\DirectorDatalist;
use Icinga\Module\Director\Objects\DirectorDatalistEntry;
use Icinga\Module\Director\Objects\DirectorProperty;
use Icinga\Module\Director\Objects\IcingaHost;
use Icinga\Module\Director\ProvidedHook\Icingadb\CustomVarRenderer;
use Icinga\Module\Director\Test\BaseTestCase;
use Icinga\Module\Icingadb\Model\Host;
use ipl\Html\ValidHtml;
use ReflectionMethod;
use Ramsey\Uuid\Uuid;
use Tests\Icinga\Module\Director\Lib\ProvidedHook\Icingadb\CapturingLogWriter;
use Tests\Icinga\Module\Director\Lib\ProvidedHook\Icingadb\TestableCustomVarRenderer;

class CustomVarRendererTest extends BaseTestCase
{
    private const PREFIX = '___TEST___';
    private const TEMPLATE_NAME = self::PREFIX . 'webserver-template';
    private const PROPERTY_KEY = self::PREFIX . 'ssh_credentials';
    private const CATEGORY_NAME = self::PREFIX . 'monitoring_team';

    public function setUp(): void
    {
        parent::setUp();

        // CustomVarRenderer::db() resolves its own db connection via
        // Config::module('director')->get('db', 'resource'), independently of
        // BaseTestCase's own db handling. Point it at the very same resources.ini
        // entry BaseTestCase uses, so both sides talk to the same test database.
        if ($this->hasDb()) {
            Config::module('director')->setSection('db', ['resource' => static::getDbResourceName()]);
        }
    }

    public function testGetObjectCustomPropertiesQueryRunsWithACategoryJoined(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $dba = $db->getDbAdapter();

        if (IcingaHost::exists(self::TEMPLATE_NAME, $db)) {
            IcingaHost::load(self::TEMPLATE_NAME, $db)->delete();
        }

        $host = IcingaHost::create([
            'object_name' => self::TEMPLATE_NAME,
            'object_type' => 'template',
        ]);
        $host->store($db);

        $category = DirectorDatafieldCategory::create([
            'category_name' => self::CATEGORY_NAME,
        ], $db);
        $category->store();

        $property = DirectorProperty::create([
            'uuid'        => Uuid::uuid4()->getBytes(),
            'key_name'    => self::PROPERTY_KEY,
            'value_type'  => 'string',
            'label'       => 'SSH credentials',
            'category_id' => $category->get('id'),
        ], $db);
        $property->store();

        $dba->insert('icinga_host_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($property->get('uuid'), $dba),
            'host_uuid'     => DbUtil::quoteBinaryCompat($host->get('uuid'), $dba),
        ]);

        $renderer = new CustomVarRenderer();
        $method = new ReflectionMethod($renderer, 'getObjectCustomProperties');

        // This must not throw. Under PostgreSQL (and MySQL with ONLY_FULL_GROUP_BY),
        // selecting cpc.category_name / iop.host_uuid without grouping or aggregating
        // them raises a SQL error instead of returning a result.
        $result = $method->invoke($renderer, $host);

        $this->assertArrayHasKey(self::PROPERTY_KEY, $result);
        $this->assertEquals(self::CATEGORY_NAME, $result[self::PROPERTY_KEY]['category']);
    }

    public function testDataListValueOfADataFieldShowsItsLabel(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $dba = $db->getDbAdapter();
        $hostName = self::PREFIX . 'web01.example.com';
        $listName = self::PREFIX . 'datacenters';
        $varName = self::PREFIX . 'datacenter';

        $list = DirectorDatalist::create(['list_name' => $listName, 'owner' => 'test'], $db);
        $list->store();
        DirectorDatalistEntry::create([
            'list_id'     => $list->get('id'),
            'entry_name'  => 'fra1',
            'entry_value' => 'Frankfurt',
            'format'      => 'string',
        ], $db)->store();
        $field = DirectorDatafield::create([
            'varname'     => $varName,
            'caption'     => 'Datacenter',
            'datatype'    => DataTypeDatalist::class,
            'datalist_id' => $list->get('id'),
        ], $db);
        $field->store();
        $host = IcingaHost::create(['object_name' => $hostName, 'object_type' => 'object'], $db);
        $host->store();
        $dba->insert('icinga_host_field', [
            'host_id'      => $host->get('id'),
            'datafield_id' => $field->get('id'),
            'is_required'  => 'n',
        ]);

        try {
            $model = new Host();
            $model->name = $hostName;
            $renderer = new CustomVarRenderer();

            $this->assertTrue($renderer->prefetchForObject($model));
            $caption = $renderer->renderCustomVarValue($varName, 'fra1');

            // A broken lookup is only logged, the value then has no label
            $this->assertNotNull($caption);
            $this->assertSame('<span title="Frankfurt [fra1]">Frankfurt</span>', $caption->render());
        } finally {
            $host->delete();
            $dba->delete('director_datafield', $dba->quoteInto('varname = ?', $varName));
            $dba->delete('director_datalist', $dba->quoteInto('list_name = ?', $listName));
        }
    }

    public function testSameNamedChildrenInDifferentDictionariesDoNotShareVisibility(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // Two unrelated dictionaries each have a "password" child. Only the database
        // connection's password is meant to be masked - the monitoring API key's
        // "password" child (a plain webhook token field) must render in the clear.
        $renderer->seedDictionaryChild('database_connection', 'password', [
            'label' => 'Database password',
            'visibility' => 'hidden',
        ]);
        $renderer->seedDictionaryChild('monitoring_api_key', 'password', [
            'label' => 'Webhook token',
        ]);
        $renderer->seedDictionaryName('database_connection');
        $renderer->seedDictionaryName('monitoring_api_key');

        $sensitiveRendered = $renderer->renderCustomVarValue('password', 's3cr3t-db-pass', 'database_connection');
        $plainRendered = $renderer->renderCustomVarValue('password', 'webhook-token-abc123', 'monitoring_api_key');

        $this->assertEquals('***', $sensitiveRendered);
        // A plain value with nothing special to render returns null by design, letting
        // the caller fall back to the raw value (see the "?? $value" call sites in
        // renderDictionaryVal()). The point of this assertion is that it must NOT be
        // masked just because an unrelated dictionary has a sensitive child sharing the
        // same key_name.
        $this->assertNotEquals(
            '***',
            $plainRendered,
            'A non-sensitive dictionary child must not be masked due to a same-named '
            . 'sensitive child in a different dictionary'
        );
    }

    public function testSameNamedNestedDictionariesUnderDifferentRootsDoNotShareVisibility(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // Two top level dictionaries each nest a "credentials" dictionary with a
        // password child. Only server_a's is sensitive, server_b's must stay in the clear.
        $renderer->seedDictionaryChild('credentials', 'password', [
            'label' => 'Database password',
            'visibility' => 'hidden',
        ], 'server_a');
        $renderer->seedDictionaryChild('credentials', 'password', [
            'label' => 'API token',
        ], 'server_b');

        $sensitiveRendered = $renderer->renderCustomVarValue('password', 's3cr3t', 'credentials', 'server_a');
        $plainRendered = $renderer->renderCustomVarValue('password', 'plain-token', 'credentials', 'server_b');

        $this->assertEquals('***', $sensitiveRendered);
        $this->assertNotEquals(
            '***',
            $plainRendered,
            'A non-sensitive child must not be masked by a same-named sensitive child under an unrelated root'
        );
    }

    public function testSameNamedArrayItemsUnderDifferentDictionariesDoNotShareMasking(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // Two dictionaries each nest a fixed-array named "targets". Only network_a's
        // second item is sensitive, network_b's matching position must stay in the clear.
        $renderer->seedDictionaryChild('network_a', 'targets', ['label' => 'Targets']);
        $renderer->seedDictionaryChild('network_b', 'targets', ['label' => 'Targets']);
        $renderer->seedSensitiveArrayItem('targets', '1', 'network_a');

        $maskedValue = $renderer->renderCustomVarValue('targets', ['host1', 'secret-host2'], 'network_a');
        $plainValue = $renderer->renderCustomVarValue('targets', ['host1', 'host2'], 'network_b');

        $this->assertEquals('***', $maskedValue[1]);
        $this->assertNotEquals(
            '***',
            $plainValue[1],
            'An array item must not be masked by a same-named sensitive item in an unrelated dictionary'
        );
    }

    public function testSameNamedDatalistPropertiesUnderDifferentDictionariesDoNotShareCaptions(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // Two unrelated dictionaries each have a "status" child bound to its own
        // datalist. Both datalists happen to use the raw value "up", but the
        // caption for it must come from the right dictionary, not whichever one
        // got merged in last.
        $renderer->seedDictionaryChild('database_a', 'status', ['label' => 'Status']);
        $renderer->seedDictionaryChild('database_b', 'status', ['label' => 'Status']);
        $renderer->seedDatalistEntry('status', 'up', 'Database A is healthy', 'database_a');
        $renderer->seedDatalistEntry('status', 'up', 'Database B is healthy', 'database_b');

        $renderedA = $renderer->renderCustomVarValue('status', 'up', 'database_a');
        $renderedB = $renderer->renderCustomVarValue('status', 'up', 'database_b');

        $this->assertStringContainsString('Database A is healthy', $renderedA->render());
        $this->assertStringContainsString('Database B is healthy', $renderedB->render());
    }

    public function testFixedArrayDatalistResolvesByItemPositionNotWholeArray(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // "targets" is a fixed-array nested under "network_a". Only position "0"
        // has its own datalist attached, position "1" holds the same raw value
        // but has none of its own, so it must render raw, not borrow position 0's
        // caption just because they share the array's name.
        $renderer->seedDictionaryChild('network_a', 'targets', ['label' => 'Targets']);
        $renderer->seedDatalistEntry('0', 'prod', 'Production DC', 'targets', 'network_a');

        $rendered = $renderer->renderCustomVarValue('targets', ['prod', 'prod'], 'network_a');

        $this->assertInstanceOf(ValidHtml::class, $rendered[0]);
        $this->assertStringContainsString('Production DC', $rendered[0]->render());
        $this->assertEquals(
            'prod',
            $rendered[1],
            'A position with no datalist of its own must not inherit a sibling position\'s caption'
        );
    }

    public function testFixedArrayListValuedDatalistMapsEachPickedEntry(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // "targets" is a fixed-array under "network_a". Position "0" is a list-valued
        // datalist (its item type is a dynamic-array), so its stored value is itself
        // an array of picks rather than a single string. Position "1" is a plain
        // scalar with no datalist of its own.
        $renderer->seedDictionaryChild('network_a', 'targets', ['label' => 'Targets']);
        $renderer->seedDatalistEntry('0', 'prod', 'Production DC', 'targets', 'network_a');
        $renderer->seedDatalistEntry('0', 'staging', 'Staging DC', 'targets', 'network_a');

        $rendered = $renderer->renderCustomVarValue('targets', [['prod', 'staging', 'unknown'], 'db1'], 'network_a');

        $this->assertInstanceOf(ValidHtml::class, $rendered[0][0]);
        $this->assertStringContainsString('Production DC', $rendered[0][0]->render());
        $this->assertStringContainsString('Staging DC', $rendered[0][1]->render());
        $this->assertEquals('unknown', $rendered[0][2], 'A pick with no matching entry must render raw');
        $this->assertEquals('db1', $rendered[1], 'A plain sibling position must still render raw as before');
    }

    public function testDynamicDictionaryEntriesMaskSensitiveChildrenAcrossEveryEntry(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // "servers" is a dynamic-dictionary: end users add arbitrary entries
        // ("primary", "backup", ...), each a sub-dictionary with a schema-declared
        // "password" child. The schema child is scoped directly under "servers",
        // not under the runtime entry key - rendering must look it up the same way,
        // or the sensitive value slips through in the clear for every entry.
        $renderer->seedDictionaryName('servers');
        $renderer->seedPropertyValueType('servers', 'dynamic-dictionary');
        $renderer->seedDictionaryChild('servers', 'password', [
            'label'      => 'Password',
            'visibility' => 'hidden',
        ]);

        $html = $renderer->renderDictionaryValForTest('servers', [
            'primary' => ['password' => 'hunter2'],
            'backup'  => ['password' => 'hunter3'],
        ])->render();

        $this->assertStringNotContainsString('hunter2', $html);
        $this->assertStringNotContainsString('hunter3', $html);
        $this->assertStringContainsString('***', $html);
    }

    public function testNestedFixedDictionaryChildStillMasksUnderItsOwnScope(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // "config" is a fixed-dictionary whose "db" child is itself a nested
        // fixed-dictionary with a "password" child. Unlike a dynamic-dictionary,
        // "db" is a real declared schema child of "config", so the existing
        // scope chain (child under db under config) must still apply unchanged.
        $renderer->seedDictionaryName('config');
        $renderer->seedPropertyValueType('config', 'fixed-dictionary');
        $renderer->seedDictionaryChild('db', 'password', [
            'label'      => 'Database password',
            'visibility' => 'hidden',
        ], 'config');

        $html = $renderer->renderDictionaryValForTest('config', [
            'db' => ['password' => 'super-secret'],
        ])->render();

        $this->assertStringNotContainsString('super-secret', $html);
        $this->assertStringContainsString('***', $html);
    }

    public function testDynamicDictionaryChildSharingParentNameStillMasksWithoutCrashing(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // "credentials" is a dynamic-dictionary keyed by service name (grafana,
        // elasticsearch, ...), and each entry's one field happens to be named
        // "credentials" too, since that's just what the value itself is. dictionaryNames
        // is a flat list of dictionary property names, so a naive check on the child key
        // alone wrongly matches the unrelated top-level "credentials" dictionary and
        // tries to treat the masked string as an array, which used to crash instead of
        // just rendering "***".
        $renderer->seedDictionaryName('credentials');
        $renderer->seedPropertyValueType('credentials', 'dynamic-dictionary');
        $renderer->seedDictionaryChild('credentials', 'credentials', [
            'label'      => 'Credentials',
            'visibility' => 'hidden',
        ], null, 'sensitive');

        $html = $renderer->renderDictionaryValForTest('credentials', [
            'grafana'       => ['credentials' => 'glsa_9f8e7d6c5b4a'],
            'elasticsearch' => ['credentials' => 'esa_1a2b3c4d5e6f'],
        ])->render();

        $this->assertStringNotContainsString('glsa_9f8e7d6c5b4a', $html);
        $this->assertStringNotContainsString('esa_1a2b3c4d5e6f', $html);
        $this->assertStringContainsString('***', $html);
    }

    public function testRenderCustomVarValueMasksEverythingWhenPrefetchFailed(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // prefetchForObject() throwing (DB error, whatever) leaves every masking
        // config empty. That must not read as "nothing here is sensitive", or a
        // failed metadata lookup would just show every var raw instead of erroring.
        $renderer->seedPrefetchFailed();

        $result = $renderer->renderCustomVarValue('api_token', 's3cr3t-value');

        $this->assertSame('***', $result);
    }

    public function testPrefetchForObjectStaysRegisteredEvenWhenItFails(): void
    {
        $originalWriter = Logger::getInstance()->getWriter();
        $writer = new CapturingLogWriter();
        Logger::replaceRunningInstance($writer);

        try {
            // No usable db resource, so the prefetch blows up on its own.
            Config::module('director')->setSection('db', ['resource' => '']);

            $renderer = new CustomVarRenderer();
            $host = new Host(['name' => self::PREFIX . 'unreachable-host']);

            // Icinga DB only renders through hooks whose prefetch came back true.
            // False here would drop us from the pipeline and show secrets raw.
            $this->assertTrue($renderer->prefetchForObject($host));

            // The failure must actually get logged too, or nobody would ever notice
            // the db went unreachable.
            $this->assertTrue($writer->hasMessageContaining('Cannot identify director db'));
        } finally {
            Logger::replaceRunningInstance($originalWriter);

            if ($this->hasDb()) {
                Config::module('director')->setSection('db', ['resource' => static::getDbResourceName()]);
            } else {
                Config::module('director')->removeSection('db');
            }
        }
    }

    public function testRenderCustomVarValueMasksOnRenderFailure(): void
    {
        $originalWriter = Logger::getInstance()->getWriter();
        $writer = new CapturingLogWriter();
        Logger::replaceRunningInstance($writer);

        try {
            $renderer = new TestableCustomVarRenderer();

            // A var we do recognize as ours, but something breaks while working out how
            // to render it. Falling back to null here would show the raw value instead.
            $renderer->seedDictionaryName('servers');
            $renderer->seedPropertyValueType('servers', 'dynamic-dictionary');
            $renderer->seedCustomPropertyDictionary('servers');
            $renderer->forceRenderFailure();

            $result = $renderer->renderCustomVarValue('servers', ['primary' => ['password' => 'hunter2']]);

            $this->assertSame('***', $result);
            $this->assertTrue($writer->hasMessageContaining('forced failure for test'));
        } finally {
            Logger::replaceRunningInstance($originalWriter);
        }
    }

    public function testPrefetchFailedResetsBetweenObjects(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $hostName = self::PREFIX . 'clean-host';

        if (IcingaHost::exists($hostName, $db)) {
            IcingaHost::load($hostName, $db)->delete();
        }

        $host = IcingaHost::create([
            'object_name' => $hostName,
            'object_type' => 'object',
        ]);
        $host->store($db);

        $renderer = new TestableCustomVarRenderer();

        // act like an earlier object on this renderer already blew up, that
        // shouldn't stick to a fresh, healthy one
        $renderer->seedPrefetchFailed();

        $icingadbHost = new Host(['name' => $hostName]);
        $this->assertTrue($renderer->prefetchForObject($icingadbHost));

        $this->assertFalse($renderer->isPrefetchFailed());
    }

    public function testNestedLoadFailureStillMasksChild(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $originalWriter = Logger::getInstance()->getWriter();
        $writer = new CapturingLogWriter();
        Logger::replaceRunningInstance($writer);

        try {
            $db = $this->getDb();
            $dba = $db->getDbAdapter();
            $hostName = self::PREFIX . 'partial-failure-host';

            if (IcingaHost::exists($hostName, $db)) {
                IcingaHost::load($hostName, $db)->delete();
            }

            $host = IcingaHost::create([
                'object_name' => $hostName,
                'object_type' => 'object',
            ]);
            $host->store($db);

            // leftover from a previous run, deleting it cascades to its own child too
            $dba->delete('director_property', ['key_name = ?' => self::PREFIX . 'credentials']);

            // a dictionary with one sensitive child. its own top level info
            // loads before the nested lookup that would flag "token" as
            // sensitive, that nested step is what we're about to break
            $propertyUuid = Uuid::uuid4()->getBytes();
            $property = DirectorProperty::create([
                'uuid'       => $propertyUuid,
                'key_name'   => self::PREFIX . 'credentials',
                'value_type' => 'dynamic-dictionary',
                'label'      => 'Credentials',
            ], $db);
            $property->store();

            DirectorProperty::create([
                'uuid'        => Uuid::uuid4()->getBytes(),
                'parent_uuid' => $propertyUuid,
                'key_name'    => 'token',
                'value_type'  => 'sensitive',
                'label'       => 'Token',
            ], $db)->store();

            $dba->insert('icinga_host_property', [
                'property_uuid' => DbUtil::quoteBinaryCompat($propertyUuid, $dba),
                'host_uuid'     => DbUtil::quoteBinaryCompat($host->get('uuid'), $dba),
            ]);

            $renderer = new TestableCustomVarRenderer();
            $renderer->forceNestedConfigFailure();

            $icingadbHost = new Host(['name' => $hostName]);

            // Icinga DB only renders through hooks whose prefetch came back true.
            $this->assertTrue($renderer->prefetchForObject($icingadbHost));
            $this->assertTrue($writer->hasMessageContaining('forced nested config failure for test'));

            // the dictionary itself loaded fine and reads as recognized, only
            // "token" never got flagged sensitive since that's the lookup we
            // broke. masking still has to win here
            $result = $renderer->renderCustomVarValue('token', 's3cr3t-token-value', self::PREFIX . 'credentials');

            $this->assertSame('***', $result);
        } finally {
            Logger::replaceRunningInstance($originalWriter);
        }
    }

    public function testSensitiveVarDoesNotLeakAcrossHosts(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $dba = $db->getDbAdapter();

        $sensitiveHostName = self::PREFIX . 'creds-host';
        $plainHostName = self::PREFIX . 'plain-host';

        foreach ([$sensitiveHostName, $plainHostName] as $name) {
            if (IcingaHost::exists($name, $db)) {
                IcingaHost::load($name, $db)->delete();
            }
        }

        $sensitiveHost = IcingaHost::create([
            'object_name' => $sensitiveHostName,
            'object_type' => 'object',
        ]);
        $sensitiveHost->store($db);

        $plainHost = IcingaHost::create([
            'object_name' => $plainHostName,
            'object_type' => 'object',
        ]);
        $plainHost->store($db);

        // leftover from a previous run
        $dba->delete('director_property', ['key_name = ?' => self::PREFIX . 'api_token']);

        $propertyUuid = Uuid::uuid4()->getBytes();
        DirectorProperty::create([
            'uuid'       => $propertyUuid,
            'key_name'   => self::PREFIX . 'api_token',
            'value_type' => 'sensitive',
            'label'      => 'API Token',
        ], $db)->store();

        $dba->insert('icinga_host_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($propertyUuid, $dba),
            'host_uuid'     => DbUtil::quoteBinaryCompat($sensitiveHost->get('uuid'), $dba),
        ]);

        // one renderer instance, reused for two unrelated hosts in a row, same
        // as Icinga DB would do if it ever rendered more than one object per
        // request
        $renderer = new CustomVarRenderer();

        $icingadbSensitiveHost = new Host(['name' => $sensitiveHostName]);
        $this->assertTrue($renderer->prefetchForObject($icingadbSensitiveHost));
        $this->assertSame(
            '***',
            $renderer->renderCustomVarValue(self::PREFIX . 'api_token', 's3cr3t-token')
        );

        $icingadbPlainHost = new Host(['name' => $plainHostName]);
        $this->assertTrue($renderer->prefetchForObject($icingadbPlainHost));

        // plain-host never had this property attached, if the first host's
        // config leaked through this would come back masked instead of null
        $this->assertNull(
            $renderer->renderCustomVarValue(self::PREFIX . 'api_token', 'not-actually-secret')
        );
    }

    public function testInheritedSensitiveVarStaysMasked(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $dba = $db->getDbAdapter();

        $templateName = self::PREFIX . 'inherit-template';
        $hostName = self::PREFIX . 'inherit-host';
        $propertyKey = self::PREFIX . 'inherited_secret';

        foreach ([$hostName, $templateName] as $name) {
            if (IcingaHost::exists($name, $db)) {
                IcingaHost::load($name, $db)->delete();
            }
        }
        if (DirectorProperty::exists($propertyKey, $db)) {
            DirectorProperty::load($propertyKey, $db)->delete();
        }

        $template = IcingaHost::create([
            'object_name' => $templateName,
            'object_type' => 'template',
        ]);
        $template->store($db);

        $host = IcingaHost::create([
            'object_name' => $hostName,
            'object_type' => 'object',
            'imports'     => [$templateName],
        ]);
        $host->store($db);

        $propertyUuid = Uuid::uuid4()->getBytes();
        DirectorProperty::create([
            'uuid'       => $propertyUuid,
            'key_name'   => $propertyKey,
            'value_type' => 'sensitive',
            'label'      => 'Inherited secret',
        ], $db)->store();

        // attached only to the template, the host never has its own row in
        // icinga_host_property, it only reaches this property by inheritance
        $dba->insert('icinga_host_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($propertyUuid, $dba),
            'host_uuid'     => DbUtil::quoteBinaryCompat($template->get('uuid'), $dba),
        ]);

        try {
            $renderer = new CustomVarRenderer();
            $icingadbHost = new Host(['name' => $hostName]);

            $this->assertTrue($renderer->prefetchForObject($icingadbHost));
            $this->assertSame(
                '***',
                $renderer->renderCustomVarValue($propertyKey, 's3cr3t-inherited-value'),
                'A sensitive property attached only to an ancestor template must still '
                . 'mask for a host that inherits it without its own attachment row'
            );
        } finally {
            $host->delete();
            $template->delete();
            DirectorProperty::load($propertyKey, $db)->delete();
        }
    }

    public function testSensitiveFixedArrayItemMasksInFullyRenderedHtml(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // Unlike testSameNamedArrayItemsUnderDifferentDictionariesDoNotShareMasking,
        // this renders the full HTML table, not just the array return value. Masking
        // an array item used to build a raw "***" string straight into an HtmlElement,
        // which requires a ValidHtml, not a plain string, and crashed.
        $renderer->seedDictionaryName('backup');
        $renderer->seedDictionaryChild('backup', 'targets', ['label' => 'Targets']);
        $renderer->seedSensitiveArrayItem('targets', '0', 'backup');

        $html = $renderer->renderDictionaryValForTest('backup', [
            'targets' => ['rsync://backup:s3cr3t@backup.example.com/data'],
        ])->render();

        $this->assertStringNotContainsString('rsync://backup:s3cr3t@backup.example.com/data', $html);
        $this->assertStringContainsString('***', $html);
    }

    public function testNestedArrayChildPassedAsObjectRendersWithArraySuffix(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // Real custom var values come from JSON and often arrive as stdClass rather
        // than arrays, so the array/dictionary recursion check must accept objects
        // too, not just arrays.
        $renderer->seedDictionaryName('clusters');
        $renderer->seedPropertyValueType('clusters', 'fixed-dictionary');
        $renderer->seedDictionaryChild('us_east', 'endpoints', ['label' => 'Endpoints'], 'clusters');

        $html = $renderer->renderDictionaryValForTest('clusters', [
            'us_east' => (object) ['endpoints' => (object) ['metrics' => 'https://prometheus.us-east.example.com']],
        ])->render();

        $this->assertStringContainsString('prometheus.us-east.example.com', $html);
        $this->assertStringContainsString('(Array)', $html);
    }

    public function testNestedDictionaryTypedChildRendersWithDictionarySuffix(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // "endpoints" is itself declared as a fixed-dictionary in the schema, scoped
        // under "us_east" under "clusters". The Array/Dictionary label must come from
        // that scoped schema lookup, not from a flat, unscoped name check.
        $renderer->seedDictionaryName('clusters');
        $renderer->seedPropertyValueType('clusters', 'fixed-dictionary');
        $renderer->seedDictionaryChild(
            'us_east',
            'endpoints',
            ['label' => 'Endpoints'],
            'clusters',
            'fixed-dictionary'
        );

        $html = $renderer->renderDictionaryValForTest('clusters', [
            'us_east' => ['endpoints' => ['metrics' => 'https://prometheus.us-east.example.com']],
        ])->render();

        $this->assertStringContainsString('(Dictionary)', $html);
    }

    public function testDictionaryDirectArrayChildGetsItsOwnArraySuffix(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // "gateway1" is a direct child of "network", not a further-nested grandchild.
        // Only a grandchild ever got the "(Array)" suffix and its configured label,
        // a direct child used to render with the raw key and no suffix at all.
        $renderer->seedDictionaryChild('network', 'gateway1', ['label' => 'Gateway 1']);

        $html = $renderer->renderDictionaryValForTest('network', [
            'gateway1' => ['primary', 'secondary'],
        ])->render();

        $this->assertStringContainsString('Gateway 1 (Array)', $html);
    }

    public function testDictionaryDirectDictionaryChildGetsItsOwnDictionarySuffix(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // "credentials" is a direct child of "network", declared as its own
        // fixed-dictionary. It must read "(Dictionary)", not "(Array)".
        $renderer->seedDictionaryChild('network', 'credentials', ['label' => 'Credentials'], null, 'fixed-dictionary');

        $html = $renderer->renderDictionaryValForTest('network', [
            'credentials' => ['username' => 'admin'],
        ])->render();

        $this->assertStringContainsString('Credentials (Dictionary)', $html);
    }

    public function testTopLevelDictionaryKeyGetsItsOwnDictionarySuffix(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // Icingadb calls this with no parent key for the variable's own row, and
        // can't tag a dictionary itself since all it sees is pre-rendered HTML.
        $renderer->seedDictionaryName('network');
        $renderer->seedCustomVariableLabel('network', 'Network');

        $rendered = $renderer->renderCustomVarKey('network');

        $this->assertStringContainsString('Network (Dictionary)', $rendered->render());
    }

    public function testTopLevelArrayKeyGetsNoSuffixOfItsOwn(): void
    {
        $renderer = new TestableCustomVarRenderer();

        // Icingadb already tags a raw array itself, tagging it here too would double it.
        $renderer->seedCustomVariableLabel('gateways', 'Gateways');
        $renderer->seedPropertyValueType('gateways', 'fixed-array');

        $rendered = $renderer->renderCustomVarKey('gateways');

        $this->assertStringNotContainsString('(Array)', $rendered->render());
    }

    public function testAppliedForArrayUsesItsValuesAsNameSuffix(): void
    {
        $renderer = new CustomVarRenderer();
        $method = new ReflectionMethod($renderer, 'isGeneratedApplyForServiceName');

        $hostVar = CustomVariable::create('datacenters', ['fra', 'ams']);

        $this->assertTrue($method->invoke($renderer, $hostVar, 'vhost-', 'vhost-fra'));
        $this->assertFalse($method->invoke($renderer, $hostVar, 'vhost-', 'vhost-lhr'));
    }

    public function testAppliedForDictionaryUsesItsKeysNotValuesAsNameSuffix(): void
    {
        $renderer = new CustomVarRenderer();
        $method = new ReflectionMethod($renderer, 'isGeneratedApplyForServiceName');

        // Each value is itself an array, which broke the old by-value lookup since
        // it tried to concatenate an array into a string key.
        $hostVar = CustomVariable::create('vhosts', [
            'shop.example.com' => ['port' => 443, 'tls' => true],
            'blog.example.com' => ['port' => 80, 'tls' => false],
        ]);

        $this->assertTrue($method->invoke($renderer, $hostVar, 'vhost-', 'vhost-shop.example.com'));
        $this->assertFalse($method->invoke($renderer, $hostVar, 'vhost-', 'vhost-status.example.com'));
    }

    protected function tearDown(): void
    {
        $db = $this->hasDb() ? $this->getDb() : null;

        if ($db && IcingaHost::exists(self::TEMPLATE_NAME, $db)) {
            IcingaHost::load(self::TEMPLATE_NAME, $db)->delete();
        }

        if ($db && DirectorProperty::exists(self::PROPERTY_KEY, $db)) {
            DirectorProperty::load(self::PROPERTY_KEY, $db)->delete();
        }

        if ($db && DirectorDatafieldCategory::exists(self::CATEGORY_NAME, $db)) {
            DirectorDatafieldCategory::load(self::CATEGORY_NAME, $db)->delete();
        }

        parent::tearDown();
    }
}
