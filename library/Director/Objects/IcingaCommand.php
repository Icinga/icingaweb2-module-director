<?php

// SPDX-FileCopyrightText: 2018 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Icinga\Module\Director\Objects;

use Icinga\Module\Director\Db;
use Icinga\Module\Director\DirectorObject\Automation\ExportInterface;
use Icinga\Module\Director\Exception\NestingError;
use Icinga\Module\Director\IcingaConfig\IcingaConfigHelper as c;
use Icinga\Module\Director\IcingaConfig\IcingaLegacyConfigHelper as c1;
use Icinga\Module\Director\Objects\Extension\Arguments;
use PDO;
use Zend_Db_Select as DbSelect;

class IcingaCommand extends IcingaObject implements ObjectWithArguments, ExportInterface
{
    use Arguments;

    /** @var array<string, string> Command types that do not render as CheckCommand, with the kind they render as */
    protected const NON_CHECK_COMMAND_TYPES = [
        'PluginNotification' => 'notification command',
        'PluginEvent'        => 'event command',
    ];

    protected $table = 'icinga_command';

    protected $type = 'CheckCommand';

    protected $uuidColumn = 'uuid';

    protected $defaultProperties = [
        'id'              => null,
        'uuid'            => null,
        'object_name'     => null,
        'object_type'     => null,
        'disabled'        => 'n',
        'methods_execute' => null,
        'command'         => null,
        'timeout'         => null,
        'zone_id'         => null,
        'is_string'       => null,
    ];

    protected $booleans = [
        'is_string' => 'is_string',
    ];

    protected $supportsCustomVars = true;

    protected $supportsFields = true;

    protected $supportsCustomVariables = true;

    protected $supportsImports = true;

    protected $supportedInLegacy = true;

    protected $intervalProperties = [
        'timeout' => 'timeout',
    ];

    protected $relations = [
        'zone' => 'IcingaZone',
    ];

    protected static $pluginDir;

    protected $hiddenExecuteTemplates = [
        'PluginCheck'        => 'plugin-check-command',
        'PluginNotification' => 'plugin-notification-command',
        'PluginEvent'        => 'plugin-event-command',

        // Special, internal:
        'IcingaCheck'      => 'icinga-check-command',
        'ClusterCheck'     => 'cluster-check-command',
        'ClusterZoneCheck' => 'cluster-zone-check-command',
        'IdoCheck'         => 'ido-check-command',
        'RandomCheck'      => 'random-check-command',
    ];

    /**
     * Render the 'medhods_execute' property as 'execute'
     *
     * Execute is a reserved word in SQL, column name was prefixed
     *
     * Avoid complaints for method names with underscore:
     * @codingStandardsIgnoreStart
     *
     * @return string
     */
    protected function renderMethods_execute()
    {
        // @codingStandardsIgnoreEnd
        return '';
    }

    protected function renderObjectHeader()
    {
        if ($execute = $this->get('methods_execute')) {
            $itlImport = sprintf(
                '    import "%s"' . "\n",
                $this->hiddenExecuteTemplates[$execute]
            );
        } else {
            $itlImport = '';
        }

        $execute = $this->getSingleResolvedProperty('methods_execute');
        if ($execute === 'PluginNotification') {
            return $this->renderObjectHeaderWithType('NotificationCommand') . $itlImport;
        } elseif ($execute === 'PluginEvent') {
            return $this->renderObjectHeaderWithType('EventCommand') . $itlImport;
        } else {
            return parent::renderObjectHeader() . $itlImport;
        }
    }

    /**
     * @param $type
     * @return string
     */
    protected function renderObjectHeaderWithType($type)
    {
        return sprintf(
            "%s %s %s {\n",
            $this->getObjectTypeName(),
            $type,
            c::renderString($this->getObjectName())
        );
    }

    public function mungeCommand($value)
    {
        if (is_array($value)) {
            $value = implode(' ', $value);
        } elseif (is_object($value)) {
            // {  type => Function } -> really??
            return null;
            // return $value;
        }

        if (isset($value, self::$pluginDir) && strpos($value, self::$pluginDir) === 0) {
            $value = substr($value, strlen(self::$pluginDir) + 1);
        }

        return $value;
    }

