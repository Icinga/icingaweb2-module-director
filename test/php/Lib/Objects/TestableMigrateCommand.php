<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Lib\Objects;

use Icinga\Cli\Params;
use Icinga\Cli\Screen;
use Icinga\Module\Director\Clicommands\MigrateCommand;
use Icinga\Module\Director\Db;

/**
 * Test adapter that bypasses CLI bootstrap for MigrateCommand.
 *
 * Injects DB and params directly into the protected properties that
 * the CLI base constructor normally sets from the running application.
 */
class TestableMigrateCommand extends MigrateCommand
{
    /** @var ?callable Runs inside the cleanup transaction, right before the rows get locked */
    public $beforeLock;

    /** @var ?callable Runs inside the cleanup transaction, right after the rows got locked */
    public $afterLock;

    public function __construct(Db $db, array $argv = [])
    {
        $this->db = $db;
        $this->params = new Params(array_merge(['program'], $argv));
        $this->isVerbose = in_array('--verbose', $argv);
        $this->isDebugging = false;
        $this->screen = Screen::instance(STDOUT);
    }

    public function runDatafields(): string
    {
        ob_start();
        $this->datafieldsAction();

        return (string) ob_get_clean();
    }

    public function runCleanupDatafields(): string
    {
        ob_start();

        // Close the buffer even when the action throws, so a failing run does not leak it
        try {
            $this->cleanupDatafieldsAction();

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    protected function lockCleanupRows(array $datafieldIds, array $propertyUuids): void
    {
        if ($this->beforeLock !== null) {
            ($this->beforeLock)();
        }

        parent::lockCleanupRows($datafieldIds, $propertyUuids);

        if ($this->afterLock !== null) {
            ($this->afterLock)();
        }
    }
}
