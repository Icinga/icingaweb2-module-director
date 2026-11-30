<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Objects;

use Icinga\Module\Director\CustomVariable\PropertyDetachmentCleaner;
use Icinga\Module\Director\Db;
use Icinga\Module\Director\Db\DbUtil;
use Icinga\Module\Director\Objects\DirectorDatafield;
use Icinga\Module\Director\Objects\DirectorDatafieldCategory;
use Icinga\Module\Director\Objects\DirectorDatalist;
use Icinga\Module\Director\Objects\IcingaCommand;
use Icinga\Module\Director\Objects\IcingaCommandField;
use Icinga\Module\Director\Objects\IcingaHost;
use Icinga\Module\Director\Objects\IcingaHostField;
use Icinga\Module\Director\Test\BaseTestCase;
use PDOException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Tests\Icinga\Module\Director\Lib\Objects\TestableMigrateCommand;
use Zend_Db_Exception;
use Zend_Db_Statement_Exception;

class MigrateCommandTest extends BaseTestCase
{
    private const PREFIX = '___TEST___';

    // Migratable datafield varnames
    private const VAR_ENV            = self::PREFIX . 'env';

    private const VAR_HTTP_VHOSTS    = self::PREFIX . 'http_vhosts';

    private const VAR_CHECK_INTERVAL = self::PREFIX . 'check_interval';

    private const VAR_ENV_CHOICES    = self::PREFIX . 'env_choices';

    private const VAR_ENV_SUGGEST    = self::PREFIX . 'env_suggest';

    private const VAR_ENV_CHOICES_DEFAULT_BEHAVIOR = self::PREFIX . 'env_choices_default_behavior';

    private const VAR_ENV_CHOICES_NO_DATA_TYPE = self::PREFIX . 'env_choices_no_data_type';

    // Non-migratable datafield varnames
    private const VAR_SQL_QUERY    = self::PREFIX . 'sql_query_field';

    // Migratable, category must carry over to the new property
    private const VAR_CATEGORIZED  = self::PREFIX . 'categorized_field';

    // Migratable as 'sensitive' (legacy hidden-visibility string)
    private const VAR_HIDDEN       = self::PREFIX . 'snmp_community';

    private const VAR_DUP          = self::PREFIX . 'notification_email';

    private const VAR_TIME_FIELD = self::PREFIX . 'time_field';

    // Case-only duplicate pair (skip both, since key_name is case-insensitive)
    private const VAR_CASE_DUP_LOWER = self::PREFIX . 'region';

    private const VAR_CASE_DUP_UPPER = self::PREFIX . 'Region';

    // Collides with a pre-existing property that only differs in case
    private const VAR_CASE_EXISTING = self::PREFIX . 'Datacenter';

    private const LIST_NAME = self::PREFIX . 'migrate_list';

    private const OTHER_LIST_NAME = self::PREFIX . 'other_list';

    private const CAT_NAME  = self::PREFIX . 'migrate_category';

    private const HOST_NAME = self::PREFIX . 'binding_host';

    // A host importing the binding template
    private const NODE_NAME = self::PREFIX . 'web01';

    // A template that imports the binding template, for a Dictionary to build on
    private const MEMBER_NAME = self::PREFIX . 'vhost_member';

    private const COMMAND_NAME = self::PREFIX . 'check_http';

    private const COMMAND_TEMPLATE_NAME = self::PREFIX . 'http_base';

    // Dictionary datafield, never migrated
    private const VAR_DICT = self::PREFIX . 'http_vhost_list';

    // Data List datafield without a list ID, like a basket import whose list was missing
    private const VAR_OS_FAMILY = self::PREFIX . 'os_family';

    // A Data List ID no list has, like one deleted straight in the database
    private const MISSING_LIST_ID = 2147480000;

    private const MIGRATABLE = [
        self::VAR_ENV,
        self::VAR_HTTP_VHOSTS,
        self::VAR_CHECK_INTERVAL,
        self::VAR_ENV_CHOICES,
        self::VAR_ENV_SUGGEST,
        self::VAR_HIDDEN,
        self::VAR_ENV_CHOICES_DEFAULT_BEHAVIOR,
        self::VAR_ENV_CHOICES_NO_DATA_TYPE,
        self::VAR_CATEGORIZED,
    ];

    private const ALL_TEST_VARS = [
        self::VAR_ENV,
        self::VAR_HTTP_VHOSTS,
        self::VAR_CHECK_INTERVAL,
        self::VAR_ENV_CHOICES,
        self::VAR_ENV_SUGGEST,
        self::VAR_ENV_CHOICES_DEFAULT_BEHAVIOR,
        self::VAR_ENV_CHOICES_NO_DATA_TYPE,
        self::VAR_SQL_QUERY,
        self::VAR_CATEGORIZED,
        self::VAR_HIDDEN,
        self::VAR_DUP,
        self::VAR_TIME_FIELD,
        self::VAR_CASE_DUP_LOWER,
        self::VAR_CASE_DUP_UPPER,
        self::VAR_CASE_EXISTING,
        self::PREFIX . 'tls_cert_path',
        self::PREFIX . 'tls_key_path',
        self::VAR_DICT,
        self::VAR_OS_FAMILY,
    ];

    public function testDryRunPrintsWhatWouldMigrateWithoutWriting(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db, ['--dry-run']);
        $output = $cmd->runDatafields();

        foreach (self::MIGRATABLE as $varname) {
            $this->assertStringContainsString(
                $varname,
                $output,
                "Dry-run output must list '$varname' as migratable"
            );
        }

