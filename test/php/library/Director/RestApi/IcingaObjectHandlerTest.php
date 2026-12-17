<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\RestApi;

use Icinga\Exception\NotFoundError;
use Icinga\Module\Director\Data\Exporter;
use Icinga\Module\Director\Db;
use Icinga\Module\Director\Db\DbUtil;
use Icinga\Module\Director\Objects\DirectorProperty;
use Icinga\Module\Director\Objects\IcingaApiUser;
use Icinga\Module\Director\Objects\IcingaCommand;
use Icinga\Module\Director\Objects\IcingaHost;
use Icinga\Module\Director\Objects\IcingaHostGroup;
use Icinga\Module\Director\Objects\IcingaService;
use Icinga\Module\Director\Repository\IcingaTemplateRepository;
use Icinga\Module\Director\RestApi\CustomVarApplyRequest;
use Icinga\Module\Director\RestApi\CustomVariableValueApplier;
use Icinga\Module\Director\RestApi\IcingaObjectHandler;
use Icinga\Module\Director\RestApi\IcingaObjectWriteRequest;
use Icinga\Module\Director\Test\BaseTestCase;
use Icinga\Web\Request;
use Icinga\Web\Response;
use Icinga\Web\UrlParams;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

class IcingaObjectHandlerTest extends BaseTestCase
{
    private const PREFIX = '___TEST___';
    private const TEMPLATE_NAME = self::PREFIX . 'webserver-template';
    private const DB_CONNECTION_KEY = self::PREFIX . 'database_connection';
    private const REGION_KEY = self::PREFIX . 'region';
    private const CYCLE_HOST_CHILD = self::PREFIX . 'linux-server';
    private const CYCLE_HOST_PARENT = self::PREFIX . 'generic-host';
    private const CYCLE_COMMAND_CHILD = self::PREFIX . 'check_http';
    private const CYCLE_COMMAND_PARENT = self::PREFIX . 'plugin-check-command';
    private const SERVICE_HOST_A = self::PREFIX . 'web1.example.com';
    private const SERVICE_HOST_B = self::PREFIX . 'web2.example.com';
    private const SHARED_SERVICE_NAME = self::PREFIX . 'ssh';
    private const SSH_PORT_KEY = self::PREFIX . 'ssh_port';
    private const IMPORT_DROP_LEAF_HOST = self::PREFIX . 'db-server';
    private const API_USER_NAME = self::PREFIX . 'automation';
    private const HOSTGROUP_TEMPLATE_NAME = self::PREFIX . 'hostgroup-template';
    private const HOSTGROUP_LEAF_NAME = self::PREFIX . 'hostgroup-leaf';
    private const EXTERNAL_COMMAND_NAME = self::PREFIX . 'http';

    public function testObjectChangeAndCustomVarValidationFailureRollBackTogether(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        if (IcingaHost::exists(self::TEMPLATE_NAME, $db)) {
            IcingaHost::load(self::TEMPLATE_NAME, $db)->delete();
        }

        $host = IcingaHost::create([
            'object_name'  => self::TEMPLATE_NAME,
            'object_type'  => 'template',
            'display_name' => 'Webserver Template',
        ]);
        $host->store($db);

        $dictProperty = DirectorProperty::create([
            'uuid'       => Uuid::uuid4()->getBytes(),
            'key_name'   => self::DB_CONNECTION_KEY,
            'value_type' => 'fixed-dictionary',
            'label'      => 'Database connection',
        ], $db);
        $dictProperty->store();

        $dba = $db->getDbAdapter();
        $dba->insert('icinga_host_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($dictProperty->get('uuid'), $dba),
            'host_uuid'     => DbUtil::quoteBinaryCompat($host->get('uuid'), $dba),
        ]);

        $handler = new IcingaObjectHandler(new Request(), new Response(), $db);
        $method = new ReflectionMethod($handler, 'persistObjectAndApplyVars');

        $writeRequest = new IcingaObjectWriteRequest(
            $host,
            ['display_name' => 'Webserver Template (renamed)'],
            'host',
            'index',
            'PUT',
            false,
            // A fixed-dictionary custom variable given a plain (non-associative)
            // array is a type mismatch, mirroring CustomVariableValueApplierTest's
            // own testFailedValidationRollsBackFullReplace scenario.
            [self::DB_CONNECTION_KEY => ['not', 'a', 'dictionary']],
            false,
            new UrlParams()
        );

        $threw = false;
        try {
            $db->runFailSafeTransaction(function () use ($method, $handler, $writeRequest) {
                $method->invoke($handler, $writeRequest);
            });
        } catch (Throwable $e) {
            $threw = true;
            $this->assertInstanceOf(InvalidArgumentException::class, $e);
        }

