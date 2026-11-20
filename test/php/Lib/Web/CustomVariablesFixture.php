<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Lib\Web;

use Icinga\Module\Director\Db;
use Icinga\Module\Director\Db\DbUtil;
use Icinga\Module\Director\Objects\DirectorProperty;
use Icinga\Module\Director\Objects\IcingaHost;
use Icinga\Module\Director\Repository\IcingaTemplateRepository;
use Ramsey\Uuid\Uuid;

/**
 * Create hosts, host templates and custom properties for a test of the Custom Variables tab and remove them afterwards
 *
 * Every name gets the prefix "___TEST___cvtab-". Call {@see removeFixtures()} in tearDown().
 */
trait CustomVariablesFixture
{
    /** @var IcingaHost[] Created hosts and host templates, in creation order */
    protected array $fixtureHosts = [];

    /**
     * Get the database of the test
     *
     * @return Db
     */
    abstract protected static function getDb();

    /**
     * Prefix a fixture name
     *
     * @param string $name
     *
     * @return string
     */
    protected function fx(string $name): string
    {
        return '___TEST___cvtab-' . $name;
    }

    /**
     * Create a root custom property
     *
     * @param string $name Unprefixed key name
     * @param string $type
     *
     * @return DirectorProperty
     */
    protected function createFixtureProperty(string $name, string $type = 'string'): DirectorProperty
    {
        $db = $this->getDb();
        $db->getDbAdapter()->delete('director_property', ['key_name = ?' => $this->fx($name)]);
        $property = DirectorProperty::create([
            'uuid'       => Uuid::uuid4()->getBytes(),
            'key_name'   => $this->fx($name),
            'value_type' => $type,
            'label'      => $name,
        ], $db);
        $property->store();

        return $property;
    }

    /**
     * Create a host or host template and attach properties to it
     *
     * @param string $name Unprefixed object name
     * @param string $objectType
     * @param string[] $imports Unprefixed names of imported host templates
     * @param DirectorProperty[] $attach Properties to attach
     *
     * @return IcingaHost
     */
    protected function createFixtureHost(
        string $name,
        string $objectType = 'object',
        array $imports = [],
        array $attach = [],
    ): IcingaHost {
        $host = IcingaHost::create(['object_name' => $this->fx($name), 'object_type' => $objectType], $this->getDb());
        $host->setImports(array_map($this->fx(...), $imports));
        $host->store();
        $this->fixtureHosts[] = $host;

        $dba = $this->getDb()->getDbAdapter();
        foreach ($attach as $property) {
            $dba->insert('icinga_host_property', [
                'host_uuid'     => DbUtil::quoteBinaryCompat($host->get('uuid'), $dba),
                'property_uuid' => DbUtil::quoteBinaryCompat($property->get('uuid'), $dba),
                'required'      => 'n',
            ]);
        }

        // The repository caches the templates of every host, which the new host can change.
        IcingaTemplateRepository::clear();

        return $host;
    }

    /**
     * Store a value on a stored host, linked to the given property
     *
     * @param IcingaHost $host
     * @param string $name Unprefixed variable name
     * @param mixed $value
     * @param DirectorProperty $property
     *
     * @return void
     */
    protected function storeFixtureValue(
        IcingaHost $host,
        string $name,
        mixed $value,
        DirectorProperty $property,
    ): void {
        $vars = $host->vars();
        $vars->set($this->fx($name), $value);
        $vars->registerVarUuid($this->fx($name), Uuid::fromBytes($property->get('uuid')));
        $vars->storeToDb($host);
    }

    /**
     * Remove every host and property the fixture created
     *
     * @return void
     */
    protected function removeFixtures(): void
    {
        if (! $this->hasDb()) {
            return;
        }

        IcingaTemplateRepository::clear();
        // Remove the hosts before the templates they import.
        foreach (array_reverse($this->fixtureHosts) as $host) {
            IcingaHost::loadWithAutoIncId((int) $host->get('id'), $this->getDb())->delete();
        }

        $this->fixtureHosts = [];
        $this->getDb()->getDbAdapter()->delete('director_property', ['key_name LIKE ?' => $this->fx('%')]);
        IcingaTemplateRepository::clear();
    }
}