    public function getNextSkippableKeyName()
    {
        $key = $this->makeSkipKey();
        $cnt = 1;
        while (isset($this->arguments()->$key)) {
            $cnt++;
            $key = $this->makeSkipKey($cnt);
        }

        return $key;
    }

    protected function makeSkipKey($num = null)
    {
        if ($num === null) {
            return '(no key)';
        }

        return sprintf('(no key.%d)', $num);
    }

    protected function prefersGlobalZone()
    {
        return true;
    }

    /**
     * @return string
     * @throws \Zend_Db_Select_Exception
     */
    public function countDirectUses()
    {
        $db = $this->getDb();
        $id = (int) $this->get('id');

        $qh = $db->select()->from(
            array('h' => 'icinga_host'),
            array('cnt' => 'COUNT(*)')
        )->where('h.check_command_id = ?', $id)
         ->orWhere('h.event_command_id = ?', $id);
        $qs = $db->select()->from(
            array('s' => 'icinga_service'),
            array('cnt' => 'COUNT(*)')
        )->where('s.check_command_id = ?', $id)
            ->orWhere('s.event_command_id = ?', $id);
        $qn = $db->select()->from(
            array('n' => 'icinga_notification'),
            array('cnt' => 'COUNT(*)')
        )->where('n.command_id = ?', $id);
        $qc = $db->select()->from(
            ['c' => 'icinga_command_inheritance'],
            ['cnt' => 'COUNT(*)']
        )->where('c.parent_command_id = ?', $id);

        $query = $db->select()->union(
            [$qh, $qs, $qn, $qc],
            DbSelect::SQL_UNION_ALL
        );

        return $db->fetchOne($db->select()->from(
            ['all_cnts' => $query],
            ['cnt' => 'SUM(cnt)']
        ));
    }

    /**
     * Commands don't have to import a template, and external ones can't
     *
     * @return bool
     */
    public function definesCustomProperties(): bool
    {
        return $this->supportsCustomProperties();
    }

    /**
     * Get the kind of command that keeps hosts and services from using this one as check command
     *
     * A command is a check command unless it is a template or renders as NotificationCommand or EventCommand. The
     * command type is resolved through the command imports, like in the rendered config. A command without its own
     * command type whose imports form a loop has no resolved type and counts as a check command. Rendering it reports
     * the loop.
     *
     * @return ?string "command template", "notification command" or "event command", null for a check command
     */
    public function getNonCheckCommandKind(): ?string
    {
        if ($this->isTemplate()) {
            return 'command template';
        }

        try {
            $type = $this->getSingleResolvedProperty('methods_execute');
        } catch (NestingError) {
            return null;
        }

        return $type === null ? null : static::NON_CHECK_COMMAND_TYPES[$type] ?? null;
    }

    /**
     * Fetch the names of the commands that hosts and services can use as check command
     *
     * Runs one query for the commands, and one for their imports when a command takes its command type from an import.
     *
     * @param Db $db
     *
     * @return string[] Ordered by name
     */
    public static function fetchCheckCommandNames(Db $db): array
    {
        $dba = $db->getDbAdapter();
        $query = $dba->select()
            ->from('icinga_command', ['id', 'object_name', 'object_type', 'methods_execute'])
            ->order('object_name');

        $rows = $dba->fetchAll($query, [], PDO::FETCH_ASSOC);
        $types = [];
        foreach ($rows as $row) {
            $types[(int) $row['id']] = $row['methods_execute'];
        }

        $imports = null;
        $names = [];
        foreach ($rows as $row) {
            if ($row['object_type'] === 'template') {
                continue;
            }

            $type = $row['methods_execute'];
            if ($type === null) {
                // Without an own command type, the command imports decide. Templates are common, so many
                // commands may need this.
                $imports ??= static::fetchCommandImportIds($db);
                $type = static::resolveInheritedCommandType((int) $row['id'], $types, $imports);
            }

            if ($type === null || ! isset(static::NON_CHECK_COMMAND_TYPES[$type])) {
                $names[] = $row['object_name'];
            }
        }

        return $names;
    }

