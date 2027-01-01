<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Import;

use Icinga\Authentication\Auth;
use Icinga\Exception\IcingaException;
use Icinga\Module\Director\Controllers\SyncruleController;
use Icinga\Module\Director\Data\Db\DbObject;
use Icinga\Module\Director\Data\Db\DbObjectStore;
use Icinga\Module\Director\Db\Branch\Branch;
use Icinga\Module\Director\Db\Branch\BranchStore;
use Icinga\Module\Director\Db\Cache\PrefetchCache;
use Icinga\Module\Director\Db\DbUtil;
use Icinga\Module\Director\Import\Sync;
use Icinga\Module\Director\Objects\IcingaCommand;
use Icinga\Module\Director\Objects\IcingaHost;
use Icinga\Module\Director\Test\SyncTest;
use Icinga\Module\Director\Web\Controller\ActionController;
use Icinga\User;
use Icinga\Web\Request;
use Icinga\Web\UrlParams;
use Icinga\Web\View;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionProperty;
use Tests\Icinga\Module\Director\Lib\CustomVariable\CommandVariableFixture;

class SyncCheckCommandKindTest extends SyncTest
{
    use CommandVariableFixture;

    /** @var string */
    protected $objectType = 'host';

    /** @var string */
    protected $keyColumn = 'host';

    protected ?Branch $branch = null;

    protected ?User $formerUser = null;

    protected bool $isAuthenticated = false;

    public function testSyncFailsForANotificationCommandAsCheckCommandAndStoresNothing(): void
    {
        $this->createKindCommand('mail', 'PluginNotification');
        $this->setUpProperty([
            'source_expression' => '${host}',
            'destination_field' => 'object_name',
            'priority'          => 2,
        ]);
        $this->setUpProperty([
            'source_expression' => '${command}',
            'destination_field' => 'check_command',
            'priority'          => 1,
        ]);

        $this->runImport([['host' => 'SYNCTEST_web01', 'command' => $this->fx('mail')]]);

        try {
            $this->sync->apply();
            $this->fail('sync must reject a notification command as check command');
        } catch (IcingaException $e) {
            $this->assertInstanceOf(InvalidArgumentException::class, $e->getPrevious());
            $this->assertStringContainsString(
                sprintf('Cannot use the notification command "%s"', $this->fx('mail')),
                $e->getMessage(),
            );
        }

        $this->assertFalse(IcingaHost::exists('SYNCTEST_web01', $this->getDb()));
    }

    public function testAWebSyncStoresNoHostBeforeItRejectsALaterOne(): void
    {
        $this->createKindCommand('check-disk', 'PluginCheck');
        $this->createKindCommand('mail', 'PluginNotification');
        $this->setUpHostProperties();
        $this->runImport([
            ['host' => 'SYNCTEST_web01', 'command' => $this->fx('check-disk'), 'note' => 'new'],
            ['host' => 'SYNCTEST_web02', 'command' => $this->fx('mail'), 'note' => 'new'],
        ]);

        try {
            (new Sync($this->rule, new DbObjectStore($this->getDb(), new Branch())))->apply();
            $this->fail('the sync must reject a notification command as check command');
        } catch (IcingaException $e) {
            $this->assertStringContainsString('SYNCTEST_web02: Cannot use the notification command', $e->getMessage());
        }

        $this->assertFalse(IcingaHost::exists('SYNCTEST_web01', $this->getDb()));
    }

    public function testASyncPreviewAcceptsObjectsWithoutACheckCommand(): void
    {
        $this->rule->set('object_type', 'hostgroup');
        $this->rule->store();
        $this->setUpProperty([
            'source_expression' => '${host}',
            'destination_field' => 'object_name',
            'priority'          => 1,
        ]);
        $this->runImport([['host' => 'SYNCTEST_linux']]);

        (new Sync($this->rule, $this->startPreview()))->apply();

        $this->assertSame(1, $this->countPreviewActivities());
    }

