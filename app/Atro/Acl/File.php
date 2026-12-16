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

namespace Atro\Acl;

use Espo\Core\Acl\Base;
use Atro\Entities\User;
use Espo\ORM\Entity;

class File extends Base
{
    public const array FILE_FIELD_TYPES = ['asset', 'image', 'file'];

    public function checkEntity(User $user, Entity $entity, $data, $action)
    {
        if ($user->isAdmin()) {
            return true;
        }

        if (!empty($entity->get('exportJobId'))) {
            $exportJob = $this->getEntityManager()->getEntity('ExportJob', $entity->get('exportJobId'));

            if (!empty($exportJob)) {
                if (!$this->getAclManager()->checkEntity($user, $exportJob, 'read')) {
                    return false;
                }
            }
        }

        if (!empty($entity->get('importJobId'))) {
            $importJob = $this->getEntityManager()->getEntity('ImportJob', $entity->get('importJobId'));

            if (!empty($importJob)) {
                if (!$this->getAclManager()->checkEntity($user, $importJob, 'read')) {
                    return false;
                }
            }
        }

        return parent::checkEntity($user, $entity, $data, $action);
    }

    public function checkEntityReadInContext(User $user, Entity $file, string $entityName, string $entityRecordId): bool
    {
        if ($this->getAclManager()->checkEntity($user, $file, 'read')) {
            return true;
        }

        if ($entityName === '' || $entityRecordId === '' || in_array($entityName, ['File', 'Note'], true)) {
            return false;
        }

        if (empty($this->getMetadata()->get(['scopes', $entityName, 'entity']))) {
            return false;
        }

        $record = $this->getEntityManager()->getEntity($entityName, $entityRecordId);
        if (empty($record) || !$this->getAclManager()->checkEntity($user, $record, 'read')) {
            return false;
        }

        return $this->isInFileField($user, $file, $record) || $this->isAttachedToStream($file, $record);
    }

    protected function isInFileField(User $user, Entity $file, Entity $record): bool
    {
        $forbiddenFields = $this->getAclManager()->getScopeForbiddenFieldList($user, $record->getEntityType(), 'read');

        foreach ($this->getMetadata()->get(['entityDefs', $record->getEntityType(), 'fields'], []) as $field => $defs) {
            if (
                in_array($defs['type'] ?? null, self::FILE_FIELD_TYPES, true)
                && !in_array($field, $forbiddenFields, true)
                && $record->get("{$field}Id") === $file->get('id')
            ) {
                return true;
            }
        }

        return false;
    }

    protected function isAttachedToStream(Entity $file, Entity $record): bool
    {
        $notes = $this->getEntityManager()->getRepository('Note')
            ->where([
                'parentType' => $record->getEntityType(),
                'parentId'   => $record->get('id'),
                'data*'      => '%"' . $file->get('id') . '"%',
            ])
            ->find();

        foreach ($notes as $note) {
            $attachmentsIds = ((array)($note->get('data') ?? []))['attachmentsIds'] ?? [];
            if (is_array($attachmentsIds) && in_array($file->get('id'), $attachmentsIds, true)) {
                return true;
            }
        }

        return false;
    }

    protected function getMetadata()
    {
        return $this->container->get('metadata');
    }
}
