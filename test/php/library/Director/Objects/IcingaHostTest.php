<?php

// SPDX-FileCopyrightText: 2018 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Objects;

use Icinga\Exception\NotFoundError;
use Icinga\Module\Director\CustomVariable\PropertyDetachmentCleaner;
use Icinga\Module\Director\Data\PropertiesFilter\ArrayCustomVariablesFilter;
use Icinga\Module\Director\Data\PropertiesFilter\CustomVariablesFilter;
use Icinga\Module\Director\Db\DbUtil;
use Icinga\Module\Director\IcingaConfig\IcingaConfig;
use Icinga\Module\Director\Objects\DirectorDatafield;
use Icinga\Module\Director\Objects\DirectorProperty;
use Icinga\Module\Director\Objects\IcingaHost;
use Icinga\Module\Director\Objects\IcingaHostGroup;
use Icinga\Module\Director\Objects\IcingaZone;
use Icinga\Module\Director\Repository\IcingaTemplateRepository;
use Icinga\Module\Director\Test\BaseTestCase;
use Ramsey\Uuid\Uuid;

class IcingaHostTest extends BaseTestCase
{
    protected $testHostName = '___TEST___host';
    protected $testDatafieldName = 'test5';

    public function testPropertiesCanBeSet()
    {
        $host = $this->host();
        $host->display_name = 'Something else';
        $this->assertEquals(
            $host->display_name,
            'Something else'
        );
    }

    public function testCanBeReplaced()
    {
        $host = $this->host();
        $newHost = IcingaHost::create(
            array('display_name' => 'Replaced display'),
            $this->getDb()
        );

        $this->assertEquals(
            count($host->vars()),
            4
        );
        $this->assertEquals(
            $host->address,
            '127.0.0.127'
        );

        $host->replaceWith($newHost);
        $this->assertEquals(
            $host->display_name,
            'Replaced display'
        );
        $this->assertEquals(
            $host->address,
            null
        );

        $this->assertEquals(
            count($host->vars()),
            0
        );
    }

    public function testCanBeMerged()
    {
        $host = $this->host();
        $newHost = IcingaHost::create(
            array('display_name' => 'Replaced display'),
            $this->getDb()
        );

        $this->assertEquals(
            count($host->vars()),
            4
        );
        $this->assertEquals(
            $host->address,
            '127.0.0.127'
        );

        $host->merge($newHost);
        $this->assertEquals(
            $host->display_name,
            'Replaced display'
        );
        $this->assertEquals(
            $host->address,
            '127.0.0.127'
        );
        $this->assertEquals(
            count($host->vars()),
            4
        );
    }

    public function testPropertiesCanBePreservedWhenBeingReplaced()
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->host()->store($db);
        $host = IcingaHost::load($this->testHostName, $db);

        $newHost = IcingaHost::create(
            array(
                'display_name'  => 'Replaced display',
                'address'       => '1.2.2.3',
                'vars'          => array(
                    'test1'     => 'newstring',
                    'test2'     => 18,
                    'initially' => 'set and then preserved',
                )
            ),
            $this->getDb()
        );

        $preserve = array('address', 'vars.test1', 'vars.initially');
        $host->replaceWith($newHost, $preserve);
        $this->assertEquals(
            $host->address,
            '127.0.0.127'
        );

        $this->assertEquals(
            $host->{'vars.test2'},
            18
        );

        $this->assertEquals(
            $host->vars()->test2->getValue(),
            18
        );

        $this->assertEquals(
            $host->{'vars.initially'},
            'set and then preserved'
        );

        $this->assertFalse(
            array_key_exists('address', $host->getModifiedProperties()),
            'Preserved property stays unmodified'
        );

        $newHost->set('vars.initially', 'changed later on');
        $newHost->set('vars.test2', 19);

        $host->replaceWith($newHost, $preserve);
        $this->assertEquals(
            $host->{'vars.initially'},
            'set and then preserved'
        );

        $this->assertEquals(
            $host->get('vars.test2'),
            19
        );