        $dba = $db->getDbAdapter();
        foreach (self::MIGRATABLE as $varname) {
            $count = $dba->fetchOne(
                $dba->select()->from('director_property', ['cnt' => 'COUNT(*)'])->where('key_name = ?', $varname)
            );

            $this->assertEquals(0, (int) $count, "Dry-run must not create director_property for '$varname'");
        }
    }

    public function testLiveMigrationCreatesDirectorPropertyRows(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        foreach (self::MIGRATABLE as $varname) {
            $count = $dba->fetchOne(
                $dba->select()->from('director_property', ['cnt' => 'COUNT(*)'])->where('key_name = ?', $varname)
            );
            $this->assertEquals(1, (int) $count, "Migration must create director_property for '$varname'");
        }
    }

    public function testArrayDatafieldMigratesAsDynamicArray(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $row = $dba->fetchRow(
            $dba->select()->from('director_property', ['value_type'])->where('key_name = ?', self::VAR_HTTP_VHOSTS)
        );

        $this->assertNotFalse($row, 'http_vhosts property must be created');
        $this->assertEquals('dynamic-array', $row->value_type);
    }

    public function testDatalistStrictMigratesCorrectly(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $row = $dba->fetchRow(
            $dba->select()->from('director_property', ['value_type'])->where('key_name = ?', self::VAR_ENV_CHOICES)
        );

        $this->assertNotFalse($row, 'env_choices property must be created');
        $this->assertEquals('datalist-strict', $row->value_type);
    }

    public function testDatalistNonStrictMigratesCorrectly(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $row = $dba->fetchRow(
            $dba->select()->from('director_property', ['value_type'])->where('key_name = ?', self::VAR_ENV_SUGGEST)
        );

        $this->assertNotFalse($row, 'env_suggest property must be created');
        $this->assertEquals('datalist-non-strict', $row->value_type);
    }

    public function testDatalistWithoutExplicitBehaviorDefaultsToStrict(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $row = $dba->fetchRow(
            $dba->select()->from('director_property', ['value_type'])
                ->where('key_name = ?', self::VAR_ENV_CHOICES_DEFAULT_BEHAVIOR)
        );

        $this->assertNotFalse($row, 'env_choices_default_behavior property must be created');
        $this->assertEquals(
            'datalist-strict',
            $row->value_type,
            'a datalist datafield with no explicit "behavior" setting must migrate as strict, '
            . 'matching DataTypeDatalist\'s own default'
        );
    }

    public function testDatalistWithoutDataTypeSettingMigratesAsString(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $property = $dba->fetchRow(
            $dba->select()->from('director_property', ['uuid'])
                ->where('key_name = ?', self::VAR_ENV_CHOICES_NO_DATA_TYPE)
        );
        $this->assertNotFalse($property, 'env_choices_no_data_type property must be created');

        $itemValueType = $dba->fetchOne(
            $dba->select()->from('director_property', ['value_type'])
                ->where(
                    'parent_uuid = ?',
                    DbUtil::quoteBinaryCompat(DbUtil::binaryResult($property->uuid), $dba)
                )
        );

        $this->assertEquals(
            'string',
            $itemValueType,
            'a datalist datafield with no "data_type" setting must migrate its item type as string, '
            . 'not warn or abort'
        );
    }

    public function testDatalistStrictMigrationLinksDatalist(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $property = $dba->fetchRow(
            $dba->select()->from('director_property', ['uuid'])->where('key_name = ?', self::VAR_ENV_CHOICES)
        );
        $this->assertNotFalse($property, 'env_choices property must be created');

        $linkedListName = $dba->fetchOne(
            $dba->select()->from(['dd' => 'director_datalist'], ['list_name'])
                ->join(['dpdl' => 'director_property_datalist'], 'dpdl.list_uuid = dd.uuid', [])
                ->where(
                    'dpdl.property_uuid = ?',
                    DbUtil::quoteBinaryCompat(DbUtil::binaryResult($property->uuid), $dba)
                )
        );

        $this->assertEquals(
            self::LIST_NAME,
            $linkedListName,
            'migrating a legacy datalist-strict datafield must link the new property to its datalist'
        );
    }

    public function testDeleteOptionRemovesMigratedDatafields(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db, ['--delete']);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        foreach (self::MIGRATABLE as $varname) {
            $dfCount = $dba->fetchOne(
                $dba->select()->from('director_datafield', ['cnt' => 'COUNT(*)'])->where('varname = ?', $varname)
            );
            $this->assertEquals(0, (int) $dfCount, "--delete must remove director_datafield for '$varname'");

            $propCount = $dba->fetchOne(
                $dba->select()->from('director_property', ['cnt' => 'COUNT(*)'])->where('key_name = ?', $varname)
            );
            $this->assertEquals(1, (int) $propCount, "director_property must survive --delete for '$varname'");
        }
    }

    public function testDeleteIsSkippedOnDryRun(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db, ['--dry-run', '--delete']);
        $output = $cmd->runDatafields();

        $this->assertStringContainsString(
            'would be migrated and deleted',
            $output,
            '--dry-run --delete must report the pending deletion in future tense'
        );
        $this->assertStringNotContainsString(
            'have been migrated and deleted',
            $output,
            '--dry-run --delete must not claim datafields were already deleted'
        );

        $dba = $db->getDbAdapter();
        foreach (self::MIGRATABLE as $varname) {
            $count = $dba->fetchOne(
                $dba->select()->from('director_datafield', ['cnt' => 'COUNT(*)'])->where('varname = ?', $varname)
            );

            $this->assertEquals(
                1,
                (int) $count,
                "--dry-run --delete must not remove director_datafield for '$varname'"
            );
        }
    }

    public function testCategorizedDatafieldMigratesWithCategory(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $property = $dba->fetchRow(
            $dba->select()->from('director_property', ['category_id'])
                ->where('key_name = ?', self::VAR_CATEGORIZED)
        );
        $this->assertNotFalse($property, 'categorized_field property must be created');

        $category = DirectorDatafieldCategory::load(self::CAT_NAME, $db);
        $this->assertEquals(
            $category->get('id'),
            $property->category_id,
            'migrating a categorized datafield must carry its category_id over'
        );
    }

    public function testHiddenStringFieldMigratesAsSensitive(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $row = $dba->fetchRow(
            $dba->select()->from('director_property', ['value_type'])->where('key_name = ?', self::VAR_HIDDEN)
        );

        $this->assertNotFalse($row, 'snmp_community property must be created');
        $this->assertEquals(
            'sensitive',
            $row->value_type,
            'a legacy string datafield with visibility=hidden must migrate as the sensitive value type'
        );
    }

    public function testUnsupportedTypeIsSkipped(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $count = $dba->fetchOne(
            $dba->select()->from('director_property', ['cnt' => 'COUNT(*)'])->where('key_name = ?', self::VAR_SQL_QUERY)
        );
        $this->assertEquals(0, (int) $count, 'SqlQuery datafield must not be migrated (unsupported type)');
    }

    public function testUnsupportedTimeTypeIsSkippedEvenWithoutVerbose(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $count = $dba->fetchOne(
            $dba->select()
                ->from('director_property', ['cnt' => 'COUNT(*)'])
                ->where('key_name = ?', self::VAR_TIME_FIELD)
        );
        $this->assertEquals(0, (int) $count);
    }

    public function testTotalMigratedCountExcludesUnsupportedTypes(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db);
        $output = $cmd->runDatafields();

        $expectedMigrated = count(self::MIGRATABLE);
        $this->assertStringContainsString(
            "Total number of datafields migrated: $expectedMigrated\n",
            $output,
            'the migrated count must not include datafields with an unsupported type that were skipped'
        );
    }

    public function testTotalMigratedCountExcludesAFieldHeldBackByAFilter(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $this->createHostFieldBinding($db);

        $totalDatafields = count(DirectorDatafield::loadAll($db));
        $expectedMigrated = count(self::MIGRATABLE) - 1; // VAR_ENV is held back by its filter
        $expectedSkipped = $totalDatafields - $expectedMigrated;

        $cmd = new TestableMigrateCommand($db);
        $output = $cmd->runDatafields();

        $this->assertStringContainsString(
            "Total number of datafields migrated: $expectedMigrated\n",
            $output,
            'a field held back by a filter must not be counted as migrated'
        );
        $this->assertStringContainsString(
            "Total number of datafields skipped: $expectedSkipped\n",
            $output,
            'a field held back by a filter must count towards skipped, not migrated'
        );
    }

    public function testSummaryCountsAFieldHeldBackByAFilterAsSkipped(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $this->createHostFieldBinding($db);

        $totalDatafields = count(DirectorDatafield::loadAll($db));
        $expectedMigrated = count(self::MIGRATABLE) - 1; // VAR_ENV is held back by its filter
        $expectedSkipped = $totalDatafields - $expectedMigrated;

        $cmd = new class ($db) extends TestableMigrateCommand {
            public function runSummary(): string
            {
                ob_start();
                $this->summaryAction();

                return (string) ob_get_clean();
            }
        };

        $output = $cmd->runSummary();

        $this->assertStringContainsString(
            "Total number of datafields that will be migrated: $expectedMigrated\n",
            $output,
            'summary must not count a field held back by a filter as migrated'
        );
        $this->assertStringContainsString(
            "Total number of datafields that will be skipped: $expectedSkipped\n",
            $output,
            'summary must count a field held back by a filter as skipped'
        );
        $this->assertStringNotContainsString(
            "has a var_filter set",
            $output,
            'summary already lists why fields are skipped, the migrate classifier must not repeat it'
        );
    }

    public function testSkippedCountStaysCorrectAfterDelete(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $totalBefore = count(DirectorDatafield::loadAll($db));
        $expectedMigrated = count(self::MIGRATABLE);
        $expectedSkipped = $totalBefore - $expectedMigrated;

        $cmd = new TestableMigrateCommand($db, ['--delete']);
        $output = $cmd->runDatafields();

        $this->assertStringContainsString(
            "Total number of datafields skipped: $expectedSkipped\n",
            $output,
            '--delete must not shrink the skipped count by counting datafields after they were removed'
        );
    }

    public function testMigrateDatafieldsRollsBackOnMidLoopFailure(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $dba = $db->getDbAdapter();

        $sharedUuid = Uuid::uuid4()->getBytes();
        $customProperties = [
            self::PREFIX . 'tls_cert_path' => [
                'datafield_id' => 90001,
                'uuid'         => $sharedUuid,
                'key_name'     => self::PREFIX . 'tls_cert_path',
                'label'        => null,
                'description'  => null,
                'category_id'  => null,
                'value_type'   => 'string',
            ],
            self::PREFIX . 'tls_key_path' => [
                'datafield_id' => 90002,
                'uuid'         => $sharedUuid,
                'key_name'     => self::PREFIX . 'tls_key_path',
                'label'        => null,
                'description'  => null,
                'category_id'  => null,
                'value_type'   => 'string',
            ],
        ];

        $cmd = new TestableMigrateCommand($db);

        try {
            self::callMethod($cmd, 'migrateDatafields', [$customProperties, false]);
            $this->fail('Expected an exception from the duplicate uuid on the second insert');
        } catch (\Throwable $e) {
            // expected
        }

        $this->assertFalse(
            $dba->getConnection()->inTransaction(),
            'migrateDatafields() must roll back its transaction when interrupted by an exception'
        );

        $count = $dba->fetchOne(
            $dba->select()->from('director_property', ['cnt' => 'COUNT(*)'])
                ->where('key_name = ?', self::PREFIX . 'tls_cert_path')
        );
        $this->assertEquals(
            0,
            (int) $count,
            'the first insert must be rolled back along with the failing second one'
        );
    }

    public function testDuplicateNamesAreSkipped(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $count = $dba->fetchOne(
            $dba->select()->from('director_property', ['cnt' => 'COUNT(*)'])->where('key_name = ?', self::VAR_DUP)
        );
        $this->assertEquals(0, (int) $count, 'Duplicate-named datafield must not be migrated');
    }

    public function testCaseOnlyDuplicateNamesAreBothSkipped(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        // key_name is case-insensitive in the new schema, so "region" and "Region"
        // collide there even though the legacy datafield table happily holds both.
        DirectorDatafield::create([
            'varname'  => self::VAR_CASE_DUP_LOWER,
            'caption'  => 'Region',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeString',
        ], $db)->store();

        DirectorDatafield::create([
            'varname'  => self::VAR_CASE_DUP_UPPER,
            'caption'  => 'Region (added later by someone else)',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeString',
        ], $db)->store();

        $cmd = new TestableMigrateCommand($db, ['--verbose']);
        $output = $cmd->runDatafields();

        $this->assertStringContainsString(self::VAR_CASE_DUP_LOWER, $output);
        $this->assertStringContainsString(self::VAR_CASE_DUP_UPPER, $output);

        $dba = $db->getDbAdapter();
        foreach ([self::VAR_CASE_DUP_LOWER, self::VAR_CASE_DUP_UPPER] as $varname) {
            $count = $dba->fetchOne(
                $dba->select()->from('director_property', ['cnt' => 'COUNT(*)'])->where('key_name = ?', $varname)
            );
            $this->assertEquals(0, (int) $count, "case-only duplicate '$varname' must not be migrated");
        }
    }

    public function testExistingCustomPropertyBlocksMigrationRegardlessOfCase(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        DirectorDatafield::create([
            'varname'  => self::VAR_CASE_EXISTING,
            'caption'  => 'Datacenter',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeString',
        ], $db)->store();

        // Pre-create a director_property whose key_name only differs in case
        $existingKeyName = strtolower(self::VAR_CASE_EXISTING);
        $db->insert('director_property', [
            'uuid'       => DbUtil::quoteBinaryCompat(Uuid::uuid4()->getBytes(), $db->getDbAdapter()),
            'key_name'   => $existingKeyName,
            'value_type' => 'string',
        ]);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $count = $dba->fetchOne(
            $dba->select()->from('director_property', ['cnt' => 'COUNT(*)'])->where('key_name = ?', $existingKeyName)
        );
        $this->assertEquals(
            1,
            (int) $count,
            'a legacy datafield differing only in case from an existing property must not be migrated'
        );
    }

    public function testExistingCustomPropertyBlocksMigration(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        // Pre-create a director_property with key_name matching VAR_ENV
        $db->insert('director_property', [
            'uuid'       => DbUtil::quoteBinaryCompat(Uuid::uuid4()->getBytes(), $db->getDbAdapter()),
            'key_name'   => self::VAR_ENV,
            'value_type' => 'string',
        ]);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $count = $dba->fetchOne(
            $dba->select()->from('director_property', ['cnt' => 'COUNT(*)'])->where('key_name = ?', self::VAR_ENV)
        );
        $this->assertEquals(1, (int) $count, 'Pre-existing custom property must not be duplicated by migration');
    }

    public function testObjectTemplateBindingPreservesIsRequired(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $this->createHostFieldBinding($db);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $row = $dba->fetchRow(
            $dba->select()->from(['ihp' => 'icinga_host_property'], ['required'])
                ->join(['dp' => 'director_property'], 'dp.uuid = ihp.property_uuid', [])
                ->where('dp.key_name = ?', self::VAR_CHECK_INTERVAL)
        );

        $this->assertNotFalse($row, 'icinga_host_property row must be created for the bound host');
        $this->assertEquals('n', $row->required, 'is_required must be carried over into the new required column');
    }

    public function testObjectTemplateBindingWarnsAboutUnmigratedVarFilter(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $this->createHostFieldBinding($db);

        $cmd = new TestableMigrateCommand($db);
        $output = $cmd->runDatafields();

        $this->assertStringContainsString(
            "Datafield '" . self::VAR_ENV . "' has a var_filter set for its icinga_host binding",
            $output
        );

        $dba = $db->getDbAdapter();
        $count = $dba->fetchOne(
            $dba->select()->from(['ihp' => 'icinga_host_property'], ['cnt' => 'COUNT(*)'])
                ->join(['dp' => 'director_property'], 'dp.uuid = ihp.property_uuid', [])
                ->where('dp.key_name = ?', self::VAR_ENV)
        );
        $this->assertEquals(0, (int) $count, 'a filtered binding must not be migrated by default');

        $propertyCount = $dba->fetchOne(
            $dba->select()->from('director_property', ['cnt' => 'COUNT(*)'])->where('key_name = ?', self::VAR_ENV)
        );
        $this->assertEquals(
            0,
            (int) $propertyCount,
            'a datafield with an unmigrated var_filter must not get a director_property row at all,'
            . ' or a later run with --allow-lossy-filters would find it already there and skip it'
        );
    }

    public function testAllowLossyFiltersMigratesFilteredBinding(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $this->createHostFieldBinding($db);

        $cmd = new TestableMigrateCommand($db, ['--allow-lossy-filters']);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $count = $dba->fetchOne(
            $dba->select()->from(['ihp' => 'icinga_host_property'], ['cnt' => 'COUNT(*)'])
                ->join(['dp' => 'director_property'], 'dp.uuid = ihp.property_uuid', [])
                ->where('dp.key_name = ?', self::VAR_ENV)
        );
        $this->assertEquals(1, (int) $count, '--allow-lossy-filters must migrate the binding despite its filter');
    }

    public function testDeleteKeepsDatafieldWithUnmigratedVarFilter(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $host = $this->createHostFieldBinding($db);

        $cmd = new TestableMigrateCommand($db, ['--delete']);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $dfCount = $dba->fetchOne(
            $dba->select()->from('director_datafield', ['cnt' => 'COUNT(*)'])->where('varname = ?', self::VAR_ENV)
        );
        $this->assertEquals(
            1,
            (int) $dfCount,
            '--delete must not remove a datafield that still has a var_filter binding'
        );

        $fieldCount = $dba->fetchOne(
            $dba->select()->from('icinga_host_field', ['cnt' => 'COUNT(*)'])
                ->where('host_id = ?', $host->get('id'))
                ->where('var_filter IS NOT NULL')
        );
        $this->assertEquals(
            1,
            (int) $fieldCount,
            '--delete must not remove the original filtered binding'
        );

        // check_interval has no filter, so it must still be migrated and deleted as usual
        $checkIntervalCount = $dba->fetchOne(
            $dba->select()->from('director_datafield', ['cnt' => 'COUNT(*)'])
                ->where('varname = ?', self::VAR_CHECK_INTERVAL)
        );
        $this->assertEquals(
            0,
            (int) $checkIntervalCount,
            '--delete must still remove a datafield whose bindings have no filter'
        );
    }

    public function testRetainedFilteredDatafieldCanStillBeMigratedOnALaterRun(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $this->createHostFieldBinding($db);

        // a default run leaves the filtered binding, and its datafield, untouched
        $cmd = new TestableMigrateCommand($db, ['--delete']);
        $cmd->runDatafields();

        $dba = $db->getDbAdapter();
        $dfCount = $dba->fetchOne(
            $dba->select()->from('director_datafield', ['cnt' => 'COUNT(*)'])->where('varname = ?', self::VAR_ENV)
        );
        $this->assertEquals(1, (int) $dfCount, 'the filtered datafield must survive the default run');

        // a later run with --allow-lossy-filters --delete must be able to finish the job,
        // this used to get stuck because the first run already created a director_property
        // row for it, which made prepareCustomProperties() treat it as already migrated
        $cmd = new TestableMigrateCommand($db, ['--allow-lossy-filters', '--delete']);
        $cmd->runDatafields();

        $propCount = $dba->fetchOne(
            $dba->select()->from('director_property', ['cnt' => 'COUNT(*)'])->where('key_name = ?', self::VAR_ENV)
        );
        $this->assertEquals(
            1,
            (int) $propCount,
            'a later run with --allow-lossy-filters must finally create the property'
        );

        $dfCountAfter = $dba->fetchOne(
            $dba->select()->from('director_datafield', ['cnt' => 'COUNT(*)'])->where('varname = ?', self::VAR_ENV)
        );
        $this->assertEquals(
            0,
            (int) $dfCountAfter,
            'once actually migrated, the legacy datafield must get deleted too'
        );

        $bindingCount = $dba->fetchOne(
            $dba->select()->from(['ihp' => 'icinga_host_property'], ['cnt' => 'COUNT(*)'])
                ->join(['dp' => 'director_property'], 'dp.uuid = ihp.property_uuid', [])
                ->where('dp.key_name = ?', self::VAR_ENV)
        );
        $this->assertEquals(1, (int) $bindingCount, 'the filtered binding itself must be migrated too');
    }

    public function testDryRunDeleteReportsFilteredBindingAsRetained(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $this->createHostFieldBinding($db);

        $cmd = new TestableMigrateCommand($db, ['--dry-run', '--delete', '--verbose']);
        $output = $cmd->runDatafields();

        $this->assertStringContainsString(
            'would be left untouched',
            $output,
            '--dry-run --delete must report a filtered binding as left untouched, not deletable'
        );

        $deletedSection = strstr($output, 'would be migrated and deleted:');
        $retainedSection = strstr($output, 'would be left untouched');
        $this->assertNotFalse($deletedSection);
        $this->assertNotFalse($retainedSection);
        $deletedSection = substr($deletedSection, 0, strpos($deletedSection, 'would be left untouched'));

        // match the trailing " \n" too, VAR_ENV is a substring of VAR_ENV_CHOICES and co
        $this->assertStringNotContainsString(
            self::VAR_ENV . " \n",
            $deletedSection,
            '--dry-run --delete must not list a filtered datafield among the ones it would delete'
        );
        $this->assertStringContainsString(
            self::VAR_ENV . " \n",
            $retainedSection,
            '--dry-run --delete must list the filtered datafield among the ones it would leave untouched'
        );
        $this->assertStringContainsString(
            self::VAR_CHECK_INTERVAL . " \n",
            $deletedSection,
            '--dry-run --delete must still list an unfiltered datafield among the ones it would delete'
        );
    }

    public function testObjectTemplateBindingWithoutFilterDoesNotWarn(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $this->createHostFieldBinding($db);

        $cmd = new TestableMigrateCommand($db);
        $output = $cmd->runDatafields();

        $this->assertStringNotContainsString(
            "Datafield '" . self::VAR_CHECK_INTERVAL . "' has a var_filter",
            $output
        );

        $dba = $db->getDbAdapter();
        $row = $dba->fetchRow(
            $dba->select()->from(['ihp' => 'icinga_host_property'], ['required'])
                ->join(['dp' => 'director_property'], 'dp.uuid = ihp.property_uuid', [])
                ->where('dp.key_name = ?', self::VAR_CHECK_INTERVAL)
        );

        $this->assertNotFalse($row, 'icinga_host_property row must be created for the bound host');
        $this->assertEquals('n', $row->required);
    }

    public function testMigrationStampsExistingValueWithNewPropertyUuid(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $host = $this->createHostFieldBinding($db);

        $dba = $db->getDbAdapter();
        $dba->insert('icinga_host_var', [
            'host_id'  => $host->get('id'),
            'varname'  => self::VAR_CHECK_INTERVAL,
            'varvalue' => json_encode('60'),
            'format'   => 'json',
        ]);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $propertyUuid = DbUtil::binaryResult($dba->fetchOne(
            $dba->select()->from('director_property', ['uuid'])->where('key_name = ?', self::VAR_CHECK_INTERVAL)
        ));
        $storedUuid = DbUtil::binaryResult($dba->fetchOne(
            $dba->select()->from('icinga_host_var', ['property_uuid'])
                ->where('host_id = ?', $host->get('id'))
                ->where('varname = ?', self::VAR_CHECK_INTERVAL)
        ));

        $this->assertEquals(
            $propertyUuid,
            $storedUuid,
            'migration must stamp a pre-existing stored value with the new property UUID, so'
            . ' detaching the property later can find it'
        );
    }

    public function testFilteredBindingLeavesExistingValueUnstamped(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $host = $this->createHostFieldBinding($db);

        $dba = $db->getDbAdapter();
        $dba->insert('icinga_host_var', [
            'host_id'  => $host->get('id'),
            'varname'  => self::VAR_ENV,
            'varvalue' => json_encode('production'),
            'format'   => 'json',
        ]);

        $cmd = new TestableMigrateCommand($db);
        $cmd->runDatafields();

        $storedUuid = $dba->fetchOne(
            $dba->select()->from('icinga_host_var', ['property_uuid'])
                ->where('host_id = ?', $host->get('id'))
                ->where('varname = ?', self::VAR_ENV)
        );

        $this->assertNull(
            $storedUuid,
            'a value whose only binding was left filtered and unmigrated must not be stamped yet'
        );
    }

    public function testDatafieldsPointsAtCleanupAfterAPlainMigration(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $dryRun = (new TestableMigrateCommand($db, ['--dry-run']))->runDatafields();
        $this->assertStringNotContainsString('migrate cleanupDatafields', $dryRun);

        $output = (new TestableMigrateCommand($db))->runDatafields();
        $this->assertStringContainsString('migrate cleanupDatafields', $output);
    }

    public function testDatafieldsDoesNotPointAtCleanupWithDeleteOrWhenNothingMigrated(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $withDelete = (new TestableMigrateCommand($db, ['--delete']))->runDatafields();
        $this->assertStringNotContainsString('migrate cleanupDatafields', $withDelete);

        // Everything is migrated and deleted by now, so a rerun has nothing to do
        $again = (new TestableMigrateCommand($db))->runDatafields();
        $this->assertStringNotContainsString('migrate cleanupDatafields', $again);
    }

    public function testDatafieldsPointsAtCleanupWhenFieldsWereMigratedEarlier(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db);

        // Nothing new to migrate, but the leftovers from the earlier run are still there
        $dryRun = (new TestableMigrateCommand($db, ['--dry-run', '--delete']))->runDatafields();
        $this->assertStringContainsString('migrate cleanupDatafields', $dryRun);

        $withDelete = (new TestableMigrateCommand($db, ['--delete']))->runDatafields();
        $this->assertStringContainsString('Total number of datafields migrated: 0', $withDelete);
        $this->assertStringContainsString('migrate cleanupDatafields', $withDelete);
    }

    public function testCleanupDeletesDatafieldsMigratedEarlier(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db);

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        foreach (self::MIGRATABLE as $varname) {
            $this->assertFalse($this->datafieldExists($db, $varname), "Cleanup must remove datafield '$varname'");
            $this->assertTrue($this->propertyExists($db, $varname), "Cleanup must keep property '$varname'");
        }

        $this->assertStringContainsString(
            'Total number of migrated datafields deleted: ' . count(self::MIGRATABLE),
            $output
        );
        $this->assertStringContainsString('Total number of datafields kept because of a conflict: 0', $output);
    }

    public function testCleanupKeepsDatafieldsThatCanNotBeMigrated(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db);

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertTrue($this->datafieldExists($db, self::VAR_SQL_QUERY), 'Unsupported type must stay');
        $this->assertTrue($this->datafieldExists($db, self::VAR_DUP), 'Duplicate names must stay');
        $this->assertStringNotContainsString("Keeping datafield '" . self::VAR_SQL_QUERY . "'", $output);
        $this->assertStringNotContainsString("Keeping datafield '" . self::VAR_DUP . "'", $output);
        $this->assertStringContainsString('Total number of datafields kept because of a conflict: 0', $output);
    }

    public function testCleanupDryRunWritesNothing(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db);

        $output = (new TestableMigrateCommand($db, ['--dry-run', '--verbose']))->runCleanupDatafields();

        $this->assertStringContainsString(
            'Total number of migrated datafields that would be deleted: ' . count(self::MIGRATABLE),
            $output
        );
        $this->assertStringContainsString(
            'Total number of datafields that would be kept because of a conflict: 0',
            $output
        );
        $this->assertStringContainsString("[*] Would delete datafield '" . self::VAR_ENV . "'", $output);
        $this->assertStringNotContainsString('[+] Deleted', $output);

        foreach (self::MIGRATABLE as $varname) {
            $this->assertTrue($this->datafieldExists($db, $varname), "Dry run must keep datafield '$varname'");
        }
    }

    public function testCleanupVerboseListsDeletedDatafields(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db);

        $output = (new TestableMigrateCommand($db, ['--verbose']))->runCleanupDatafields();

        $this->assertStringContainsString("[+] Deleted datafield '" . self::VAR_ENV . "'", $output);
    }

    public function testCleanupListsNothingWithoutVerbose(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db);

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertStringNotContainsString('[+] Deleted', $output);
    }

    public function testCleanupRemovesTheLegacyBindingsOfDeletedDatafields(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);
        $dba = $db->getDbAdapter();
        $before = $this->hostFieldCount($db);

        (new TestableMigrateCommand($db))->runCleanupDatafields();

        $after = $this->hostFieldCount($db);
        $this->assertSame(2, $before);
        $this->assertSame(0, $after, 'The legacy bindings must go together with their datafields');
        $this->assertSame(2, $this->hostPropertyCount($db), 'The new bindings must stay');
    }

    public function testCleanupKeepsDatafieldWhenABindingWasNotCarriedOver(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);

        // Drop the new binding of one field, as if it never got migrated
        $dba = $db->getDbAdapter();
        $dba->delete(
            'icinga_host_property',
            'property_uuid IN (SELECT uuid FROM director_property WHERE key_name = '
            . $dba->quote(self::VAR_CHECK_INTERVAL) . ')'
        );

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertStringContainsString(
            "Keeping datafield '" . self::VAR_CHECK_INTERVAL . "', its host binding on '" . self::HOST_NAME
            . "' was not carried over to the property",
            $output
        );
        $this->assertTrue($this->datafieldExists($db, self::VAR_CHECK_INTERVAL));
        $this->assertFalse($this->datafieldExists($db, self::VAR_ENV), 'Datafields that are fine must still go');
    }

    public function testCleanupDeletesDatafieldWhenOnlyTheRequiredFlagDiffers(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);

        // The legacy binding of the check interval is optional, make the new one mandatory
        $dba = $db->getDbAdapter();
        $propertyFilter = 'property_uuid IN (SELECT uuid FROM director_property WHERE key_name = '
            . $dba->quote(self::VAR_CHECK_INTERVAL) . ')';
        $dba->update('icinga_host_property', ['required' => 'y'], $propertyFilter);

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertStringNotContainsString('Keeping', $output);
        $this->assertStringContainsString(
            "[i] Datafield '" . self::VAR_CHECK_INTERVAL . "' is optional on host '" . self::HOST_NAME
            . "' but its property is required, the property's setting is kept",
            $output
        );
        $this->assertStringNotContainsString(
            "[i] Datafield '" . self::VAR_ENV . "'",
            $output,
            'Only bindings with a changed flag are reported'
        );
        $this->assertFalse($this->datafieldExists($db, self::VAR_CHECK_INTERVAL));
        $this->assertSame(
            'y',
            $dba->fetchOne($dba->select()->from('icinga_host_property', ['required'])->where($propertyFilter)),
            'The newer flag on the property must stay as it is'
        );
    }

    public function testCleanupDryRunNoticesARequiredFieldTurningOptional(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);

        // The legacy binding of env is mandatory, someone made the new one optional later
        $dba = $db->getDbAdapter();
        $dba->update(
            'icinga_host_property',
            ['required' => 'n'],
            'property_uuid IN (SELECT uuid FROM director_property WHERE key_name = '
            . $dba->quote(self::VAR_ENV) . ')'
        );

        $output = (new TestableMigrateCommand($db, ['--dry-run']))->runCleanupDatafields();

        $this->assertStringContainsString(
            "[i] Datafield '" . self::VAR_ENV . "' is required on host '" . self::HOST_NAME
            . "' but its property is optional, the property's setting is kept",
            $output
        );
        $this->assertTrue($this->datafieldExists($db, self::VAR_ENV), 'A dry run must not delete anything');
    }

    public function testCleanupKeepsDatafieldWhenThePropertyHasADifferentType(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db);

        // A hand made property that only shares the name
        $dba = $db->getDbAdapter();
        $dba->update(
            'director_property',
            ['value_type' => 'string'],
            $dba->quoteInto('key_name = ?', self::VAR_CHECK_INTERVAL)
        );

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertStringContainsString(
            "Keeping datafield '" . self::VAR_CHECK_INTERVAL . "', its property is a 'string'"
            . " but the datafield would migrate as 'number'",
            $output
        );
        $this->assertStringContainsString('Total number of datafields kept because of a conflict: 1', $output);
        $this->assertTrue($this->datafieldExists($db, self::VAR_CHECK_INTERVAL));
    }

    public function testCleanupDryRunSaysWhyADatafieldIsKept(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db);

        $dba = $db->getDbAdapter();
        $dba->update(
            'director_property',
            ['value_type' => 'string'],
            $dba->quoteInto('key_name = ?', self::VAR_CHECK_INTERVAL)
        );

        $output = (new TestableMigrateCommand($db, ['--dry-run']))->runCleanupDatafields();

        $this->assertStringContainsString(
            "[-] Keeping datafield '" . self::VAR_CHECK_INTERVAL . "', its property is a 'string'"
            . " but the datafield would migrate as 'number'",
            $output
        );
        $this->assertStringContainsString(
            'Total number of datafields that would be kept because of a conflict: 1',
            $output
        );
    }

    public function testCleanupKeepsDatafieldWhenItsPropertyIsSpelledInAnotherCase(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db);
        $node = $this->createNode($db, false);
        $node->set('vars.' . self::VAR_HIDDEN, 'public-ro');
        $node->store();

        // Someone renamed the property, Icinga sees that as another custom variable
        $renamed = self::PREFIX . 'SNMP_Community';
        $dba = $db->getDbAdapter();
        $dba->update('director_property', ['key_name' => $renamed], $dba->quoteInto('key_name = ?', self::VAR_HIDDEN));

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertStringContainsString(
            "Keeping datafield '" . self::VAR_HIDDEN . "', its property is spelled '$renamed',"
            . ' the names must match exactly',
            $output
        );
        $this->assertTrue(
            $this->datafieldExists($db, self::VAR_HIDDEN),
            'the datafield still masks the stored value, it must stay'
        );
        $this->assertNull(
            $this->storedPropertyUuid($db, $node, self::VAR_HIDDEN),
            'the value must not get linked to a property spelled differently'
        );
        $this->assertFalse($this->datafieldExists($db, self::VAR_ENV), 'Datafields that are fine must still go');
    }

    public function testCleanupDeletesDatafieldWithAMixedCaseNameSpelledTheSame(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        DirectorDatafield::create([
            'varname'  => self::VAR_CASE_EXISTING,
            'caption'  => 'Datacenter',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeString',
        ], $db)->store();
        (new TestableMigrateCommand($db))->runDatafields();

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertStringNotContainsString("Keeping datafield '" . self::VAR_CASE_EXISTING . "'", $output);
        $this->assertFalse($this->datafieldExists($db, self::VAR_CASE_EXISTING));
    }

    public function testCleanupKeepsDatafieldLinkedToADifferentDatalist(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db);

        $other = DirectorDatalist::create(['list_name' => self::OTHER_LIST_NAME, 'owner' => 'test'], $db);
        $other->store();
        $dba = $db->getDbAdapter();
        $dba->update(
            'director_property_datalist',
            ['list_uuid' => DbUtil::quoteBinaryCompat($other->get('uuid'), $dba)],
            'property_uuid = ' . $this->quotedPropertyUuid($db, self::VAR_ENV_CHOICES)
        );

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertStringContainsString(
            "Keeping datafield '" . self::VAR_ENV_CHOICES . "', its property uses a different Data List",
            $output
        );
        $this->assertTrue($this->datafieldExists($db, self::VAR_ENV_CHOICES));
        $this->assertFalse($this->datafieldExists($db, self::VAR_ENV_SUGGEST));
    }

    public function testCleanupKeepsADataListFieldWithoutListIdWhenItsPropertyUsesAList(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $this->createOsFamilyField($db);
        (new TestableMigrateCommand($db))->runDatafields();

        // Someone picked a list on the property later
        $dba = $db->getDbAdapter();
        $listUuid = DirectorDatalist::load(self::LIST_NAME, $db)->get('uuid');
        $dba->insert('director_property_datalist', [
            'property_uuid' => $this->quotedPropertyUuid($db, self::VAR_OS_FAMILY),
            'list_uuid'     => DbUtil::quoteBinaryCompat($listUuid, $dba),
        ]);

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertStringContainsString(
            "Keeping datafield '" . self::VAR_OS_FAMILY . "', it has no Data List set but its property uses one",
            $output
        );
        $this->assertTrue($this->datafieldExists($db, self::VAR_OS_FAMILY));
        $this->assertFalse(
            $this->datafieldExists($db, self::VAR_ENV_CHOICES),
            'Datafields that are fine must still go'
        );
    }

    public function testCleanupDeletesADataListFieldWithoutListIdWhenItsPropertyHasNoListEither(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $this->createOsFamilyField($db);
        (new TestableMigrateCommand($db))->runDatafields();

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertStringNotContainsString("Keeping datafield '" . self::VAR_OS_FAMILY . "'", $output);
        $this->assertFalse($this->datafieldExists($db, self::VAR_OS_FAMILY));
    }

    public function testCleanupKeepsADataListFieldWhenItsPropertyHasNoList(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db);

        // Someone took the list off the property later
        $dba = $db->getDbAdapter();
        $dba->delete(
            'director_property_datalist',
            'property_uuid = ' . $this->quotedPropertyUuid($db, self::VAR_ENV_CHOICES)
        );

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertStringContainsString(
            "Keeping datafield '" . self::VAR_ENV_CHOICES . "', it uses a Data List but its property has none",
            $output
        );
        $this->assertTrue($this->datafieldExists($db, self::VAR_ENV_CHOICES));
    }

    public function testMigrationSkipsADataListFieldWhoseListIsGone(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $this->createOsFamilyField($db, self::MISSING_LIST_ID);

        $output = (new TestableMigrateCommand($db, ['--delete']))->runDatafields();

        $this->assertStringContainsString(
            "[-] Skipping migration of datafield '" . self::VAR_OS_FAMILY . "', its Data List with ID "
            . self::MISSING_LIST_ID . ' no longer exists',
            $output
        );
        $this->assertFalse($this->propertyExists($db, self::VAR_OS_FAMILY));
        $this->assertTrue($this->datafieldExists($db, self::VAR_OS_FAMILY));
        $this->assertTrue($this->propertyExists($db, self::VAR_ENV_CHOICES), 'Other datafields must still migrate');
    }

    public function testCleanupKeepsADataListFieldWhoseListIsGone(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $this->createOsFamilyField($db, (int) DirectorDatalist::load(self::LIST_NAME, $db)->get('id'));
        (new TestableMigrateCommand($db))->runDatafields();

        // The list got deleted straight in the database, the datafield still points at it
        $dba = $db->getDbAdapter();
        $dba->update(
            'director_datafield_setting',
            ['setting_value' => self::MISSING_LIST_ID],
            $dba->quoteInto('setting_name = ?', 'datalist_id') . $dba->quoteInto(
                ' AND datafield_id = ?',
                $dba->fetchOne(
                    $dba->select()->from('director_datafield', ['id'])->where('varname = ?', self::VAR_OS_FAMILY)
                )
            )
        );

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertStringContainsString(
            "Keeping datafield '" . self::VAR_OS_FAMILY . "', its Data List with ID " . self::MISSING_LIST_ID
            . ' no longer exists',
            $output
        );
        $this->assertTrue($this->datafieldExists($db, self::VAR_OS_FAMILY));
        $this->assertFalse(
            $this->datafieldExists($db, self::VAR_ENV_CHOICES),
            'Datafields that are fine must still go'
        );
    }

    public function testCleanupKeepsDatafieldWhenTheItemTypeDiffers(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db);

        $dba = $db->getDbAdapter();
        $dba->update(
            'director_property',
            ['value_type' => 'number'],
            'parent_uuid = ' . $this->quotedPropertyUuid($db, self::VAR_HTTP_VHOSTS)
        );

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertStringContainsString(
            "Keeping datafield '" . self::VAR_HTTP_VHOSTS . "', its property holds a different kind of items",
            $output
        );
        $this->assertTrue($this->datafieldExists($db, self::VAR_HTTP_VHOSTS));
    }

    public function testCleanupLeavesAFilteredDatafieldThatWasNeverMigrated(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $this->createHostFieldBinding($db);

        // No lossy option, so the filtered field is held back and gets no property
        (new TestableMigrateCommand($db))->runDatafields();
        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertTrue($this->datafieldExists($db, self::VAR_ENV), 'A field that was never migrated must stay');
        $this->assertFalse($this->propertyExists($db, self::VAR_ENV));
        $this->assertStringNotContainsString("'" . self::VAR_ENV . "'", $output);
        $this->assertFalse($this->datafieldExists($db, self::VAR_CHECK_INTERVAL));
    }

    public function testCleanupWarnsThatAVarFilterIsLost(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);

        $dryRun = (new TestableMigrateCommand($db, ['--dry-run']))->runCleanupDatafields();
        $this->assertStringContainsString(
            "[!] Datafield '" . self::VAR_ENV . "' has a var_filter on its icinga_host binding",
            $dryRun
        );
        $this->assertTrue($this->datafieldExists($db, self::VAR_ENV));

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();
        $this->assertStringContainsString(
            "[!] Datafield '" . self::VAR_ENV . "' has a var_filter on its icinga_host binding",
            $output
        );
        $this->assertStringNotContainsString(
            "Datafield '" . self::VAR_CHECK_INTERVAL . "' has a var_filter",
            $output,
            'Only bindings with a filter are reported'
        );
        $this->assertFalse($this->datafieldExists($db, self::VAR_ENV), 'The warning must not block the delete');
    }

    public function testCleanupWithNothingToDoPrintsZeros(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertStringContainsString('Total number of migrated datafields deleted: 0', $output);
        $this->assertStringContainsString('Total number of datafields kept because of a conflict: 0', $output);
        $this->assertTrue($this->datafieldExists($db, self::VAR_ENV));
    }

    public function testCleanupTwiceMakesTheSecondRunANoOp(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db);

        (new TestableMigrateCommand($db))->runCleanupDatafields();
        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertStringContainsString('Total number of migrated datafields deleted: 0', $output);
        $this->assertStringContainsString('Total number of datafields kept because of a conflict: 0', $output);
    }

    public function testCleanupRollsBackWhenTheDeleteFailsHalfway(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);
        $dba = $db->getDbAdapter();

        // A table pointing at one datafield makes the final delete fail, after the bindings are gone.
        // MySQL quietly ignores a foreign key written next to the column, so it has its own line.
        $idType = $db->isPgsql() ? 'integer' : 'INT(10) UNSIGNED';
        $dba->query(
            "CREATE TABLE director_cleanup_blocker (datafield_id $idType NOT NULL,"
            . ' FOREIGN KEY (datafield_id) REFERENCES director_datafield (id))'
        );

        try {
            $dba->insert('director_cleanup_blocker', [
                'datafield_id' => $dba->fetchOne(
                    $dba->select()->from('director_datafield', ['id'])
                        ->where('varname = ?', self::VAR_CHECK_INTERVAL)
                ),
            ]);

            try {
                (new TestableMigrateCommand($db))->runCleanupDatafields();
                $this->fail('Expected the delete to fail on the blocking row');
            } catch (Zend_Db_Exception $e) {
                // Expected, the blocking row stops the delete
            }

            $this->assertFalse($dba->getConnection()->inTransaction(), 'The transaction must be rolled back');
            foreach (self::MIGRATABLE as $varname) {
                $this->assertTrue($this->datafieldExists($db, $varname), "Datafield '$varname' must survive");
            }

            $count = $this->hostFieldCount($db);
            $this->assertSame(2, $count, 'Bindings deleted before the failure must be restored');
        } finally {
            $dba->query('DROP TABLE director_cleanup_blocker');
        }
    }

    public function testCleanupLinksAValueOfADataListField(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->createAllFixtures($db);
        $template = $this->createHostFieldBinding($db);
        $dba = $db->getDbAdapter();
        IcingaHostField::create([
            'host_id'      => $template->get('id'),
            'datafield_id' => $dba->fetchOne(
                $dba->select()->from('director_datafield', ['id'])->where('varname = ?', self::VAR_ENV_CHOICES)
            ),
            'is_required'  => 'n',
        ], $db)->store();
        (new TestableMigrateCommand($db, ['--allow-lossy-filters']))->runDatafields();

        // The Data List check reads the property uuid too, the value must still get the real one
        $node = $this->createNode($db, true);
        $node->set('vars.' . self::VAR_ENV_CHOICES, 'production');
        $node->store();

        (new TestableMigrateCommand($db))->runCleanupDatafields();

        $propertyUuid = DbUtil::binaryResult($dba->fetchOne(
            $dba->select()->from('director_property', ['uuid'])->where('key_name = ?', self::VAR_ENV_CHOICES)
        ));
        $this->assertFalse($this->datafieldExists($db, self::VAR_ENV_CHOICES));
        $this->assertSame(
            bin2hex($propertyUuid),
            bin2hex((string) $this->storedPropertyUuid($db, $node, self::VAR_ENV_CHOICES))
        );
    }

    public function testCleanupLinksAValueSavedAfterTheMigrationSoDetachRemovesIt(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);
        $node = $this->createNode($db, true);

        // Same as "host set --vars.*", it stores the value without a property link
        $node->set('vars.' . self::VAR_CHECK_INTERVAL, '120');
        $node->store();
        $this->assertNull(
            $this->storedPropertyUuid($db, $node, self::VAR_CHECK_INTERVAL),
            'a value saved through the CLI after the migration starts out unlinked'
        );

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertFalse($this->datafieldExists($db, self::VAR_CHECK_INTERVAL));
        $this->assertStringContainsString(
            "[i] Linking 1 stored value of '" . self::VAR_CHECK_INTERVAL . "' to its property",
            $output
        );
        $quotedUuid = $this->quotedPropertyUuid($db, self::VAR_CHECK_INTERVAL);
        $propertyUuid = DbUtil::binaryResult($db->getDbAdapter()->fetchOne(
            $db->getDbAdapter()->select()->from('director_property', ['uuid'])
                ->where('key_name = ?', self::VAR_CHECK_INTERVAL)
        ));
        $this->assertEquals(
            $propertyUuid,
            $this->storedPropertyUuid($db, $node, self::VAR_CHECK_INTERVAL),
            'cleanup must link the value before it deletes the datafield'
        );

        // Detach the property from the template, the way the custom variables form does it
        $template = IcingaHost::load(self::HOST_NAME, $db);
        $dba = $db->getDbAdapter();
        $dba->delete(
            'icinga_host_property',
            $dba->quoteInto('property_uuid = ?', $quotedUuid)
            . $dba->quoteInto(
                ' AND host_uuid = ?',
                DbUtil::quoteBinaryCompat(DbUtil::binaryResult($template->get('uuid')), $dba)
            )
        );
        PropertyDetachmentCleaner::removeStaleValues($template, [$quotedUuid], $db);

        $this->assertFalse(
            $this->storedValueExists($db, $node, self::VAR_CHECK_INTERVAL),
            'detaching the property must remove the value once it was linked by the cleanup'
        );
    }

    public function testCleanupKeepsDatafieldWhenAValueCanNotBeMatchedToItsProperty(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);

        // This host doesn't import the template, so nothing gives it the property
        $node = $this->createNode($db, false);
        $node->set('vars.' . self::VAR_CHECK_INTERVAL, '120');
        $node->store();

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertTrue($this->datafieldExists($db, self::VAR_CHECK_INTERVAL));
        $this->assertStringContainsString(
            "[-] Keeping datafield '" . self::VAR_CHECK_INTERVAL . "', the value on host '" . self::NODE_NAME
            . "' isn't linked to its property",
            $output
        );
        $this->assertNull($this->storedPropertyUuid($db, $node, self::VAR_CHECK_INTERVAL));
    }

    public function testCleanupDryRunDoesNotLinkValues(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);
        $node = $this->createNode($db, true);
        $node->set('vars.' . self::VAR_CHECK_INTERVAL, '120');
        $node->store();

        $output = (new TestableMigrateCommand($db, ['--dry-run']))->runCleanupDatafields();

        $this->assertStringContainsString(
            "[i] Would link 1 stored value of '" . self::VAR_CHECK_INTERVAL . "' to its property",
            $output
        );
        $this->assertNull($this->storedPropertyUuid($db, $node, self::VAR_CHECK_INTERVAL));
        $this->assertTrue($this->datafieldExists($db, self::VAR_CHECK_INTERVAL));
    }

    public function testCleanupKeepsDatafieldOfADictionaryMemberTemplate(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);

        $this->createDictionaryField($db, self::HOST_NAME);

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertTrue($this->datafieldExists($db, self::VAR_CHECK_INTERVAL));
        $this->assertStringContainsString(
            "[-] Keeping datafield '" . self::VAR_CHECK_INTERVAL . "', Dictionary field '" . self::VAR_DICT
            . "' still uses it through template '" . self::HOST_NAME . "'",
            $output
        );
        $this->assertFalse(
            $this->datafieldExists($db, self::VAR_HIDDEN),
            'a datafield the template has no binding for is still deleted'
        );
    }

    public function testCleanupKeepsDatafieldOfATemplateTheDictionaryMemberTemplateImports(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);

        IcingaHost::create([
            'object_name' => self::MEMBER_NAME,
            'object_type' => 'template',
            'imports'     => [self::HOST_NAME],
        ], $db)->store();
        $this->createDictionaryField($db, self::MEMBER_NAME);

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertTrue(
            $this->datafieldExists($db, self::VAR_CHECK_INTERVAL),
            'the Dictionary editor also shows the datafields of templates its member template imports'
        );
        $this->assertStringContainsString(
            "through template '" . self::MEMBER_NAME . "'",
            $output
        );
    }

    public function testCleanupKeepsCommandDatafieldWhileTheCommandIsInUse(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateWithCommandBinding($db);
        $template = IcingaHost::load(self::HOST_NAME, $db);
        $template->set('check_command', self::COMMAND_NAME);
        $template->store();

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertTrue($this->datafieldExists($db, self::VAR_HTTP_VHOSTS));
        $this->assertStringContainsString(
            "[-] Keeping datafield '" . self::VAR_HTTP_VHOSTS . "', hosts or services using command '"
            . self::COMMAND_NAME . "' still need it",
            $output
        );
    }

    public function testCleanupKeepsDatafieldOfACommandTemplateACheckCommandImports(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateWithCommandBinding($db, true);
        $template = IcingaHost::load(self::HOST_NAME, $db);
        $template->set('check_command', self::COMMAND_NAME);
        $template->store();

        $output = (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertTrue(
            $this->datafieldExists($db, self::VAR_HTTP_VHOSTS),
            'host forms also show the datafields of command templates the check command imports'
        );
        $this->assertStringContainsString(
            "[-] Keeping datafield '" . self::VAR_HTTP_VHOSTS . "', hosts or services using command '"
            . self::COMMAND_NAME . "' still need it",
            $output
        );
    }

    public function testCleanupDeletesCommandDatafieldWhenNothingUsesTheCommand(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateWithCommandBinding($db);

        (new TestableMigrateCommand($db))->runCleanupDatafields();

        $this->assertFalse($this->datafieldExists($db, self::VAR_HTTP_VHOSTS));
    }

    public function testCleanupKeepsDatafieldWhenItsPropertyIsDetachedDuringTheRun(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);
        $node = $this->createNode($db, true);
        $node->set('vars.' . self::VAR_CHECK_INTERVAL, '120');
        $node->store();

        $other = $this->openOtherConnection($db);
        $cmd = new TestableMigrateCommand($db);
        $cmd->beforeLock = function () use ($other) {
            $this->detachFromTemplate($other, self::VAR_CHECK_INTERVAL);
        };

        try {
            $output = $cmd->runCleanupDatafields();
        } finally {
            $other->getDbAdapter()->closeConnection();
        }

        $this->assertStringContainsString(
            "Keeping datafield '" . self::VAR_CHECK_INTERVAL . "', its host binding on '" . self::HOST_NAME
            . "' was not carried over to the property",
            $output
        );
        $this->assertTrue($this->datafieldExists($db, self::VAR_CHECK_INTERVAL));
        $this->assertNull(
            $this->storedPropertyUuid($db, $node, self::VAR_CHECK_INTERVAL),
            'a value must not get linked to a property its template just lost'
        );
        $this->assertFalse($this->datafieldExists($db, self::VAR_ENV), 'Datafields that are fine must still go');
    }

    public function testCleanupKeepsALegacyBindingAddedDuringTheRun(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);
        $node = $this->createNode($db, false);
        $dba = $db->getDbAdapter();
        $datafieldId = (int) $dba->fetchOne(
            $dba->select()->from('director_datafield', ['id'])->where('varname = ?', self::VAR_CHECK_INTERVAL)
        );

        $other = $this->openOtherConnection($db);
        $cmd = new TestableMigrateCommand($db);
        $cmd->beforeLock = function () use ($other, $node, $datafieldId) {
            $other->getDbAdapter()->insert('icinga_host_field', [
                'host_id'      => $node->get('id'),
                'datafield_id' => $datafieldId,
                'is_required'  => 'n',
            ]);
        };

        try {
            $output = $cmd->runCleanupDatafields();
        } finally {
            $other->getDbAdapter()->closeConnection();
        }

        $this->assertStringContainsString(
            "Keeping datafield '" . self::VAR_CHECK_INTERVAL . "', its host binding on '" . self::NODE_NAME
            . "' was not carried over to the property",
            $output
        );
        $this->assertTrue($this->datafieldExists($db, self::VAR_CHECK_INTERVAL));
        $this->assertSame(1, (int) $dba->fetchOne(
            $dba->select()->from('icinga_host_field', ['cnt' => 'COUNT(*)'])
                ->where('host_id = ?', $node->get('id'))
                ->where('datafield_id = ?', $datafieldId)
        ), 'the binding added during the run must survive');
    }

    public function testCleanupKeepsDatafieldWhenItsPropertyIsRetypedDuringTheRun(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);

        $other = $this->openOtherConnection($db);
        $cmd = new TestableMigrateCommand($db);
        $cmd->beforeLock = function () use ($other) {
            $otherDba = $other->getDbAdapter();
            $otherDba->update(
                'director_property',
                ['value_type' => 'number'],
                $otherDba->quoteInto('key_name = ?', self::VAR_ENV)
            );
        };

        try {
            $output = $cmd->runCleanupDatafields();
        } finally {
            $other->getDbAdapter()->closeConnection();
        }

        $this->assertStringContainsString(
            "Keeping datafield '" . self::VAR_ENV . "', its property is a 'number'",
            $output
        );
        $this->assertTrue($this->datafieldExists($db, self::VAR_ENV));
    }

    public function testCleanupMakesEditsToWhatItLockedWait(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);
        $node = $this->createNode($db, false);
        $dba = $db->getDbAdapter();
        $datafieldId = (int) $dba->fetchOne(
            $dba->select()->from('director_datafield', ['id'])->where('varname = ?', self::VAR_CHECK_INTERVAL)
        );

        $other = $this->openOtherConnection($db);
        $otherDba = $other->getDbAdapter();
        $this->setShortLockTimeout($other);
        $edits = [
            'detach' => function () use ($other) {
                $this->detachFromTemplate($other, self::VAR_CHECK_INTERVAL);
            },
            'retype' => function () use ($otherDba) {
                $otherDba->update(
                    'director_property',
                    ['value_type' => 'number'],
                    $otherDba->quoteInto('key_name = ?', self::VAR_ENV)
                );
            },
            'new binding' => function () use ($otherDba, $node, $datafieldId) {
                $otherDba->insert('icinga_host_field', [
                    'host_id'      => $node->get('id'),
                    'datafield_id' => $datafieldId,
                    'is_required'  => 'n',
                ]);
            },
        ];

        $blocked = [];
        $cmd = new TestableMigrateCommand($db);
        $cmd->afterLock = function () use ($edits, &$blocked) {
            foreach ($edits as $name => $edit) {
                try {
                    $edit();
                    $blocked[$name] = false;
                } catch (Zend_Db_Exception $e) {
                    $blocked[$name] = true;
                }
            }
        };

        try {
            $cmd->runCleanupDatafields();
        } finally {
            $otherDba->closeConnection();
        }

        $this->assertSame(
            ['detach' => true, 'retype' => true, 'new binding' => true],
            $blocked,
            'edits to what the cleanup locked must wait until it is done'
        );
        $this->assertFalse($this->datafieldExists($db, self::VAR_CHECK_INTERVAL));
        $this->assertSame(2, $this->hostPropertyCount($db), 'the blocked detach must not have gone through');
    }

    public function testCleanupStopsWithoutDeletingWhenItCanNotGetItsLocks(): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);

        // Someone else is halfway through a detach and holds on to the binding
        $other = $this->openOtherConnection($db);
        $otherDba = $other->getDbAdapter();
        $cmd = new TestableMigrateCommand($db);
        $cmd->beforeLock = function () use ($db, $other, $otherDba) {
            $otherDba->beginTransaction();
            $this->detachFromTemplate($other, self::VAR_CHECK_INTERVAL);
            $this->setShortLockTimeout($db);
        };

        try {
            $cmd->runCleanupDatafields();
            $this->fail('Expected the cleanup to give up on the held lock');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('nothing was deleted. Run the cleanup again', $e->getMessage());
        } finally {
            if ($otherDba->getConnection()->inTransaction()) {
                $otherDba->rollBack();
            }

            $other->getDbAdapter()->closeConnection();
            $this->resetLockTimeout($db);
        }

        $this->assertFalse($db->getDbAdapter()->getConnection()->inTransaction());
        foreach (self::MIGRATABLE as $varname) {
            $this->assertTrue($this->datafieldExists($db, $varname), "Datafield '$varname' must survive");
        }
    }

    /**
     * @dataProvider provideDatabaseErrors
     */
    public function testCleanupOnlyAsksForARerunOnLockErrors(array $errorInfo, bool $isLockError): void
    {
        if ($this->skipForMissingDb()) {
            return;
        }

        $db = $this->getDb();
        $this->migrateEarlier($db, true);

        // Same wrapping Zend uses for a failed statement
        $driverError = new PDOException('SQLSTATE[' . $errorInfo[0] . ']: ' . $errorInfo[2]);
        $driverError->errorInfo = $errorInfo;
        $error = new Zend_Db_Statement_Exception($driverError->getMessage(), 0, $driverError);

        $cmd = new TestableMigrateCommand($db);
        $cmd->afterLock = function () use ($error) {
            throw $error;
        };

        try {
            $cmd->runCleanupDatafields();
            $this->fail('Expected the cleanup to stop');
        } catch (RuntimeException $e) {
            $this->assertTrue($isLockError, 'only a lock error may ask for a rerun');
            $this->assertSame($error, $e->getPrevious());
        } catch (Zend_Db_Statement_Exception $e) {
            $this->assertFalse($isLockError, 'a lock error must ask for a rerun');
            $this->assertSame($error, $e);
        }

        $this->assertFalse($db->getDbAdapter()->getConnection()->inTransaction());
        $this->assertTrue($this->datafieldExists($db, self::VAR_CHECK_INTERVAL), 'nothing may be deleted');
    }

    public function provideDatabaseErrors(): array
    {
        return [
            'MySQL lock wait timeout'      => [['HY000', 1205, 'Lock wait timeout exceeded'], true],
            'MySQL NOWAIT'                 => [['HY000', 3572, 'Lock could not be acquired, NOWAIT is set'], true],
            'MySQL lock wait aborted'      => [['HY000', 1689, 'Wait on a lock was aborted'], true],
            'MySQL deadlock'               => [['40001', 1213, 'Deadlock found when trying to get lock'], true],
            'MySQL translated lock wait'   => [['HY000', 1205, 'Zeitüberschreitung beim Warten auf Sperre'], true],
            'PostgreSQL lock timeout'      => [['55P03', 7, 'canceling statement due to lock timeout'], true],
            'PostgreSQL deadlock'          => [['40P01', 7, 'deadlock detected'], true],
            'PostgreSQL serialization'     => [['40001', 7, 'could not serialize access'], true],
            'MySQL duplicate key'          => [['23000', 1062, 'Duplicate entry'], false],
            'MySQL server gone away'       => [['HY000', 2006, 'MySQL server has gone away'], false],
            'MySQL lock table full'        => [['HY000', 1206, 'Too many locks'], false],
            'PostgreSQL unique violation'  => [['23505', 7, 'duplicate key value violates unique constraint'], false],
            'Lock words in another error'  => [['42S02', 1146, "Table 'Lock wait timeout' doesn't exist"], false],
        ];
    }

    protected function tearDown(): void
    {
        if ($this->hasDb()) {
            $db = $this->getDb();
            $dba = $db->getDbAdapter();
            if ($dba->getConnection()->inTransaction()) {
                $dba->getConnection()->rollBack();
            }

            // Delete the host before the properties/datafields below — icinga_host cascades
            // to icinga_host_field and icinga_host_property.
            $dba->delete('icinga_host', ['object_name = ?' => self::NODE_NAME]);
            $dba->delete('icinga_host', ['object_name = ?' => self::MEMBER_NAME]);
            $dba->delete('icinga_host', ['object_name = ?' => self::HOST_NAME]);
            $dba->delete('icinga_command', ['object_name = ?' => self::COMMAND_NAME]);
            $dba->delete('icinga_command', ['object_name = ?' => self::COMMAND_TEMPLATE_NAME]);

            $this->deleteTestProperties($db);
            $this->deleteTestDatafields($db);
            $this->deleteTestCategory($db);
            $this->deleteTestDatalist($db);
        }

        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Fixture helpers
    // -------------------------------------------------------------------------

    private function createAllFixtures(Db $db): void
    {
        if (! DirectorDatalist::exists(self::LIST_NAME, $db)) {
            DirectorDatalist::create(['list_name' => self::LIST_NAME, 'owner' => 'test'], $db)->store();
        }
        $datalist = DirectorDatalist::load(self::LIST_NAME, $db);
        $datalistId = $datalist->get('id');

        if (! DirectorDatafieldCategory::exists(self::CAT_NAME, $db)) {
            DirectorDatafieldCategory::create(['category_name' => self::CAT_NAME], $db)->store();
        }

        $category = DirectorDatafieldCategory::load(self::CAT_NAME, $db);
        $categoryId = $category->get('id');

        $this->deleteTestDatafields($db);

        // 1. env — string
        DirectorDatafield::create([
            'varname'  => self::VAR_ENV,
            'caption'  => 'Environment',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeString',
        ], $db)->store();

        // 2. http_vhosts — array
        DirectorDatafield::create([
            'varname'  => self::VAR_HTTP_VHOSTS,
            'caption'  => 'HTTP Vhosts',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeArray',
        ], $db)->store();

        // 3. check_interval — number
        DirectorDatafield::create([
            'varname'  => self::VAR_CHECK_INTERVAL,
            'caption'  => 'Check Interval',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeNumber',
        ], $db)->store();

        // 4. env_choices — datalist-strict
        $field = DirectorDatafield::create([
            'varname'  => self::VAR_ENV_CHOICES,
            'caption'  => 'Environment Choices',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeDatalist',
        ], $db);
        $field->set('behavior', 'strict');
        $field->set('data_type', 'string');
        $field->set('datalist_id', $datalistId);
        $field->store();

        // 5. env_suggest — datalist-non-strict
        $field = DirectorDatafield::create([
            'varname'  => self::VAR_ENV_SUGGEST,
            'caption'  => 'Environment Suggest',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeDatalist',
        ], $db);
        $field->set('behavior', 'suggest');
        $field->set('data_type', 'string');
        $field->set('datalist_id', $datalistId);
        $field->store();

        // 5b. env_choices_default_behavior — datalist datafield with no explicit 'behavior'
        // setting; must default to strict, matching DataTypeDatalist::getSetting('behavior', 'strict').
        $field = DirectorDatafield::create([
            'varname'  => self::VAR_ENV_CHOICES_DEFAULT_BEHAVIOR,
            'caption'  => 'Environment Choices Default Behavior',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeDatalist',
        ], $db);
        $field->set('data_type', 'string');
        $field->set('datalist_id', $datalistId);
        $field->store();

        // 5c. env_choices_no_data_type — datalist datafield with no 'data_type' setting at
        // all, must default to 'string', matching the legacy runtime's own fallback.
        $field = DirectorDatafield::create([
            'varname'  => self::VAR_ENV_CHOICES_NO_DATA_TYPE,
            'caption'  => 'Environment Choices No Data Type',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeDatalist',
        ], $db);
        $field->set('behavior', 'strict');
        $field->set('datalist_id', $datalistId);
        $field->store();

        // 6. sql_query_field — unsupported type
        DirectorDatafield::create([
            'varname'  => self::VAR_SQL_QUERY,
            'caption'  => 'SQL Query',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeSqlQuery',
        ], $db)->store();

        // 7. categorized_field, has a category, migrates with category_id carried over
        $field = DirectorDatafield::create([
            'varname'     => self::VAR_CATEGORIZED,
            'caption'     => 'Categorized Field',
            'datatype'    => 'Icinga\Module\Director\DataType\DataTypeString',
            'category_id' => $categoryId,
        ], $db);
        $field->store();

        // 8. snmp_community — string with visibility=hidden, migrates as 'sensitive'
        $field = DirectorDatafield::create([
            'varname'  => self::VAR_HIDDEN,
            'caption'  => 'SNMP Community String',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeString',
        ], $db);
        $field->set('visibility', 'hidden');
        $field->store();

        // 9. notification_email × 2 — duplicate varname (skip both)
        //    DirectorDatafield has no uniqueness constraint on varname, so raw insert is safe.
        $dba = $db->getDbAdapter();
        $dba->insert('director_datafield', [
            'uuid'     => DbUtil::quoteBinaryCompat(Uuid::uuid4()->getBytes(), $dba),
            'varname'  => self::VAR_DUP,
            'caption'  => 'Notification Email (added by the ops team)',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeString',
        ]);
        $dba->insert('director_datafield', [
            'uuid'     => DbUtil::quoteBinaryCompat(Uuid::uuid4()->getBytes(), $dba),
            'varname'  => self::VAR_DUP,
            'caption'  => 'Notification Email (added by the NOC)',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeString',
        ]);

        // 10. time_field — unsupported type
        DirectorDatafield::create([
            'varname'  => self::VAR_TIME_FIELD,
            'caption'  => 'Time Field',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeTime',
        ], $db)->store();
    }

    private function createHostFieldBinding(Db $db): IcingaHost
    {
        $host = IcingaHost::create([
            'object_name' => self::HOST_NAME,
            'object_type' => 'template',
        ], $db);
        $host->store();

        $dba = $db->getDbAdapter();
        $envFieldId = $dba->fetchOne(
            $dba->select()->from('director_datafield', ['id'])->where('varname = ?', self::VAR_ENV)
        );
        IcingaHostField::create([
            'host_id'      => $host->get('id'),
            'datafield_id' => $envFieldId,
            'is_required'  => 'y',
            'var_filter'   => 'host.vars.os=Linux',
        ], $db)->store();

        $checkIntervalFieldId = $dba->fetchOne(
            $dba->select()->from('director_datafield', ['id'])->where('varname = ?', self::VAR_CHECK_INTERVAL)
        );
        IcingaHostField::create([
            'host_id'      => $host->get('id'),
            'datafield_id' => $checkIntervalFieldId,
            'is_required'  => 'n',
        ], $db)->store();

        return $host;
    }

    /**
     * Migrate the fixtures without deleting anything, like a run from before the cleanup existed
     */
    private function migrateEarlier(Db $db, bool $withBindings = false): void
    {
        $this->createAllFixtures($db);
        if ($withBindings) {
            $this->createHostFieldBinding($db);
        }

        (new TestableMigrateCommand($db, ['--allow-lossy-filters']))->runDatafields();
    }

    /**
     * A host object, importing the binding template or not
     */
    private function createNode(Db $db, bool $importTemplate): IcingaHost
    {
        $node = IcingaHost::create([
            'object_name' => self::NODE_NAME,
            'object_type' => 'object',
        ], $db);
        if ($importTemplate) {
            $node->setImports([self::HOST_NAME]);
        }

        $node->store();

        return IcingaHost::load(self::NODE_NAME, $db);
    }

    /**
     * A Dictionary datafield that builds its entries from the given host template
     */
    private function createDictionaryField(Db $db, string $templateName): void
    {
        $field = DirectorDatafield::create([
            'varname'  => self::VAR_DICT,
            'caption'  => 'HTTP vhosts',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeDictionary',
        ], $db);
        $field->set('template_object_type', 'host');
        $field->set('template_name', $templateName);
        $field->store();
    }

    /**
     * Migrate the fixtures with the http vhosts datafield also bound to a command
     *
     * With a template, the datafield sits on a command template the command imports.
     */
    private function migrateWithCommandBinding(Db $db, bool $onTemplate = false): void
    {
        $this->createAllFixtures($db);
        $this->createHostFieldBinding($db);

        $boundCommand = null;
        if ($onTemplate) {
            $boundCommand = IcingaCommand::create([
                'object_name' => self::COMMAND_TEMPLATE_NAME,
                'object_type' => 'template',
                'command'     => '/usr/lib/nagios/plugins/check_http',
            ], $db);
            $boundCommand->store();
        }

        $command = IcingaCommand::create([
            'object_name' => self::COMMAND_NAME,
            'object_type' => 'object',
            'command'     => '/usr/lib/nagios/plugins/check_http',
        ], $db);
        if ($onTemplate) {
            $command->setImports([self::COMMAND_TEMPLATE_NAME]);
        }

        $command->store();

        $dba = $db->getDbAdapter();
        IcingaCommandField::create([
            'command_id'   => ($boundCommand ?? $command)->get('id'),
            'datafield_id' => $dba->fetchOne(
                $dba->select()->from('director_datafield', ['id'])->where('varname = ?', self::VAR_HTTP_VHOSTS)
            ),
            'is_required'  => 'n',
        ], $db)->store();

        (new TestableMigrateCommand($db, ['--allow-lossy-filters']))->runDatafields();
    }

    /**
     * The property uuid stored with a host's value, null when it isn't linked
     */
    private function storedPropertyUuid(Db $db, IcingaHost $host, string $varname): ?string
    {
        $dba = $db->getDbAdapter();
        $uuid = $dba->fetchOne(
            $dba->select()->from('icinga_host_var', ['property_uuid'])
                ->where('host_id = ?', $host->get('id'))
                ->where('varname = ?', $varname)
        );

        return $uuid === null ? null : DbUtil::binaryResult($uuid);
    }

    private function storedValueExists(Db $db, IcingaHost $host, string $varname): bool
    {
        $dba = $db->getDbAdapter();

        return (int) $dba->fetchOne(
            $dba->select()->from('icinga_host_var', ['cnt' => 'COUNT(*)'])
                ->where('host_id = ?', $host->get('id'))
                ->where('varname = ?', $varname)
        ) > 0;
    }

    /**
     * A second connection to the test database, for what someone else does meanwhile
     */
    private function openOtherConnection(Db $db): Db
    {
        return new Db($db->getConfig());
    }

    /**
     * Take a property off the binding template, the way the custom variables form does it
     */
    private function detachFromTemplate(Db $db, string $varname): void
    {
        $dba = $db->getDbAdapter();
        $template = IcingaHost::load(self::HOST_NAME, $db);
        $dba->delete(
            'icinga_host_property',
            $dba->quoteInto('property_uuid = ?', $this->quotedPropertyUuid($db, $varname))
            . $dba->quoteInto(
                ' AND host_uuid = ?',
                DbUtil::quoteBinaryCompat(DbUtil::binaryResult($template->get('uuid')), $dba)
            )
        );
    }

    /**
     * Give up waiting on a lock after a second, instead of the long default
     */
    private function setShortLockTimeout(Db $db): void
    {
        $db->getDbAdapter()->query(
            $db->isPgsql() ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1'
        );
    }

    private function resetLockTimeout(Db $db): void
    {
        $db->getDbAdapter()->query(
            $db->isPgsql() ? 'SET lock_timeout = DEFAULT' : 'SET SESSION innodb_lock_wait_timeout = DEFAULT'
        );
    }

    /**
     * A Data List datafield, without a list ID unless one is given
     */
    private function createOsFamilyField(Db $db, ?int $datalistId = null): void
    {
        $settings = ['behavior' => 'strict', 'data_type' => 'string'];
        if ($datalistId !== null) {
            $settings['datalist_id'] = $datalistId;
        }

        DirectorDatafield::create([
            'varname'  => self::VAR_OS_FAMILY,
            'caption'  => 'OS family',
            'datatype' => 'Icinga\Module\Director\DataType\DataTypeDatalist',
            'settings' => $settings,
        ], $db)->store();
    }

    private function datafieldExists(Db $db, string $varname): bool
    {
        $dba = $db->getDbAdapter();

        return (int) $dba->fetchOne(
            $dba->select()->from('director_datafield', ['cnt' => 'COUNT(*)'])->where('varname = ?', $varname)
        ) > 0;
    }

    private function propertyExists(Db $db, string $varname): bool
    {
        $dba = $db->getDbAdapter();

        return (int) $dba->fetchOne(
            $dba->select()->from('director_property', ['cnt' => 'COUNT(*)'])->where('key_name = ?', $varname)
        ) > 0;
    }

    /**
     * Count the legacy bindings of the test host, other tests leave bindings of their own behind
     */
    private function hostFieldCount(Db $db): int
    {
        $dba = $db->getDbAdapter();

        return (int) $dba->fetchOne(
            $dba->select()->from(['hf' => 'icinga_host_field'], ['cnt' => 'COUNT(*)'])
                ->join(['h' => 'icinga_host'], 'h.id = hf.host_id', [])
                ->where('h.object_name = ?', self::HOST_NAME)
        );
    }

    /**
     * Count the new bindings of the test host
     */
    private function hostPropertyCount(Db $db): int
    {
        $dba = $db->getDbAdapter();

        return (int) $dba->fetchOne(
            $dba->select()->from(['hp' => 'icinga_host_property'], ['cnt' => 'COUNT(*)'])
                ->join(['h' => 'icinga_host'], 'h.uuid = hp.host_uuid', [])
                ->where('h.object_name = ?', self::HOST_NAME)
        );
    }

    /**
     * The uuid of a top level property, quoted so it works on MySQL and PostgreSQL
     */
    private function quotedPropertyUuid(Db $db, string $varname)
    {
        $dba = $db->getDbAdapter();
        $uuid = $dba->fetchOne(
            $dba->select()->from('director_property', ['uuid'])
                ->where('key_name = ?', $varname)
                ->where('parent_uuid IS NULL')
        );

        return DbUtil::quoteBinaryCompat(DbUtil::binaryResult($uuid), $dba);
    }

    private function deleteTestDatafields(Db $db): void
    {
        $dba = $db->getDbAdapter();
        foreach (self::ALL_TEST_VARS as $varname) {
            $rows = $dba->fetchAll(
                $dba->select()->from('director_datafield', ['id'])->where('varname = ?', $varname)
            );
            foreach ($rows as $row) {
                $dba->delete('director_datafield_setting', $dba->quoteInto('datafield_id = ?', $row->id));
            }

            $dba->delete('director_datafield', $dba->quoteInto('varname = ?', $varname));
        }
    }

    private function deleteTestProperties(Db $db): void
    {
        $dba = $db->getDbAdapter();
        foreach (self::ALL_TEST_VARS as $varname) {
            $rows = $dba->fetchAll(
                $dba->select()->from('director_property', ['uuid'])->where('key_name = ?', $varname)
            );

            foreach ($rows as $row) {
                $dba->delete(
                    'director_property',
                    $dba->quoteInto(
                        'parent_uuid = ?',
                        DbUtil::quoteBinaryCompat(DbUtil::binaryResult($row->uuid), $dba)
                    )
                );
            }

            $dba->delete('director_property', $dba->quoteInto('key_name = ?', $varname));
        }
    }

    private function deleteTestCategory(Db $db): void
    {
        if (DirectorDatafieldCategory::exists(self::CAT_NAME, $db)) {
            $db->getDbAdapter()->delete(
                'director_datafield_category',
                $db->getDbAdapter()->quoteInto('category_name = ?', self::CAT_NAME)
            );
        }
    }

    private function deleteTestDatalist(Db $db): void
    {
        foreach ([self::LIST_NAME, self::OTHER_LIST_NAME] as $listName) {
            if (DirectorDatalist::exists($listName, $db)) {
                DirectorDatalist::load($listName, $db)->delete();
            }
        }
    }
}
