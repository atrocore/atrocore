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

class V3Dot1Dot0 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-15 12:00:00');
    }

    public function up(): void
    {
        if ($this->isPgSQL()) {
            $this->exec("CREATE SEQUENCE link_resolution_number_seq INCREMENT BY 1 MINVALUE 1 START 1");
            $this->exec("CREATE TABLE link_resolution (id VARCHAR(36) NOT NULL, name VARCHAR(255) DEFAULT NULL, deleted BOOLEAN DEFAULT 'false', number INT DEFAULT nextval('link_resolution_number_seq') NOT NULL, source_link_field VARCHAR(255) DEFAULT NULL, resolved_link_field VARCHAR(255) DEFAULT NULL, original_link_field VARCHAR(255) DEFAULT NULL, original_link_target_entity VARCHAR(255) DEFAULT NULL, hash VARCHAR(255) DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, modified_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, contributor_entity_id VARCHAR(36) DEFAULT NULL, original_link_entity_id VARCHAR(36) DEFAULT NULL, created_by_id VARCHAR(36) DEFAULT NULL, modified_by_id VARCHAR(36) DEFAULT NULL, PRIMARY KEY(id))");
            $this->exec("CREATE UNIQUE INDEX UNIQ_AA59CF7FD1B862B8EB3B4E33 ON link_resolution (hash, deleted)");
            $this->exec("CREATE INDEX IDX_LINK_RESOLUTION_CREATED_BY_ID ON link_resolution (created_by_id, deleted)");
            $this->exec("CREATE INDEX IDX_LINK_RESOLUTION_MODIFIED_BY_ID ON link_resolution (modified_by_id, deleted)");
            $this->exec("CREATE INDEX IDX_LINK_RESOLUTION_CONTRIBUTOR_ENTITY_ID ON link_resolution (contributor_entity_id, deleted)");
            $this->exec("CREATE INDEX IDX_LINK_RESOLUTION_ORIGINAL_LINK_ENTITY_ID ON link_resolution (original_link_entity_id, deleted)");
            $this->exec("CREATE INDEX IDX_LINK_RESOLUTION_CREATED_AT ON link_resolution (created_at, deleted)");
            $this->exec("ALTER TABLE consolidation ADD skip_unresolved_links BOOLEAN DEFAULT 'false' NOT NULL");
            $this->exec("CREATE TABLE action_type_resolve_link (id VARCHAR(36) NOT NULL, apply_to_preselected_records BOOLEAN DEFAULT 'false' NOT NULL, search_entity VARCHAR(255) DEFAULT NULL, link_resolution_id VARCHAR(36) DEFAULT NULL, PRIMARY KEY(id))");
            $this->exec("CREATE INDEX IDX_ACTION_TYPE_RESOLVE_LINK_LINK_RESOLUTION_ID ON action_type_resolve_link (link_resolution_id)");
            $this->exec("ALTER TABLE action_type_resolve_link ADD CONSTRAINT FK_ACTION_TYPE_RESOLVE_LINK_ID FOREIGN KEY (id) REFERENCES action (id) ON DELETE CASCADE");
        } else {
            $this->exec("CREATE TABLE link_resolution (id VARCHAR(36) NOT NULL, name VARCHAR(255) DEFAULT NULL, deleted TINYINT(1) DEFAULT '0', number INT NOT NULL, source_link_field VARCHAR(255) DEFAULT NULL, resolved_link_field VARCHAR(255) DEFAULT NULL, original_link_field VARCHAR(255) DEFAULT NULL, original_link_target_entity VARCHAR(255) DEFAULT NULL, hash VARCHAR(255) DEFAULT NULL, created_at DATETIME DEFAULT NULL, modified_at DATETIME DEFAULT NULL, contributor_entity_id VARCHAR(36) DEFAULT NULL, original_link_entity_id VARCHAR(36) DEFAULT NULL, created_by_id VARCHAR(36) DEFAULT NULL, modified_by_id VARCHAR(36) DEFAULT NULL, UNIQUE INDEX UNIQ_AA59CF7FD1B862B8EB3B4E33 (hash, deleted), INDEX IDX_LINK_RESOLUTION_CREATED_BY_ID (created_by_id, deleted), INDEX IDX_LINK_RESOLUTION_MODIFIED_BY_ID (modified_by_id, deleted), INDEX IDX_LINK_RESOLUTION_CONTRIBUTOR_ENTITY_ID (contributor_entity_id, deleted), INDEX IDX_LINK_RESOLUTION_ORIGINAL_LINK_ENTITY_ID (original_link_entity_id, deleted), INDEX IDX_LINK_RESOLUTION_CREATED_AT (created_at, deleted), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
            $this->exec("CREATE UNIQUE INDEX UNIQ_AA59CF7F96901F54 ON link_resolution (number)");
            $this->exec("ALTER TABLE link_resolution CHANGE number number INT AUTO_INCREMENT NOT NULL");
            $this->exec("ALTER TABLE consolidation ADD skip_unresolved_links TINYINT(1) DEFAULT '0' NOT NULL");
            $this->exec("CREATE TABLE action_type_resolve_link (id VARCHAR(36) NOT NULL, apply_to_preselected_records TINYINT(1) DEFAULT '0' NOT NULL, search_entity VARCHAR(255) DEFAULT NULL, link_resolution_id VARCHAR(36) DEFAULT NULL, INDEX IDX_ACTION_TYPE_RESOLVE_LINK_LINK_RESOLUTION_ID (link_resolution_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
            $this->exec("ALTER TABLE action_type_resolve_link ADD CONSTRAINT FK_ACTION_TYPE_RESOLVE_LINK_ID FOREIGN KEY (id) REFERENCES action (id) ON DELETE CASCADE");
        }
    }

    private function exec(string $sql): void
    {
        try {
            $this->getPDO()->exec($sql);
        } catch (\Throwable $e) {
        }
    }
}
