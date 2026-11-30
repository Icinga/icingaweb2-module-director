<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Icinga\Module\Director\Clicommands;

use Icinga\Data\Db\DbQuery;
use Icinga\Data\Filter\Filter;
use Icinga\Data\Filter\FilterMatch;
use Icinga\Module\Director\Cli\Command;
use Icinga\Module\Director\CustomVariable\CustomVariableValueCleaner;
use Icinga\Module\Director\Data\Db\DbObjectTypeRegistry;
use Icinga\Module\Director\DataType\DataTypeDictionary;
use Icinga\Module\Director\Db\DbSelectParenthesis;
use Icinga\Module\Director\Db\DbUtil;
use Icinga\Module\Director\Objects\DirectorDatafield;
use Icinga\Module\Director\Objects\DirectorProperty;
use PDO;
use PDOException;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use RuntimeException;
use Throwable;
use Zend_Db_Exception;

/**
 * Handle DB migrations
 *
 * This command retrieves information about unapplied database migration and
 * helps applying them.
 */
class MigrateCommand extends Command
{
    /**
     * Datatype suffixes (after 'Icinga\Module\Director\DataType\DataType') that are supported
     * for migration.
     */
    private const SUPPORTED_DATATYPES = ['Array', 'Boolean', 'Number', 'String', 'Datalist'];

    /**
     * Object types that can carry a datafield binding
     */
    private const OBJECT_TYPES = ['host', 'service', 'notification', 'command', 'user'];

    /**
     * SQLSTATEs for a lock someone else holds, on MySQL and PostgreSQL
     *
     * 40001 is a MySQL deadlock or a PostgreSQL serialization failure, 40P01 a PostgreSQL
     * deadlock and 55P03 a PostgreSQL lock timeout or NOWAIT.
     */
    private const LOCK_CONFLICT_SQLSTATES = ['40001' => true, '40P01' => true, '55P03' => true];

    /**
     * MySQL and MariaDB error codes that only come with the general SQLSTATE HY000
     *
     * 1205 is a lock wait timeout, also NOWAIT on MariaDB, 1689 a lock wait cut short by
     * another session and 3572 NOWAIT on MySQL.
     */
    private const LOCK_CONFLICT_MYSQL_CODES = [1205 => true, 1689 => true, 3572 => true];

    /**
     * Legacy bindings already looked up in this run, by datafield id
     *
     * The cleanup checks the same datafields a few times, this saves going back to the database
     * each time. Cleared once datafields get deleted.
     *
     * @var array
     */
    private array $legacyBindings = [];

    /**
     * Property bindings already looked up in this run, by property uuid
     *
     * @var array
     */
    private array $propertyBindings = [];

    /**
     * Objects whose datafields the old editors still read, looked up once per run
     *
     * @var ?array
     */
    private ?array $objectsLegacyEditorsUse = null;

    /**
     * Ancestor ids already looked up in this run, by type and object id
     *
     * @var array
     */
    private array $ancestorIds = [];

    /**
     * Show what would be migrated, without making any changes
     *
     * USAGE
     *
     * icingacli director migrate summary
     *
     * @return void
     */
    public function summaryAction()
    {
        [$customPropertiesToMigrate, $existingCustomProperties] = $this->prepareCustomProperties();
        $this->printMigrationDetails($customPropertiesToMigrate, $existingCustomProperties);

        // same check a real run does, so a field held back by a filter doesn't
        // count as migrated here either. no output of its own, printMigrationDetails()
        // above already covers that
        [$migratedDataFields] = $this->migrateDatafields($customPropertiesToMigrate, true, false, false, false);
        $totalMigrated = count($migratedDataFields);

        $totalSkipped = count(DirectorDatafield::loadAll($this->db())) - $totalMigrated;

        echo "Summary:\n";
        printf("Total number of datafields that will be migrated: %d\n", $totalMigrated);
        printf("Total number of datafields that will be skipped: %d\n", $totalSkipped);
    }

    /**
     * Run datafield migration
     *
     * USAGE
     *
     * icingacli director migrate datafields --dry-run --delete --allow-lossy-filters --verbose
     *
     * OPTIONS
     *
     *  --dry-run              Preview what would be migrated without writing to the database
     *
     *  --delete               Remove original datafield records and their bindings after migration
     *                         (skipped with --dry-run)
     *
     *  --allow-lossy-filters  Migrate a binding even if it has a var_filter, dropping the filter.
     *                         By default such bindings and their datafield are left alone.
     *
     *  --verbose              Show detailed migration results
     *
     * @return void
     */
    public function datafieldsAction()
    {
        $db = $this->db();
        [$customPropertiesToMigrate, $existingCustomProperties] = $this->prepareCustomProperties();
        // count datafields now, before delete wipes the migrated rows away
        $totalDatafields = count(DirectorDatafield::loadAll($db));
        $dryRun = $this->params->shift('dry-run') ?? false;
        $delete = $this->params->shift('delete') ?? false;
        $allowLossyFilters = $this->params->shift('allow-lossy-filters') ?? false;
        // Dry run summary
        if ($dryRun) {
            $this->printMigrationDetails($customPropertiesToMigrate, $existingCustomProperties);
        }

        echo "Migrating Data fields\n";

        foreach ($existingCustomProperties as $varname) {
            unset($customPropertiesToMigrate[$varname]);

            if ($this->isVerbose) {
                echo "[-] Skipping migrating datafield '$varname' as a custom variable"
                . " with the same name already exists\n";
            }
        }

        $typeOffset = strlen("Icinga\Module\Director\DataType\DataType");
        if ($this->isVerbose) {
            foreach ($this->getDatafieldsWithUnsupportedValuetype() as $varname => $datatype) {
                $dataType = substr($datatype, $typeOffset);

                echo "[-] Skipping migrating datafield '$varname' as it has an unsupported datatype '$dataType'\n";
            }

            foreach ($this->getDatafieldsWithDuplicateNames() as $varname => $count) {
                printf(
                    "[-] Skipping migrating datafield '%s' as there are '%d' datafields with same name\n",
                    $varname,
                    $count
                );
            }
        }

        $migratedDataFields = [];
        $retainedDataFields = [];
        if (! empty($customPropertiesToMigrate)) {
            [$migratedDataFields, $retainedDataFields] = $this->migrateDatafields(
                $customPropertiesToMigrate,
                $dryRun,
                $delete && ! $dryRun,
                $allowLossyFilters
            );
        }

        echo "Migration completed\n";

        // a field held back by a filter lands in $retainedDataFields, not here,
        // counting it as migrated too would also shrink the skipped total below
        $totalMigrated = count($migratedDataFields);

        $totalSkipped = $totalDatafields - $totalMigrated;
        if ($delete) {
            if ($dryRun) {
                echo "The following datafields would be migrated and deleted:\n";
                if ($this->isVerbose) {
                    foreach ($migratedDataFields as $dataField) {
                        echo "$dataField \n";
                    }
                }

                if (! empty($retainedDataFields)) {
                    echo "The following datafields would be left untouched, as one or more of their bindings"
                        . " has a var_filter that needs --allow-lossy-filters to migrate:\n";
                    if ($this->isVerbose) {
                        foreach ($retainedDataFields as $dataField) {
                            echo "$dataField \n";
                        }
                    }
                }
            } else {
                echo "The following datafields have been migrated and deleted:\n";
                if ($this->isVerbose) {
                    foreach ($migratedDataFields as $dataField) {
                        echo "$dataField \n";
                    }
                }

                if (! empty($retainedDataFields)) {
                    echo "The following datafields were left untouched, as one or more of their bindings"
                        . " has a var_filter that needs --allow-lossy-filters to migrate:\n";
                    if ($this->isVerbose) {
                        foreach ($retainedDataFields as $dataField) {
                            echo "$dataField \n";
                        }
                    }
                }
            }
        }

        echo "Summary:\n";
        printf("Total number of datafields migrated: %d\n", $totalMigrated);
        printf("Total number of datafields skipped: %d\n", $totalSkipped);

        // Fields migrated by an earlier run are never touched here, not even with --delete
        $leftForCleanup = ! empty($existingCustomProperties)
            || ($totalMigrated > 0 && ! $dryRun && ! $delete);

        if ($leftForCleanup) {
            echo "Run 'icingacli director migrate cleanupDatafields' to remove the migrated datafields\n";
        }
    }

