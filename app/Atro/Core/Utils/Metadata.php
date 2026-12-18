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

namespace Atro\Core\Utils;

use Atro\Core\Container;
use Atro\Core\DataManager;
use Atro\Core\EventManager\Event;
use Atro\Core\EventManager\Manager as EventManager;
use Atro\Core\Exceptions\Error;
use Atro\Core\ModuleManager\Manager as ModuleManager;

class Metadata
{
    public const SUBTYPE_FIELD_UNSUPPORTED_TYPES = ['linkMultiple', 'address', 'password'];

    private const ADDITIONAL_FIELD_COPIED_PARAMS = [
        'readOnly',
        'notStorable',
        'layoutListDisabled',
        'layoutDetailDisabled',
        'massUpdateDisabled',
        'filterDisabled',
    ];

    private Container $container;
    private ModuleManager $moduleManager;
    private EventManager $eventManager;
    private DataManager $dataManager;

    private $data = null;
    private ?string $dataHash = null;
    private string $customPath = 'data/metadata';
    private array $deletedData = [];
    private array $changedData = [];

    public function __construct(Container $container)
    {
        $this->container     = $container;
        $this->dataManager   = $container->get('dataManager');
        $this->moduleManager = $container->get('moduleManager');
        $this->eventManager  = $container->get('eventManager');
    }

    public function isCached(): bool
    {
        return $this->dataManager->isCacheExist('metadata');
    }

    private const FULL_CACHE_NAME = 'metadata_full';

    private const DEPENDENCY_DIRS = [
        'data/reference-data',
        'data/metadata',
        'data/custom-code/CustomActions',
        'data/custom-code/CustomConditionTypes',
    ];

    private const IGNORED_CONFIG_KEYS = ['cacheTimestamp' => true];

    public function init(bool $reload = false): void
    {
        $this->dataHash = null;

        if (!$reload) {
            $cached = $this->loadFullCache();
            if ($cached !== null) {
                $this->data = $cached['data'];
                $this->dataHash = $cached['hash'] ?? null;
                return;
            }
        }

        $configFingerprint = $this->getConfigFingerprint();
        $directoriesFingerprint = $this->getDirectoriesFingerprint();
        $this->dataManager->startRecording();

        try {
            $data = $reload ? null : $this->dataManager->getCacheData('metadata');
            if ($data === null) {
                $data = $this
                    ->getEventManager()
                    ->dispatch('Metadata', 'loadData', new Event(['data' => $this->loadData()]))
                    ->getArgument('data');

                $this->dataManager->setCacheData('metadata', $data);
            }

            $data = $this
                ->getEventManager()
                ->dispatch('Metadata', 'modify', new Event(['data' => $data]))
                ->getArgument('data');

            $data = $this
                ->getEventManager()
                ->dispatch('Metadata', 'afterInit', new Event(['data' => $data]))
                ->getArgument('data');

            $this->clearMetadata($data);
        } finally {
            $caches = $this->dataManager->stopRecording();
        }

        $this->data = $data;

        $this->storeFullCache($data, $caches, $configFingerprint, $directoriesFingerprint);
    }

    private function loadFullCache(): ?array
    {
        if (!$this->dataManager->isUseCache(self::FULL_CACHE_NAME)) {
            return null;
        }

        $cached = $this->dataManager->getPhpCache(self::FULL_CACHE_NAME);
        if ($cached === null || !$this->isFullCacheValid($cached['dependencies'])) {
            return null;
        }

        return $cached;
    }

    public function getDataHash(): string
    {
        $data = $this->getData();

        if ($this->dataHash === null) {
            $this->dataHash = $this->computeDataHash($data);
        }

        return $this->dataHash;
    }

    private function computeDataHash(array $data): string
    {
        return hash('xxh3', serialize($data));
    }

    private function isFullCacheValid(array $dependencies): bool
    {
        foreach ($dependencies['caches'] as $name => $hash) {
            if ($this->dataManager->getCacheFingerprint($name) !== $hash) {
                return false;
            }
        }

        return $this->getConfigFingerprint() === $dependencies['config']
            && $this->getDirectoriesFingerprint() === $dependencies['directories'];
    }

