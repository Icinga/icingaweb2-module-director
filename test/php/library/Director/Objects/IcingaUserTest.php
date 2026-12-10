<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Objects;

use Icinga\Module\Director\Objects\IcingaUser;
use Icinga\Module\Director\Test\BaseTestCase;

class IcingaUserTest extends BaseTestCase
{
    public function testHasStatesAndTypesAsRelatedSets(): void
    {
        $this->assertEqualsCanonicalizing(['states', 'types'], IcingaUser::create()->listRelatedSets());
    }
}
