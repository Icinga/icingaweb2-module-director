<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Objects;

use Icinga\Module\Director\Data\Db\DbObjectStore;
use Icinga\Module\Director\Data\Exporter;
use Icinga\Module\Director\Db\Branch\Branch;
use Icinga\Module\Director\DirectorObject\Automation\BasketSnapshot;
use Icinga\Module\Director\Forms\IcingaCloneObjectForm;
use Icinga\Module\Director\Forms\IcingaHostForm;
use Icinga\Module\Director\Objects\IcingaCommand;
use Icinga\Module\Director\Objects\IcingaHost;
use Icinga\Module\Director\Objects\IcingaObject;
use Icinga\Module\Director\Objects\IcingaService;
use Icinga\Module\Director\Objects\IcingaServiceSet;
use Icinga\Module\Director\Repository\IcingaTemplateRepository;
use Icinga\Module\Director\RestApi\IcingaObjectHandler;
use Icinga\Module\Director\RestApi\IcingaObjectWriteRequest;
use Icinga\Module\Director\Test\BaseTestCase;
use Icinga\Web\Request;
use Icinga\Web\Response;
use Icinga\Web\UrlParams;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Icinga\Module\Director\Lib\CustomVariable\CommandVariableFixture;
use Tests\Icinga\Module\Director\Lib\Web\SimulatesRequests;

class CheckCommandKindTest extends BaseTestCase
{
    use CommandVariableFixture;
    use SimulatesRequests;

