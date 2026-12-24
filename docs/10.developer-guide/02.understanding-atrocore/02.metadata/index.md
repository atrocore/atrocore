---
title: Metadata
---

This page explains the concept of metadata in **AtroCore** and how developers can work with it to define and extend
entity structures.

## What is Metadata?

Metadata stores various useful data in the system that can be extended by any other modules, like data about entities,
including options, fields, relationships, frontend controllers, custom services and more.
These data are defined in **JSON** format in the `Resources/metadata` folder, located in the root directory of an
application or custom module.
Metadata is loaded and merged into a single structure during system initialization.

**AtroCore** uses metadata in two main layers:
* **Application Layer**: Metadata tells the system how to render fields in the UI (e.g., ```varchar``` → input,
  ```text``` → textarea), how to filter/search, and how to manage relationships.
* **Database Layer**: Metadata defines which fields and indexes should exist in the database.

## Common Metadata

Here are some commonly used metadata available in **AtroCore**:

| Data         | Description                                                                                                                                                                |
|--------------|----------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `scopes`     | Defines entity parameters, such as the type. Each file is  name  as `{EntityName}.json` (e.g. Product.json)                                                                |
| `entityDefs` | Describes the structure of an entity: its **fields**, **relationships**, **indexes**, and **collection behavior**. Each file is  name  as `{EntityName}.json`              |
| `clientDefs` | Stores data about frontend controllers, views, panels, and dashlets. This data determines the frontend behavior for entities. each file is  name  as `{EntityName}.json`   |
| `twig`       | Contains `filters.json` and `functions.json`, which register filters and functions used in script fields. Learn more in [Twig Templating](../../80.twig-tutorial/index.md). |
| `app`        | Defines application-level data. with data like `acl.json` or `adminPanels` listing the links in the Admin panel                                                            |


## Storing new data

Let's store a new data  by creating the file `Resources/metadata/examples/images.json` with the content:

```json
{
    "image1": "image1-url",
    "image2": "image2-url",
    "thumbnail":{
        "iphone": "iphone-thumbnail-url"
    },
    "sizes" : [20, 40]
}
```

## Accessing Metadata

To access data from metadata,  get `metadata`  from the service container:

```php
/** @var \Atro\Core\Utils\Metadata $metadata */
$metadata = $container->get('metadata')

$image1 = $metadata->get(['examples', 'images', 'image1'])
// $image1 is "image1-url"
$image2 = $metadata->get(['examples', 'images', 'image2'])
// $$image2 is image2-url
$image3 = $metadata->get(['examples', 'images', 'image3'])
// $image3 is null
$image3 = $metadata->get(['examples', 'images', 'image3'], 'default-image3-url')
// $image3 is 'default-image3-url'
$thumbnail =  $image3 = $metadata->get(['examples', 'images', 'thumbnail', 'iphone'])
// is iphone-thumbnail-url
```
! The PhpStorm plugin [AtroCore Toolkit](https://plugins.jetbrains.com/plugin/28159-atrocore-toolkit) can help you with the autocompletion of metadata keys.

In the frontend the metadata can be accessed from any view like this:

```js
let image1 = this.getMetadata().get(['examples', 'images', 'image1'])
```

## Extending  Metadata

One of AtroCore's most powerful features is the ability to extend and override metadata from any module.
This allows for customization without modifying core files.
There are two approaches to extending metadata:


### 1. Static Extension

You can extend existing metadata by creating files with the same path in your custom module. AtroCore loads metadata in module order, so later modules can override earlier ones.

**Example:**
To extend the `images.json` metadata we created earlier, add a file with the same path in your module:

`Resources/metadata/examples/images.json`:
```json
{
    "image2": "new-image2-url",
    "image3": "https://picsum.photos/id/2/50/50",
    "sizes": [
        "__APPEND__",
        50
    ]
}
```

Special notes:
- Values are overwritten by default
- For arrays, you can use the special `__APPEND__` keyword to add new values instead of replacing the entire array

After merging, the metadata will contain:
```json
{
    "image1": "image1-url",
    "image2": "new-image2-url",
    "image3": "https://picsum.photos/id/2/50/50",
    "thumbnail": {
        "iphone": "iphone-thumbnail-url"
    },
    "sizes": [20, 40, 50]
}
```

### 2. Dynamic Extension via Passes
For conditional metadata modifications or complex logic, a module adds metadata passes that modify the metadata programmatically. This approach is covered in [How Metadata Is Built](#how-metadata-is-built).

## Entity Management and custom Metadata

AtroCore provides a powerful Entity Manager in the administration panel that allows users with appropriate permissions to:

* Add new fields to existing entities
* Create relationships between entities
* Define entirely new custom entities

Changes made through the Entity Manager are stored as metadata files in the `data/metadata/` directory on your server. These files are merged last, so they override the JSON files of the core and of the modules.

Check the Administration Entity Manager documentation [here](../../../01.atrocore/03.administration/11.entity-management/index.md)

## Modifying the content of metadata

To modify metadata in your code, use the `set` and `save` methods:

```php
/** @var \Atro\Core\Utils\Metadata $metadata */
$metadata = $container->get('metadata');

$metadata->set($folderName, $fileName, $keyValueContains);

// apply the change
$metadata->save();
```

* `$folderName `is any directories listed in `Resources/metadata` (or `data/metadata` on your server)
* `$fileName`  Base name of the JSON file (without the `.json` extension)
* `$keyValueContains` Array of values to merge into the existing metadata

**Example:**
Let's assume we want to make the fields `name` of the entity `Product` `required`.
To achieve that, we need to set the property `required` to `true` in the field définition in `Product` entityDefs metadata.

> Learn more about how to create entities definition [here](../05.entities).

```php
/** @var \Atro\Core\Utils\Metadata $metadata */
$metadata = $container->get('metadata');

$metadata->set('entityDefs', 'Product', [
     "fields" => [
        "name" => [
            "required" => true
        ]
    ]
]);

// apply the change
$metadata->save();
```

This change will be saved to `data/metadata/entityDefs/Product.json` on your server and will override any existing definitions from modules.

> The files in `data/metadata/` of the server are merged last, so they override the JSON files of every module. The metadata passes run after this merge and can still change a value, see [Order of the Passes](#order-of-the-passes).


## How Metadata Is Built

Metadata is built from its sources, compiled once, and read by every request without being rebuilt.

1. **JSON files.** The `Resources/metadata` folders of the core and of each module, then `data/metadata`, are merged.
2. **Passes.** Ordered transformations add what can be derived: owner fields, multilingual fields, relation entities, subtypes, derivatives and so on.
3. **Compiled file.** The result is written to `data/cache/metadata.php`, which OPcache keeps in shared memory. A request includes this file and only checks that its inputs have not changed.

### Passes

A pass implements `Atro\Core\Metadata\Interfaces\MetadataPassInterface`. It receives the metadata array by reference and a `CompilationContext`. `getLoadOrder()` returns its position, see [Order of the Passes](#order-of-the-passes). The class name starts with a verb and says which transformation the pass does:

```php
<?php
namespace {ModuleNamespace}\MetadataPasses;

use Atro\Core\Metadata\CompilationContext;
use Atro\Core\Metadata\Interfaces\MetadataPassInterface;

final class AddProductLabels implements MetadataPassInterface
{
    public static function getLoadOrder(): int
    {
        return 5250;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        foreach ($context->getConfig('inputLanguageList', []) as $language) {
            $metadata['entityDefs']['Product']['fields']['label_' . $language] = ['type' => 'varchar'];
        }
    }
}
```

The passes are found automatically, in the core and in the modules: every PHP file directly in the `MetadataPasses` folder is a pass and runs, no registration is needed. A class in this folder that does not implement `MetadataPassInterface` stops the build with an error, so helper classes belong to another folder, and files in subfolders are not read.

The passes live in `app/MetadataPasses` and the sources in `app/MetadataSources` of the module, next to each other at the root of its namespace. The core uses `app/Atro/MetadataPasses` and `app/Atro/MetadataSources`. A pass groups the transformations of one topic: `process()` calls one method per transformation.

### Order of the Passes

The passes of the core and of all installed modules form one list, sorted by `getLoadOrder()`. The lowest number runs first:

- **Only the number of the pass counts.** The load order of the module and the name of the file have no influence.
- **A pass sees everything the passes before it did**, and nothing of the passes after it. The first pass gets the merged JSON files, including `data/metadata`.
- **The last pass that sets a value wins.** To change a result of the core or of another module, run after the pass that creates it. To keep a value that is already set, e.g. in the Entity Manager, use `??=` instead of `=`.
- **Each number is used only once.** Two passes with the same number stop the build with an error that names both of them, e.g. if `AddProductLabels` above returned 5120:

```
Metadata passes Pim\MetadataPasses\ConfigureProductCategoryAndListing and {ModuleNamespace}\MetadataPasses\AddProductLabels have the same load order 5120.
```

These are the passes of the core. The numbers in between are free for modules:

| Load order | Pass | What it does |
|---|---|---|
| 100 | `PrepareBaseDefinitions` | Subtype scopes, followers, user profile, data pipelines |
| 1000 | `AddEntityFeatureFields` | Parent and children links, owner, assigned user, teams, created and modified, bool filters, archive, active, tree |
| 1100 | `BuildSubtypeEntities` | Subtype entities, removal of the action set when no module provides it |
| 1200 | `BuildDerivativeEntities` | Derivative entities |
| 1300 | `AddAttributeValueEntities` | Attribute value entities |
| 1400 | `SetForeignNames` | Name fields of the linked entities |
| 1500 | `AddHierarchyFields` | Inherited fields and sorting of the children of hierarchies |
| 1600 | `AddLanguageFields` | Multilingual fields, language options, active languages |
| 1700 | `PrepareFieldTypes` | Range, unit and prefix fields, script fields, dropdown fields |
| 1800 | `AddFileThumbnailFields` | Thumbnail fields of files |
| 1900 | `SetAclActions` | ACL actions of the entities |
| 2000 | `AddPersonalDataEntities` | Personal data entities |
| 2100 | `AddNotificationTransportsAndRules` | Notification transports and rules |
| 2200 | `BuildAssociatedRecordEntities` | Associated records |
| 2300 | `AddClassificationLinks` | Classifications of entities |
| 2400 | `AddMasterDataDefinitions` | Link resolutions, key grouping consolidations, matchings and clusters |
| 2500 | `RegisterActions` | Preview templates, custom actions and condition types, dynamic actions |
| 2600 | `SetTextFiltersAndSlugIndexes` | Text filter fields, indexes of slug fields |
| 10000 | `BuildRelationEntities` | Relation entities and their sort order |
| 10100 | `SetScopeDefaultsAndCheckEntityMethods` | Default parameters of the scopes, check of the entity methods |
| 11000 | `PruneFieldDefinitions` | Removal of redundant field parameters |

#### Choosing the Number

| Load order | Use it when the pass |
|---|---|
| 101 to 999 | prepares definitions that the core extends, e.g. a multilingual field: `AddLanguageFields` (1600) then adds its language fields. |
| 1001 to 2599 | has to run between two passes of the core, e.g. 1650 after the language fields and before the unit fields. |
| 5000 to 9999 | needs the result of the core. This is the usual place. `BuildRelationEntities` still creates the relation entities of the links it adds. |
| 10200 to 10999 | reads or changes the relation entities or the default parameters of the scopes. |
| above 11000 | must have the last word. The redundant field parameters are already removed at this point, so the pass must not add them again. |

In the range 5000 to 9999, start with the load order of the module, e.g. 5120 for a module with the load order 5120, and take the next free number if it is used. A pass that needs the result of another module gets a higher number than the pass of that module.

#### Example

A module adds the multilingual field `slogan` to products and makes all its language versions required. This takes two passes, because the list of the language versions, `lingualFields`, is created by the core pass `AddLanguageFields` (1600):

| Load order | Pass | Result |
|---|---|---|
| 150 | `AddSloganField` of the module | `slogan` exists with `isMultilang`. |
| 1600 | `AddLanguageFields` of the core | `sloganDeDe`, `sloganFrFr`, … are created and listed in `lingualFields` of `slogan`. |
| 5250 | `RequireSloganInAllLanguages` of the module | Every field of `lingualFields` is required. |

```php
public function process(array &$metadata, CompilationContext $context): void
{
    foreach ($metadata['entityDefs']['Product']['fields']['slogan']['lingualFields'] ?? [] as $field) {
        $metadata['entityDefs']['Product']['fields'][$field]['required'] = true;
    }
}
```

With the number 1550, `RequireSloganInAllLanguages` would run before `AddLanguageFields`, find no `lingualFields` and change nothing.

### Inputs of a Pass

A pass reads the metadata array and its inputs through the `CompilationContext` only. The context records every input, and each request checks the compiled file against these inputs. That is how the compiled metadata stays up to date without any manual cache invalidation.

| Input | Method | The compiled metadata is rebuilt when |
|---|---|---|
| Configuration | `getConfig('key', $default)` | the value of the key changes. |
| Cached source | `getSource(SomeSource::class)` | the cache file of the source is removed. |
| Live source | `getSource(SomeSource::class)` | the result of the source changes. |
| Reference data | `getReferenceData('Locale')` | the content of `data/reference-data/Locale.json` changes, or the file is created or deleted. |
| Database driver | `getDatabaseDriver()` | never: it is part of the installation. |
| Installed modules | `isModuleInstalled('Pim')` | a module is installed or removed, which clears the cache. |

Reference data is tracked by a hash of its content, not by its modification time. A reference data file that exists but cannot be read makes the build fail.

A pass gets every external input through the `CompilationContext`, and two builds with the same inputs must give the same metadata. A pass must therefore not use:

| Category | Forbidden |
|---|---|
| Container and services | `Container`, `getContainer()`, `EntityManager`, `getEntityManager()`, `getRepository()`, `DataManager`, `getDataManager()`, `getMemoryStorage()` |
| Database | `Connection`, `getDbal()`, `getConnection()` |
| Filesystem | `file_exists()`, `file_get_contents()`, `is_file()`, `is_dir()`, `glob()`, `scandir()`, `Util::scanDir()`, `opendir()`, `fopen()`, `DirectoryIterator`, `RecursiveDirectoryIterator`, `FilesystemIterator`, `SplFileObject` |
| External programs and network | `exec()`, `shell_exec()`, `system()`, `passthru()`, `proc_open()`, `popen()`, `curl_init()` |
| Environment and request | `getenv()`, `$_SERVER`, `$_ENV`, `$_GET`, `$_POST`, `$_COOKIE`, `$_SESSION` |
| Non-deterministic values | `time()`, `date()`, `microtime()`, `rand()`, `random_int()`, `uniqid()` |

Database data and files are read by sources, reference data by `getReferenceData()` and configuration by `getConfig()`. The passes are the classes of the `MetadataPasses` folders of the core and of the modules.

### Sources

A source returns an array that a pass reads with `$context->getSource(SomeSource::class)`. The compiler loads each source at most once per metadata initialization, whichever kind it is and however many passes read it. A source is either cached or live; a class that is neither stops the build with an error.

**Cached sources** read data that changes only through the application, e.g. records of the database. They extend `Atro\Core\Metadata\Sources\AbstractCachedMetadataSource`, which implements `CachedMetadataSourceInterface` and provides `$this->config` and `$this->dbal`:

```php
<?php
namespace {ModuleNamespace}\MetadataSources;

use Atro\Core\Metadata\Sources\AbstractCachedMetadataSource;
use Doctrine\DBAL\ParameterType;

class ActiveChannels extends AbstractCachedMetadataSource
{
    public function getName(): string
    {
        return 'active_channels';
    }

    public function load(): array
    {
        return $this->dbal->createQueryBuilder()
            ->select('id, code')
            ->from('channel')
            ->where('deleted = :false')
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchAllAssociative();
    }
}
```

The result is cached in `data/cache/<name>.json`. Code that changes the underlying records removes this cache in `afterSave`, `afterRemove` and `afterRestore` of the repository, or in a listener when the entity belongs to another module:

```php
$this->getDataManager()->removeCacheData('active_channels');
```

Removing the cache file is all that is needed: the next request sees that the source is missing and rebuilds the metadata.

The `AfterInstall` and `AfterDelete` steps of a module do not remove the cache of a source: the whole cache is cleared before and after they run.

**Live sources** read inputs that change outside the application, e.g. the custom code classes in `data/custom-code`. They implement `Atro\Core\Metadata\Sources\Interfaces\LiveMetadataSourceInterface` and get neither the configuration nor a database connection. A live source runs on every metadata initialization, also when the compiled file is used, so it must be fast, free of side effects and return the same array for the same inputs, in a stable order. Its result is not stored: the compiled file keeps only the class and the hash of the result, and the metadata is rebuilt when the hash changes. When it is rebuilt, the passes get the result that was already computed for the check.

```php
<?php
namespace {ModuleNamespace}\MetadataSources;

use Atro\Core\Metadata\Sources\Interfaces\LiveMetadataSourceInterface;
use Atro\Core\Utils\Util;

class CustomExporters implements LiveMetadataSourceInterface
{
    public function load(): array
    {
        $fileNames = Util::scanDir('data/custom-code/CustomExporters');
        sort($fileNames, SORT_STRING);

        return $fileNames;
    }
}
```

### Metadata Listeners

Metadata is not dispatched as events. A `Listeners/Metadata.php` class of a module is ignored, and its logic belongs in passes and sources.

### Caching Behavior

* Cached location: `data/cache/metadata.php`.
* The file is rebuilt when the cache is cleared, when the metadata is saved from the Entity Manager, and when one of its inputs changes.
* Run `php console.php clear cache` after changing metadata files or the code of a pass.
* The compiled file is written by the first request that builds it, also right after the cache is cleared.
* While a system update is running, the metadata is built on each request and not saved.

> **Developer Tip:** During development, you can disable caching by setting `useCache` to `false` in `data/config.php`. The metadata is then rebuilt with every request. The CLI never uses the compiled file.

### API Access

You can retrieve the complete metadata through the API using:
```
GET /api/Metadata
```

For more information about the AtroCore API, see the [REST API documentation](../../10.rest-api/index.md).

## Troubleshooting

- If metadata changes aren't applied, ensure you've cleared the cache
- Check JSON syntax for errors in your metadata files
- Verify file paths match the expected structure
- For dynamic extensions, check that the pass is in `app/MetadataPasses` of the module and that its load order places it after the passes it depends on
- Use logging to debug metadata loading issues

---

This documentation covers the core concepts of metadata in AtroCore. For entity-specific metadata details, refer to the [Entities documentation](../05.entities).