    /**
     * Fetch the IDs of the commands that each command imports
     *
     * @param Db $db
     *
     * @return array<int, list<int>> Import IDs by command ID, the import that wins first
     */
    protected static function fetchCommandImportIds(Db $db): array
    {
        $dba = $db->getDbAdapter();
        $imports = [];
        $query = $dba->select()
            ->from('icinga_command_inheritance', ['command_id', 'parent_command_id'])
            ->order('command_id')
            ->order('weight');
        foreach ($dba->fetchAll($query, [], PDO::FETCH_ASSOC) as $row) {
            $imports[(int) $row['command_id']][] = (int) $row['parent_command_id'];
        }

        // The last import wins, like in the rendered config.
        return array_map(array_reverse(...), $imports);
    }

    /**
     * Resolve the command type of a command that has none of its own
     *
     * Follows the imports like {@see IcingaObject::getSingleResolvedProperty()}. It visits the winning import first
     * and the imports of each import right after it. A command whose imports form a loop has no resolved type.
     *
     * @param int $id The command
     * @param array<int, ?string> $types The own command type of every command by ID
     * @param array<int, list<int>> $imports Import IDs by command ID, the import that wins first
     *
     * @return ?string The command type, null for none
     */
    protected static function resolveInheritedCommandType(int $id, array $types, array $imports): ?string
    {
        $ancestors = [];
        $path = [];
        $collect = static function (int $commandId) use (&$collect, &$ancestors, &$path, $imports): bool {
            if (isset($path[$commandId])) {
                return false;
            }

            if (isset($ancestors[$commandId])) {
                return true;
            }

            $ancestors[$commandId] = true;
            $path[$commandId] = true;
            foreach ($imports[$commandId] ?? [] as $importId) {
                if (! $collect($importId)) {
                    return false;
                }
            }

            unset($path[$commandId]);

            return true;
        };

        if (! $collect($id)) {
            return null;
        }

        foreach (array_keys($ancestors) as $ancestorId) {
            if (($types[$ancestorId] ?? null) !== null) {
                return $types[$ancestorId];
            }
        }

        return null;
    }

    /**
     * @return bool
     * @throws \Zend_Db_Select_Exception
     */
    public function isInUse()
    {
        return $this->countDirectUses() > 0;
    }

    public function getUniqueIdentifier()
    {
        return $this->getObjectName();
    }

    protected function renderCommand()
    {
        $command = $this->get('command');
        $prefix = '';
        if (preg_match('~^([A-Z][A-Za-z0-9_]+\s\+\s)(.+?)$~', $command, $m)) {
            $prefix = $m[1];
            $command = $m[2];
        } elseif (! $this->isAbsolutePath($command)) {
            $prefix = 'PluginDir + ';
            $command = '/' . $command;
        }

        $inherited = $this->getInheritedProperties();

        if (
            $this->get('is_string') === 'y' || ($this->get('is_string') === null
                && property_exists($inherited, 'is_string') && $inherited->is_string === 'y')
        ) {
            return c::renderKeyValue('command', $prefix . c::renderString($command));
        } else {
            $parts = preg_split('/\s+/', $command, -1, PREG_SPLIT_NO_EMPTY);
            array_unshift($parts, c::alreadyRendered($prefix . c::renderString(array_shift($parts))));

            return c::renderKeyValue('command', c::renderArray($parts));
        }
    }

    /**
     * @codingStandardsIgnoreStart
     */
    protected function renderIs_string()
    {
        // @codingStandardsIgnoreEnd
        return '';
    }

    protected function isAbsolutePath($path)
    {
         return $path[0] === '/'
            || $path[0] === '\\'
            || preg_match('/^[A-Za-z]:\\\/', substr($path, 0, 3))
            || preg_match('/^%[A-Z][A-Za-z0-9\(\)-]*%/', $path);
    }

    public static function setPluginDir($pluginDir)
    {
        self::$pluginDir = $pluginDir;
    }

    public function getLegacyObjectType()
    {
        // there is only one type of command in Icinga 1.x
        return 'command';
    }

    protected function renderLegacyCommand()
    {
        $command = $this->get('command');
        if (preg_match('~^(\$USER\d+\$/?)(.+)$~', $command)) {
            // should be fine, since the user decided to use a macro
        } elseif (! $this->isAbsolutePath($command)) {
            $command = '$USER1$/' . $command;
        }

        return c1::renderKeyValue(
            $this->getLegacyObjectType() . '_line',
            c1::renderString($command)
        );
    }
}