    /**
     * Delete datafields that an earlier run already migrated
     *
     * A datafield is only deleted when a property with exactly the same name exists and matches
     * it in full, anything else is kept and listed with the reason. A datafield the Dictionary
     * editor or a check command still needs is kept too. Datafields the migration skips, or that
     * have no property yet, aren't touched and don't show up in the summary.
     *
     * A value set after the migration doesn't know its property yet, so it gets connected to
     * it first. That only happens when the object, or one of its templates, has the property.
     * If even one value has none, the datafield is kept.
     *
     * The rows it decides on are locked while it deletes, so edits to them wait until it's done.
     *
     * USAGE
     *
     * icingacli director migrate cleanupDatafields --dry-run --verbose
     *
     * OPTIONS
     *
     *  --dry-run  Preview what would be deleted without writing to the database
     *
     *  --verbose  List every datafield that is deleted
     *
     * @return void
     *
     * @throws RuntimeException When someone else holds a lock the cleanup needs
     */
    public function cleanupDatafieldsAction()
    {
        $dryRun = $this->params->shift('dry-run') ?? false;

        echo "Cleaning up migrated Data fields\n";

        // A first look without locks, it loads lots of objects and would block web edits for long
        [$migratedDataFields, $conflicts, $report, , $propertyUuids] = $this->planCleanup($dryRun);

        if (! $dryRun && ! empty($migratedDataFields)) {
            $candidates = $migratedDataFields;
            try {
                $this->db()->runFailSafeTransaction(
                    function () use ($candidates, $propertyUuids, &$migratedDataFields, &$conflicts, &$report) {
                        $this->lockCleanupRows(array_keys($candidates), $propertyUuids);

                        // Look again now that nobody can change these rows anymore
                        $this->legacyBindings = [];
                        $this->propertyBindings = [];
                        [$migratedDataFields, $conflicts, $report, $valuesToLink] = $this->planCleanup(
                            false,
                            $candidates
                        );

                        $this->linkValues($valuesToLink);
                        $this->deleteMigratedDataFields($migratedDataFields);
                    }
                );
            } catch (Zend_Db_Exception $e) {
                if (! $this->isLockConflict($e)) {
                    throw $e;
                }

                throw new RuntimeException(
                    'Someone changed Data Fields or Custom Variables while the cleanup ran, nothing was'
                    . ' deleted. Run the cleanup again',
                    0,
                    $e
                );
            }
        }

        echo $report;

        if ($this->isVerbose) {
            foreach ($migratedDataFields as $varName) {
                echo ($dryRun ? '[*] Would delete' : '[+] Deleted') . " datafield '$varName'\n";
            }
        }

        echo "Summary:\n";
        printf(
            "Total number of migrated datafields %s: %d\n",
            $dryRun ? 'that would be deleted' : 'deleted',
            count($migratedDataFields)
        );
        printf(
            "Total number of datafields %s because of a conflict: %d\n",
            $dryRun ? 'that would be kept' : 'kept',
            count($conflicts)
        );
    }

    /**
     * Print the datatype/duplicate breakdown, and reconcile it against
     * datafields that are skipped because a custom property with the same name
     * already exists, so the final migrated/skipped totals aren't a mystery.
     *
     * @param array $customPropertiesToMigrate
     * @param array $existingCustomProperties
     *
     * @return void
     */
    private function printMigrationDetails(array $customPropertiesToMigrate, array $existingCustomProperties): void
    {
        $this->checkMigrateableDatafieldTypes();
        $this->checkUnmigrateableDatafieldTypes();
        $this->checkDatafieldsWithDuplicateNames();

        $supportedDatatypeCount = count($customPropertiesToMigrate) + count($existingCustomProperties);
        printf(
            "Of the %d datafields with a supported datatype, %d already have a matching new custom variable"
            . " and will be skipped\n\n",
            $supportedDatatypeCount,
            count($existingCustomProperties)
        );
    }

    /**
     * Prepare custom properties to migrate
     *
     * @return array{0: array, 1: array} [$customPropertiesToMigrate, $existingCustomProperties]
     */
    private function prepareCustomProperties(): array
    {
        $db = $this->db();
        $directorProperty = DirectorProperty::loadAll(
            $db,
            $db->getDbAdapter()->select()->from('director_property')->where('parent_uuid IS NULL'),
            'key_name'
        );

        // key_name is case-insensitive in the new schema (citext/utf8mb4_unicode_ci),
        // but a plain PHP array lookup on $directorProperty is not, so a legacy
        // datafield differing only by case would slip past this check and blow up
        // later on the database's own unique constraint instead.
        $existingKeyNamesByLower = [];
        foreach (array_keys($directorProperty) as $keyName) {
            $existingKeyNamesByLower[mb_strtolower($keyName, 'UTF-8')] = true;
        }

        $customProperties = [];
        $existingCustomProperties = [];
        $migrationQuery = $this->getDataFieldsMigrationQuery();
        foreach ($migrationQuery as $row) {
            if (isset($existingKeyNamesByLower[mb_strtolower($row->varname, 'UTF-8')])) {
                $existingCustomProperties[] = $row->varname;

                continue;
            }

            $customProperties[$row->varname] = $this->buildCustomProperty($row);
        }

        return [$customProperties, $existingCustomProperties];
    }

