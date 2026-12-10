<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Import;

use Icinga\Module\Director\Import\Sync;
use Icinga\Module\Director\Objects\IcingaNotification;
use Icinga\Module\Director\Test\SyncTest;

class NotificationSyncTest extends SyncTest
{
    protected $objectType = 'notification';

    protected $keyColumn = 'notification';

    private function setUpNotificationProperties(): void
    {
        $this->setUpProperty([
            'source_expression' => '${notification}',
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

    public function testStatesAndTypesAreStoredForNewNotifications(): void
    {
        $this->runImport([[
            'notification' => 'SYNCTEST_notify-oncall-hosts',
            'states'       => ['Up', 'Down'],
            'types'        => ['Problem', 'Recovery'],
        ]]);
        $this->setUpNotificationProperties();

        $this->assertTrue($this->sync->hasModifications());
        $this->assertGreaterThan(0, $this->sync->apply());

        $notification = IcingaNotification::load('SYNCTEST_notify-oncall-hosts', $this->getDb());
        $this->assertEqualsCanonicalizing(['Up', 'Down'], $notification->get('states'));
        $this->assertEqualsCanonicalizing(['Problem', 'Recovery'], $notification->get('types'));
    }

    public function testEmptyListsHaveNoModificationsOnTheNextRun(): void
    {
        $this->runImport([[
            'notification' => 'SYNCTEST_notify-oncall-nobody',
            'states'       => [],
            'types'        => [],
        ]]);
        $this->setUpNotificationProperties();
        $this->sync->apply();

        $this->assertFalse((new Sync($this->rule))->hasModifications());
    }

    public function testSecondRunWithUnsortedValuesHasNoModifications(): void
    {
        $this->runImport([[
            'notification' => 'SYNCTEST_notify-oncall-services',
            'states'       => ['Warning', 'Critical', 'OK'],
            'types'        => ['Recovery', 'Problem'],
        ]]);
        $this->setUpNotificationProperties();
        $this->sync->apply();

        $this->assertFalse((new Sync($this->rule))->hasModifications());
    }
}
