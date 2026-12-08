<?php
/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

declare(strict_types=1);

namespace Atro\Migrations;

use Atro\Core\Migration\Base;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;

class V3Dot0Dot19 extends Base
{
    protected const string TABLE = 'pending_entity_action';

    protected const string OLD_TABLE = 'pseudo_transaction_job';

    protected const string OLD_FLAG_FILE = 'data/has-transactions-jobs.log';

    protected const string ACTION_TYPE = 'executePendingEntityActions';

    protected const string ACTION_SUBTYPE_TABLE = 'action_type_execute_pending_entity_actions';

    protected const string NAME = 'Execute pending entity actions';

    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-07 12:00:00');
    }

    /**
     * The action types whose executions link the counters to the records of the action: the type => the table of its
     * subtype keeping the target entity, if any.
     */
    protected const array LIST_SCOPE_ACTION_TYPES = [
        'create'            => 'action_type_create',
        'update'            => 'action_type_update',
        'createOrUpdate'    => 'action_type_create_or_update',
        'createRendition'   => null,
        'reImportFailedJob' => null,
        'reExportFailedJob' => null,
    ];

    /**
     * The pending entity actions are kept in the table "pending_entity_action". The steps not executed yet are moved
     * there with their ids: the ids are time-ordered, so the steps keep their order. They have no Action Execution. The
     * steps are given to the executing jobs by the action "executePendingEntityActions" scheduled every minute.
     *
     * The entity of the counters of an Action Execution is kept in the execution, so an execution without an Action
     * has it too.
     */
    public function up(): void
    {
        $fromSchema = $this->getCurrentSchema();
        $toSchema = clone $fromSchema;

        $this->createTable($toSchema);

        if (!$toSchema->hasTable(self::ACTION_SUBTYPE_TABLE)) {
            $table = $toSchema->createTable(self::ACTION_SUBTYPE_TABLE);
            $table->addColumn('id', 'string', ['length' => 36, 'notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addForeignKeyConstraint('action', ['id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_' . strtoupper(self::ACTION_SUBTYPE_TABLE) . '_ID');
        }

        if ($toSchema->hasTable('action_execution') && !$toSchema->getTable('action_execution')->hasColumn('list_scope')) {
            $toSchema->getTable('action_execution')->addColumn('list_scope', 'string', ['length' => 100, 'notnull' => false]);
        }

        if ($toSchema->hasTable('action_execution') && !$toSchema->getTable('action_execution')->hasColumn('deleted_count')) {
            $toSchema->getTable('action_execution')->addColumn('deleted_count', 'integer', ['notnull' => false]);
        }

        if ($toSchema->hasTable('action_execution') && !$toSchema->getTable('action_execution')->hasColumn('job_id')) {
            $toSchema->getTable('action_execution')->addColumn('job_id', 'string', ['length' => 36, 'notnull' => false]);
            $toSchema->getTable('action_execution')->addIndex(['job_id', 'deleted'], 'IDX_ACTION_EXECUTION_JOB_ID');
        }

        $addJobActionExecution = $toSchema->hasTable('job') && !$toSchema->getTable('job')->hasColumn('action_execution_id');
        if ($addJobActionExecution) {
            $toSchema->getTable('job')->addColumn('action_execution_id', 'string', ['length' => 36, 'notnull' => false]);
            $toSchema->getTable('job')->addIndex(['action_execution_id', 'status', 'deleted'], 'IDX_JOB_ACTION_EXECUTION');
        }

        foreach ($this->schemasDiffToSql($fromSchema, $toSchema) as $sql) {
            $this->getDbal()->executeStatement($sql);
        }

        if ($toSchema->hasTable('action_execution') && $toSchema->hasTable('action')) {
            $this->fillListScope($toSchema);
        }

        if ($addJobActionExecution) {
            $this->fillJobActionExecution();
        }

        if ($fromSchema->hasTable(self::OLD_TABLE)) {
            $this->moveRows();

            $fromSchema = $this->getCurrentSchema();
            $toSchema = clone $fromSchema;
            $toSchema->dropTable(self::OLD_TABLE);

            foreach ($this->schemasDiffToSql($fromSchema, $toSchema) as $sql) {
                $this->getDbal()->executeStatement($sql);
            }
        }

        if (file_exists(self::OLD_FLAG_FILE)) {
            unlink(self::OLD_FLAG_FILE);
        }

        if ($toSchema->hasTable('action') && $toSchema->hasTable('scheduled_job')) {
            $this->createScheduledAction($toSchema);
        }

        $this->moveModifiedExtendedRelations();
    }

    /**
     * The action, its subtype record and its scheduled job are created when they are missing, e.g. the action was
     * created by an earlier version of the migration.
     */
    protected function createScheduledAction(Schema $schema): void
    {
        $connection = $this->getDbal();
        $now = (new \DateTime())->format('Y-m-d H:i:s');

        $actionId = $connection->createQueryBuilder()
            ->select('id')
            ->from($connection->quoteIdentifier('action'))
            ->where('type = :type')
            ->andWhere('deleted = :false')
            ->setParameter('type', self::ACTION_TYPE)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchOne();

        if ($actionId === false) {
            $actionId = $this->createAction($now);
        }

        $subtypeId = $connection->createQueryBuilder()
            ->select('id')
            ->from(self::ACTION_SUBTYPE_TABLE)
            ->where('id = :id')
            ->setParameter('id', $actionId)
            ->fetchOne();

        if ($subtypeId === false) {
            $connection->createQueryBuilder()
                ->insert(self::ACTION_SUBTYPE_TABLE)
                ->setValue('id', ':id')
                ->setParameter('id', $actionId)
                ->executeStatement();
        }

        $scheduledJobId = $connection->createQueryBuilder()
            ->select('id')
            ->from('scheduled_job')
            ->where('action_id = :actionId')
            ->andWhere('deleted = :false')
            ->setParameter('actionId', $actionId)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchOne();

        if ($scheduledJobId === false) {
            $this->createScheduledJob($schema, $actionId, $now);
        }
    }

    protected function createAction(string $now): string
    {
        $connection = $this->getDbal();
        $actionId = $this->generateId();

        $connection->createQueryBuilder()
            ->insert($connection->quoteIdentifier('action'))
            ->values([
                'id'          => ':id',
                'name'        => ':name',
                'type'        => ':type',
                'execute_as'  => ':executeAs',
                'is_active'   => ':true',
                'unique_key'  => ':type',
                'deleted'     => ':false',
                'created_at'  => ':now',
                'modified_at' => ':now',
            ])
            ->setParameter('id', $actionId)
            ->setParameter('name', self::NAME)
            ->setParameter('type', self::ACTION_TYPE)
            ->setParameter('executeAs', 'system')
            ->setParameter('true', true, ParameterType::BOOLEAN)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->setParameter('now', $now)
            ->executeStatement();

        return $actionId;
    }

    protected function createScheduledJob(Schema $schema, string $actionId, string $now): void
    {
        $values = [
            'id'          => ':id',
            'name'        => ':name',
            'action_id'   => ':actionId',
            'is_active'   => ':true',
            'scheduling'  => ':scheduling',
            'deleted'     => ':false',
            'created_at'  => ':now',
            'modified_at' => ':now',
        ];

        $qb = $this->getDbal()->createQueryBuilder();

        // the column of the former types of the scheduled jobs may be still there
        if ($schema->getTable('scheduled_job')->hasColumn('type')) {
            $values['type'] = ':jobType';
            $qb->setParameter('jobType', 'Action');
        }

        $qb
            ->insert('scheduled_job')
            ->values($values)
            ->setParameter('id', $this->generateId())
            ->setParameter('name', self::NAME)
            ->setParameter('actionId', $actionId)
            ->setParameter('scheduling', '* * * * *')
            ->setParameter('true', true, ParameterType::BOOLEAN)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->setParameter('now', $now)
            ->executeStatement();
    }

    /**
     * A time-ordered UUID (version 7).
     */
    protected function generateId(): string
    {
        $bytes = random_bytes(16);

        $time = (int)floor(microtime(true) * 1000);
        for ($i = 5; $i >= 0; $i--) {
            $bytes[$i] = chr($time & 0xff);
            $time >>= 8;
        }

        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        $hex = bin2hex($bytes);

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }

    /**
     * The table created by an earlier version of the migration gets the missing columns and indexes.
     */
    protected function createTable(Schema $schema): void
    {
        $columns = [
            'id'                  => ['string', ['length' => 36, 'notnull' => true]],
            'job_id'              => ['string', ['length' => 36, 'notnull' => false]],
            'action_execution_id' => ['string', ['length' => 36, 'notnull' => false]],
            'parent_id'           => ['string', ['length' => 36, 'notnull' => false]],
            'entity_name'         => ['string', ['length' => 100, 'notnull' => false]],
            'entity_id'           => ['string', ['length' => 36, 'notnull' => false]],
            'action'              => ['string', ['length' => 255, 'notnull' => false]],
            'payload'             => ['jsonObject', ['notnull' => false]],
            'hash'                => ['string', ['length' => 32, 'notnull' => false]],
            'attempts'            => ['integer', ['notnull' => true, 'default' => 0]],
            'created_at'          => ['datetime', ['notnull' => false]],
            'created_by_id'       => ['string', ['length' => 36, 'notnull' => false]],
        ];

        $isNew = !$schema->hasTable(self::TABLE);
        $table = $isNew ? $schema->createTable(self::TABLE) : $schema->getTable(self::TABLE);

        foreach ($columns as $name => [$type, $options]) {
            if (!$table->hasColumn($name)) {
                $table->addColumn($name, $type, $options);
            }
        }

        if ($isNew) {
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['hash']);
        }

        foreach (['job_id', 'action_execution_id', 'parent_id', 'created_by_id'] as $column) {
            $indexName = 'IDX_' . strtoupper(self::TABLE . '_' . $column);
            if (!$table->hasIndex($indexName)) {
                $table->addIndex([$column], $indexName);
            }
        }

        $indexName = 'IDX_' . strtoupper(self::TABLE . '_entity');
        if (!$table->hasIndex($indexName)) {
            $table->addIndex(['entity_name', 'entity_id'], $indexName);
        }
    }

    protected function fillListScope(Schema $schema): void
    {
        foreach (self::LIST_SCOPE_ACTION_TYPES as $type => $subtypeTable) {
            $value = 'a.source_entity';
            $join = '';
            if ($subtypeTable !== null && $schema->hasTable($subtypeTable)) {
                $value = 'COALESCE(s.target_entity, a.source_entity)';
                $join = "LEFT JOIN $subtypeTable s ON s.id = a.id";
            }

            $this->getDbal()->executeStatement(
                "UPDATE action_execution
                 SET list_scope = (SELECT $value FROM action a $join WHERE a.id = action_execution.action_id)
                 WHERE list_scope IS NULL
                   AND action_id IN (SELECT id FROM action WHERE type = :type)",
                ['type' => $type]
            );
        }
    }

    protected function moveRows(): void
    {
        $action = $this->getDbal()->quoteIdentifier('action');

        $this->getDbal()->executeStatement(
            "INSERT INTO " . self::TABLE . " (id, parent_id, entity_name, entity_id, $action, payload, hash, attempts, created_by_id)
             SELECT id, parent_id, entity_type, NULLIF(entity_id, ''), $action, NULLIF(input_data, ''), md5, 0, created_by_id
             FROM " . self::OLD_TABLE
        );

        $this->moveAttributeValueSteps();
    }

    /**
     * The creation of an attribute value was a call of the method of the service "Attribute" with the record in the
     * payload: now the step belongs to the record.
     */
    protected function moveAttributeValueSteps(): void
    {
        $action = $this->getDbal()->quoteIdentifier('action');

        $rows = $this->getDbal()->createQueryBuilder()
            ->select('id', 'payload')
            ->from(self::TABLE)
            ->where('entity_name = :entityName')
            ->andWhere("$action = :action")
            ->setParameter('entityName', 'Attribute')
            ->setParameter('action', 'createAttributeValue')
            ->fetchAllAssociative();

        foreach ($rows as $row) {
            $input = json_decode((string)$row['payload'], true);

            $this->getDbal()->createQueryBuilder()
                ->update(self::TABLE)
                ->set('entity_name', ':entityName')
                ->set('entity_id', ':entityId')
                ->set('payload', ':payload')
                ->where('id = :id')
                ->setParameter('entityName', $input['entityName'] ?? null)
                ->setParameter('entityId', $input['entityId'] ?? null)
                ->setParameter('payload', isset($input['data']) ? json_encode($input['data'], JSON_UNESCAPED_UNICODE) : null)
                ->setParameter('id', $row['id'])
                ->executeStatement();
        }
    }

    /**
     * The execution of a job was kept in its payload only. It is filled for the active jobs: an execution is finished
     * when it has no active jobs.
     */
    protected function fillJobActionExecution(): void
    {
        $rows = $this->getDbal()->createQueryBuilder()
            ->select('id', 'payload')
            ->from($this->getDbal()->quoteIdentifier('job'))
            ->where('status IN (:statuses)')
            ->andWhere('payload LIKE :payload')
            ->setParameter('statuses', ['Awaiting', 'Pending', 'Running'], Connection::PARAM_STR_ARRAY)
            ->setParameter('payload', '%"actionExecutionId":"%')
            ->fetchAllAssociative();

        foreach ($rows as $row) {
            $actionExecutionId = json_decode((string)$row['payload'], true)['actionExecutionId'] ?? null;
            if (!is_string($actionExecutionId)) {
                continue;
            }

            $this->getDbal()->createQueryBuilder()
                ->update($this->getDbal()->quoteIdentifier('job'))
                ->set('action_execution_id', ':actionExecutionId')
                ->where('id = :id')
                ->setParameter('actionExecutionId', $actionExecutionId)
                ->setParameter('id', $row['id'])
                ->executeStatement();
        }
    }

    /**
     * The relations effecting the modification date/time of an entity are the parameters of the fields now. The change
     * of the data of the related records keeps updating the date/time for the one-to-many relations only: for a
     * many-to-many relation, the change of e.g. the name of a category updated all its products.
     */
    protected function moveModifiedExtendedRelations(): void
    {
        $dir = 'data/metadata/scopes';
        if (!is_dir($dir)) {
            return;
        }

        $metadataDirs = null;
        foreach (scandir($dir) as $item) {
            if (!str_ends_with($item, '.json')) {
                continue;
            }

            $scopeDefs = @json_decode((string)file_get_contents("$dir/$item"), true);
            if (!is_array($scopeDefs) || !array_key_exists('modifiedExtendedRelations', $scopeDefs)) {
                continue;
            }

            $entityName = substr($item, 0, -5);
            $relations = is_array($scopeDefs['modifiedExtendedRelations']) ? $scopeDefs['modifiedExtendedRelations'] : [];
            unset($scopeDefs['modifiedExtendedRelations']);

            $entityDefsFile = "data/metadata/entityDefs/$entityName.json";
            $entityDefs = file_exists($entityDefsFile) ? @json_decode((string)file_get_contents($entityDefsFile), true) : [];
            if (!is_array($entityDefs)) {
                $entityDefs = [];
            }

            $metadataDirs ??= $this->getMetadataDirs();
            foreach ($relations as $field) {
                // the links of a hierarchy are not in the files, they are many-to-many
                $isHierarchyLink = in_array($field, ['parents', 'children'], true);

                $linkDefs = $this->getLinkDefs($metadataDirs, $entityName, $field);
                if (empty($linkDefs) && !$isHierarchyLink) {
                    continue;
                }

                $entityDefs['fields'][$field]['modifiedExtendedEnabled'] = true;
                $entityDefs['fields'][$field]['modifiedExtendedOnRelatedChange'] = !$isHierarchyLink && empty($linkDefs['relationName']);
            }

            if (!empty($entityDefs)) {
                if (!is_dir('data/metadata/entityDefs')) {
                    mkdir('data/metadata/entityDefs', 0777, true);
                }
                file_put_contents($entityDefsFile, json_encode($entityDefs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }

            if (empty($scopeDefs)) {
                unlink("$dir/$item");
            } else {
                file_put_contents("$dir/$item", json_encode($scopeDefs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }
    }

    /**
     * The directories of the metadata of the core, of the installed modules and of the customization, in the order of
     * their merging.
     */
    protected function getMetadataDirs(): array
    {
        $result = [CORE_PATH . '/Atro/Resources/metadata'];

        $modules = @json_decode((string)@file_get_contents('data/modules.json'), true);
        foreach (is_array($modules) ? $modules : [] as $module) {
            $className = "\\$module\\Module";
            if (!class_exists($className)) {
                continue;
            }

            // the module is in the directory of its "composer.json"
            $path = dirname((new \ReflectionClass($className))->getFileName());
            while (!file_exists("$path/composer.json") && $path !== dirname($path)) {
                $path = dirname($path);
            }

            $result[] = "$path/app/Resources/metadata";
        }

        $result[] = 'data/metadata';

        return $result;
    }

    protected function getLinkDefs(array $metadataDirs, string $entityName, string $link): array
    {
        $result = [];
        foreach ($metadataDirs as $dir) {
            $file = "$dir/entityDefs/$entityName.json";
            if (!file_exists($file)) {
                continue;
            }

            $defs = @json_decode((string)file_get_contents($file), true);
            if (is_array($defs['links'][$link] ?? null)) {
                $result = array_merge($result, $defs['links'][$link]);
            }
        }

        return $result;
    }
}
