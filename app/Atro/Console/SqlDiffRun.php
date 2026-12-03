<?php
/**
* AtroCore Software
*
* This source file is available under GNU General Public License version 3 (GPLv3).
* Full copyright and license information is available in LICENSE.txt, located in the root directory.
*
*  @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
*  @license    GPLv3 (https://www.gnu.org/licenses/)
*/

declare(strict_types=1);

namespace Atro\Console;

/**
 * Class SqlDiffRun
 */
class SqlDiffRun extends AbstractConsole
{
    /**
     * @inheritDoc
     */
    public static function getDescription(): string
    {
        return 'Run SQL diff.';
    }

    /**
     * @inheritDoc
     */
    public function run(array $data): void
    {
        try {
            /** @var array $queries */
            $queries = $this->getContainer()->get('dataManager')->getSchemaDiff();
        } catch (\Throwable $e) {
            echo $e->getTraceAsString() . PHP_EOL;
            self::show($e->getMessage(), self::ERROR, true);
        }

        if (!empty($queries)) {
            /** @var \PDO $pdo */
            $pdo = $this->getContainer()->get('pdo');
            foreach ($queries as $query) {
                $pdo->exec($query);
                echo $query;
                self::show(' Done!', self::SUCCESS);
            }

            // the notification about the needed rebuild of the database is removed when nothing is left to rebuild
            $this->getContainer()->get('dataManager')->getSchemaDiff();
            die();
        }

        if (empty($queries)) {
            self::show('No database changes were detected.', self::SUCCESS, true);
        }

        echo implode(';' . PHP_EOL, $queries) . PHP_EOL;
        die();
    }
}