    public function testASyncPreviewFailsLikeTheRunForANotificationCommandAsCheckCommand(): void
    {
        $this->createKindCommand('check-disk', 'PluginCheck');
        $this->createKindCommand('mail', 'PluginNotification');
        $host = $this->createFixtureHost('web01', 'object', [], 'check-disk');
        $this->setUpHostProperties();
        $this->runImport([
            ['host' => $this->fx('web01'), 'command' => $this->fx('mail'), 'note' => 'changed'],
            ['host' => 'SYNCTEST_web02', 'command' => $this->fx('mail'), 'note' => 'new'],
        ]);

        $store = $this->startPreview();
        try {
            (new Sync($this->rule, $store))->apply();
            $this->fail('the sync preview must reject a notification command as check command');
        } catch (IcingaException $e) {
            $this->assertInstanceOf(InvalidArgumentException::class, $e->getPrevious());
            $this->assertStringContainsString(
                sprintf('Cannot use the notification command "%s"', $this->fx('mail')),
                $e->getMessage(),
            );
        }

        $this->assertSame(0, $this->countPreviewActivities());
        $stored = IcingaHost::load($this->fx('web01'), $this->getDb());
        $this->assertSame($this->fx('check-disk'), $stored->get('check_command'));
        $this->assertSame($host->get('notes'), $stored->get('notes'));
    }

    public function testASyncPreviewRejectsANewHostWithANotificationCommandAsCheckCommand(): void
    {
        $this->createKindCommand('mail', 'PluginNotification');
        $this->setUpHostProperties();
        $this->runImport([['host' => 'SYNCTEST_web02', 'command' => $this->fx('mail'), 'note' => 'new']]);

        $store = $this->startPreview();
        try {
            (new Sync($this->rule, $store))->apply();
            $this->fail('the sync preview must reject a notification command as check command');
        } catch (IcingaException $e) {
            $this->assertInstanceOf(InvalidArgumentException::class, $e->getPrevious());
        }

        $this->assertSame(0, $this->countPreviewActivities());
    }

    public function testASyncPreviewKeepsAStoredReferenceToACommandOfAnotherKindThatItDoesNotChange(): void
    {
        $this->createKindCommand('check-disk', 'PluginCheck');
        $this->createKindCommand('mail', 'PluginNotification');
        $host = $this->createFixtureHost('web01', 'object', [], 'check-disk');
        // Data stored before writes checked the kind of the command.
        $this->getDb()->getDbAdapter()->update(
            'icinga_host',
            ['check_command_id' => (int) IcingaCommand::load($this->fx('mail'), $this->getDb())->get('id')],
            ['id = ?' => (int) $host->get('id')],
        );
        $this->setUpHostProperties();
        $this->runImport([['host' => $this->fx('web01'), 'command' => $this->fx('mail'), 'note' => 'changed']]);

        $store = $this->startPreview();
        (new Sync($this->rule, $store))->apply();

        $staged = $store->load('icinga_host', $host->getUniqueId());
        $this->assertSame('changed', $staged->get('notes'));
        $this->assertSame(1, $this->countPreviewActivities());
    }

    public function testAFailedSyncPreviewIsDiscardedAndNotShownPartiallyOnTheNextVisit(): void
    {
        $this->createKindCommand('check-disk', 'PluginCheck');
        $this->createKindCommand('mail', 'PluginNotification');
        $this->createFixtureHost('web01', 'object', [], 'check-disk');
        $this->setUpHostProperties();
        $this->runImport([
            ['host' => $this->fx('web01'), 'command' => $this->fx('check-disk'), 'note' => 'changed'],
            ['host' => 'SYNCTEST_web02', 'command' => $this->fx('mail'), 'note' => 'new'],
        ]);

        foreach ([1, 2] as $visit) {
            $page = $this->visitPreview();

            $this->assertStringContainsString('Cannot use the notification command', $page, "visit $visit");
            $this->assertStringNotContainsString('This preview has been generated', $page, "visit $visit");
        }

        $this->assertSame(0, $this->countPreviewActivities());
    }

    public function testAPreviewWithoutTemporaryBranchRejectsANotificationCommandAsCheckCommand(): void
    {
        $this->createKindCommand('mail', 'PluginNotification');
        $this->setUpHostProperties();
        $this->setUpProperty([
            'source_expression' => '${choice}',
            'destination_field' => 'template_choice',
            'priority'          => 4,
        ]);
        $this->runImport([
            ['host' => 'SYNCTEST_web02', 'command' => $this->fx('mail'), 'note' => 'new', 'choice' => null],
        ]);

        $page = $this->visitPreview();

        $this->assertNull($this->branch);
        $this->assertStringContainsString('Cannot use the notification command', $page);
    }

    public function testAPreviewWithoutTemporaryBranchFindsACommandNamedInAnotherCaseLikeTheRun(): void
    {
        if ($this->getDb()->isPgsql()) {
            $this->markTestSkipped('PostgreSQL compares names case-sensitively');
        }

        $this->createKindCommand('mail', 'PluginNotification');
        $this->setUpHostProperties();
        $this->setUpProperty([
            'source_expression' => '${choice}',
            'destination_field' => 'template_choice',
            'priority'          => 4,
        ]);
        $name = strtoupper($this->fx('mail'));
        $this->runImport([['host' => 'SYNCTEST_web02', 'command' => $name, 'note' => 'new', 'choice' => null]]);

        $this->assertStringContainsString('Cannot use the notification command', $this->visitPreview());
    }