    /**
     * Work out the custom property a datafield turns into
     *
     * @param object $row A datafield row from the migration query
     *
     * @return array
     */
    private function buildCustomProperty(object $row): array
    {
        $db = $this->db();
        $typeOffset = strlen("Icinga\Module\Director\DataType\DataType");
        $customProperty = [
            'datafield_id' => $row->id,
            'uuid' => Uuid::uuid4()->getBytes(),
            'key_name' => $row->varname,
            'label' => $row->caption,
            'description' => $row->description,
            'category_id' => $row->category_id
        ];
        $dataType = strtolower(substr($row->datatype, $typeOffset));

        if ($dataType === 'array') {
            $customProperty['value_type'] = 'dynamic-array';
            $customProperty['item_type'] = 'string';
        } elseif ($dataType === 'boolean' || $dataType === 'number') {
            $customProperty['value_type'] = $dataType === 'boolean' ? 'bool' : $dataType;
        } elseif ($dataType === 'string') {
            $settings = DirectorDatafield::load($row->id, $db)->getSettings();
            $customProperty['value_type'] = ($settings['visibility'] ?? null) === 'hidden'
                ? 'sensitive'
                : 'string';
        } elseif ($dataType === 'datalist') {
            $datalist = DirectorDatafield::load($row->id, $db);
            $settings = $datalist->getSettings();
            $behaviour = $settings['behavior'] ?? 'strict';
            if ($behaviour === 'strict' || $behaviour === 'suggest_strict') {
                $customProperty['value_type'] = 'datalist-strict';
            } else {
                $customProperty['value_type'] = 'datalist-non-strict';
            }

            // older datalists were saved without this setting, and it defaulted to string
            $customProperty['item_type'] = ($settings['data_type'] ?? 'string') === 'array'
                ? 'dynamic-array'
                : 'string';

            if (isset($settings['datalist_id'])) {
                $dbAdapter = $db->getDbAdapter();
                $datalistUuid = DbUtil::binaryResult($dbAdapter->fetchOne(
                    $dbAdapter->select()->from('director_datalist', ['uuid'])
                        ->where('id = ?', (int) $settings['datalist_id'])
                ));

                // A list deleted straight in the database leaves the ID behind with nothing to link
                if ($datalistUuid === false) {
                    $customProperty['missing_datalist_id'] = (int) $settings['datalist_id'];
                } else {
                    $customProperty['datalist_uuid'] = $datalistUuid;
                }
            }
        } else {
            $customProperty['value_type'] = "unsupported-$dataType";
        }

        return $customProperty;
    }

    /**
     * Migrate given prepared custom properties
     *
     * With $delete, legacy bindings and definitions are removed in the same transaction as
     * the migration, so a failure on either side rolls back both. A datafield with a binding
     * that has a var_filter we're not allowed to drop is left completely untouched, no property
     * gets created for it either, or a later run with --allow-lossy-filters would find that
     * property already there and skip the datafield for good. Old values also get stamped with
     * the new property's UUID, unless the datafield was left untouched this way.
     *
     * @param array $customProperties
     * @param bool  $dryRun            Classify everything but skip the actual writes
     * @param bool  $delete            Also remove the migrated legacy bindings and definitions
     * @param bool  $allowLossyFilters Migrate a filtered binding anyway, dropping the var_filter
     * @param bool  $reportProgress    Print per-field lines, off when a caller already prints its
     *                                 own summary and doesn't need every field listed twice
     *
     * @return array{0: array, 1: array} [$migratedDataFields, $retainedDataFields], both as
     *         ['id' => 'datafield_name']. Filled on a dry run too, since the var_filter
     *         classification runs either way, only the actual writes are skipped.
     *         $retainedDataFields never overlaps with $migratedDataFields, it's the datafields
     *         left untouched because of a filter we can't drop.
     */
    private function migrateDatafields(
        array $customProperties,
        bool $dryRun,
        bool $delete = false,
        bool $allowLossyFilters = false,
        bool $reportProgress = true
    ): array {
        $db = $this->db();
        $cleaner = new CustomVariableValueCleaner($db);
        $migratedDataFields = [];
        $retainedDataFields = [];

        $migrate = function () use (
            $db,
            $cleaner,
            $customProperties,
            $dryRun,
            $allowLossyFilters,
            $reportProgress,
            &$migratedDataFields,
            &$retainedDataFields
        ) {
            $dbAdapter = $db->getDbAdapter();
            foreach ($customProperties as $varName => $customProperty) {
                if (str_starts_with($customProperty['value_type'], 'unsupported-')) {
                    if ($reportProgress && $this->isVerbose) {
                        echo "[-] Skipping migration of datafield '$varName' as it has an unsupported datatype '"
                            . substr($customProperty['value_type'], strlen('unsupported-'))
                            . "'\n";
                    }

                    continue;
                }

                if (isset($customProperty['missing_datalist_id'])) {
                    if ($reportProgress) {
                        echo "[-] Skipping migration of datafield '$varName', its Data List with ID"
                            . " {$customProperty['missing_datalist_id']} no longer exists\n";
                    }

                    continue;
                }

                $datafieldId = $customProperty['datafield_id'];

                if ($this->hasUnmigratableFilterBinding($datafieldId, $varName, $allowLossyFilters, $reportProgress)) {
                    $retainedDataFields[$datafieldId] = $varName;

                    continue;
                }

                $itemType = null;
                if (isset($customProperty['item_type'])) {
                    $itemType = $customProperty['item_type'];
                    unset($customProperty['item_type']);
                }

                $datalistUuidBytes = null;
                if (isset($customProperty['datalist_uuid'])) {
                    $datalistUuidBytes = $customProperty['datalist_uuid'];
                    unset($customProperty['datalist_uuid']);
                }

                $uuidBytes = $customProperty['uuid'];
                $propertyUuid = Uuid::fromBytes($uuidBytes);
                $migratedDataFields[$datafieldId] = $varName;

                if (! $dryRun) {
                    unset($customProperty['datafield_id']);
                    $customProperty['uuid'] = DbUtil::quoteBinaryCompat($uuidBytes, $dbAdapter);
                    $db->insert('director_property', $customProperty);

                    if ($itemType !== null) {
                        $childUuidBytes = Uuid::uuid4()->getBytes();
                        $db->insert('director_property', [
                            'uuid' => DbUtil::quoteBinaryCompat($childUuidBytes, $dbAdapter),
                            'key_name' => 0,
                            'value_type' => $itemType,
                            'parent_uuid' => DbUtil::quoteBinaryCompat($uuidBytes, $dbAdapter)
                        ]);
                    }

                    if ($datalistUuidBytes !== null) {
                        $db->insert('director_property_datalist', [
                            'property_uuid' => DbUtil::quoteBinaryCompat($uuidBytes, $dbAdapter),
                            'list_uuid' => DbUtil::quoteBinaryCompat($datalistUuidBytes, $dbAdapter)
                        ]);
                    }
                }

                $this->migrateDatafieldObjectTemplateBinding(
                    $datafieldId,
                    $dryRun ? null : $propertyUuid,
                    $varName,
                    $allowLossyFilters,
                    $dryRun
                );

                if (! $dryRun) {
                    // old values had no UUID, stamp them now or detach won't find them later
                    $cleaner->backfillPropertyUuid($varName, $propertyUuid);
                }

                if ($reportProgress) {
                    if ($dryRun) {
                        echo "[*] Would migrate datafield '$varName'\n";
                    } elseif ($this->isVerbose) {
                        echo "[+] Datafield '$varName' successfully migrated\n";
                    }
                }
            }
        };

        if ($dryRun) {
            $migrate();

            return [$migratedDataFields, $retainedDataFields];
        }

        if ($delete) {
            $db->runFailSafeTransaction(function () use ($migrate, &$migratedDataFields) {
                $migrate();
                $this->deleteMigratedDataFields($migratedDataFields);
            });
        } else {
            $db->runFailSafeTransaction($migrate);
        }

        return [$migratedDataFields, $retainedDataFields];
    }