        $this->assertTrue($threw, 'The mismatched custom variable type must raise an exception');

        $reloaded = IcingaHost::load(self::TEMPLATE_NAME, $db);
        $this->assertEquals(
            'Webserver Template',
            $reloaded->get('display_name'),
            'The object property change must not survive a custom-variable validation '
            . 'failure that happens in the same request'
        );
        $this->assertNull(
            $reloaded->vars()->get(self::DB_CONNECTION_KEY),
            'The rejected custom variable must not have been persisted either'
        );
    }

    public function testVarsOnlyPostReportsSuccessNotNotModified(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        if (IcingaHost::exists(self::TEMPLATE_NAME, $db)) {
            IcingaHost::load(self::TEMPLATE_NAME, $db)->delete();
        }

        $host = IcingaHost::create([
            'object_name'  => self::TEMPLATE_NAME,
            'object_type'  => 'template',
            'display_name' => 'Webserver Template',
        ]);
        $host->store($db);

        $regionProperty = DirectorProperty::create([
            'uuid'       => Uuid::uuid4()->getBytes(),
            'key_name'   => self::REGION_KEY,
            'value_type' => 'string',
            'label'      => 'Region',
        ], $db);
        $regionProperty->store();

        $dba = $db->getDbAdapter();
        $dba->insert('icinga_host_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($regionProperty->get('uuid'), $dba),
            'host_uuid'     => DbUtil::quoteBinaryCompat($host->get('uuid'), $dba),
        ]);

        $response = new Response();
        $handler = new IcingaObjectHandler(new Request(), $response, $db);
        $method = new ReflectionMethod($handler, 'persistObjectAndApplyVars');

        // Mirrors a base-object POST body of {"vars": {"region": "us-east"}} with
        // no other property changes, same as handleApiRequest() builds for a
        // vars-only POST.
        $writeRequest = new IcingaObjectWriteRequest(
            $host,
            [],
            'host',
            'index',
            'POST',
            true,
            [self::REGION_KEY => 'us-east'],
            false,
            new UrlParams()
        );

        $db->runFailSafeTransaction(function () use ($method, $handler, $writeRequest) {
            $method->invoke($handler, $writeRequest);
        });

        $this->assertEquals(
            200,
            $response->getHttpResponseCode(),
            'A vars-only POST that really mutates data must not report 304 Not Modified'
        );

        $reloaded = IcingaHost::load(self::TEMPLATE_NAME, $db);
        $this->assertEquals(
            'us-east',
            $reloaded->vars()->get(self::REGION_KEY)->getValue(),
            'The custom variable must actually have been persisted'
        );
    }

    public function testNoOpVarsPostKeepsNotModifiedStatus(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        if (IcingaHost::exists(self::TEMPLATE_NAME, $db)) {
            IcingaHost::load(self::TEMPLATE_NAME, $db)->delete();
        }

        $host = IcingaHost::create([
            'object_name'  => self::TEMPLATE_NAME,
            'object_type'  => 'template',
            'display_name' => 'Webserver Template',
        ]);
        $host->store($db);

        $response = new Response();
        $handler = new IcingaObjectHandler(new Request(), $response, $db);
        $method = new ReflectionMethod($handler, 'persistObjectAndApplyVars');

        // Null for a variable that was never set is a true no-op, nothing to
        // wipe or write. Unlike the real mutation above, this must keep 304.
        $writeRequest = new IcingaObjectWriteRequest(
            $host,
            [],
            'host',
            'index',
            'POST',
            true,
            [self::REGION_KEY => null],
            false,
            new UrlParams()
        );

        $db->runFailSafeTransaction(function () use ($method, $handler, $writeRequest) {
            $method->invoke($handler, $writeRequest);
        });

        $this->assertEquals(
            304,
            $response->getHttpResponseCode(),
            'A vars override that resolves to a true no-op must keep reporting 304 Not Modified'
        );
    }

    public function testResubmittingUnchangedInheritedPropertyValueKeepsNotModified(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createTemplateWithRegionProperty($db);
        $this->createLeafHostWithRegion($db, 'eu-west');

        $status = $this->postToHost($db, self::IMPORT_DROP_LEAF_HOST, [
            'object_name' => self::IMPORT_DROP_LEAF_HOST,
            'object_type' => 'object',
            'imports'     => [self::TEMPLATE_NAME],
        ], [self::REGION_KEY => 'eu-west']);

        $this->assertEquals(
            304,
            $status,
            'Sending the same value again for an attached custom property must keep reporting 304'
        );
    }

    public function testResubmittingUnchangedDirectPropertyValueKeepsNotModified(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createTemplateWithRegionProperty($db);
        $data = ['object_name' => self::TEMPLATE_NAME, 'object_type' => 'template'];

        $this->postToHost($db, self::TEMPLATE_NAME, $data, [self::REGION_KEY => 'eu-west']);
        $status = $this->postToHost($db, self::TEMPLATE_NAME, $data, [self::REGION_KEY => 'eu-west']);

        $this->assertEquals(304, $status);
    }

    public function testChangedPropertyValueStillReportsSuccess(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createTemplateWithRegionProperty($db);
        $this->createLeafHostWithRegion($db, 'eu-west');

        $status = $this->postToHost($db, self::IMPORT_DROP_LEAF_HOST, [
            'object_name' => self::IMPORT_DROP_LEAF_HOST,
            'object_type' => 'object',
            'imports'     => [self::TEMPLATE_NAME],
        ], [self::REGION_KEY => 'us-east']);

        $this->assertEquals(200, $status);
        $this->assertEquals(
            'us-east',
            IcingaHost::load(self::IMPORT_DROP_LEAF_HOST, $db)->vars()->get(self::REGION_KEY)->getValue()
        );
    }

    public function testResubmittingValueStoredBeforeAttachmentLinksItAndStaysNotModified(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $template = IcingaHost::create([
            'object_name' => self::TEMPLATE_NAME,
            'object_type' => 'template',
        ]);
        $template->store($db);

        // The value is saved as a plain variable while nothing is attached yet
        $this->createLeafHostWithRegion($db, 'eu-west');
        $this->assertNull(
            IcingaHost::load(self::IMPORT_DROP_LEAF_HOST, $db)->vars()->get(self::REGION_KEY)->getUuid()
        );

        $this->attachRegionProperty($db, $template);
        $status = $this->postToHost($db, self::IMPORT_DROP_LEAF_HOST, [
            'object_name' => self::IMPORT_DROP_LEAF_HOST,
            'object_type' => 'object',
            'imports'     => [self::TEMPLATE_NAME],
        ], [self::REGION_KEY => 'eu-west']);

        $this->assertEquals(
            304,
            $status,
            'Linking an unchanged value to its property is not a change, so it must report 304'
        );
        $this->assertNotNull(
            IcingaHost::load(self::IMPORT_DROP_LEAF_HOST, $db)->vars()->get(self::REGION_KEY)->getUuid(),
            'The unchanged value must still get linked to the property it now belongs to'
        );
    }

    public function testPutDroppingAnImportRemovesTheValueThatOnlyExistedBecauseOfIt(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        if (IcingaHost::exists(self::TEMPLATE_NAME, $db)) {
            IcingaHost::load(self::TEMPLATE_NAME, $db)->delete();
        }

        if (IcingaHost::exists(self::IMPORT_DROP_LEAF_HOST, $db)) {
            IcingaHost::load(self::IMPORT_DROP_LEAF_HOST, $db)->delete();
        }

        $template = IcingaHost::create([
            'object_name' => self::TEMPLATE_NAME,
            'object_type' => 'template',
        ]);
        $template->store($db);

        $regionProperty = DirectorProperty::create([
            'uuid'       => Uuid::uuid4()->getBytes(),
            'key_name'   => self::REGION_KEY,
            'value_type' => 'string',
            'label'      => 'Region',
        ], $db);
        $regionProperty->store();

        $dba = $db->getDbAdapter();
        $dba->insert('icinga_host_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($regionProperty->get('uuid'), $dba),
            'host_uuid'     => DbUtil::quoteBinaryCompat($template->get('uuid'), $dba),
        ]);

        $leaf = IcingaHost::create([
            'object_name' => self::IMPORT_DROP_LEAF_HOST,
            'object_type' => 'object',
        ]);
        $leaf->setImports([self::TEMPLATE_NAME]);
        $leaf->store($db);
        $leaf = IcingaHost::load(self::IMPORT_DROP_LEAF_HOST, $db);

        (new CustomVariableValueApplier($db))->apply(new CustomVarApplyRequest(
            $leaf,
            [self::REGION_KEY => 'eu-west'],
            'index',
            'POST',
            false
        ));

        $handler = new IcingaObjectHandler(new Request(), new Response(), $db);
        $method = new ReflectionMethod($handler, 'persistObjectAndApplyVars');

        // a PUT body with no "imports" key replaces the object without any
        // imports, same as dropping the last one in the UI
        $writeRequest = new IcingaObjectWriteRequest(
            $leaf,
            ['address' => '127.0.0.1'],
            'host',
            'index',
            'PUT',
            false,
            [],
            false,
            new UrlParams()
        );

        $db->runFailSafeTransaction(function () use ($method, $handler, $writeRequest) {
            $method->invoke($handler, $writeRequest);
        });

        $reloaded = IcingaHost::load(self::IMPORT_DROP_LEAF_HOST, $db);
        $this->assertNull(
            $reloaded->vars()->get(self::REGION_KEY),
            'a value only kept because of the dropped import must not survive a PUT that drops it'
        );
    }

    public function testPutOnAnApiUserWorksEvenThoughItHasNoImportsSupport(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        if (IcingaApiUser::exists(self::API_USER_NAME, $db)) {
            IcingaApiUser::load(self::API_USER_NAME, $db)->delete();
        }

        $user = IcingaApiUser::create([
            'object_name' => self::API_USER_NAME,
            'object_type' => 'object',
            'password'    => 'first-password',
        ]);
        $user->store($db);
        $user = IcingaApiUser::load(self::API_USER_NAME, $db);

        $handler = new IcingaObjectHandler(new Request(), new Response(), $db);
        $method = new ReflectionMethod($handler, 'persistObjectAndApplyVars');

        $writeRequest = new IcingaObjectWriteRequest(
            $user,
            ['password' => 'rotated'],
            'apiuser',
            'index',
            'PUT',
            false,
            [],
            false,
            new UrlParams()
        );

        $db->runFailSafeTransaction(function () use ($method, $handler, $writeRequest) {
            $method->invoke($handler, $writeRequest);
        });

        $reloaded = IcingaApiUser::load(self::API_USER_NAME, $db);
        $this->assertEquals('rotated', $reloaded->get('password'));
    }

    public function testPutDroppingAnImportOnAHostGroupDoesNotBlowUp(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();

        if (IcingaHostGroup::exists(self::HOSTGROUP_LEAF_NAME, $db)) {
            IcingaHostGroup::load(self::HOSTGROUP_LEAF_NAME, $db)->delete();
        }

        if (IcingaHostGroup::exists(self::HOSTGROUP_TEMPLATE_NAME, $db)) {
            IcingaHostGroup::load(self::HOSTGROUP_TEMPLATE_NAME, $db)->delete();
        }

        $template = IcingaHostGroup::create([
            'object_name' => self::HOSTGROUP_TEMPLATE_NAME,
            'object_type' => 'template',
        ]);
        $template->store($db);

        $leaf = IcingaHostGroup::create([
            'object_name' => self::HOSTGROUP_LEAF_NAME,
            'object_type' => 'object',
        ]);
        $leaf->setImports([self::HOSTGROUP_TEMPLATE_NAME]);
        $leaf->store($db);
        $leaf = IcingaHostGroup::load(self::HOSTGROUP_LEAF_NAME, $db);

        $handler = new IcingaObjectHandler(new Request(), new Response(), $db);
        $method = new ReflectionMethod($handler, 'persistObjectAndApplyVars');

        // hostgroups support imports but not custom vars, dropping an
        // import here used to crash looking up a property table that
        // doesn't exist for this type
        $writeRequest = new IcingaObjectWriteRequest(
            $leaf,
            [],
            'hostgroup',
            'index',
            'PUT',
            false,
            [],
            false,
            new UrlParams()
        );

        $db->runFailSafeTransaction(function () use ($method, $handler, $writeRequest) {
            $method->invoke($handler, $writeRequest);
        });

        $reloaded = IcingaHostGroup::load(self::HOSTGROUP_LEAF_NAME, $db);
        $this->assertEquals([], $reloaded->getImports());
    }

    public function testServiceVariablesWriteReloadsTheRightServiceWhenNamesCollideAcrossHosts(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->deleteServiceFixtures($db);

        $hostA = IcingaHost::create([
            'object_name' => self::SERVICE_HOST_A,
            'object_type' => 'object',
            'address'     => '127.0.0.1',
        ]);
        $hostA->store($db);

        $hostB = IcingaHost::create([
            'object_name' => self::SERVICE_HOST_B,
            'object_type' => 'object',
            'address'     => '127.0.0.2',
        ]);
        $hostB->store($db);

        $serviceA = IcingaService::create([
            'object_name' => self::SHARED_SERVICE_NAME,
            'object_type' => 'object',
            'host_id'     => $hostA->get('id'),
        ]);
        $serviceA->store($db);

        $serviceB = IcingaService::create([
            'object_name' => self::SHARED_SERVICE_NAME,
            'object_type' => 'object',
            'host_id'     => $hostB->get('id'),
        ]);
        $serviceB->store($db);

        // A plain object can only get a custom variable that has already been
        // declared and attached to it (or to one of its templates).
        $sshPortProperty = DirectorProperty::create([
            'uuid'       => Uuid::uuid4()->getBytes(),
            'key_name'   => self::SSH_PORT_KEY,
            'value_type' => 'string',
            'label'      => 'SSH Port',
        ], $db);
        $sshPortProperty->store();

        $dba = $db->getDbAdapter();
        $dba->insert('icinga_service_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($sshPortProperty->get('uuid'), $dba),
            'service_uuid'  => DbUtil::quoteBinaryCompat($serviceA->get('uuid'), $dba),
        ]);

        $handler = new IcingaObjectHandler(new Request(), new Response(), $db);
        $method = new ReflectionMethod($handler, 'persistObjectAndApplyVars');

        // Both services share an object_name, only host_id tells them apart.
        // A reload keyed on object_name alone (the old code) can't tell which
        // one to load, and a composite key given a scalar id throws outright.
        $writeRequest = new IcingaObjectWriteRequest(
            $serviceA,
            [],
            'service',
            'variables',
            'PUT',
            false,
            [self::SSH_PORT_KEY => '2222'],
            false,
            new UrlParams()
        );

        $result = null;
        $db->runFailSafeTransaction(function () use ($method, $handler, $writeRequest, &$result) {
            $result = $method->invoke($handler, $writeRequest);
        });

        $this->assertNotNull($result, 'a service variables write must reload the object, not throw');
        $this->assertEquals(
            Uuid::fromBytes($serviceA->get('uuid'))->toString(),
            $result->getUniqueId()->toString(),
            'the reloaded object must be the service the request actually targeted'
        );

        $reloadedA = IcingaService::loadWithUniqueId(Uuid::fromBytes($serviceA->get('uuid')), $db);
        $this->assertEquals('2222', $reloadedA->vars()->get(self::SSH_PORT_KEY)->getValue());

        $reloadedB = IcingaService::loadWithUniqueId(Uuid::fromBytes($serviceB->get('uuid')), $db);
        $this->assertNull(
            $reloadedB->vars()->get(self::SSH_PORT_KEY),
            'the other host, same-named service must not have picked up the write'
        );
    }

    public function testServiceOverrideDoesNotRespondBeforeItIsActuallyPersisted(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->deleteServiceFixtures($db);

        $host = IcingaHost::create([
            'object_name' => self::SERVICE_HOST_A,
            'object_type' => 'object',
            'address'     => '127.0.0.1',
        ]);
        $host->store($db);

        $service = IcingaService::create([
            'object_name'            => self::SHARED_SERVICE_NAME,
            'object_type'            => 'object',
            'host_id'                => $host->get('id'),
            'vars.use_var_overrides' => 'y',
        ]);
        $service->store($db);

        $handler = new IcingaObjectHandler(new Request(), new Response(), $db);
        $method = new ReflectionMethod($handler, 'persistObjectAndApplyVars');

        // No object could be resolved up front, host and name come from the
        // query string instead, same as a real POST with allowOverrides=1.
        $params = new UrlParams();
        $params->set('host', self::SERVICE_HOST_A);
        $params->set('name', self::SHARED_SERVICE_NAME);

        $writeRequest = new IcingaObjectWriteRequest(
            null,
            [],
            'service',
            'index',
            'POST',
            false,
            [self::SSH_PORT_KEY => '2222'],
            true,
            $params
        );

        $result = null;
        ob_start();
        $db->runFailSafeTransaction(function () use ($method, $handler, $writeRequest, &$result) {
            $result = $method->invoke($handler, $writeRequest);
        });
        $output = ob_get_clean();

        // this used to send the JSON response from inside the transaction,
        // so a commit failure right after could still leave the client
        // thinking the override was saved
        $this->assertSame('', $output, 'persisting a service override must not send a response itself');
        $this->assertInstanceOf(IcingaHost::class, $result, 'the caller needs the host back to build the response');

        $reloaded = IcingaHost::load(self::SERVICE_HOST_A, $db);
        $overrides = $reloaded->getOverriddenServiceVars(self::SHARED_SERVICE_NAME);
        $this->assertEquals(
            '2222',
            $overrides->{self::SSH_PORT_KEY},
            'the override must actually have been persisted'
        );
    }

    public function testRejectsVariablesOnAnObjectThatWasNeverCreated(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $handler = new IcingaObjectHandler(new Request(), new Response(), $db);
        $method = new ReflectionMethod($handler, 'persistObjectAndApplyVars');

        // No object_name in the body, so createByType() builds an object that
        // persistChanges() finds unmodified and never stores.
        $writeRequest = new IcingaObjectWriteRequest(
            null,
            [],
            'host',
            'index',
            'POST',
            true,
            [self::REGION_KEY => 'us-east'],
            false,
            new UrlParams()
        );

        $this->expectException(InvalidArgumentException::class);
        $method->invoke($handler, $writeRequest);
    }

    public static function cycleScenarioProvider(): array
    {
        return [
            'host POST'    => ['host', 'POST'],
            'host PUT'     => ['host', 'PUT'],
            'command POST' => ['command', 'POST'],
            'command PUT'  => ['command', 'PUT'],
        ];
    }

    #[DataProvider('cycleScenarioProvider')]
    public function testIndirectImportCycleIsRejectedBeforeBeingPersisted(string $type, string $method): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        // Template tree is cached per type for the whole run and never refreshes
        // itself, so clear it or an earlier test leaves us with stale ancestry.
        IcingaTemplateRepository::clear();

        // "linux-server" already imports "generic-host" (and "check_http" already
        // imports "plugin-check-command"), like most real Director setups. Making
        // the base template import the child back would close a two-node loop.
        [$child, $parent] = $type === 'host'
            ? [self::CYCLE_HOST_CHILD, self::CYCLE_HOST_PARENT]
            : [self::CYCLE_COMMAND_CHILD, self::CYCLE_COMMAND_PARENT];

        $this->deleteIfExists($type, $child, $db);
        $this->deleteIfExists($type, $parent, $db);

        $class = $type === 'host' ? IcingaHost::class : IcingaCommand::class;

        try {
            $parentTemplate = $class::create([
                'object_name' => $parent,
                'object_type' => 'template',
            ], $db);
            $parentTemplate->store($db);

            $childTemplate = $class::create([
                'object_name' => $child,
                'object_type' => 'template',
                'imports'     => [$parent],
            ], $db);
            $childTemplate->store($db);

            $handler = new IcingaObjectHandler(new Request(), new Response(), $db);
            $reflectionMethod = new ReflectionMethod($handler, 'persistObjectAndApplyVars');

            $data = $method === 'PUT'
                ? ['object_type' => 'template', 'imports' => [$child]]
                : ['imports' => [$child]];

            $writeRequest = new IcingaObjectWriteRequest(
                $parentTemplate,
                $data,
                $type,
                'index',
                $method,
                false,
                [],
                false,
                new UrlParams()
            );

            $threw = false;
            try {
                $db->runFailSafeTransaction(function () use ($reflectionMethod, $handler, $writeRequest) {
                    $reflectionMethod->invoke($handler, $writeRequest);
                });
            } catch (Throwable $e) {
                $threw = true;
                $this->assertInstanceOf(RuntimeException::class, $e);
            }

            $this->assertTrue($threw, 'Closing an indirect two-node import cycle must raise an exception');

            $reloaded = $class::load($parent, $db);
            $this->assertSame(
                [],
                $reloaded->getImports(),
                'The rejected import cycle must not have been persisted'
            );
        } finally {
            $this->deleteIfExists($type, $child, $db);
            $this->deleteIfExists($type, $parent, $db);
        }
    }

    /**
     * Create the template and attach the region property to it
     */
    protected function createTemplateWithRegionProperty($db): void
    {
        if (IcingaHost::exists(self::TEMPLATE_NAME, $db)) {
            IcingaHost::load(self::TEMPLATE_NAME, $db)->delete();
        }

        $template = IcingaHost::create([
            'object_name' => self::TEMPLATE_NAME,
            'object_type' => 'template',
        ]);
        $template->store($db);
        $this->attachRegionProperty($db, $template);
    }

    /**
     * Create the region property and attach it to the given template
     */
    protected function attachRegionProperty($db, IcingaHost $template): void
    {
        $regionProperty = DirectorProperty::create([
            'uuid'       => Uuid::uuid4()->getBytes(),
            'key_name'   => self::REGION_KEY,
            'value_type' => 'string',
            'label'      => 'Region',
        ], $db);
        $regionProperty->store();

        $dba = $db->getDbAdapter();
        $dba->insert('icinga_host_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($regionProperty->get('uuid'), $dba),
            'host_uuid'     => DbUtil::quoteBinaryCompat($template->get('uuid'), $dba),
        ]);
    }

    /**
     * Create a host importing the template and store the region value on it
     */
    protected function createLeafHostWithRegion($db, string $region): void
    {
        if (IcingaHost::exists(self::IMPORT_DROP_LEAF_HOST, $db)) {
            IcingaHost::load(self::IMPORT_DROP_LEAF_HOST, $db)->delete();
        }

        $leaf = IcingaHost::create([
            'object_name' => self::IMPORT_DROP_LEAF_HOST,
            'object_type' => 'object',
        ]);
        $leaf->setImports([self::TEMPLATE_NAME]);
        $leaf->store($db);

        (new CustomVariableValueApplier($db))->apply(new CustomVarApplyRequest(
            IcingaHost::load(self::IMPORT_DROP_LEAF_HOST, $db),
            [self::REGION_KEY => $region],
            'index',
            'POST',
            false
        ));
    }

    /**
     * Send a POST for the given host and return the HTTP status it ends up with
     */
    protected function postToHost($db, string $name, array $data, array $vars): int
    {
        $response = new Response();
        $handler = new IcingaObjectHandler(new Request(), $response, $db);
        $method = new ReflectionMethod($handler, 'persistObjectAndApplyVars');
        $writeRequest = new IcingaObjectWriteRequest(
            IcingaHost::load($name, $db),
            $data,
            'host',
            'index',
            'POST',
            true,
            $vars,
            false,
            new UrlParams()
        );

        $db->runFailSafeTransaction(function () use ($method, $handler, $writeRequest) {
            $method->invoke($handler, $writeRequest);
        });

        return $response->getHttpResponseCode();
    }

    private function deleteIfExists(string $type, string $name, $db): void
    {
        $class = $type === 'host' ? IcingaHost::class : IcingaCommand::class;
        if ($class::exists($name, $db)) {
            $class::load($name, $db)->delete();
        }
    }

    public function testValueOnTheVariablesEndpointOfAnExternalCommandIsUnprocessable(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $command = $this->createExternalCommandWithRegionProperty($db);

        // processApiRequest() answers an InvalidArgumentException with 422
        $this->expectException(InvalidArgumentException::class);
        $this->putExternalCommandVariables($db, $command, new Response(), [self::REGION_KEY => 'eu-west']);
    }

    public function testNullOnTheVariablesEndpointOfAnExternalCommandAttachesAndKeepsItsValues(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $command = $this->createExternalCommandWithRegionProperty($db);
        $response = new Response();

        $this->putExternalCommandVariables($db, $command, $response, [self::REGION_KEY => null]);

        $this->assertEquals(200, $response->getHttpResponseCode());
        $dba = $db->getDbAdapter();
        $this->assertEquals(1, $dba->fetchOne(
            $dba->select()
                ->from('icinga_command_property', ['COUNT(*)'])
                ->where('command_uuid = ?', DbUtil::quoteBinaryCompat($command->get('uuid'), $dba))
        ), 'The variable must be attached');
        $this->assertSame(
            '$check_address$',
            IcingaCommand::load(self::EXTERNAL_COMMAND_NAME, $db)->getVars()->http_address ?? null,
            'The values imported by kickstart must be kept'
        );
    }

    public function testPutAcceptsTheBodyOfAGet(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->deleteIfExists('command', self::CYCLE_COMMAND_CHILD, $db);
        $command = IcingaCommand::create([
            'object_name' => self::CYCLE_COMMAND_CHILD,
            'object_type' => 'object',
            'command'     => '/usr/lib/nagios/plugins/check_http',
        ]);
        $command->store($db);
        $property = DirectorProperty::create([
            'uuid'       => Uuid::uuid4()->getBytes(),
            'key_name'   => self::REGION_KEY,
            'value_type' => 'string',
            'label'      => 'Region',
        ], $db);
        $property->store();
        $dba = $db->getDbAdapter();
        $dba->insert('icinga_command_property', [
            'property_uuid' => DbUtil::quoteBinaryCompat($property->get('uuid'), $dba),
            'command_uuid'  => DbUtil::quoteBinaryCompat($command->get('uuid'), $dba),
            'required'      => 'n',
        ]);
        $command = IcingaCommand::load(self::CYCLE_COMMAND_CHILD, $db);

        $body = (array) json_decode(json_encode((new Exporter($db))->export($command)));
        $this->assertArrayHasKey('customVariables', $body);
        $this->assertArrayHasKey('fields', $body);
        $body['command'] = '/usr/lib/nagios/plugins/check_https';

        $response = new Response();
        $handler = new IcingaObjectHandler(new Request(), $response, $db);
        $method = new ReflectionMethod($handler, 'persistObjectAndApplyVars');
        $writeRequest = new IcingaObjectWriteRequest(
            $command,
            $body,
            'command',
            'index',
            'PUT',
            false,
            [],
            false,
            new UrlParams()
        );
        $db->runFailSafeTransaction(function () use ($method, $handler, $writeRequest): void {
            $method->invoke($handler, $writeRequest);
        });

        $this->assertEquals(200, $response->getHttpResponseCode());
        $this->assertSame(
            '/usr/lib/nagios/plugins/check_https',
            IcingaCommand::load(self::CYCLE_COMMAND_CHILD, $db)->get('command')
        );
        $this->assertEquals(1, $dba->fetchOne(
            $dba->select()
                ->from('icinga_command_property', ['COUNT(*)'])
                ->where('command_uuid = ?', DbUtil::quoteBinaryCompat($command->get('uuid'), $dba))
        ), 'The attachment must be kept');
    }

    public function testDeleteIsAllowedOnTheIndexAction(): void
    {
        IcingaObjectHandler::assertDeleteAllowed('index');
        $this->addToAssertionCount(1);
    }

    public function testDeleteIsRejectedOnTheVariablesAction(): void
    {
        $this->expectException(NotFoundError::class);
        IcingaObjectHandler::assertDeleteAllowed('variables');
    }

    public function testJsonObjectBodyIsAccepted(): void
    {
        IcingaObjectHandler::assertJsonBodyIsObject((object) ['environment' => 'production']);
        $this->addToAssertionCount(1);
    }

    public function testJsonArrayBodyIsRejected(): void
    {
        // InvalidArgumentException is what processApiRequest() maps to HTTP 422,
        // the same status every other malformed override in this handler returns.
        $this->expectException(InvalidArgumentException::class);
        IcingaObjectHandler::assertJsonBodyIsObject([1, 2, 3]);
    }

    protected function tearDown(): void
    {
        if ($this->hasDb()) {
            $db = $this->getDb();
            $dba = $db->getDbAdapter();

            if (IcingaHost::exists(self::IMPORT_DROP_LEAF_HOST, $db)) {
                IcingaHost::load(self::IMPORT_DROP_LEAF_HOST, $db)->delete();
            }

            if (IcingaApiUser::exists(self::API_USER_NAME, $db)) {
                IcingaApiUser::load(self::API_USER_NAME, $db)->delete();
            }

            if (IcingaHostGroup::exists(self::HOSTGROUP_LEAF_NAME, $db)) {
                IcingaHostGroup::load(self::HOSTGROUP_LEAF_NAME, $db)->delete();
            }

            if (IcingaHostGroup::exists(self::HOSTGROUP_TEMPLATE_NAME, $db)) {
                IcingaHostGroup::load(self::HOSTGROUP_TEMPLATE_NAME, $db)->delete();
            }

            if (IcingaHost::exists(self::TEMPLATE_NAME, $db)) {
                $host = IcingaHost::load(self::TEMPLATE_NAME, $db);
                $dba->delete(
                    'icinga_host_property',
                    $dba->quoteInto(
                        'host_uuid = ?',
                        DbUtil::quoteBinaryCompat(DbUtil::binaryResult($host->get('uuid')), $dba)
                    )
                );
                $host->delete();
            }

            $this->deleteIfExists('command', self::EXTERNAL_COMMAND_NAME, $db);
            $this->deleteIfExists('command', self::CYCLE_COMMAND_CHILD, $db);
            $dba->delete('director_property', $dba->quoteInto('key_name = ?', self::DB_CONNECTION_KEY));
            $dba->delete('director_property', $dba->quoteInto('key_name = ?', self::REGION_KEY));

            // Delete the hosts (and cascaded services/vars) before the property row,
            // a service var written during the test still points at its uuid until then.
            $this->deleteServiceFixtures($db);
            $dba->delete('director_property', $dba->quoteInto('key_name = ?', self::SSH_PORT_KEY));
        }

        parent::tearDown();
    }

    private function createExternalCommandWithRegionProperty(Db $db): IcingaCommand
    {
        $this->deleteIfExists('command', self::EXTERNAL_COMMAND_NAME, $db);
        $command = IcingaCommand::create([
            'object_name' => self::EXTERNAL_COMMAND_NAME,
            'object_type' => 'external_object',
        ]);
        $command->vars()->set('http_address', '$check_address$');
        $command->store($db);
        DirectorProperty::create([
            'uuid'       => Uuid::uuid4()->getBytes(),
            'key_name'   => self::REGION_KEY,
            'value_type' => 'string',
            'label'      => 'Region',
        ], $db)->store();

        return IcingaCommand::load(self::EXTERNAL_COMMAND_NAME, $db);
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function putExternalCommandVariables(
        Db $db,
        IcingaCommand $command,
        Response $response,
        array $vars
    ): void {
        $handler = new IcingaObjectHandler(new Request(), $response, $db);
        $method = new ReflectionMethod($handler, 'persistObjectAndApplyVars');
        $writeRequest = new IcingaObjectWriteRequest(
            $command,
            [],
            'command',
            'variables',
            'PUT',
            false,
            $vars,
            false,
            new UrlParams()
        );

        $db->runFailSafeTransaction(function () use ($method, $handler, $writeRequest): void {
            $method->invoke($handler, $writeRequest);
        });
    }

    private function deleteServiceFixtures($db): void
    {
        // deleting the host cascades to its services
        foreach ([self::SERVICE_HOST_A, self::SERVICE_HOST_B] as $hostName) {
            if (IcingaHost::exists($hostName, $db)) {
                IcingaHost::load($hostName, $db)->delete();
            }
        }
    }
}