    private function storeFullCache(array $data, ?array $caches, string $configFingerprint, string $directoriesFingerprint): void
    {
        if ($caches === null || !$this->dataManager->isCacheWritable(self::FULL_CACHE_NAME) || !$this->container->get('config')->get('isInstalled', false)) {
            return;
        }

        $this->dataHash = $this->computeDataHash($data);

        $this->dataManager->setPhpCache(self::FULL_CACHE_NAME, [
            'dependencies' => [
                'caches'      => $caches,
                'config'      => $configFingerprint,
                'directories' => $directoriesFingerprint,
            ],
            'hash'         => $this->dataHash,
            'data'         => $data,
        ]);
    }

    private function getConfigFingerprint(): string
    {
        return hash('xxh3', serialize(array_diff_key($this->container->get('config')->getData(), self::IGNORED_CONFIG_KEYS)));
    }

    private function getDirectoriesFingerprint(): string
    {
        $entries = [];
        foreach (self::DEPENDENCY_DIRS as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $entries[] = $file->getPathname() . ':' . $file->getMTime() . ':' . $file->getSize();
            }
        }
        sort($entries);

        return hash('xxh3', implode('|', $entries));
    }

    public function getFieldList(string $scope, string $field): array
    {
        // prepare result
        $result = [];

        // get field data
        $fieldData = $this->get("entityDefs.$scope.fields.$field");

        if (!empty($fieldData)) {
            // prepare result
            $result[$field] = $fieldData;

            $additionalFields = $this->getAdditionalFieldList($field, $fieldData, $this->get('fields', []));
            if (!empty($additionalFields)) {
                // prepare result
                $result = $result + $additionalFields;
            }
        }

        return $result;
    }

    /**
     * Get Metadata
     *
     * @param mixed string|array $key
     * @param mixed $default
     *
     * @return mixed
     */
    public function get($key = null, $default = null)
    {
        return Util::getValueByKey($this->getData(), $key, $default);
    }

    /**
     * Get All Metadata context
     *
     * @param bool $isJSON
     * @param bool $reload
     *
     * @return string|array
     */
    public function getAll(bool $isJSON = false, bool $reload = false)
    {
        if ($reload) {
            $this->init($reload);
        }

        if ($isJSON) {
            return json_encode($this->data);
        }

        return $this->data;
    }

    public function getAllForFrontend(): array
    {
        $data = $this->getData();

        $frontendHiddenPathList = $data['app']['frontendHiddenPathList'] ?? [];
        $frontendHiddenPathList[] = ['app', 'frontendHiddenPathList'];

        foreach ($frontendHiddenPathList as $path) {
            $this->unsetPath($data, $path);
        }

        foreach ($data['entityDefs'] ?? [] as $entityType => $entityDefs) {
            if (!is_array($entityDefs['fields'] ?? null) || array_key_exists('id', $entityDefs['fields'])) {
                continue;
            }

            $data['entityDefs'][$entityType]['fields'] = ['id' => ['type' => 'varchar', 'emDisabled' => true]] + $entityDefs['fields'];
        }

        return $this
            ->getEventManager()
            ->dispatch('FrontendMetadata', 'modify', new Event(['data' => $data]))
            ->getArgument('data');
    }

    /**
     * Get metadata array
     *
     * @return array
     */
    protected function getData()
    {
        if (empty($this->data) || !is_array($this->data)) {
            $this->init();
        }

        return $this->data;
    }

    private function unsetPath(array &$data, array $path, int $depth = 0): bool
    {
        $key = $path[$depth] ?? null;
        if ((!is_string($key) && !is_int($key)) || !array_key_exists($key, $data)) {
            return false;
        }

        if ($depth === count($path) - 1) {
            unset($data[$key]);

            return true;
        }

        if (!is_array($data[$key]) || !$this->unsetPath($data[$key], $path, $depth + 1)) {
            return false;
        }

        if ($depth > 0 && $data[$key] === []) {
            unset($data[$key]);
        }

        return true;
    }

    public function loadData(bool $ignoreCustom = false): array
    {
        $content = $this->readMetadataDir(CORE_PATH . '/Atro/Resources/metadata');
        foreach ($this->getModules() as $module) {
            $content = DataUtil::merge($content, $this->readMetadataDir($module->getAppPath() . 'Resources/metadata'));
        }

        if (!$ignoreCustom) {
            $content = DataUtil::merge($content, $this->readMetadataDir($this->customPath));
        }

        return $this->addAdditionalFields($content);
    }

    private function readMetadataDir(string $path): array
    {
        $data = [];

        foreach (glob($path . '/*', GLOB_ONLYDIR) as $dir) {
            $section = basename($dir);
            $data[$section] = [];

            foreach (glob($dir . '/*.json') as $file) {
                $content = json_decode(file_get_contents($file), true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $GLOBALS['log']->emergency("Syntax error in $file");
                    $content = [];
                }

                $data[$section][basename($file, '.json')] = $content;
            }
        }

        return $data;
    }

    /**
     * @return EventManager
     */
    public function getEventManager(): EventManager
    {
        return $this->eventManager;
    }

    private function addAdditionalFields(array $data): array
    {
        if (empty($data['entityDefs']) || !is_array($data['entityDefs'])) {
            return $data;
        }

        $fieldDefinitionList = $data['fields'] ?? [];

        foreach ($data['entityDefs'] as $entityType => $entityDefs) {
            if (!is_array($entityDefs['fields'] ?? null)) {
                continue;
            }

            $fields = &$data['entityDefs'][$entityType]['fields'];

            foreach (array_keys($entityDefs['fields']) as $field) {
                if (!is_array($fields[$field])) {
                    continue;
                }

                $fieldTypeDefs = $fieldDefinitionList[$fields[$field]['type'] ?? '']['fieldTypeDefs'] ?? null;
                if (!empty($fieldTypeDefs)) {
                    $fields[$field] = array_merge($fields[$field], $fieldTypeDefs);
                }

                foreach ($this->getAdditionalFieldList($field, $fields[$field], $fieldDefinitionList) as $subField => $subFieldParams) {
                    $fields[$subField] = isset($fields[$subField])
                        ? DataUtil::merge($subFieldParams, $fields[$subField])
                        : $subFieldParams;
                }
            }

            $fields['_meta'] = [
                'type'                 => 'jsonObject',
                'notStorable'          => true,
                'protected'            => true,
                'layoutListDisabled'   => true,
                'layoutDetailDisabled' => true,
                'massUpdateDisabled'   => true,
                'filterDisabled'       => true,
                'importDisabled'       => true,
                'exportDisabled'       => true,
                'emHidden'             => true,
            ];

            unset($fields);
        }

        return $data;
    }

    /**
     * Get metadata definition in custom directory
     *
     * @param string|array $key
     * @param mixed        $default
     *
     * @return object|mixed
     */
    public function getCustom($key1, $key2, $default = null)
    {
        $filePath = $this->getCustomFilePath($key1, $key2);
        if (!file_exists($filePath)) {
            return $default;
        }

        return json_decode(file_get_contents($filePath), true) ?: $default;
    }

    /**
     * Set and save metadata in custom directory. The data is not merging with existing data. Use getCustom() to get existing data.
     *
     * @param string $key1
     * @param string $key2
     * @param array  $data
     *
     * @return boolean
     */
    public function saveCustom($key1, $key2, $data)
    {
        if (is_object($data)) {
            foreach ($data as $key => $item) {
                if ($item == new \stdClass()) {
                    unset($data->$key);
                }
            }
        }

        $this->writeCustomFile($this->getCustomFilePath($key1, $key2), $data);

        $this->init(true);

        return true;
    }

    /**
     * Set Metadata data
     * Ex. $key1 = menu, $key2 = Account then will be created a file metadataFolder/menu/Account.json
     *
     * @param string $key1
     * @param string $key2
     * @param JSON string $data
     *
     * @return bool
     */
    public function set($key1, $key2, $data)
    {
        if (is_array($data)) {
            foreach ($data as $key => $item) {
                if (is_array($item) && empty($item)) {
                    unset($data[$key]);
                }
            }
        }

        $newData = array(
            $key1 => array(
                $key2 => $data,
            ),
        );

        $this->changedData = Util::merge($this->changedData, $newData);
        $this->data        = Util::merge($this->getData(), $newData);
        $this->dataHash    = null;

        $this->undelete($key1, $key2, $data);
    }

    /**
     * Unset some fields and other stuff in metadat
     *
     * @param string         $key1
     * @param string         $key2
     * @param array | string $unsets Ex. 'fields.name'
     *
     * @return bool
     */
    public function delete($key1, $key2, $unsets = null)
    {
        if (!is_array($unsets)) {
            $unsets = (array)$unsets;
        }

        switch ($key1) {
            case 'entityDefs':
                //unset related additional fields, e.g. a field with "address" type
                $fieldDefinitionList = $this->get('fields', []);

                $unsetList = $unsets;
                foreach ($unsetList as $unsetItem) {
                    if (preg_match('/fields\.([^\.]+)/', $unsetItem, $matches) && isset($matches[1])) {
                        $fieldName = $matches[1];
                        $fieldPath = [$key1, $key2, 'fields', $fieldName];

                        $additionalFields = $this->getAdditionalFieldList($fieldName, $this->get($fieldPath, []), $fieldDefinitionList);
                        foreach (array_keys($additionalFields) as $additionalFieldName) {
                            $unsets[] = 'fields.' . $additionalFieldName;
                        }
                    }
                }
                break;
        }

        $normalizedData    = array(
            '__APPEND__',
        );
        $metadataUnsetData = array();
        foreach ($unsets as $unsetItem) {
            $normalizedData[]    = $unsetItem;
            $metadataUnsetData[] = implode('.', array($key1, $key2, $unsetItem));
        }

        $unsetData = array(
            $key1 => array(
                $key2 => $normalizedData
            )
        );

        $this->deletedData = Util::merge($this->deletedData, $unsetData);
        $this->deletedData = Util::unsetInArrayByValue('__APPEND__', $this->deletedData, true);

        $this->data = Util::unsetInArray($this->getData(), $metadataUnsetData, true);
        $this->dataHash = null;
    }

    /**
     * Undelete the deleted items
     *
     * @param string $key1
     * @param string $key2
     * @param array  $data
     *
     * @return void
     */
    protected function undelete($key1, $key2, $data)
    {
        if (isset($this->deletedData[$key1][$key2])) {
            foreach ($this->deletedData[$key1][$key2] as $unsetIndex => $unsetItem) {
                $value = Util::getValueByKey($data, $unsetItem);
                if (isset($value)) {
                    unset($this->deletedData[$key1][$key2][$unsetIndex]);
                }
            }
        }
    }

    /**
     * Clear unsaved changes
     *
     * @return void
     */
    public function clearChanges()
    {
        $this->changedData = array();
        $this->deletedData = array();
        $this->init(true);
    }

    /**
     * Save changes
     *
     * @return bool
     */
    public function save()
    {
        $result = true;
        if (!empty($this->changedData)) {
            foreach ($this->changedData as $key1 => $keyData) {
                foreach ($keyData as $key2 => $data) {
                    if (!empty($data)) {
                        $filePath = $this->getCustomFilePath($key1, $key2);
                        $result &= $this->writeCustomFile($filePath, Util::merge($this->readCustomFile($filePath), is_array($data) ? $data : json_decode($data, true)));
                    }
                }
            }
        }

        if (!empty($this->deletedData)) {
            foreach ($this->deletedData as $key1 => $keyData) {
                foreach ($keyData as $key2 => $unsetData) {
                    if (!empty($unsetData)) {
                        $rowResult = $this->unsetInCustomFile($this->getCustomFilePath($key1, $key2), $unsetData);
                        if ($rowResult == false) {
                            $GLOBALS['log']->warning('Metadata items [' . $key1 . '.' . $key2 . '] can be deleted for custom code only.');
                        }
                        $result &= $rowResult;
                    }
                }
            }
        }

        if ($result == false) {
            throw new Error("Error saving metadata. See log file for details.");
        }

        $this->clearChanges();

        return (bool)$result;
    }

    private function getAdditionalFieldList(string $field, array $fieldParams, array $fieldTypeDefs): array
    {
        $subFields = $fieldTypeDefs[$fieldParams['type'] ?? '']['fields'] ?? null;
        if (empty($subFields) || !is_array($subFields)) {
            return [];
        }

        $copiedParams = array_intersect_key($fieldParams, array_flip(self::ADDITIONAL_FIELD_COPIED_PARAMS));

        $result = [];
        foreach ($subFields as $subField => $subFieldParams) {
            $result[Util::getNaming($field, $subField, 'postfix')] = array_merge($copiedParams, $subFieldParams);
        }

        return $result;
    }

    private function getCustomFilePath(string $key1, string $key2): string
    {
        return "{$this->customPath}/$key1/$key2.json";
    }

    private function readCustomFile(string $filePath): array
    {
        if (!file_exists($filePath)) {
            return [];
        }

        return json_decode(file_get_contents($filePath), true) ?: [];
    }

    private function writeCustomFile(string $filePath, mixed $data): bool
    {
        if (!is_dir(dirname($filePath))) {
            mkdir(dirname($filePath), 0777, true);
        }

        $content = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return file_put_contents($filePath, $content, LOCK_EX) !== false;
    }

    private function unsetInCustomFile(string $filePath, array|string $unsets): bool
    {
        $data = Util::unsetInArray($this->readCustomFile($filePath), $unsets, true);
        if (!empty($data)) {
            return $this->writeCustomFile($filePath, $data);
        }

        return !file_exists($filePath) || unlink($filePath);
    }

    public function getEntityPath(string $entityName, string $delim = '\\'): string
    {
        // for derivative entities
        if (!empty($primaryEntityId = $this->get("scopes.$entityName.primaryEntityId"))) {
            $entityName = $primaryEntityId;
        }

        return $this->getScopeClass($entityName, 'entities', 'Entities', $delim);
    }

    public function getRepositoryPath(string $entityName, string $delim = '\\'): string
    {
        // for derivative entities
        if (!empty($primaryEntityId = $this->get("scopes.$entityName.primaryEntityId"))) {
            $entityName = $primaryEntityId;
        }

        // for derivative relations
        if (!empty($entityId = $this->get("scopes.$entityName.derivativeForRelation"))) {
            $entityName = $entityId;
        }

        return $this->getScopeClass($entityName, 'repositories', 'Repositories', $delim);
    }

    protected function getScopeClass(string $entityName, string $appKey, string $folder, string $delim): string
    {
        if (!empty($className = $this->get(['app', $appKey, $entityName]))) {
            return $delim === '\\' ? $className : str_replace('\\', $delim, ltrim($className, '\\'));
        }

        $className = Util::normilizeClassName(ucfirst($entityName));

        foreach (array_unique(array_filter([$this->getScopeModuleName($entityName), 'Atro'])) as $namespace) {
            $path = implode($delim, [$namespace, $folder, $className]);
            if (class_exists($path)) {
                return $path;
            }
        }

        return "\\Atro\\Core\\Templates\\$folder\\" . $this->get("scopes.$entityName.type");
    }

    public function getSubtypeScope(string $supertype, ?string $type): ?string
    {
        if ($type === null || $type === '') {
            return null;
        }

        return $this->get(['scopes', $supertype, 'subtypeScopes', $type]);
    }

    /** @return array{entityName: string, field: string, attribute: string, type: string}|null */
    public function getSubtypeField(string $supertype, string $name): ?array
    {
        $pos = strpos($name, '_');
        if (empty($pos) || empty($this->get(['scopes', $supertype, 'hasSubtypeFields']))) {
            return null;
        }

        $subtype = substr($name, 0, $pos);
        $attribute = substr($name, $pos + 1);

        if ($attribute === '' || $this->get(['scopes', $subtype, 'supertypeId']) !== $supertype) {
            return null;
        }

        $field = $attribute;
        if (
            empty($this->get(['entityDefs', $subtype, 'fields', $field, 'type']))
            && preg_match('/^(.+)(Id|Name)$/', $attribute, $matches)
            && in_array($this->get(['entityDefs', $subtype, 'fields', $matches[1], 'type']), ['link', 'file', 'image'], true)
        ) {
            $field = $matches[1];
        }

        if (!$this->isSubtypeFieldSupported($subtype, $field)) {
            return null;
        }

        return [
            'entityName' => $subtype,
            'field'      => $field,
            'attribute'  => $attribute,
            'type'       => $this->get(['entityDefs', $subtype, 'fields', $field, 'type']),
        ];
    }

    public function isSubtypeFieldSupported(string $subtype, string $field): bool
    {
        $defs = $this->get(['entityDefs', $subtype, 'fields', $field]);

        return !empty($defs['type'])
            && $field !== 'id'
            && empty($defs['supertypeField'])
            && empty($defs['notStorable'])
            && !in_array($defs['type'], self::SUBTYPE_FIELD_UNSUPPORTED_TYPES, true);
    }

    /**
     * @return string[]
     */
    public function getSubtypesWithField(string $supertype, string $field): array
    {
        if (!empty($this->get(['entityDefs', $supertype, 'fields', $field, 'type']))) {
            return [];
        }

        $result = [];
        foreach ($this->get(['scopes'], []) as $scope => $defs) {
            if (($defs['supertypeId'] ?? null) === $supertype && $this->isSubtypeFieldSupported($scope, $field)) {
                $result[] = $scope;
            }
        }

        return $result;
    }

    public static function prepareSubtypeFieldDefs(string $name, array $fieldDefs, array $linkDefs = []): array
    {
        unset($fieldDefs['view'], $fieldDefs['conditionalProperties'], $fieldDefs['required'], $fieldDefs['default']);

        if (!empty($linkDefs['entity'])) {
            $fieldDefs['entity'] ??= $linkDefs['entity'];
        }

        $fieldDefs['name'] = $name;
        $fieldDefs['readOnly'] = true;

        return $fieldDefs;
    }

    public function getScopeModuleName(string $scopeName): ?string
    {
        return $this->get("scopes.$scopeName.module");
    }

    public function getModules(): array
    {
        return $this->moduleManager->getModules();
    }

    public function isModuleInstalled(string $id): bool
    {
        foreach ($this->getModules() as $name => $module) {
            if ($name == $id) {
                return true;
            }
        }

        return false;
    }

    public function getDataManager(): DataManager
    {
        return $this->dataManager;
    }

    public function getConfig(): Config
    {
        return $this->container->get('config');
    }

    protected function clearMetadata(array &$data): void
    {
        $boolParameters = [
            'notNull',
            'required',
            'audited',
            'readOnly',
            'unique',
            'index',
            'tooltip',
            'notStorable',
            'emHidden',
            'emDisabled',
            'importDisabled',
            'exportDisabled',
            'massUpdateDisabled',
            'filterDisabled',
            'relationVirtualField',
        ];

        foreach ($data['entityDefs'] as $entityType => $entityDefs) {
            if (empty($entityDefs['fields'])) {
                continue;
            }

            foreach ($entityDefs['fields'] as $field => $fieldDefs) {
                if (!isset($fieldDefs['type'])) {
                    unset($data['entityDefs'][$entityType]['fields'][$field]);
                    continue;
                }

                foreach ($boolParameters as $param) {
                    if (isset($fieldDefs[$param]) && $fieldDefs[$param] === false) {
                        if ($fieldDefs['type'] === 'bool' && $param === 'notNull') {
                            continue;
                        }
                        unset($data['entityDefs'][$entityType]['fields'][$field][$param]);
                    }
                }
            }
        }
    }
}