    /**
     * Check which datafield types are supported by the new custom variable support
     *
     * This does not yet account for datafields that are skipped because a custom
     * property with the same name already exists
     *
     * @return void
     */
    private function checkMigrateableDatafieldTypes(): void
    {
        $db = $this->db();
        printf(
            "The following datafield types and the corresponding number of datafields"
            . " have a supported datatype:\n"
        );
        $total = 0;
        $query = $this->getDataFieldsMigrationQuery();
        $typeOffset = strlen("Icinga\Module\Director\DataType\DataType");
        foreach (
            $db->select()->from(
                ['q' =>  new DbSelectParenthesis($query->getSelectQuery())],
                ['datatype', 'count_q' => 'COUNT(*)']
            )->group('datatype') as $row
        ) {
            printf(
                "Data type: %s | count: %d\n",
                substr($row->datatype, $typeOffset),
                $row->count_q
            );
            $total += $row->count_q;
        }

        printf("Total datafields with a supported datatype: %d\n\n", $total);
    }

    /**
     * Check what datafield types can not be migrated
     *
     * @return void
     */
    private function checkUnmigrateableDatafieldTypes(): void
    {
        printf("The following datafield types and the corresponding number of datafields can not be migrated:\n");
        $total = 0;
        $groupByDataType = [];
        $typeOffset = strlen("Icinga\Module\Director\DataType\DataType");
        foreach ($this->getDatafieldsWithUnsupportedValuetype() as $varname => $datatype) {
            $groupByDataType[$datatype][] = $varname;
            $total++;
        }

        foreach ($groupByDataType as $datatype => $datafields) {
            printf("Data type: %s | count: %d\n", substr($datatype, $typeOffset), count($datafields));
        }

        if ($total > 0) {
            printf(
                "Total datafields that can not be migrated because of incompatible datatypes"
                . " with new custom variable support: %d\n\n",
                $total
            );
        }
    }

    /**
     * Get query for datafields that can be migrated
     *
     * @return DbQuery
     */
    private function getDataFieldsMigrationQuery(): DbQuery
    {
        $query = $this->getDataFieldQuery();
        $skippedFields = array_merge(
            array_keys($this->getDatafieldsWithDuplicateNames()),
            array_keys($this->getDatafieldsWithUnsupportedValuetype())
        );

        if (! empty($skippedFields)) {
            $query->addFilter(Filter::not(Filter::where('varname', $skippedFields)));
        }

        return $query;
    }

    /**
     * Check what datafields can not be migrated because they have duplicate names
     *
     * @return void
     */
    private function checkDatafieldsWithDuplicateNames(): void
    {
        printf("The following datafields can not be migrated as there are duplicates:\n");
        $total = 0;
        foreach ($this->getDatafieldsWithDuplicateNames() as $varname => $count) {
            printf("Var name: %s | count: %d\n", $varname, $count);
            $total += $count;
        }

        printf("Total datafields that can not be migrated because of having duplicates: %d\n\n", $total);
    }

    /**
     * Get query for datafields
     *
     * @return DbQuery
     */
    private function getDataFieldQuery(): DbQuery
    {
        return $this->db()->select()
            ->from(
                ['dd' => 'director_datafield'],
                [
                    'id' => 'dd.id',
                    'varname' => 'dd.varname',
                    'caption' => 'dd.caption',
                    'description' => 'dd.description',
                    'datatype' => 'dd.datatype',
                    'category_id' => 'dd.category_id',
                ]
            );
    }

    /**
     * Get datafields with unsupported value type in new custom variable support
     *
     * A datafield is unsupported unless its datatype is handled explicitly by
     * prepareCustomProperties(); keep self::SUPPORTED_DATATYPES in sync with the
     * types handled there so migrateable/unmigrateable counts never drift apart.
     *
     * @return array
     */
    private function getDatafieldsWithUnsupportedValuetype()
    {
        $query = $this->getDataFieldQuery();
        $supportedFilters = [];
        foreach (self::SUPPORTED_DATATYPES as $suffix) {
            $supportedFilters[] = FilterMatch::where('datatype', "*$suffix");
        }

        $query->addFilter(Filter::not(Filter::matchAny($supportedFilters)));
        $query->columns(['varname', 'datatype']);

        return $query->fetchPairs();
    }

    /**
     * Get datafields with duplicate names
     *
     * @return array
     */
    private function getDatafieldsWithDuplicateNames(): array
    {
        $query = $this->getDataFieldQuery();
        $query->columns(['varname' => 'dd.varname']);

        // key_name is case-insensitive in the new schema, but the legacy varname column
        // is not, so this groups by lowercase name in PHP rather than relying on a SQL
        // GROUP BY, which would follow the datafield table's own case-sensitive collation
        // and miss names that only differ by case.
        $varnamesByLower = [];
        foreach ($query->fetchColumn() as $varname) {
            $varnamesByLower[mb_strtolower($varname, 'UTF-8')][] = $varname;
        }

        $duplicates = [];
        foreach ($varnamesByLower as $varnames) {
            if (count($varnames) > 1) {
                foreach ($varnames as $varname) {
                    $duplicates[$varname] = count($varnames);
                }
            }
        }

        return $duplicates;
    }