    public function testAnUpdateOnlySyncPreviewIgnoresTheCheckCommandOfAHostThatTheRunSkips(): void
    {
        $this->createKindCommand('check-disk', 'PluginCheck');
        $this->createKindCommand('mail', 'PluginNotification');
        $this->createFixtureHost('web01', 'object', [], 'check-disk');
        $this->setUpHostProperties();
        $this->rule->set('update_policy', 'update-only');
        $this->rule->store();
        $this->runImport([
            ['host' => $this->fx('web01'), 'command' => $this->fx('check-disk'), 'note' => 'changed'],
            ['host' => 'SYNCTEST_web02', 'command' => $this->fx('mail'), 'note' => 'new'],
        ]);

        (new Sync($this->rule, $this->startPreview()))->apply();

        $this->assertSame(1, $this->countPreviewActivities());
    }

    public function tearDown(): void
    {
        if ($this->hasDb()) {
            // A sync run leaves the objects it saw before storing in the prefetch cache.
            PrefetchCache::forget();
            DbObject::clearAllPrefetchCaches();
            if ($this->branch !== null) {
                (new BranchStore($this->getDb()))->delete($this->branch);
                $this->branch = null;
            }

            if ($this->isAuthenticated) {
                $this->isAuthenticated = false;
                $auth = Auth::getInstance();
                if ($this->formerUser === null) {
                    $auth->removeAuthorization();
                } else {
                    $auth->setUser($this->formerUser);
                }
            }
        }

        parent::tearDown();
        $this->removeFixtures();
    }

    protected function createKindCommand(string $name, string $type): void
    {
        $command = IcingaCommand::create([
            'object_name'     => $this->fx($name),
            'object_type'     => 'object',
            'methods_execute' => $type,
            'command'         => '/usr/lib/nagios/plugins/check_dummy',
        ], $this->getDb());
        $this->storeFixture($command, []);
    }

    /**
     * Sync the host name, the check command and the notes by the columns "host", "command" and "note"
     */
    protected function setUpHostProperties(): void
    {
        $this->setUpProperty([
            'source_expression' => '${host}',
            'destination_field' => 'object_name',
            'priority'          => 3,
        ]);
        $this->setUpProperty([
            'source_expression' => '${command}',
            'destination_field' => 'check_command',
            'priority'          => 2,
        ]);
        $this->setUpProperty([
            'source_expression' => '${note}',
            'destination_field' => 'notes',
            'priority'          => 1,
        ]);
    }

    /**
     * Start the temporary branch that the sync preview works in
     */
    protected function startPreview(): DbObjectStore
    {
        $this->branch = (new BranchStore($this->getDb()))
            ->createBranchByName(Branch::PREFIX_SYNC_PREVIEW . '/test', 'sync-test');
        $this->authenticate();

        return new DbObjectStore($this->getDb(), $this->branch);
    }

    /**
     * Open the preview page of the rule in the active configuration and return what the page shows
     */
    protected function visitPreview(): string
    {
        $this->authenticate();

        $controller = (new ReflectionClass(SyncruleController::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(ActionController::class, 'db'))->setValue($controller, $this->getDb());
        (new ReflectionProperty($controller, 'params'))->setValue(
            $controller,
            UrlParams::fromQueryString('id=' . $this->rule->get('id')),
        );
        $controller->setRequest(new Request());
        $controller->view = new View();
        $controller->previewAction();

        $branchStore = new BranchStore($this->getDb());
        $this->branch = $branchStore->fetchBranchByName(Branch::PREFIX_SYNC_PREVIEW . '/' . $this->rule->get('id'));

        return $controller->content()->render();
    }

    protected function authenticate(): void
    {
        if ($this->isAuthenticated) {
            return;
        }

        $auth = Auth::getInstance();
        $this->formerUser = $auth->getUser();
        $auth->setUser(new User('sync-test'));
        $this->isAuthenticated = true;
    }

    protected function countPreviewActivities(): int
    {
        $db = $this->getDb()->getDbAdapter();
        $query = $db->select()->from('director_branch_activity', 'COUNT(*)')->where(
            'branch_uuid = ?',
            DbUtil::quoteBinaryCompat($this->branch->getUuid()->getBytes(), $db),
        );

        return (int) $db->fetchOne($query);
    }
}
