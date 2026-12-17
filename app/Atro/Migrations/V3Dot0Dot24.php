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

class V3Dot0Dot24 extends Base
{
    private const BATCH_SIZE = 5000;

    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-17 12:00:00');
    }

    public function up(): void
    {
        $this->exec("ALTER TABLE action_history_record ADD navigation_tab VARCHAR(255) DEFAULT NULL");
        $this->exec("CREATE INDEX IDX_ACTION_HISTORY_RECORD_USER_NAVIGATION_TAB ON action_history_record (user_id, navigation_tab, created_at)");

        $this->fillNavigationTab();
    }

    private function fillNavigationTab(): void
    {
        $lastId = '';
        while (true) {
            $ids = $this->getDbal()->createQueryBuilder()
                ->select('id')
                ->from('action_history_record')
                ->where('id > :lastId')
                ->orderBy('id', 'ASC')
                ->setMaxResults(self::BATCH_SIZE)
                ->setParameter('lastId', $lastId)
                ->fetchFirstColumn();

            if (empty($ids)) {
                break;
            }

            $maxId = end($ids);

            $rows = $this->getDbal()->createQueryBuilder()
                ->select('id', 'data')
                ->from('action_history_record')
                ->where('id > :lastId')
                ->andWhere('id <= :maxId')
                ->andWhere('navigation_tab IS NULL')
                ->andWhere('LOWER(data) LIKE :header')
                ->setParameter('lastId', $lastId)
                ->setParameter('maxId', $maxId)
                ->setParameter('header', '%"entity-history":%')
                ->fetchAllAssociative();

            $lastId = $maxId;

            $idsByTab = [];
            foreach ($rows as $row) {
                $tab = $this->extractNavigationTab((string)$row['data']);
                if ($tab !== null) {
                    $idsByTab[$tab][] = $row['id'];
                }
            }

            foreach ($idsByTab as $tab => $ids) {
                $this->getDbal()->createQueryBuilder()
                    ->update('action_history_record')
                    ->set('navigation_tab', ':tab')
                    ->where('id IN (:ids)')
                    ->setParameter('tab', (string)$tab)
                    ->setParameter('ids', $ids, Connection::PARAM_STR_ARRAY)
                    ->executeStatement();
            }
        }
    }

    private function extractNavigationTab(string $data): ?string
    {
        $decoded = json_decode($data, true);
        $headers = $decoded['request']['headers'] ?? null;
        if (!is_array($headers)) {
            return null;
        }

        foreach ($headers as $name => $value) {
            if (strtolower((string)$name) === 'entity-history') {
                return is_array($value) ? (string)($value[0] ?? '') : (string)$value;
            }
        }

        return null;
    }

    private function exec(string $sql): void
    {
        try {
            $this->getPDO()->exec($sql);
        } catch (\Throwable $e) {
        }
    }
}