    /**
     * Check if any of this datafield's bindings has a var_filter we can't drop
     *
     * The new property system has no var_filter equivalent, so migrating a filtered binding
     * would turn a conditional requirement into an unconditional one. Runs regardless of
     * $dryRun, a preview needs to report the same retained set a real run would produce.
     *
     * This is a read only check, done before touching the database, so a datafield we end up
     * leaving alone never gets a director_property row in the first place. Otherwise a later
     * run with --allow-lossy-filters would find that property already there and skip the
     * datafield for good, without ever migrating its filtered binding.
     *
     * @param int    $datafieldId
     * @param string $varName
     * @param bool   $allowLossyFilters Treat a var_filter as droppable instead of unmigratable
     * @param bool   $reportProgress    Print a line when a filtered binding is found
     *
     * @return bool
     */
    private function hasUnmigratableFilterBinding(
        int $datafieldId,
        string $varName,
        bool $allowLossyFilters,
        bool $reportProgress = true
    ): bool {
        if ($allowLossyFilters) {
            return false;
        }

        foreach ($this->fetchLegacyBindings($datafieldId) as $binding) {
            if (! empty($binding['var_filter'])) {
                if ($reportProgress) {
                    $type = $binding['type'];
                    echo "[!] Datafield '$varName' has a var_filter set for its icinga_{$type} binding; "
                        . "var_filter is not supported by the new property system, so it will not be"
                        . " migrated or deleted\n";
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Get every object binding a datafield still has in the legacy tables
     *
     * @param int $datafieldId
     *
     * @return array Rows with the keys type, id, uuid, object_name, is_required and var_filter
     */
    private function fetchLegacyBindings(int $datafieldId): array
    {
        if (isset($this->legacyBindings[$datafieldId])) {
            return $this->legacyBindings[$datafieldId];
        }

        $dbAdapter = $this->db()->getDbAdapter();
        $bindings = [];
        foreach (self::OBJECT_TYPES as $type) {
            $query = $dbAdapter->select()->from(['io' => "icinga_{$type}"], ['id', 'uuid', 'object_name'])
                ->join(['iof' => "icinga_{$type}_field"], "io.id = iof.{$type}_id", ['is_required', 'var_filter'])
                ->where('iof.datafield_id = ?', $datafieldId);

            foreach ($dbAdapter->fetchAll($query, fetchMode: PDO::FETCH_ASSOC) as $row) {
                $row = DbUtil::normalizeRow($row);
                $row['type'] = $type;
                $bindings[] = $row;
            }
        }

        $this->legacyBindings[$datafieldId] = $bindings;

        return $bindings;
    }

    /**
     * Warn about filters that are lost once the datafields are deleted
     *
     * The new properties can't hold a filter, so it only lived on the old binding.
     *
     * @param array $migratedDataFields Datafields about to be deleted, as ['id' => 'datafield_name']
     *
     * @return void
     */
    private function warnAboutDroppedFilters(array $migratedDataFields): void
    {
        foreach ($migratedDataFields as $datafieldId => $varName) {
            foreach ($this->fetchLegacyBindings($datafieldId) as $binding) {
                if (! empty($binding['var_filter'])) {
                    echo "[!] Datafield '$varName' has a var_filter on its icinga_{$binding['type']} binding,"
                        . " it is not part of the migrated property and is lost once the datafield is deleted\n";
                }
            }
        }
    }

    /**
     * Tell when a binding's required flag differs from the one on the property
     *
     * The cleanup keeps the property's flag, so a required field may turn optional. Say so,
     * also on a dry run, instead of changing it quietly.
     *
     * @param array $migratedDataFields Datafields about to be deleted, as ['id' => 'datafield_name']
     * @param array $propertyUuids      Their property's uuid as ['id' => raw bytes]
     *
     * @return void
     */
    private function noticeChangedRequiredFlags(array $migratedDataFields, array $propertyUuids): void
    {
        foreach ($migratedDataFields as $datafieldId => $varName) {
            $propertyBindings = $this->fetchPropertyBindings($propertyUuids[$datafieldId]);
            foreach ($this->fetchLegacyBindings($datafieldId) as $binding) {
                $type = $binding['type'];
                $propertyFlag = $propertyBindings[$type][Uuid::fromBytes($binding['uuid'])->toString()] ?? null;
                if ($propertyFlag === null || $propertyFlag === $binding['is_required']) {
                    continue;
                }

                printf(
                    "[i] Datafield '%s' is %s on %s '%s' but its property is %s,"
                    . " the property's setting is kept\n",
                    $varName,
                    $binding['is_required'] === 'y' ? 'required' : 'optional',
                    $type,
                    $binding['object_name'],
                    $propertyFlag === 'y' ? 'required' : 'optional'
                );
            }
        }
    }

    /**
     * Migrate the binding of the datafield-to-object bindings
     *
     * Only called once we already know none of this datafield's bindings has a var_filter
     * we're not allowed to drop, see hasUnmigratableFilterBinding(). $allowLossyFilters is only
     * used here to decide whether to warn about a filter getting dropped along the way.
     *
     * @param int                $datafieldId
     * @param UuidInterface|null $propertyUuid Unused, and may be null, when $dryRun is true
     * @param string             $varName
     * @param bool               $allowLossyFilters
     * @param bool               $dryRun
     *
     * @return void
     */
    private function migrateDatafieldObjectTemplateBinding(
        int $datafieldId,
        ?UuidInterface $propertyUuid,
        string $varName,
        bool $allowLossyFilters,
        bool $dryRun
    ): void {
        $db = $this->db();
        $dbAdapter = $db->getDbAdapter();
        $propertyUuidExpr = $dryRun ? null : DbUtil::quoteBinaryCompat($propertyUuid->getBytes(), $dbAdapter);
        foreach (self::OBJECT_TYPES as $type) {
            $query = $dbAdapter->select()->from(['io' => "icinga_{$type}"], ['uuid'])
                ->join(['iof' => "icinga_{$type}_field"], "io.id = iof.{$type}_id", ['is_required', 'var_filter'])
                ->where('iof.datafield_id = ?', $datafieldId);

            foreach ($dbAdapter->fetchAll($query, fetchMode: PDO::FETCH_ASSOC) as $row) {
                if (! empty($row['var_filter']) && $allowLossyFilters) {
                    echo "[!] Datafield '$varName' has a var_filter set for its icinga_{$type} binding; "
                        . "var_filter is not supported by the new property system, so it will be dropped"
                        . " and the binding will be migrated without it\n";
                }

                if ($dryRun) {
                    continue;
                }

                $db->insert(
                    "icinga_{$type}_property",
                    [
                        'property_uuid' => $propertyUuidExpr,
                        "{$type}_uuid"  => DbUtil::quoteBinaryCompat(
                            DbUtil::binaryResult($row['uuid']),
                            $dbAdapter
                        ),
                        'required' => $row['is_required'],
                    ]
                );
            }
        }
    }

    /**
     * Delete the migrated datafields
     *
     * Must be called from within a transaction, it performs multiple deletes that
     * are only consistent with each other and with the migration when committed
     * or rolled back together.
     *
     * @param array $migratedDataFields Datafields to delete, as ['id' => 'datafield_name']. Must
     *                                  already exclude datafields with a retained var_filter binding.
     *
     * @return void
     */
    private function deleteMigratedDataFields(array $migratedDataFields): void
    {
        if (empty($migratedDataFields)) {
            return;
        }

        // Bindings looked up earlier are about to go, don't hand them out anymore
        $this->legacyBindings = [];
        $this->propertyBindings = [];

        $db = $this->db();
        $datafieldIds = array_keys($migratedDataFields);
        foreach (self::OBJECT_TYPES as $type) {
            $db->delete(
                "icinga_{$type}_field",
                Filter::where('datafield_id', $datafieldIds)
            );
        }

        $db->delete(
            'director_datafield',
            Filter::where('id', $datafieldIds)
        );
    }

    /**
     * Work out which datafields go and what the cleanup says about it
     *
     * @param bool   $dryRun
     * @param ?array $candidates Only these datafields may go, as ['id' => 'name'], null for all
     *
     * @return array{0: array, 1: array, 2: string, 3: array, 4: array} Same as
     *         findAlreadyMigratedDatafields(), with the text to print as the third entry
     */
    private function planCleanup(bool $dryRun, ?array $candidates = null): array
    {
        [$migratedDataFields, $conflicts, $valuesToLink, $propertyUuids] = $this->findAlreadyMigratedDatafields();
        if ($candidates !== null) {
            // Only the first look's datafields are locked, one that qualifies later waits for the next run
            $migratedDataFields = array_intersect_key($migratedDataFields, $candidates);
            $valuesToLink = array_intersect_key($valuesToLink, $migratedDataFields);
        }

        ob_start();
        try {
            foreach ($conflicts as $varName => $reason) {
                echo "[-] Keeping datafield '$varName', $reason\n";
            }

            $this->warnAboutDroppedFilters($migratedDataFields);
            $this->noticeChangedRequiredFlags($migratedDataFields, $propertyUuids);

            foreach ($valuesToLink as $values) {
                $count = array_sum(array_map('count', $values['objects']));
                printf(
                    "[i] %s %d stored %s of '%s' to its property\n",
                    $dryRun ? 'Would link' : 'Linking',
                    $count,
                    $count === 1 ? 'value' : 'values',
                    $values['varname']
                );
            }

            $report = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return [$migratedDataFields, $conflicts, $report, $valuesToLink, $propertyUuids];
    }

    /**
     * Lock the rows the cleanup decides on, until the transaction ends
     *
     * Nobody can detach, rename, retype or delete these properties meanwhile, or add an old
     * style binding to these datafields. Picking another Data List waits too, the custom
     * variables form saves the property row along with it. Locks in the same order the form
     * writes, so the two don't deadlock.
     *
     * @param int[]    $datafieldIds
     * @param string[] $propertyUuids As raw bytes
     *
     * @return void
     */
    protected function lockCleanupRows(array $datafieldIds, array $propertyUuids): void
    {
        $dbAdapter = $this->db()->getDbAdapter();
        $quotedUuids = DbUtil::quoteBinaryCompat(array_values($propertyUuids), $dbAdapter);
        foreach (self::OBJECT_TYPES as $type) {
            $dbAdapter->fetchCol(
                $dbAdapter->select()->from("icinga_{$type}_property", ['property_uuid'])
                    ->where('property_uuid IN (?)', $quotedUuids)
                    ->forUpdate()
            );
        }

        $dbAdapter->fetchCol(
            $dbAdapter->select()->from('director_property', ['uuid'])
                ->where('uuid IN (?)', $quotedUuids)
                ->forUpdate()
        );
        $dbAdapter->fetchCol(
            $dbAdapter->select()->from('director_datafield', ['id'])
                ->where('id IN (?)', $datafieldIds)
                ->forUpdate()
        );
    }

    /**
     * Check whether the database gave up on the cleanup because someone else held a lock
     *
     * Goes by the codes the driver reports, the messages may be translated.
     *
     * @param Throwable $e
     *
     * @return bool
     */
    private function isLockConflict(Throwable $e): bool
    {
        // Zend keeps the driver's exception as the previous one
        for (; $e !== null; $e = $e->getPrevious()) {
            if (! $e instanceof PDOException) {
                continue;
            }

            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());

            return isset(self::LOCK_CONFLICT_SQLSTATES[$sqlState])
                || ($sqlState === 'HY000' && isset(self::LOCK_CONFLICT_MYSQL_CODES[(int) ($e->errorInfo[1] ?? 0)]));
        }

        return false;
    }

    /**
     * Find the datafields an earlier run already migrated
     *
     * A datafield only counts when a property with exactly its name exists and matches it in
     * full. Everything else with a clashing name, also one that only differs in case, is kept
     * and comes back with the reason.
     *
     * @return array{0: array, 1: array, 2: array, 3: array} The datafields to delete as
     *         ['id' => 'name'], the datafields kept as ['name' => 'reason'], the values to link
     *         before the delete, see linkValues(), and the property uuid of each datafield to
     *         delete as ['id' => raw bytes]
     */
    private function findAlreadyMigratedDatafields(): array
    {
        $dbAdapter = $this->db()->getDbAdapter();
        $propertyRows = $dbAdapter->fetchAll(
            $dbAdapter->select()
                ->from('director_property', ['key_name', 'value_type', 'uuid'])
                ->where('parent_uuid IS NULL'),
            fetchMode: PDO::FETCH_ASSOC
        );

        // Property names clash regardless of case, so look them up that way to spot a case-only match
        $propertiesByLowerName = [];
        foreach ($propertyRows as $propertyRow) {
            // PostgreSQL hands the uuid out as a stream that can only be read once
            $propertyRow = DbUtil::normalizeRow($propertyRow);
            $propertiesByLowerName[mb_strtolower($propertyRow['key_name'], 'UTF-8')] = $propertyRow;
        }

        $migratedDataFields = [];
        $conflicts = [];
        $valuesToLink = [];
        $propertyUuids = [];
        foreach ($this->getDataFieldsMigrationQuery() as $row) {
            $property = $propertiesByLowerName[mb_strtolower($row->varname, 'UTF-8')] ?? null;
            if ($property === null) {
                continue;
            }

            // Icinga tells custom variables apart by case, so a differently spelled property is
            // another variable. Its values and display settings wouldn't apply to this one.
            if ($property['key_name'] !== $row->varname) {
                $conflicts[$row->varname] = "its property is spelled '{$property['key_name']}',"
                    . ' the names must match exactly';

                continue;
            }

            $reason = $this->findMismatch($row, $property) ?? $this->findLegacyEditorUse($row->id);
            if ($reason !== null) {
                $conflicts[$row->varname] = $reason;

                continue;
            }

            $propertyUuid = $property['uuid'];
            $objects = $this->findValuesToLink($row->varname, $propertyUuid);
            if (is_string($objects)) {
                $conflicts[$row->varname] = $objects;

                continue;
            }

            if (! empty($objects)) {
                $valuesToLink[$row->id] = [
                    'varname' => $row->varname,
                    'uuid'    => $propertyUuid,
                    'objects' => $objects,
                ];
            }

            $migratedDataFields[$row->id] = $row->varname;
            $propertyUuids[$row->id] = $propertyUuid;
        }

        return [$migratedDataFields, $conflicts, $valuesToLink, $propertyUuids];
    }

    /**
     * Check whether an old editor still reads the datafield
     *
     * The Dictionary editor builds its form from the member template's datafields, and host
     * and service forms pull in the datafields of their check command. Both also follow the
     * imports, and neither knows about properties. So deleting the datafield takes the input
     * away.
     *
     * @param int $datafieldId
     *
     * @return ?string Why the datafield is still needed, or null when nothing needs it
     */
    private function findLegacyEditorUse(int $datafieldId): ?string
    {
        $usedObjects = $this->fetchObjectsLegacyEditorsUse();
        foreach ($this->fetchLegacyBindings($datafieldId) as $binding) {
            $reason = $usedObjects[$binding['type']][(int) $binding['id']] ?? null;
            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * Get the objects whose datafields the Dictionary editor or a check command still reads
     *
     * That's every Dictionary member template and every command in use as a check command,
     * each together with what it imports.
     *
     * @return array As ['type' => ['object id' => 'why it is still needed']]
     */
    private function fetchObjectsLegacyEditorsUse(): array
    {
        if ($this->objectsLegacyEditorsUse !== null) {
            return $this->objectsLegacyEditorsUse;
        }

        $dbAdapter = $this->db()->getDbAdapter();
        $used = [];

        $query = $dbAdapter->select()->from(['dd' => 'director_datafield'], ['varname'])
            ->join(
                ['dt' => 'director_datafield_setting'],
                "dt.datafield_id = dd.id AND dt.setting_name = 'template_object_type'",
                ['type' => 'setting_value']
            )
            ->join(
                ['dn' => 'director_datafield_setting'],
                "dn.datafield_id = dd.id AND dn.setting_name = 'template_name'",
                ['template_name' => 'setting_value']
            )
            ->where('dd.datatype = ?', DataTypeDictionary::class);

        foreach ($dbAdapter->fetchAll($query, fetchMode: PDO::FETCH_ASSOC) as $row) {
            $type = $row['type'];
            if (! in_array($type, ['host', 'service'], true)) {
                continue;
            }

            $templateId = $dbAdapter->fetchOne(
                $dbAdapter->select()->from("icinga_{$type}", ['id'])
                    ->where('object_name = ?', $row['template_name'])
                    ->where('object_type = ?', 'template')
            );
            if ($templateId === false) {
                continue;
            }

            $reason = "Dictionary field '{$row['varname']}' still uses it through template"
                . " '{$row['template_name']}'";
            foreach ($this->listObjectAndAncestorIds($type, (int) $templateId) as $id) {
                $used[$type][$id] ??= $reason;
            }
        }

        foreach (['host', 'service'] as $type) {
            $commandIds = $dbAdapter->fetchCol(
                $dbAdapter->select()->distinct()->from("icinga_{$type}", ['check_command_id'])
                    ->where('check_command_id IS NOT NULL')
            );

            foreach ($commandIds as $commandId) {
                $ids = $this->listObjectAndAncestorIds('command', (int) $commandId);
                $commandName = $dbAdapter->fetchOne(
                    $dbAdapter->select()->from('icinga_command', ['object_name'])->where('id = ?', (int) $commandId)
                );
                foreach ($ids as $id) {
                    $used['command'][$id] ??= "hosts or services using command '$commandName' still need it";
                }
            }
        }

        return $this->objectsLegacyEditorsUse = $used;
    }

    /**
     * Get the id of an object and of every template it imports, directly or further up
     *
     * Remembered for the whole run, the same objects come up for many datafields.
     *
     * @param string $type
     * @param int    $id
     *
     * @return int[]
     */
    private function listObjectAndAncestorIds(string $type, int $id): array
    {
        if (! isset($this->ancestorIds[$type][$id])) {
            $class = DbObjectTypeRegistry::classByType($type);
            $ids = $class::loadWithAutoIncId($id, $this->db())->listAncestorIds();
            $ids[] = $id;
            $this->ancestorIds[$type][$id] = array_map('intval', $ids);
        }

        return $this->ancestorIds[$type][$id];
    }

    /**
     * Find the values of a datafield that aren't connected to its property yet
     *
     * A value set after the migration, like with "host set --vars.*", isn't connected to its
     * property. Once the datafield is gone, removing the property from a template would leave
     * such a value behind. A value only gets connected when its object, or one of its
     * templates, has the property.
     *
     * @param string $varName
     * @param string $propertyUuid The property's uuid as raw bytes
     *
     * @return array|string The objects whose value gets connected, as ['type' => [object ids]],
     *                      or why some of them can't be
     */
    private function findValuesToLink(string $varName, string $propertyUuid): array|string
    {
        $dbAdapter = $this->db()->getDbAdapter();
        $quotedUuid = DbUtil::quoteBinaryCompat($propertyUuid, $dbAdapter);
        $objects = [];
        $unclear = [];
        foreach (self::OBJECT_TYPES as $type) {
            $objectIds = $dbAdapter->fetchCol(
                $dbAdapter->select()->from("icinga_{$type}_var", ["{$type}_id"])
                    ->where('varname = ?', $varName)
                    ->where('property_uuid IS NULL')
            );
            if (empty($objectIds)) {
                continue;
            }

            $attachedIds = array_flip($dbAdapter->fetchCol(
                $dbAdapter->select()->from(['io' => "icinga_{$type}"], ['id'])
                    ->join(['iop' => "icinga_{$type}_property"], "iop.{$type}_uuid = io.uuid", [])
                    ->where('iop.property_uuid = ?', $quotedUuid)
            ));

            foreach ($objectIds as $objectId) {
                $objectId = (int) $objectId;
                $ids = $this->listObjectAndAncestorIds($type, $objectId);
                if (empty(array_intersect_key(array_flip($ids), $attachedIds))) {
                    $unclear[] = $type . " '" . $dbAdapter->fetchOne(
                        $dbAdapter->select()->from("icinga_{$type}", ['object_name'])->where('id = ?', $objectId)
                    ) . "'";
                } else {
                    $objects[$type][] = $objectId;
                }
            }
        }

        if (! empty($unclear)) {
            $shown = implode(', ', array_slice($unclear, 0, 5)) . (count($unclear) > 5 ? ', ...' : '');

            return count($unclear) === 1
                ? "the value on $shown isn't linked to its property and doesn't get it from any template"
                : count($unclear) . " values aren't linked to its property and don't get it from any"
                    . " template, on $shown";
        }

        return $objects;
    }

    /**
     * Link values to their property
     *
     * Must run in the same transaction that deletes the datafields.
     *
     * @param array $valuesToLink As ['datafield id' => ['varname' => ..., 'uuid' => raw bytes,
     *                            'objects' => ['type' => [object ids]]]]
     *
     * @return void
     */
    private function linkValues(array $valuesToLink): void
    {
        $dbAdapter = $this->db()->getDbAdapter();
        foreach ($valuesToLink as $values) {
            $quotedUuid = DbUtil::quoteBinaryCompat($values['uuid'], $dbAdapter);
            foreach ($values['objects'] as $type => $objectIds) {
                $dbAdapter->update(
                    "icinga_{$type}_var",
                    ['property_uuid' => $quotedUuid],
                    $dbAdapter->quoteInto('varname = ?', $values['varname'])
                    . $dbAdapter->quoteInto(" AND {$type}_id IN (?)", $objectIds)
                    . ' AND property_uuid IS NULL'
                );
            }
        }
    }

    /**
     * Compare a datafield with the property that has its name
     *
     * @param object $row      A datafield row from the migration query
     * @param array  $property The existing property with the same name
     *
     * @return ?string Why they differ, or null when the property is a faithful migration
     */
    private function findMismatch(object $row, array $property): ?string
    {
        $expected = $this->buildCustomProperty($row);
        if (isset($expected['missing_datalist_id'])) {
            return "its Data List with ID {$expected['missing_datalist_id']} no longer exists";
        }

        if ($expected['value_type'] !== $property['value_type']) {
            return "its property is a '{$property['value_type']}' but the datafield would migrate"
                . " as '{$expected['value_type']}'";
        }

        if (isset($expected['item_type']) && $this->fetchItemType($property['uuid']) !== $expected['item_type']) {
            return 'its property holds a different kind of items';
        }

        if (str_starts_with($expected['value_type'], 'datalist-')) {
            $expectedList = isset($expected['datalist_uuid'])
                ? DbUtil::binaryResult($expected['datalist_uuid'])
                : null;

            $linkedList = $this->fetchLinkedListUuid($property['uuid']);
            if ($expectedList === null && $linkedList !== null) {
                // Without a list ID the migration links no list, so this one came from elsewhere
                return 'it has no Data List set but its property uses one';
            }

            if ($expectedList !== null && $linkedList === null) {
                return 'it uses a Data List but its property has none';
            }

            if ($linkedList !== $expectedList) {
                return 'its property uses a different Data List';
            }
        }

        return $this->findMissingBinding($row->id, $property['uuid']);
    }

    /**
     * Get the item type of a property, if it has one
     *
     * @param string $propertyUuid As raw bytes
     *
     * @return ?string
     */
    private function fetchItemType(string $propertyUuid): ?string
    {
        $dbAdapter = $this->db()->getDbAdapter();
        $query = $dbAdapter->select()->from('director_property', ['value_type'])
            ->where('parent_uuid = ?', DbUtil::quoteBinaryCompat($propertyUuid, $dbAdapter));
        $itemType = $dbAdapter->fetchOne($query);

        return $itemType === false ? null : $itemType;
    }

    /**
     * Get the uuid of the datalist a property is linked to, if any
     *
     * @param string $propertyUuid As raw bytes
     *
     * @return ?string
     */
    private function fetchLinkedListUuid(string $propertyUuid): ?string
    {
        $dbAdapter = $this->db()->getDbAdapter();
        $query = $dbAdapter->select()->from('director_property_datalist', ['list_uuid'])
            ->where('property_uuid = ?', DbUtil::quoteBinaryCompat($propertyUuid, $dbAdapter));
        $listUuid = DbUtil::binaryResult($dbAdapter->fetchOne($query));

        return $listUuid === false ? null : $listUuid;
    }

    /**
     * Check every legacy binding of a datafield was carried over to the property
     *
     * The required flag isn't compared. The migration copies it as is, so a different one
     * means someone changed it on the property later, and that newer choice wins.
     *
     * @param int    $datafieldId
     * @param string $propertyUuid As raw bytes
     *
     * @return ?string Why a binding is missing, or null when all of them are there
     */
    private function findMissingBinding(int $datafieldId, string $propertyUuid): ?string
    {
        $carriedOver = $this->fetchPropertyBindings($propertyUuid);
        foreach ($this->fetchLegacyBindings($datafieldId) as $binding) {
            if (! isset($carriedOver[$binding['type']][Uuid::fromBytes($binding['uuid'])->toString()])) {
                return "its {$binding['type']} binding on '{$binding['object_name']}' was not carried over"
                    . ' to the property';
            }
        }

        return null;
    }

    /**
     * Get the required flag of every object binding a property has
     *
     * @param string $propertyUuid As raw bytes
     *
     * @return array As ['type' => ['object uuid' => 'y' or 'n']]
     */
    private function fetchPropertyBindings(string $propertyUuid): array
    {
        if (isset($this->propertyBindings[$propertyUuid])) {
            return $this->propertyBindings[$propertyUuid];
        }

        $dbAdapter = $this->db()->getDbAdapter();
        $quotedUuid = DbUtil::quoteBinaryCompat($propertyUuid, $dbAdapter);
        $bindings = [];
        foreach (self::OBJECT_TYPES as $type) {
            $query = $dbAdapter->select()
                ->from("icinga_{$type}_property", ["{$type}_uuid", 'required'])
                ->where('property_uuid = ?', $quotedUuid);

            foreach ($dbAdapter->fetchAll($query, fetchMode: PDO::FETCH_ASSOC) as $row) {
                $row = DbUtil::normalizeRow($row);
                $bindings[$type][Uuid::fromBytes($row["{$type}_uuid"])->toString()] = $row['required'];
            }
        }

        $this->propertyBindings[$propertyUuid] = $bindings;

        return $bindings;
    }
}
