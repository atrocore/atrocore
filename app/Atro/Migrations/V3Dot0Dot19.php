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
use Doctrine\DBAL\Schema\Schema;

class V3Dot0Dot19 extends Base
{
    protected const string TABLE = 'pending_entity_action';

    protected const string OLD_TABLE = 'pseudo_transaction_job';

    protected const string OLD_FLAG_FILE = 'data/has-transactions-jobs.log';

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
     * there with their ids: the ids are time-ordered, so the steps keep their order. Their Jobs are created by the cron
     * for the steps without a Job.
     *
     * The entity of the counters of an Action Execution is kept in the execution, so an execution without an Action
     * has it too.
     */
    public function up(): void
    {
        $fromSchema = $this->getCurrentSchema();
        $toSchema = clone $fromSchema;

        $this->createTable($toSchema);

        if ($toSchema->hasTable('action_execution') && !$toSchema->getTable('action_execution')->hasColumn('list_scope')) {
            $toSchema->getTable('action_execution')->addColumn('list_scope', 'string', ['length' => 100, 'notnull' => false]);
        }

        foreach ($this->schemasDiffToSql($fromSchema, $toSchema) as $sql) {
            $this->getDbal()->executeStatement($sql);
        }

        if ($toSchema->hasTable('action_execution') && $toSchema->hasTable('action')) {
            $this->fillListScope($toSchema);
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
    }

    protected function createTable(Schema $schema): void
    {
        if ($schema->hasTable(self::TABLE)) {
            return;
        }

        $table = $schema->createTable(self::TABLE);
        $table->addColumn('id', 'string', ['length' => 36, 'notnull' => true]);
        $table->addColumn('job_id', 'string', ['length' => 36, 'notnull' => false]);
        $table->addColumn('parent_id', 'string', ['length' => 36, 'notnull' => false]);
        $table->addColumn('entity_name', 'string', ['length' => 100, 'notnull' => false]);
        $table->addColumn('entity_id', 'string', ['length' => 36, 'notnull' => false]);
        $table->addColumn('action', 'string', ['length' => 255, 'notnull' => false]);
        $table->addColumn('payload', 'jsonObject', ['notnull' => false]);
        $table->addColumn('hash', 'string', ['length' => 32, 'notnull' => false]);
        $table->addColumn('created_at', 'datetime', ['notnull' => false]);
        $table->addColumn('created_by_id', 'string', ['length' => 36, 'notnull' => false]);

        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['hash']);

        foreach (['job_id', 'parent_id', 'created_by_id'] as $column) {
            $table->addIndex([$column], 'IDX_' . strtoupper(self::TABLE . '_' . $column));
        }

        $table->addIndex(['entity_name', 'entity_id'], 'IDX_' . strtoupper(self::TABLE . '_entity'));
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
            "INSERT INTO " . self::TABLE . " (id, parent_id, entity_name, entity_id, $action, payload, hash, created_by_id)
             SELECT id, parent_id, entity_type, NULLIF(entity_id, ''), $action, NULLIF(input_data, ''), md5, created_by_id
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
}
