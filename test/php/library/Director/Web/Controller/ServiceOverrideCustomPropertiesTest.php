<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Web\Controller;

use Icinga\Module\Director\Controllers\HostController;
use Icinga\Module\Director\Db\DbUtil;
use Icinga\Module\Director\Objects\DirectorProperty;
use Icinga\Module\Director\Objects\IcingaCommand;
use Icinga\Module\Director\Objects\IcingaHost;
use Icinga\Module\Director\Objects\IcingaObject;
use Icinga\Module\Director\Objects\IcingaService;
use Icinga\Module\Director\Test\BaseTestCase;
use Icinga\Module\Director\Web\Controller\ActionController;
use Ramsey\Uuid\Uuid;
use ReflectionClass;
use ReflectionProperty;

class ServiceOverrideCustomPropertiesTest extends BaseTestCase
{
    private const COMMAND_TEMPLATE = '___TEST___plugin-check-command';
    private const COMMAND = '___TEST___check_http';
    private const SERVICE_TEMPLATE = '___TEST___generic-service';
    private const APPLY_RULE = '___TEST___http';
    private const HOST = '___TEST___web01.example.com';

    private const TIMEOUT_VAR = '___TEST___check_timeout';
    private const URI_VAR = '___TEST___http_uri';
    private const SSL_VAR = '___TEST___http_ssl';
    private const NOTES_VAR = '___TEST___service_notes';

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

    public function testOverrideOffersThePropertiesOfTheCheckCommandAndItsTemplates(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $apply = $this->createApplyRuleWithProperties();
        $this->createHost((object) [self::URI_VAR => '/health']);

        $rows = $this->fetchRows($apply, true);

        $this->assertSame(
            [self::TIMEOUT_VAR, self::SSL_VAR, self::URI_VAR, self::NOTES_VAR],
            $this->sortedKeys($rows),
        );
        $this->assertSame('/health', $rows[self::URI_VAR]['value']);
        foreach ([self::TIMEOUT_VAR, self::URI_VAR] as $key) {
            $this->assertFalse($rows[$key]['required'], "$key must not be required on an override");
            $this->assertFalse($rows[$key]['allow_removal'], "$key must not be removable on an override");
        }
    }

    public function testServiceAttachmentWinsOverACommandAttachmentOfTheSameProperty(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $apply = $this->createApplyRuleWithProperties();
        $this->createHost((object) []);

        $rows = $this->fetchRows($apply, true);

        $this->assertTrue(
            $rows[self::SSL_VAR]['required'],
            'the attachment of the service template must decide, not the one of the command',
        );
    }

    public function testCustomVariablesTabOfTheServiceOmitsCommandProperties(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $apply = $this->createApplyRuleWithProperties();
        $this->createHost((object) []);

        $rows = $this->fetchRows($apply, false);

        $this->assertSame([self::SSL_VAR, self::NOTES_VAR], $this->sortedKeys($rows));
    }

    private function createApplyRuleWithProperties(): IcingaService
    {
        $db = $this->getDb();

        $commandTemplate = IcingaCommand::create([
            'object_name' => self::COMMAND_TEMPLATE,
            'object_type' => 'template',
        ], $db);
        $commandTemplate->store();

        $command = IcingaCommand::create([
            'object_name' => self::COMMAND,
            'object_type' => 'object',
            'imports'     => [self::COMMAND_TEMPLATE],
            'command'     => '/usr/lib/nagios/plugins/check_http',
        ], $db);
        $command->store();

        $serviceTemplate = IcingaService::create([
            'object_name'   => self::SERVICE_TEMPLATE,
            'object_type'   => 'template',
            'check_command' => self::COMMAND,
        ], $db);
        $serviceTemplate->store();

        $apply = IcingaService::create([
            'object_name'   => self::APPLY_RULE,
            'object_type'   => 'apply',
            'imports'       => [self::SERVICE_TEMPLATE],
            'assign_filter' => 'host.name="' . self::HOST . '"',
        ], $db);
        $apply->store();

        $this->attachProperty(self::TIMEOUT_VAR, 'number', $commandTemplate);
        $this->attachProperty(self::URI_VAR, 'string', $command);
        $this->attachProperty(self::SSL_VAR, 'bool', $command);
        $this->attachProperty(self::SSL_VAR, 'bool', $serviceTemplate, required: true);
        $this->attachProperty(self::NOTES_VAR, 'string', $serviceTemplate);

        return $apply;
    }

    private function attachProperty(string $key, string $valueType, IcingaObject $object, bool $required = false): void
    {
        $db = $this->getDb();
        $dba = $db->getDbAdapter();
        $type = $object->getShortTableName();

        $uuid = $dba->fetchOne(
            $dba->select()->from('director_property', ['uuid'])->where('key_name = ?', $key),
        );
        if ($uuid) {
            $uuid = DbUtil::binaryResult($uuid);
        } else {
            $uuid = Uuid::uuid4()->getBytes();
            DirectorProperty::create([
                'uuid'       => $uuid,
                'key_name'   => $key,
                'value_type' => $valueType,
                'label'      => $key,
            ], $db)->store();
        }

        $dba->insert("icinga_{$type}_property", [
            "{$type}_uuid"  => DbUtil::quoteBinaryCompat($object->get('uuid'), $dba),
            'property_uuid' => DbUtil::quoteBinaryCompat($uuid, $dba),
            'required'      => $required ? 'y' : 'n',
        ]);
    }

    private function createHost(object $overrides): void
    {
        $host = IcingaHost::create(['object_name' => self::HOST, 'object_type' => 'object'], $this->getDb());
        $host->overrideServiceVars(self::APPLY_RULE, $overrides);
        $host->store();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function fetchRows(IcingaService $apply, bool $isOverrideVars): array
    {
        $db = $this->getDb();
        $controller = (new ReflectionClass(HostController::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(ActionController::class, 'db'))->setValue($controller, $db);
        $host = IcingaHost::load(self::HOST, $db);
        (function () use ($host): void {
            $this->object = $host;
        })->call($controller);

        return self::callMethod($controller, 'getObjectCustomProperties', [
            IcingaService::loadWithAutoIncId((int) $apply->get('id'), $db),
            $isOverrideVars,
        ]);
    }

    /**
     * @param array<string, array<string, mixed>> $rows
     *
     * @return string[]
     */
    private function sortedKeys(array $rows): array
    {
        $keys = array_keys($rows);
        sort($keys);

        return $keys;
    }

    private function cleanup(): void
    {
        $db = $this->getDb();
        $dba = $db->getDbAdapter();

        if (IcingaHost::exists(self::HOST, $db)) {
            IcingaHost::load(self::HOST, $db)->delete();
        }

        foreach ([self::APPLY_RULE, self::SERVICE_TEMPLATE] as $name) {
            $id = $dba->fetchOne($dba->select()->from('icinga_service', ['id'])->where('object_name = ?', $name));
            if ($id) {
                IcingaService::loadWithAutoIncId((int) $id, $db)->delete();
            }
        }

        foreach ([self::COMMAND, self::COMMAND_TEMPLATE] as $name) {
            if (IcingaCommand::exists($name, $db)) {
                IcingaCommand::load($name, $db)->delete();
            }
        }

        $dba->delete('director_property', $dba->quoteInto(
            'key_name IN (?)',
            [self::TIMEOUT_VAR, self::URI_VAR, self::SSL_VAR, self::NOTES_VAR],
        ));
    }
}