    /** @var int[] Ids of the commands whose imports form a loop */
    protected array $loopCommandIds = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->skipForMissingDb();
    }

    /**
     * @return array<string, array{string, string}> Unprefixed command name, kind in the error
     */
    public static function otherKinds(): array
    {
        return [
            'command template'                   => ['plugin', 'command template'],
            'notification command'               => ['mail', 'notification command'],
            'event command'                      => ['restart', 'event command'],
            'notification command by its import' => ['mail-sms', 'notification command'],
            'external event command'             => ['ext-restart', 'event command'],
        ];
    }

    #[DataProvider('otherKinds')]
    public function testCreatingAHostWithACommandOfAnotherKindFails(string $command, string $kind): void
    {
        $this->createCommands();
        // What `director host create web01 --check_command <command>` does.
        $host = IcingaHost::create([
            'object_name'   => $this->fx('web01'),
            'object_type'   => 'object',
            'check_command' => $this->fx($command),
        ], $this->getDb());

        $this->assertStoreFails($host, $kind, $command);
        $this->assertFalse(IcingaHost::exists($this->fx('web01'), $this->getDb()));
    }

    #[DataProvider('otherKinds')]
    public function testChangingTheCheckCommandOfAServiceTemplateToACommandOfAnotherKindFails(
        string $command,
        string $kind,
    ): void {
        $this->createCommands();
        $this->createFixtureService('generic', 'template', [], 'check-disk');

        // What `director service set generic --check_command <command>` does.
        $service = $this->loadServiceTemplate('generic');
        $service->setProperties(['check_command' => $this->fx($command)]);

        $this->assertStoreFails($service, $kind, $command);
        $this->assertSame($this->fx('check-disk'), $this->loadServiceTemplate('generic')->get('check_command'));
    }

    /**
     * @return array<string, array{string}> Unprefixed command name
     */
    public static function checkCommands(): array
    {
        return [
            'without a command type'                    => ['check-disk'],
            'plugin check command'                      => ['check-ping'],
            'internal check command'                    => ['icinga'],
            'external check command'                    => ['ext-ping'],
            'check command by its import'               => ['ping-by-import'],
            'own check type over a notification import' => ['check-own-type'],
        ];
    }

    #[DataProvider('checkCommands')]
    public function testAHostAcceptsACheckCommand(string $command): void
    {
        $this->createCommands();
        $this->createFixtureHost('web01', 'object', [], $command);

        $this->assertSame(
            $this->fx($command),
            IcingaHost::load($this->fx('web01'), $this->getDb())->get('check_command'),
        );
    }

    public function testAHostThatAlreadyUsesACommandOfAnotherKindStillLoadsRendersAndStores(): void
    {
        $this->createCommands();
        $host = $this->createFixtureHost('web01', 'object', [], 'check-disk');
        // Data stored before writes checked the kind of the command.
        $this->getDb()->getDbAdapter()->update(
            'icinga_host',
            ['check_command_id' => (int) IcingaCommand::load($this->fx('mail'), $this->getDb())->get('id')],
            ['id = ?' => (int) $host->get('id')],
        );

        $host = IcingaHost::load($this->fx('web01'), $this->getDb());
        $host->set('notes', 'Changed');
        $host->store();

        $host = IcingaHost::load($this->fx('web01'), $this->getDb());
        $this->assertSame('Changed', $host->get('notes'));
        $this->assertStringContainsString(
            sprintf('check_command = "%s"', $this->fx('mail')),
            (string) $host,
        );

        $host->set('check_command', $this->fx('restart'));
        $this->assertStoreFails($host, 'event command', 'restart');
    }

    public function testARestWriteThatSetsACommandOfAnotherKindFailsAndStoresNothing(): void
    {
        $this->createCommands();
        $template = $this->createFixtureHost('linux', 'template', [], 'check-disk');
        $db = $this->getDb();
        $handler = new IcingaObjectHandler(new Request(), new Response(), $db);
        $request = new IcingaObjectWriteRequest(
            IcingaHost::loadWithAutoIncId((int) $template->get('id'), $db),
            ['check_command' => $this->fx('mail'), 'notes' => 'Changed'],
            'host',
            'index',
            'POST',
            false,
            [],
            false,
            new UrlParams(),
        );

        try {
            $db->runFailSafeTransaction(function () use ($handler, $request): void {
                (new ReflectionMethod($handler, 'persistObjectAndApplyVars'))->invoke($handler, $request);
            });
            $this->fail('the REST API must reject a notification command as check command');
        } catch (InvalidArgumentException $e) {
            // The REST API answers an InvalidArgumentException with HTTP 422.
            $this->assertStringContainsString('notification command', $e->getMessage());
        }

        $stored = IcingaHost::load($this->fx('linux'), $db);
        $this->assertSame($this->fx('check-disk'), $stored->get('check_command'));
        $this->assertNull($stored->get('notes'));
    }

    public function testTheHostFormRejectsACommandTemplateAsCheckCommand(): void
    {
        $this->createCommands();
        $this->createFixtureHost('linux', 'template', [], 'check-disk');

        $form = $this->submitHostForm('linux', ['check_command' => $this->fx('plugin'), 'notes' => 'Changed']);

        $this->assertStringContainsString(
            sprintf('Cannot use the command template "%s"', $this->fx('plugin')),
            implode(' ', $form->getErrorMessages()),
        );
        $stored = IcingaHost::load($this->fx('linux'), $this->getDb());
        $this->assertSame($this->fx('check-disk'), $stored->get('check_command'));
        $this->assertNull($stored->get('notes'));
    }

    public function testABasketRestoreThatSetsACommandOfAnotherKindFailsAndRestoresNothing(): void
    {
        $this->createCommands();
        $template = $this->createFixtureHost('linux', 'template', [], 'check-disk');
        $exported = (new Exporter($this->getDb()))->export(
            IcingaHost::loadWithAutoIncId((int) $template->get('id'), $this->getDb()),
        );
        $exported->check_command = $this->fx('restart');
        $exported->notes = 'Changed';

        try {
            BasketSnapshot::restoreJson(
                json_encode(['HostTemplate' => [$template->getObjectName() => $exported]]),
                $this->getDb(),
            );
            $this->fail('a restore must reject an event command as check command');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('event command', $e->getMessage());
        }

        $stored = IcingaHost::load($this->fx('linux'), $this->getDb());
        $this->assertSame($this->fx('check-disk'), $stored->get('check_command'));
        $this->assertNull($stored->get('notes'));
    }

    /**
     * @return array<string, array{string, string, bool}> The command type of a template before and after the restore,
     *   and whether a command that inherits it can be used as check command then
     */
    public static function restoredCommandTypes(): array
    {
        return [
            'to a check command'        => ['PluginNotification', 'PluginCheck', true],
            'to a notification command' => ['PluginCheck', 'PluginNotification', false],
        ];
    }

    #[DataProvider('restoredCommandTypes')]
    public function testABasketRestoreChecksAgainstTheCommandTypeItRestores(
        string $from,
        string $to,
        bool $isAccepted,
    ): void {
        $db = $this->getDb();
        $this->createKindCommand('type', $from, 'template');
        $this->createKindCommand('middle', null, 'template', ['type']);
        $this->createKindCommand('disk', null, 'object', ['middle']);
        $this->createFixtureHost('linux', 'template');

        $exporter = new Exporter($db);
        $templates = [];
        // The import of middle loads the template type before the restore changes it.
        foreach (['middle', 'type'] as $name) {
            $templates[$this->fx($name)] = $exporter->export(IcingaCommand::load($this->fx($name), $db));
        }

        $templates[$this->fx('type')]->methods_execute = $to;
        $host = $exporter->export(IcingaHost::load($this->fx('linux'), $db));
        $host->check_command = $this->fx('disk');
        IcingaTemplateRepository::clear();

        if (! $isAccepted) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Cannot use the notification command');
        }

        BasketSnapshot::restoreJson(json_encode([
            'CommandTemplate' => $templates,
            'HostTemplate'    => [$this->fx('linux') => $host],
        ]), $db);

        $this->assertSame($this->fx('disk'), IcingaHost::load($this->fx('linux'), $db)->get('check_command'));
    }

    public function testCloningAHostWithAServiceThatUsesANotificationCommandStoresNothing(): void
    {
        $this->createCommands();
        $host = $this->createFixtureHost('web01', 'object', [], 'check-disk');
        $this->createFixtureService('disk', 'object', [], 'check-disk', 'web01');
        $this->useNotificationCommand($this->createFixtureService('mail', 'object', [], 'check-disk', 'web01'));

        $form = $this->submitCloneForm($host, 'web02');

        $this->assertStringContainsString(
            'Cannot use the notification command',
            implode(' ', $form->getErrorMessages()),
        );
        $this->assertFalse(IcingaHost::exists($this->fx('web02'), $this->getDb()));
    }

    public function testCloningAServiceSetWithAServiceThatUsesANotificationCommandStoresNothing(): void
    {
        $this->createCommands();
        $db = $this->getDb();
        $set = $this->storeFixture(IcingaServiceSet::create([
            'object_name' => $this->fx('linux-checks'),
            'object_type' => 'template',
        ], $db), []);
        foreach (['disk', 'mail'] as $name) {
            $service = $this->storeFixture(IcingaService::create([
                'object_name'   => $this->fx($name),
                'object_type'   => 'object',
                'service_set'   => $this->fx('linux-checks'),
                'check_command' => $this->fx('check-disk'),
            ], $db), []);
        }

        $this->useNotificationCommand($service);

        $form = $this->submitCloneForm($set, 'more-checks');

        $this->assertStringContainsString(
            'Cannot use the notification command',
            implode(' ', $form->getErrorMessages()),
        );
        $this->assertFalse(IcingaServiceSet::exists($this->fx('more-checks'), $db));
    }

    public function testTheCheckCommandSuggestionsOfferOnlyCheckCommands(): void
    {
        $this->createCommands();

        $names = array_values(array_filter(
            IcingaCommand::fetchCheckCommandNames($this->getDb()),
            fn(string $name): bool => str_starts_with($name, $this->fx('')),
        ));

        $this->assertSame(
            array_map($this->fx(...), [
                'check-disk',
                'check-own-type',
                'check-ping',
                'ext-ping',
                'icinga',
                'ping-by-import',
            ]),
            $names,
        );
    }

    public function testTheCheckCommandSuggestionsResolveTheCommandTypeThroughTheImports(): void
    {
        $this->createKindCommand('plugin', 'PluginCheck', 'template');
        $this->createKindCommand('notify', 'PluginNotification', 'template');
        $this->createKindCommand('middle', null, 'template', ['notify']);
        $this->createKindCommand('via-middle', null, 'object', ['middle']);
        $this->createKindCommand('plugin-last', null, 'object', ['notify', 'plugin']);
        $this->createKindCommand('notify-last', null, 'object', ['plugin', 'notify']);
        $this->createKindCommand('typed-middle', 'PluginCheck', 'template', ['notify']);
        $this->createKindCommand('typed-via-middle', null, 'object', ['typed-middle']);
        $this->createKindCommand('no-type', null, 'template');
        $this->createKindCommand('none-via-import', null, 'object', ['no-type']);
        $one = $this->createKindCommand('loop-one', null);
        $this->createKindCommand('loop-two', null, 'object', ['loop-one']);
        $one->setImports([$this->fx('loop-two')]);
        $one->store();
        $this->loopCommandIds = [(int) $one->get('id')];

        $names = array_values(array_filter(
            IcingaCommand::fetchCheckCommandNames($this->getDb()),
            fn(string $name): bool => str_starts_with($name, $this->fx('')),
        ));

        $this->assertSame(
            array_map($this->fx(...), [
                'loop-one',
                'loop-two',
                'none-via-import',
                'plugin-last',
                'typed-via-middle',
            ]),
            $names,
        );
    }

    public function testTheCheckCommandSuggestionsRunTwoQueriesForCommandsThatTakeTheirTypeFromAnImport(): void
    {
        $this->createKindCommand('plugin', 'PluginCheck', 'template');
        for ($i = 0; $i < 20; $i++) {
            $this->createKindCommand('c' . $i, null, 'object', ['plugin']);
        }

        $profiler = $this->getDb()->getDbAdapter()->getProfiler();
        $profiler->setEnabled(true);
        $profiler->clear();
        try {
            IcingaCommand::fetchCheckCommandNames($this->getDb());
            $queries = $profiler->getTotalNumQueries();
        } finally {
            $profiler->setEnabled(false);
        }

        $this->assertSame(2, $queries);
    }

    public function tearDown(): void
    {
        if ($this->hasDb()) {
            // Commands that import each other cannot be deleted, so break the loop first.
            foreach ($this->loopCommandIds as $id) {
                $this->getDb()->getDbAdapter()->delete('icinga_command_inheritance', ['command_id = ?' => $id]);
            }

            $this->loopCommandIds = [];
            foreach (['web01', 'linux'] as $name) {
                if (IcingaHost::exists($this->fx($name), $this->getDb())) {
                    IcingaHost::load($this->fx($name), $this->getDb())->delete();
                }
            }
        }

        $this->removeFixtures();
        $this->restoreRequest();

        parent::tearDown();
    }

    protected function createCommands(): void
    {
        $this->createKindCommand('plugin', null, 'template');
        $this->createKindCommand('notify', 'PluginNotification', 'template');
        $this->createKindCommand('ping', 'PluginCheck', 'template');
        $this->createKindCommand('check-disk', null);
        $this->createKindCommand('check-ping', 'PluginCheck');
        $this->createKindCommand('icinga', 'IcingaCheck');
        $this->createKindCommand('ext-ping', 'PluginCheck', 'external_object');
        $this->createKindCommand('ping-by-import', null, 'object', ['ping']);
        $this->createKindCommand('check-own-type', 'PluginCheck', 'object', ['notify']);
        $this->createKindCommand('mail', 'PluginNotification');
        $this->createKindCommand('restart', 'PluginEvent');
        $this->createKindCommand('mail-sms', null, 'object', ['notify']);
        $this->createKindCommand('ext-restart', 'PluginEvent', 'external_object');
    }

    /**
     * Create a command with a command type
     *
     * @param string   $name        Unprefixed object name
     * @param ?string  $type        The value of methods_execute
     * @param string   $objectType
     * @param string[] $imports     Unprefixed names of imported commands
     *
     * @return IcingaCommand
     */
    protected function createKindCommand(
        string $name,
        ?string $type,
        string $objectType = 'object',
        array $imports = [],
    ): IcingaCommand {
        $command = IcingaCommand::create([
            'object_name'     => $this->fx($name),
            'object_type'     => $objectType,
            'methods_execute' => $type,
            'command'         => '/usr/lib/nagios/plugins/check_dummy',
        ], $this->getDb());
        $command->setImports(array_map($this->fx(...), $imports));

        return $this->storeFixture($command, []);
    }

    /**
     * @param IcingaObject $object
     * @param string       $kind    The kind the error names
     * @param string       $command Unprefixed command name
     *
     * @return void
     */
    protected function assertStoreFails(IcingaObject $object, string $kind, string $command): void
    {
        try {
            $object->store();
            $this->fail(sprintf('a %s must not be accepted as check command', $kind));
        } catch (InvalidArgumentException $e) {
            $this->assertSame(
                sprintf(
                    'Cannot use the %s "%s" as check command of %s "%s"',
                    $kind,
                    $this->fx($command),
                    $object->getShortTableName(),
                    $object->getObjectName(),
                ),
                $e->getMessage(),
            );
        }
    }

    /**
     * @param string                $name Unprefixed name
     * @param array<string, string> $post
     *
     * @return IcingaHostForm
     */
    protected function submitHostForm(string $name, array $post): IcingaHostForm
    {
        $db = $this->getDb();
        $this->simulatePost(array_merge(['object_type' => 'template', 'object_name' => $this->fx($name)], $post));

        $stored = IcingaHost::load($this->fx($name), $db);
        $form = new IcingaHostForm();
        $form->setApiRequest()->setDb($db);
        $form->setObject((new DbObjectStore($db, new Branch()))->load($stored->getTableName(), $stored->getUniqueId()));
        $form->handleRequest();

        return $form;
    }

    /**
     * @param IcingaObject $object The original
     * @param string $name Unprefixed name of the clone
     *
     * @return IcingaCloneObjectForm
     */
    protected function submitCloneForm(IcingaObject $object, string $name): IcingaCloneObjectForm
    {
        $this->simulatePost([
            'new_object_name'    => $this->fx($name),
            'clone_type'         => 'equal',
            'clone_services'     => 'y',
            'clone_service_sets' => 'n',
            'clone_fields'       => 'n',
        ]);

        $form = new IcingaCloneObjectForm();
        $form->setApiRequest();
        $form->setObject($object::loadWithAutoIncId((int) $object->get('id'), $this->getDb()));
        $form->handleRequest();

        return $form;
    }

    /**
     * Give the service a notification command as check command, like before writes checked the kind of the command
     *
     * @param IcingaService $service
     *
     * @return void
     */
    protected function useNotificationCommand(IcingaService $service): void
    {
        $this->getDb()->getDbAdapter()->update(
            'icinga_service',
            ['check_command_id' => (int) IcingaCommand::load($this->fx('mail'), $this->getDb())->get('id')],
            ['id = ?' => (int) $service->get('id')],
        );
    }

    /**
     * @param string $name Unprefixed name
     *
     * @return IcingaService
     */
    protected function loadServiceTemplate(string $name): IcingaService
    {
        return IcingaService::load(['object_name' => $this->fx($name)], $this->getDb());
    }
}
