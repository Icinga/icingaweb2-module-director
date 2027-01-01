<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Lib\CustomVariable;

use Icinga\Exception\NotFoundError;
use Icinga\Module\Director\Db\DbUtil;
use Icinga\Module\Director\Objects\DirectorProperty;
use Icinga\Module\Director\Objects\IcingaHost;
use Icinga\Module\Director\Objects\IcingaObject;
use Icinga\Module\Director\Objects\IcingaService;
use Icinga\Module\Director\Repository\IcingaTemplateRepository;

/**
 * Create hosts and services for a test and remove them afterwards
 *
 * Every name gets the prefix "___TEST___cmdvar-". Call {@see removeFixtures()} in tearDown().
 */
trait CommandVariableFixture
{
    /** @var IcingaObject[] Created objects, in creation order */
    protected array $fixtureObjects = [];

    abstract protected static function getDb();

    protected function fx(string $name): string
    {
        return '___TEST___cmdvar-' . $name;
    }

    /**
     * Create a host or host template
     *
     * @param string $name Unprefixed object name
     * @param string $objectType
     * @param string[] $imports Unprefixed names of imported host templates
     * @param ?string $checkCommand Unprefixed name of the own check command
     * @param DirectorProperty[] $attach Properties to attach
     *
     * @return IcingaHost
     */
    protected function createFixtureHost(
        string $name,
        string $objectType = 'object',
        array $imports = [],
        ?string $checkCommand = null,
        array $attach = []
    ): IcingaHost {
        $host = IcingaHost::create([
            'object_name' => $this->fx($name),
            'object_type' => $objectType,
        ], $this->getDb());
        $host->setImports(array_map([$this, 'fx'], $imports));
        if ($checkCommand !== null) {
            $host->set('check_command', $this->fx($checkCommand));
        }

        return $this->storeFixture($host, $attach);
    }

    /**
     * Create a service, service template or service apply rule
     *
     * @param string $name Unprefixed object name
     * @param string $objectType
     * @param string[] $imports Unprefixed names of imported service templates
     * @param ?string $checkCommand Unprefixed name of the own check command
     * @param ?string $host Unprefixed name of the host of a service object
     * @param DirectorProperty[] $attach Properties to attach
     *
     * @return IcingaService
     */
    protected function createFixtureService(
        string $name,
        string $objectType = 'object',
        array $imports = [],
        ?string $checkCommand = null,
        ?string $host = null,
        array $attach = []
    ): IcingaService {
        $properties = ['object_name' => $this->fx($name), 'object_type' => $objectType];
        if ($host !== null) {
            $properties['host'] = $this->fx($host);
        }

        if ($objectType === 'apply') {
            $properties['assign_filter'] = 'host.name="' . $this->fx('nothing') . '"';
        }

        $service = IcingaService::create($properties, $this->getDb());
        $service->setImports(array_map([$this, 'fx'], $imports));
        if ($checkCommand !== null) {
            $service->set('check_command', $this->fx($checkCommand));
        }

        return $this->storeFixture($service, $attach);
    }

    protected function attachFixtureProperty(
        IcingaObject $object,
        DirectorProperty $property,
        bool $required = false
    ): void {
        $type = $object->getShortTableName();
        $dba = $this->getDb()->getDbAdapter();
        $dba->insert('icinga_' . $type . '_property', [
            $type . '_uuid' => DbUtil::quoteBinaryCompat($object->get('uuid'), $dba),
            'property_uuid' => DbUtil::quoteBinaryCompat($property->get('uuid'), $dba),
            'required'      => $required ? 'y' : 'n',
        ]);
    }

    protected function removeFixtures(): void
    {
        if (! $this->hasDb()) {
            return;
        }

        IcingaTemplateRepository::clear();
        foreach (array_reverse($this->fixtureObjects) as $object) {
            $class = $object::class;
            try {
                $class::loadWithAutoIncId((int) $object->get('id'), $this->getDb())->delete();
            } catch (NotFoundError) {
                // The test removed it already.
            }
        }

        $this->fixtureObjects = [];
        $this->getDb()->getDbAdapter()->delete('director_property', ['key_name LIKE ?' => $this->fx('%')]);
        IcingaTemplateRepository::clear();
    }

    /**
     * @template T of IcingaObject
     *
     * @param T $object
     * @param DirectorProperty[] $attach
     *
     * @return T
     */
    protected function storeFixture(IcingaObject $object, array $attach)
    {
        $object->store();
        $this->fixtureObjects[] = $object;
        foreach ($attach as $property) {
            $this->attachFixtureProperty($object, $property);
        }

        IcingaTemplateRepository::clear();

        return $object;
    }
}
