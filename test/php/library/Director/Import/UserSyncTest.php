<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Import;

use Icinga\Module\Director\Import\Sync;
use Icinga\Module\Director\Objects\IcingaUser;
use Icinga\Module\Director\Test\SyncTest;

class UserSyncTest extends SyncTest
{
    protected $objectType = 'user';

    protected $keyColumn = 'user';

    private function setUpUserProperties(): void
    {
        $this->setUpProperty([
            'source_expression' => '${user}',
            'destination_field' => 'object_name',
            'priority'          => 10,
        ]);
        $this->setUpProperty([
            'source_expression' => '${states}',
            'destination_field' => 'states',
            'priority'          => 11,
        ]);
        $this->setUpProperty([
            'source_expression' => '${types}',
            'destination_field' => 'types',
            'priority'          => 12,
        ]);
    }

    /**
     * Import runs are ordered by start time in whole seconds, so push the
     * existing ones back to make the next run the latest one
     */
    private function ageImportRuns(): void
    {
        $this->getDb()->getDbAdapter()->update(
            'import_run',
            ['start_time' => date('Y-m-d H:i:s', time() - 60)],
            'source_id = ' . (int) $this->source->get('id')
        );
    }

    public function testStatesAndTypesAreStoredForNewUsers(): void
    {
        $this->runImport([[
            'user'   => 'SYNCTEST_oncall-berlin',
            'states' => ['Up', 'Down'],
            'types'  => ['Problem', 'Recovery'],
        ]]);
        $this->setUpUserProperties();

        $this->assertTrue($this->sync->hasModifications());
        $this->assertGreaterThan(0, $this->sync->apply());

        $user = IcingaUser::load('SYNCTEST_oncall-berlin', $this->getDb());
        $this->assertEqualsCanonicalizing(['Up', 'Down'], $user->get('states'));
        $this->assertEqualsCanonicalizing(['Problem', 'Recovery'], $user->get('types'));
    }

    public function testStatesAndTypesChangeOnExistingUsers(): void
    {
        $this->runImport([[
            'user'   => 'SYNCTEST_oncall-munich',
            'states' => ['Up'],
            'types'  => ['Problem'],
        ]]);
        $this->setUpUserProperties();
        $this->sync->apply();
        $this->ageImportRuns();

        $this->runImport([[
            'user'   => 'SYNCTEST_oncall-munich',
            'states' => ['Down', 'Up'],
            'types'  => ['Recovery'],
        ]]);
        $sync = new Sync($this->rule);
        $this->assertTrue($sync->hasModifications());
        $sync->apply();

        $user = IcingaUser::load('SYNCTEST_oncall-munich', $this->getDb());
        $this->assertEqualsCanonicalizing(['Up', 'Down'], $user->get('states'));
        $this->assertEqualsCanonicalizing(['Recovery'], $user->get('types'));
    }

    public function testSecondRunWithUnsortedValuesHasNoModifications(): void
    {
        $this->runImport([[
            'user'   => 'SYNCTEST_oncall-hamburg',
            'states' => ['Warning', 'Critical', 'OK'],
            'types'  => ['Recovery', 'Problem'],
        ]]);
        $this->setUpUserProperties();
        $this->sync->apply();

        $this->assertFalse(
            (new Sync($this->rule))->hasModifications(),
            'An unchanged import must not report modifications on the next run'
        );
    }
}