        $host->delete();
    }

    public function testDistinctCustomVarsCanBeSetWithoutSideEffects()
    {
        $host = $this->host();
        $host->set('vars.test2', 18);
        $this->assertEquals(
            $host->vars()->test1->getValue(),
            'string'
        );
        $this->assertEquals(
            $host->vars()->test2->getValue(),
            18
        );
        $this->assertEquals(
            $host->vars()->test3->getValue(),
            false
        );
    }

    public function testVarsArePersisted()
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->host()->store($db);
        $host = IcingaHost::load($this->testHostName, $db);
        $this->assertEquals(
            $host->vars()->test1->getValue(),
            'string'
        );
        $this->assertEquals(
            $host->vars()->test2->getValue(),
            17
        );
        $this->assertEquals(
            $host->vars()->test3->getValue(),
            false
        );
        $this->assertEquals(
            $host->vars()->test4->getValue(),
            (object) array(
                'this' => 'is',
                'a' => array(
                    'dict',
                    'ionary'
                )
            )
        );
    }

    public function testRendersCorrectly()
    {
        $this->assertEquals(
            (string) $this->host(),
            $this->loadRendered('host1')
        );
    }

    public function testGivesPlainObjectWithInvalidUnresolvedDependencies()
    {
        $props = $this->getDummyRelatedProperties();

        $host = $this->host();
        foreach ($props as $k => $v) {
            $host->$k = $v;
        }

        $plain = $host->toPlainObject();
        foreach ($props as $k => $v) {
            $this->assertEquals($plain->$k, $v);
        }
    }

    public function testCorrectlyStoresLazyRelations()
    {
        if ($this->skipForMissingDb()) {
            return;
        }
        $db = $this->getDb();
        $host = $this->host();
        $host->zone = '___TEST___zone';
        $this->assertEquals(
            '___TEST___zone',
            $host->zone
        );

        $zone = $this->newObject('zone', '___TEST___zone');
        $zone->store($db);

        $host->store($db);
        $host->delete();
        $zone->delete();
    }

    public function testFailsToStoreWithMissingLazyRelations()
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $this->expectException(\RuntimeException::class);

        $db = $this->getDb();
        $host = $this->host();
        $host->zone = '___TEST___zone';
        $host->store($db);
    }

    public function testHandlesUnmodifiedProperties()
    {
        $this->markTestSkipped('Currently broken, needs to be fixed');

        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $host = $this->host();
        $host->store($db);

        $parent = $this->newObject('host', '___TEST___parent');
        $parent->store($db);
        $host->imports = '___TEST___parent';

        $host->store($db);

        $plain = $host->getPlainUnmodifiedObject();
        $this->assertEquals(
            'string',
            $plain->vars->test1
        );
        $host->vars()->set('test1', 'nada');

        $host->store();

        $plain = $host->getPlainUnmodifiedObject();
        $this->assertEquals(
            'nada',
            $plain->vars->test1
        );

        $host->vars()->set('test1', 'string');
        $plain = $host->getPlainUnmodifiedObject();
        $this->assertEquals(
            'nada',
            $plain->vars->test1
        );

        $plain = $host->getPlainUnmodifiedObject();
        $test = IcingaHost::create((array) $plain);

        $this->assertEquals(
            $this->loadRendered('host3'),
            (string) $test
        );

        $host->delete();
        $parent->delete();
    }

    public function testRendersWithInvalidUnresolvedDependencies()
    {
        $newHost = $this->host();
        $newHost->zone             = 'invalid';
        $newHost->check_command    = 'unknown';
        $newHost->event_command    = 'What event?';
        $newHost->check_period     = 'Not time is a good time @ nite';
        $newHost->command_endpoint = 'nirvana';

        $this->assertEquals(
            (string) $newHost,
            $this->loadRendered('host2')
        );
    }

    public function testFailsToStoreWithInvalidUnresolvedDependencies()
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $this->expectException(\RuntimeException::class);

        $host = $this->host();
        $host->zone = 'invalid';
        $host->store($this->getDb());
    }

    public function testRendersToTheCorrectZone()
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $host = $this->host()->setConnection($db);
        $masterzone = $db->getMasterZoneName();

        $config = new IcingaConfig($db);
        $host->renderToConfig($config);
        $this->assertEquals(
            array('zones.d/' . $masterzone . '/hosts.conf'),
            $config->getFileNames()
        );

        $zone = $this->newObject('zone', '___TEST___zone');
        $zone->store($db);

        $config = new IcingaConfig($db);
        $host->zone = '___TEST___zone';
        $host->renderToConfig($config);
        $this->assertEquals(
            array('zones.d/___TEST___zone/hosts.conf'),
            $config->getFileNames()
        );

        $host->has_agent = true;
        $host->master_should_connect = true;
        $host->accept_config = true;

        $config = new IcingaConfig($db);
        $host->renderToConfig($config);
        $this->assertEquals(
            array(
                'zones.d/___TEST___zone/hosts.conf',
                'zones.d/___TEST___zone/agent_endpoints.conf',
                'zones.d/___TEST___zone/agent_zones.conf'
            ),
            $config->getFileNames()
        );

        $host->object_type = 'template';
        $host->zone_id = null;

        $zone = $this->newObject('zone', '___TEST___zone2');
        $zone->store($db);

        $config = new IcingaConfig($db);
        $host->renderToConfig($config);
        $this->assertEquals(
            [
                'zones.d/___TEST___zone/host_templates.conf',
                'zones.d/___TEST___zone2/host_templates.conf',
            ],
            $config->getFileNames()
        );
    }

    public function testWhetherTwoHostsCannotBeStoredWithTheSameApiKey()
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $a = IcingaHost::create(array(
            'object_name' => '___TEST___a',
            'object_type' => 'object',
            'api_key' => 'a'
        ), $db);
        $b = IcingaHost::create(array(
            'object_name' => '___TEST___b',
            'object_type' => 'object',
            'api_key' => 'a'
        ), $db);

        $a->store();
        try {
            $b->store();
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            // MySQL 8.0.19+ prefixes the key with the table name, MariaDB does not
            $matchMysql = strpos(
                $msg,
                "Duplicate entry 'a' for key 'api_key'"
            ) !== false || strpos(
                $msg,
                "Duplicate entry 'a' for key 'icinga_host.api_key'"
            ) !== false;

            $matchPostgres = strpos(
                $msg,
                'Unique violation'
            ) !== false;

            $this->assertTrue(
                $matchMysql || $matchPostgres,
                'Exception message does not tell about unique constraint violation'
            );
            $a->delete();
        }
    }

    public function testWhetherHostCanBeLoadedWithValidApiKey()
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $a = IcingaHost::create(array(
            'object_name' => '___TEST___a',
            'object_type' => 'object',
            'api_key' => 'a1a1a1'
        ), $db);
        $b = IcingaHost::create(array(
            'object_name' => '___TEST___b',
            'object_type' => 'object',
            'api_key' => 'b1b1b1'
        ), $db);
        $a->store();
        $b->store();

        $this->assertEquals(
            IcingaHost::loadWithApiKey('b1b1b1', $db)->object_name,
            '___TEST___b'
        );

        $a->delete();
        $b->delete();
    }

    public function testWhetherInvalidApiKeyThrows404()
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $this->expectException(NotFoundError::class);

        $db = $this->getDb();
        IcingaHost::loadWithApiKey('No___such___key', $db);
    }

    public function testEnumProperties()
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $properties = IcingaHost::enumProperties($db);

        $this->assertEquals(
            array(
                'Host properties' => $this->getDefaultHostProperties()
            ),
            $properties
        );
    }

    public function testEnumPropertiesWithCustomVars()
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        $host = $this->host();
        $host->store($db);

        $properties = IcingaHost::enumProperties($db);
        $this->assertEquals(
            array(
                'Host properties' => $this->getDefaultHostProperties(),
                'Custom variables' => array(
                    'vars.test1' => 'test1',
                    'vars.test2' => 'test2',
                    'vars.test3' => 'test3',
                    'vars.test4' => 'test4'
                )
            ),
            $properties
        );
    }

    public function testEnumPropertiesWithPrefix()
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        $host = $this->host();
        $host->store($db);

        $properties = IcingaHost::enumProperties($db, 'host.');
        $this->assertEquals(
            array(
                'Host properties' => $this->getDefaultHostProperties('host.'),
                'Custom variables' => array(
                    'host.vars.test1' => 'test1',
                    'host.vars.test2' => 'test2',
                    'host.vars.test3' => 'test3',
                    'host.vars.test4' => 'test4'
                )
            ),
            $properties
        );
    }

    public function testEnumPropertiesWithFilter()
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        DirectorDatafield::create(array(
            'varname'       => $this->testDatafieldName,
            'caption'       => 'Blah',
            'description'   => '',
            'datatype'      => 'Icinga\Module\Director\DataType\DataTypeArray',
            'format'        => 'json'
        ))->store($db);

        $host = $this->host();
        $host->{'vars.test5'} = array('a', '1');
        $host->store($db);

        $properties = IcingaHost::enumProperties($db, '', new CustomVariablesFilter());
        $this->assertEquals(
            array(
                'Custom variables' => array(
                    'vars.test1' => 'test1',
                    'vars.test2' => 'test2',
                    'vars.test3' => 'test3',
                    'vars.test4' => 'test4',
                    'vars.test5' => 'test5 (Blah)'
                )
            ),
            $properties
        );
    }

    public function testEnumPropertiesWithArrayFilter()
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        DirectorDatafield::create(array(
            'varname'       => $this->testDatafieldName,
            'caption'       => 'Blah',
            'description'   => '',
            'datatype'      => 'Icinga\Module\Director\DataType\DataTypeArray',
            'format'        => 'json'
        ))->store($db);

        $host = $this->host();
        $host->{'vars.test5'} = array('a', '1');
        $host->store($db);

        $properties = IcingaHost::enumProperties($db, '', new ArrayCustomVariablesFilter());
        $this->assertEquals(
            array(
                'Custom variables' => array(
                    'vars.test5' => 'test5 (Blah)'
                )
            ),
            $properties
        );
    }

    public function testMergingObjectKeepsGroupsIfNotGiven()
    {
        $one = IcingaHostGroup::create([
            'object_name' => 'one',
            'object_type' => 'object',
        ]);
        $two = IcingaHostGroup::create([
            'object_name' => 'two',
            'object_type' => 'object',
        ]);
        $a = IcingaHost::create([
            'object_name' => 'one',
            'object_type' => 'object',
            'imports'     => [],
            'address'     => '127.0.0.2',
            'groups'      => [$one, $two]
        ]);

        $b = IcingaHost::create([
            'object_name' => 'one',
            'object_type' => 'object',
            'imports'     => [],
            'address'     => '127.0.0.42',
        ]);

        $a->merge($b);
        $this->assertEquals(
            '127.0.0.42',
            $a->get('address')
        );
        $this->assertEquals(
            ['one', 'two'],
            $a->getGroups()
        );
    }

    protected function getDummyRelatedProperties()
    {
        return array(
            'zone'             => 'invalid',
            'check_command'    => 'unknown',
            'event_command'    => 'What event?',
            'check_period'     => 'Not time is a good time @ nite',
            'command_endpoint' => 'nirvana',
        );
    }

    protected function host()
    {
        return IcingaHost::create(array(
            'object_name'  => $this->testHostName,
            'object_type'  => 'object',
            'address'      => '127.0.0.127',
            'display_name' => 'Whatever',
            'vars'         => array(
                'test1' => 'string',
                'test2' => 17,
                'test3' => false,
                'test4' => (object) array(
                    'this' => 'is',
                    'a' => array(
                        'dict',
                        'ionary'
                    )
                )
            )
        ), $this->getDb());
    }

    protected function getDefaultHostProperties($prefix = '')
    {
        return array(
            "{$prefix}name" => "name",
            "{$prefix}action_url" => "action_url",
            "{$prefix}address" => "address",
            "{$prefix}address6" => "address6",
            "{$prefix}api_key" => "api_key",
            "{$prefix}check_command" => "check_command",
            "{$prefix}check_interval" => "check_interval",
            "{$prefix}check_period" => "check_period",
            "{$prefix}check_timeout" => "check_timeout",
            "{$prefix}command_endpoint" => "command_endpoint",
            "{$prefix}display_name" => "display_name",
            "{$prefix}enable_active_checks" => "enable_active_checks",
            "{$prefix}enable_event_handler" => "enable_event_handler",
            "{$prefix}enable_flapping" => "enable_flapping",
            "{$prefix}enable_notifications" => "enable_notifications",
            "{$prefix}enable_passive_checks" => "enable_passive_checks",
            "{$prefix}enable_perfdata" => "enable_perfdata",
            "{$prefix}event_command" => "event_command",
            "{$prefix}flapping_threshold_high" => "flapping_threshold_high",
            "{$prefix}flapping_threshold_low" => "flapping_threshold_low",
            "{$prefix}icon_image" => "icon_image",
            "{$prefix}icon_image_alt" => "icon_image_alt",
            "{$prefix}max_check_attempts" => "max_check_attempts",
            "{$prefix}notes" => "notes",
            "{$prefix}notes_url" => "notes_url",
            "{$prefix}retry_interval" => "retry_interval",
            "{$prefix}volatile" => "volatile",
            "{$prefix}zone" => "zone",
            "{$prefix}groups" => "Groups",
            "{$prefix}templates" => "templates"
        );
    }

    public function testDynamicDictionaryVarUsesOverrideOperator(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        // Template needs at least one icinga_host_var row to satisfy the JOIN in
        // CustomVariables::renderSingleVar() that detects dynamic-dictionary properties.
        $template = IcingaHost::create([
            'object_name' => '___TEST___linux-server',
            'object_type' => 'template',
            'vars'        => ['env' => 'production'],
        ], $db);
        $template->store();

        $property = DirectorProperty::create([
            'uuid'       => Uuid::uuid4()->getBytes(),
            'key_name'   => '___TEST___disk_checks_dyn',
            'value_type' => 'dynamic-dictionary',
            'label'      => 'Disk Checks',
        ], $db);
        $property->store();

        $dba = $db->getDbAdapter();
        $db->insert('icinga_host_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($property->get('uuid'), $dba),
            'host_uuid'     => DbUtil::quoteBinaryCompat($template->get('uuid'), $dba),
        ]);

        $child = IcingaHost::create([
            'object_name' => '___TEST___db-server-01',
            'object_type' => 'object',
            'address'     => '10.0.1.42',
            'vars'        => [
                '___TEST___disk_checks_dyn' => (object) [
                    'root' => (object) ['mount_point' => '/', 'warn' => '20%', 'crit' => '10%'],
                    'data' => (object) ['mount_point' => '/data', 'warn' => '15%', 'crit' => '5%'],
                ],
            ],
        ], $db);
        $child->imports = '___TEST___linux-server';
        $child->store();

        $loaded = IcingaHost::load('___TEST___db-server-01', $db);

        $this->assertEquals(
            $this->loadRendered('host_dynamic_dict'),
            (string) $loaded
        );
    }

    public function testDynamicDictionaryAttachedToTwoChainedTemplatesMergesBoth(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        $templateA = IcingaHost::create([
            'object_name' => '___TEST___disk-chain-parent',
            'object_type' => 'template',
        ], $db);
        $templateA->store();

        $property = DirectorProperty::create([
            'uuid'       => Uuid::uuid4()->getBytes(),
            'key_name'   => '___TEST___disk_checks_chain',
            'value_type' => 'dynamic-dictionary',
            'label'      => 'Disk Checks',
        ], $db);
        $property->store();

        $dba = $db->getDbAdapter();
        $db->insert('icinga_host_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($property->get('uuid'), $dba),
            'host_uuid'     => DbUtil::quoteBinaryCompat($templateA->get('uuid'), $dba),
        ]);
        $templateA->vars()->set('___TEST___disk_checks_chain', (object) [
            'root' => (object) ['mount_point' => '/', 'warn' => '20%', 'crit' => '10%'],
        ]);
        $templateA->store();

        // a child template can attach a property it already inherits, to add its own entries
        $templateB = IcingaHost::create([
            'object_name' => '___TEST___disk-chain-child',
            'object_type' => 'template',
        ], $db);
        $templateB->imports = '___TEST___disk-chain-parent';
        $templateB->store();

        $db->insert('icinga_host_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($property->get('uuid'), $dba),
            'host_uuid'     => DbUtil::quoteBinaryCompat($templateB->get('uuid'), $dba),
        ]);
        $templateB->vars()->set('___TEST___disk_checks_chain', (object) [
            'data' => (object) ['mount_point' => '/data', 'warn' => '15%', 'crit' => '5%'],
        ]);
        $templateB->store();

        $loaded = IcingaHost::load('___TEST___disk-chain-child', $db);

        $this->assertStringContainsString(
            'vars["___TEST___disk_checks_chain"] +=',
            (string) $loaded,
            'a template that both inherits and directly attaches a dynamic-dictionary must'
            . ' still merge with the parent template instead of overwriting its entries'
        );
    }

    public function testDetachingPropertyFromAncestorKeepsChildsOwnDirectAttachment(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $dba = $db->getDbAdapter();

        $templateA = IcingaHost::create([
            'object_name' => '___TEST___detach-parent',
            'object_type' => 'template',
        ], $db);
        $templateA->store();

        $property = DirectorProperty::create([
            'uuid'       => Uuid::uuid4()->getBytes(),
            'key_name'   => '___TEST___detach_check',
            'value_type' => 'dynamic-dictionary',
            'label'      => 'Detach Check',
        ], $db);
        $property->store();

        $db->insert('icinga_host_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($property->get('uuid'), $dba),
            'host_uuid'     => DbUtil::quoteBinaryCompat($templateA->get('uuid'), $dba),
        ]);
        $templateA->vars()->set('___TEST___detach_check', (object) [
            'root' => (object) ['mount_point' => '/', 'warn' => '20%', 'crit' => '10%'],
        ]);
        $templateA->store();

        $templateB = IcingaHost::create([
            'object_name' => '___TEST___detach-child',
            'object_type' => 'template',
        ], $db);
        $templateB->imports = '___TEST___detach-parent';
        $templateB->store();

        $db->insert('icinga_host_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($property->get('uuid'), $dba),
            'host_uuid'     => DbUtil::quoteBinaryCompat($templateB->get('uuid'), $dba),
        ]);
        $templateB->vars()->set('___TEST___detach_check', (object) [
            'data' => (object) ['mount_point' => '/data', 'warn' => '15%', 'crit' => '5%'],
        ]);
        $templateB->store();

        // detach from the parent only, same as the Custom Variables form would
        $dba->delete(
            'icinga_host_property',
            $dba->quoteInto('property_uuid = ?', DbUtil::quoteBinaryCompat($property->get('uuid'), $dba))
            . ' AND ' . $dba->quoteInto('host_uuid = ?', DbUtil::quoteBinaryCompat($templateA->get('uuid'), $dba))
        );
        PropertyDetachmentCleaner::removeStaleValues(
            $templateA,
            [DbUtil::quoteBinaryCompat($property->get('uuid'), $dba)],
            $db
        );

        $reloadedB = IcingaHost::load('___TEST___detach-child', $db);

        $this->assertStringContainsString(
            'data = {',
            (string) $reloadedB,
            'the child template attached this property directly too, its own value must survive'
            . ' the parent losing its attachment'
        );
    }

    public function testDynamicDictionaryOriginListsEachContributingTemplateOnce(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        $templateA = IcingaHost::create([
            'object_name' => '___TEST___tpl-a',
            'object_type' => 'template',
            'vars'        => ['env' => 'production'],
        ], $db);
        $templateA->store();

        $templateB = IcingaHost::create([
            'object_name' => '___TEST___tpl-b',
            'object_type' => 'template',
            'vars'        => ['env' => 'production'],
        ], $db);
        $templateB->store();

        $property = DirectorProperty::create([
            'uuid'       => Uuid::uuid4()->getBytes(),
            'key_name'   => '___TEST___disk_checks_origin',
            'value_type' => 'dynamic-dictionary',
            'label'      => 'Disk Checks',
        ], $db);
        $property->store();

        $dba = $db->getDbAdapter();
        foreach ([$templateA, $templateB] as $template) {
            $db->insert('icinga_host_property', [
                'property_uuid' => DbUtil::quoteBinaryCompat($property->get('uuid'), $dba),
                'host_uuid'     => DbUtil::quoteBinaryCompat($template->get('uuid'), $dba),
            ]);
        }

        $templateA->vars()->set('___TEST___disk_checks_origin', (object) [
            'root' => (object) ['mount_point' => '/', 'warn' => '20%', 'crit' => '10%'],
        ]);
        $templateA->store();

        $templateB->vars()->set('___TEST___disk_checks_origin', (object) [
            'data' => (object) ['mount_point' => '/data', 'warn' => '15%', 'crit' => '5%'],
            'logs' => (object) ['mount_point' => '/logs', 'warn' => '15%', 'crit' => '5%'],
            'tmp'  => (object) ['mount_point' => '/tmp', 'warn' => '15%', 'crit' => '5%'],
        ]);
        $templateB->store();

        $child = IcingaHost::create([
            'object_name' => '___TEST___db-server-01',
            'object_type' => 'object',
            'address'     => '10.0.1.42',
        ], $db);
        $child->set('imports', ['___TEST___tpl-a', '___TEST___tpl-b']);
        $child->store();

        $loaded = IcingaHost::load('___TEST___db-server-01', $db);
        $origins = $loaded->getOriginsVars();

        $this->assertEquals(
            '___TEST___tpl-a, ___TEST___tpl-b',
            $origins->___TEST___disk_checks_origin,
            'a template contributing several entries must show up only once in the origin list'
        );
    }

    public function testDynamicDictionaryMergesSiblingBranches(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        // two roots, no common ancestor, each holding one branch's entry
        $rootA = IcingaHost::create([
            'object_name' => '___TEST___disk-root-a',
            'object_type' => 'template',
        ], $db);
        $rootA->store();

        $rootB = IcingaHost::create([
            'object_name' => '___TEST___disk-root-b',
            'object_type' => 'template',
        ], $db);
        $rootB->store();

        $property = DirectorProperty::create([
            'uuid'       => Uuid::uuid4()->getBytes(),
            'key_name'   => '___TEST___disk_checks_branch',
            'value_type' => 'dynamic-dictionary',
            'label'      => 'Disk Checks',
        ], $db);
        $property->store();

        // attach the dictionary property to both roots directly, this is what makes it
        // resolve as dynamic-dictionary instead of a plain var
        $dba = $db->getDbAdapter();
        foreach ([$rootA, $rootB] as $root) {
            $db->insert('icinga_host_property', [
                'property_uuid' => DbUtil::quoteBinaryCompat($property->get('uuid'), $dba),
                'host_uuid'     => DbUtil::quoteBinaryCompat($root->get('uuid'), $dba),
            ]);
        }

        $rootA->vars()->set('___TEST___disk_checks_branch', (object) [
            'root' => (object) ['mount_point' => '/', 'warn' => '20%', 'crit' => '10%'],
        ]);
        $rootA->store();

        $rootB->vars()->set('___TEST___disk_checks_branch', (object) [
            'data' => (object) ['mount_point' => '/data', 'warn' => '15%', 'crit' => '5%'],
        ]);
        $rootB->store();

        // each branch only imports one root, stacking both branches on the same host is
        // what triggers the bug, importing both roots directly does not
        $branchX = IcingaHost::create([
            'object_name' => '___TEST___disk-branch-x',
            'object_type' => 'template',
        ], $db);
        $branchX->imports = '___TEST___disk-root-a';
        $branchX->store();

        $branchY = IcingaHost::create([
            'object_name' => '___TEST___disk-branch-y',
            'object_type' => 'template',
        ], $db);
        $branchY->imports = '___TEST___disk-root-b';
        $branchY->store();

        $child = IcingaHost::create([
            'object_name' => '___TEST___db-server-02',
            'object_type' => 'object',
            'address'     => '10.0.1.43',
        ], $db);
        $child->set('imports', ['___TEST___disk-branch-x', '___TEST___disk-branch-y']);
        $child->store();

        $loaded = IcingaHost::load('___TEST___db-server-02', $db);
        $dict = $loaded->getResolvedVars()->___TEST___disk_checks_branch;

        $this->assertTrue(
            property_exists($dict, 'root') && property_exists($dict, 'data'),
            'both branches added an entry to the same dictionary, both must survive the merge'
        );
    }

    public function testDynamicDictionaryMergesDiamondSharedAncestor(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        $root = IcingaHost::create([
            'object_name' => '___TEST___disk-diamond-root',
            'object_type' => 'template',
        ], $db);
        $root->store();

        $property = DirectorProperty::create([
            'uuid'       => Uuid::uuid4()->getBytes(),
            'key_name'   => '___TEST___disk_checks_diamond',
            'value_type' => 'dynamic-dictionary',
            'label'      => 'Disk Checks',
        ], $db);
        $property->store();

        $dba = $db->getDbAdapter();
        $db->insert('icinga_host_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($property->get('uuid'), $dba),
            'host_uuid'     => DbUtil::quoteBinaryCompat($root->get('uuid'), $dba),
        ]);
        $root->vars()->set('___TEST___disk_checks_diamond', (object) [
            'root' => (object) ['mount_point' => '/', 'warn' => '20%', 'crit' => '10%'],
        ]);
        $root->store();

        // both branches import the same root, one of them adds its own entry
        $branchA = IcingaHost::create([
            'object_name' => '___TEST___disk-diamond-branch-a',
            'object_type' => 'template',
        ], $db);
        $branchA->imports = '___TEST___disk-diamond-root';
        $branchA->store();

        $db->insert('icinga_host_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($property->get('uuid'), $dba),
            'host_uuid'     => DbUtil::quoteBinaryCompat($branchA->get('uuid'), $dba),
        ]);
        $branchA->vars()->set('___TEST___disk_checks_diamond', (object) [
            'data' => (object) ['mount_point' => '/data', 'warn' => '15%', 'crit' => '5%'],
        ]);
        $branchA->store();

        $branchB = IcingaHost::create([
            'object_name' => '___TEST___disk-diamond-branch-b',
            'object_type' => 'template',
        ], $db);
        $branchB->imports = '___TEST___disk-diamond-root';
        $branchB->store();

        // leaf imports both branches, both trace back to the same root
        $leaf = IcingaHost::create([
            'object_name' => '___TEST___db-server-03',
            'object_type' => 'object',
            'address'     => '10.0.1.44',
        ], $db);
        $leaf->set('imports', ['___TEST___disk-diamond-branch-a', '___TEST___disk-diamond-branch-b']);
        $leaf->store();

        $loaded = IcingaHost::load('___TEST___db-server-03', $db);
        $dict = $loaded->getResolvedVars()->___TEST___disk_checks_diamond;

        $this->assertTrue(
            property_exists($dict, 'root') && property_exists($dict, 'data'),
            'a branch\'s own entry must survive even though the sibling branch shares the same root'
        );
    }

    public function testOnlyHostTemplatesDefineCustomProperties(): void
    {
        $template = IcingaHost::create([
            'object_name' => 'linux-server',
            'object_type' => 'template',
        ]);
        $object = IcingaHost::create([
            'object_name' => 'app-server-01',
            'object_type' => 'object',
        ]);

        $this->assertTrue($template->definesCustomProperties());
        $this->assertFalse($object->definesCustomProperties());
    }

    public function testResolvingADescendantDoesNotContaminateAnAncestorsInheritedCache(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        $templateA = IcingaHost::create([
            'object_name' => '___TEST___tpl-a',
            'object_type' => 'template',
            'vars'        => [
                '___TEST___tags_dyn' => (object) ['from_a' => (object) ['value' => 'a']],
            ],
        ], $db);
        $templateA->store();

        $property = DirectorProperty::create([
            'uuid'       => Uuid::uuid4()->getBytes(),
            'value_type' => 'dynamic-dictionary',
            'key_name'   => '___TEST___tags_dyn',
            'label'      => 'Tags',
        ], $db);
        $property->store();

        $dba = $db->getDbAdapter();
        $db->insert('icinga_host_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($property->get('uuid'), $dba),
            'host_uuid'     => DbUtil::quoteBinaryCompat($templateA->get('uuid'), $dba),
        ]);

        $templateB = IcingaHost::create([
            'object_name' => '___TEST___tpl-b',
            'object_type' => 'template',
            'vars'        => [
                '___TEST___tags_dyn' => (object) ['from_b' => (object) ['value' => 'b']],
            ],
        ], $db);
        $templateB->imports = '___TEST___tpl-a';
        $templateB->store();

        $child = IcingaHost::create([
            'object_name' => '___TEST___tpl-c',
            'object_type' => 'object',
            'address'     => '10.0.1.1',
        ], $db);
        $child->imports = '___TEST___tpl-b';
        $child->store();

        $child = IcingaHost::load('___TEST___tpl-c', $db);

        // Grab the same B instance the child's resolve() will reuse, and prime its
        // own inherited cache before touching the child at all.
        $sharedB = IcingaTemplateRepository::instanceByObject($child)
            ->getTemplatesIndexedByNameFor($child, true)['___TEST___tpl-b'];

        $primedInherited = $sharedB->getInheritedVars();
        $this->assertFalse(
            property_exists($primedInherited->___TEST___tags_dyn, 'from_b'),
            'sanity check, B must not inherit its own direct entry'
        );

        $child->getResolvedVars();

        $stillInherited = $sharedB->getInheritedVars();
        $this->assertFalse(
            property_exists($stillInherited->___TEST___tags_dyn, 'from_b'),
            'resolving a descendant must not leak the descendant chain into B\'s own inherited cache'
        );
    }

    protected function loadRendered($name)
    {
        return file_get_contents(__DIR__ . '/rendered/' . $name . '.out');
    }

    public function tearDown(): void
    {
        if ($this->hasDb()) {
            $db = $this->getDb();
            $dba = $db->getDbAdapter();
            $kill = array(
                $this->testHostName,
                '___TEST___parent',
                '___TEST___a',
                '___TEST___b',
                '___TEST___db-server-01',
                '___TEST___linux-server',
                '___TEST___disk-chain-child',
                '___TEST___disk-chain-parent',
                '___TEST___detach-child',
                '___TEST___detach-parent',
                '___TEST___db-server-02',
                '___TEST___disk-branch-x',
                '___TEST___disk-branch-y',
                '___TEST___disk-root-a',
                '___TEST___disk-root-b',
                '___TEST___db-server-03',
                '___TEST___disk-diamond-branch-a',
                '___TEST___disk-diamond-branch-b',
                '___TEST___disk-diamond-root',
                '___TEST___tpl-c',
                '___TEST___tpl-b',
                '___TEST___tpl-a',
            );
            foreach ($kill as $name) {
                if (IcingaHost::exists($name, $db)) {
                    IcingaHost::load($name, $db)->delete();
                }
            }

            $kill = ['___TEST___zone', '___TEST___zone2'];
            foreach ($kill as $name) {
                if (IcingaZone::exists($name, $db)) {
                    IcingaZone::load($name, $db)->delete();
                }
            }

            $this->deleteDatafields();

            $rows = $dba->fetchAll(
                $dba->select()
                    ->from('director_property', ['uuid'])
                    ->where('key_name = ?', '___TEST___disk_checks_dyn')
            );
            foreach ($rows as $row) {
                $dba->delete('director_property', $dba->quoteInto('parent_uuid = ?', $row->uuid));
            }
            $dba->delete('director_property', $dba->quoteInto('key_name = ?', '___TEST___disk_checks_dyn'));

            $propertyKeyNames = [
                '___TEST___disk_checks_origin',
                '___TEST___tags_dyn',
                '___TEST___disk_checks_chain',
                '___TEST___disk_checks_branch',
                '___TEST___disk_checks_diamond',
                '___TEST___detach_check',
            ];
            foreach ($propertyKeyNames as $keyName) {
                $dba->delete('director_property', $dba->quoteInto('key_name = ?', $keyName));
            }
        }

        IcingaTemplateRepository::clear();
        parent::tearDown();
    }

    protected function deleteDatafields()
    {
        $db = $this->getDb();
        $dbAdapter = $db->getDbAdapter();
        $kill = array($this->testDatafieldName);

        foreach ($kill as $name) {
            $query = $dbAdapter->select()
                ->from('director_datafield')
                ->where('varname = ?', $name);
            foreach (DirectorDatafield::loadAll($db, $query, 'id') as $datafield) {
                $datafield->delete();
            }
        }
    }
}
