---
title: Creating a module
---
## Overview
In this tutorial you will learn how to create and install your own module for AtroCore software development platform.
Example module we refer to in this guide can be found here: [https://github.com/atrocore/example-module](https://github.com/atrocore/example-module)

## Module structure
Module consist of backend and frontend parts.

![Module structure](./_assets/module-structure.png){.large}

As you can see module consist of two main folders - `app`, where the backend part is stored, and `client` - where the frontend part is stored. The root module folder should contain composer file with all information about the module as well as all its dependencies and may contain any other files such as markdown files, git files, etc.

! The PhpStorm plugin [AtroCore Toolkit](https://plugins.jetbrains.com/plugin/28159-atrocore-toolkit) can help you generate a new module automatically.


### Backend folder

`app` folder has the following structure:

- `Module.php` - main module class where module configuration (module load order, path to files, loading metadata and layouts, etc.) is described
- `Controllers` - contains the controllers of the module
- `Entities` - folder with ORM entity classes
- `Listeners` - event listener classes
- `MetadataPasses` - classes that change the metadata programmatically, found by the core without registration. See [Metadata](../02.understanding-atrocore/02.metadata/index.md#passes)
- `MetadataSources` - classes that load the database data and files for the metadata passes. See [Metadata](../02.understanding-atrocore/02.metadata/index.md#sources)
- `Repositories` - stores entities repositories where are contain queries logic.
- `Resources` - has several subfolders such as:
  - `i18n` - contain modules translations
  - `layouts` - contain module layouts
  - `metadata` - contain module metadata, which are available in the backend as instance of `Atro\Core\Utils\Metadata` class from container
  > To get data from metadata use such way `$metadata->get(['entityDefs', 'Test', 'fields', 'name', 'type'], 'varchar')`.
  Second argument means default value. In frontend metadata object is accessible from all views object by method `getMatedata`.
  For example `this.getMetadata().get(['entityDefs', 'Test', 'fields', 'name', 'type'])`.
  - Metadata has next sections:
     - `app` - application definitions
     - `clientDefs` - frontend parameters for entity types
     - `entitiyDefs` - entity definitions such as fields, links, indexes
     - `scopes` - general parameters for entity types
     - `fields` - field type definitions
- `Services` - main business logic to work with data
> A record service handles CRUD operations over entities. It extends the template of the entity type, e.g. `Atro\Core\Templates\Services\Base`.
- Main methods of the Record service are:
    - `readEntity` - get an entity record
    - `createEntity` - create new entity record
    - `updateEntity` - update entity record
    - `deleteEntity` - delete entity record
    - `findEntities` - get list of entities by search parameters, used in list view
    - `findLinkedEntities` - get list of related entities, used in relationship panels.

### Module.php

Here is a simple code example for module class.
```php
    class Module extends AbstractModule
    {
        public static function getLoadOrder(): int
        {
            return 9999;
        }

        // optional
        public function onLoad()
        {
        }
    }
```

It has only one required method that must be realized - `getLoadOrder`. It must return an integer value that point in module load order. A higher value indicates that the module will be loaded later.
 In the `onLoad` method, You can add any code that need to be executed any time your module is loaded after any incoming request.
For example, you can bind your custom classes in the [services container](../02.understanding-atrocore/01.service-container) or listen globally to any events using the [Event Manager](../02.understanding-atrocore/20.listeners).

### AfterInstall and AfterDelete steps

A module creates its default data when it is added to the system and cleans up after it is removed. Both are done by steps: small classes found without any registration.

**AfterInstall** — a class in `app/AfterInstall/` implementing `Atro\Core\ModuleManager\AfterInstallInterface`. It is run once, when the module is added to the system. The core has its own steps in `Atro\AfterInstall`, they are run once, when the system is installed.

```php
namespace ExampleModule\AfterInstall;

use Atro\Core\ModuleManager\AfterInstallInterface;
use Atro\Core\ModuleManager\Navigation;
use Espo\ORM\EntityManager;

class CreateDefaultManufacturer implements AfterInstallInterface
{
    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly Navigation $navigation
    ) {
    }

    public static function getSortOrder(): int
    {
        return 10;
    }

    public function run(): void
    {
        $manufacturer = $this->entityManager->getRepository('Manufacturer')->get();
        $manufacturer->set('name', 'Default');
        $this->entityManager->saveEntity($manufacturer);

        $this->navigation->addItems(['Manufacturer']);
    }
}
```

When the steps are run, the system is complete: the database schema, the metadata and all services are available. A step is obtained from the container, its dependencies are injected via the constructor. Create the records via the entity manager, not via SQL: a change of an entity then breaks the step loudly instead of silently. Do not catch the exceptions — a failed step fails the installation.

**AfterDelete** — a class in `app/AfterDelete/` extending `Atro\Core\ModuleManager\AbstractAfterDelete`. It is run once, after the module is removed.

```php
namespace ExampleModule\AfterDelete;

use Atro\Core\ModuleManager\AbstractAfterDelete;
use Atro\Core\ModuleManager\Navigation;

class RemoveNavigationItems extends AbstractAfterDelete
{
    public static function getSortOrder(): int
    {
        return 10;
    }

    public function run(): void
    {
        (new Navigation($this->connection))->removeItems(['Manufacturer']);
    }
}
```

When the step is run, the code of the module does not exist anymore: the `AfterDelete` folder is copied to `data/module-manager-events/{Module}/AfterDelete/` on every update, and the step is run from the copy. That is why the step gets the database connection (`$this->connection`) and the config (`$this->config`) only, and uses the classes of the core only. The entities of the module are not in the metadata anymore, so their data is changed via the connection.

**Order** — the steps of one module are run in the order of `getSortOrder()`, the lower one first. AfterInstall steps: the steps of the core are run first, then the steps of the modules in their load order (`getLoadOrder()`). AfterDelete steps of different modules are run in no particular order: each module cleans up only after itself.

### Frontend folder

All client files are saved in two main folders - `templates`, where all module templates files are stored, and `src` that contain logic that will run on the client side.

Backbone.js framework is used. You can explore its documentation via this link: https://backbonejs.org.

The frontend is based on view trees. Every page is rendered by using multiple view objects, parent view objects may have child view objects, these may have their own child objects and so on. HTML Rendering of the page is started by the child views of the last level.

Here is the example of the view `client/modules/example-module/src/views/test/record/detail.js`:
```js
    Espo.define('example-module:views/test/record/detail', 'views/record/detail',
        Dep => Dep.extend({

            // template file
            template: 'example-module:test/record/detail',

            // handlers of DOM events
            events: {
                'click a[data-action="save"]': function (e) {
                    console.log(e.currentTarget);
                }
            },

            // logic initialization
            setup() {
                // call parent setup method
                Dep.prototype.setup.call(this);

                // create child view with options parameters
                // rendering of parent view will be delayed until child view is loaded
                this.createView('someView', 'example-module/test/some-view', {
                    key1: 'value1',
                    key2: 'value2'
                });

                // listen model changing event
                this.listenTo(this.model, 'change', () => {

                });

                // listen model saving or fetching
                this.listenTo(this.model, 'sync', () => {

                });
            },

            // data that will be returned to template
            data() {
                let data = Dep.prototype.data.call(this);

                data.key1 = 'value1';

                return data;
            },


            // called after view is rendered
            afterRender() {
                Dep.prototype.afterRender.call(this);

                // get child view
                let child = this.getView('someView');

                if (child) {
                    // remove child view from DOM
                    this.clearView('someView');
                }
            }
        })
    );
```
This is an example of template file for the Detail View `client/modules/example-module/res/templates/test/record/detail.tpl`:

```html
    <div class="some-class">{{key1}}</div>
    <a class="action" data-action="save">Save</a>
```
AtroCore enables you to define custom views for certain entity types. It must be set in `app/Resources/metadata/clientDefs` folder. Here is the example `app/Resources/metadata/clientDefs/Test.json`:

```json
    {
        "controller": "controllers/record",
        "iconClass": "fas fa-square",
        "views": {
            "list": "example-module:views/test/list",
            "detail": "example-module:views/test/detail"
        },
        "recordViews": {
            "list": "example-module:views/test/record/list",
            "detail": "example-module:views/test/record/detail"
        }
    }
```

**Detail view** `example-module:views/test/detail` contains all panels, relations, header bar with buttons in the top-right corner.

**Record detail view** `example-module:views/test/record/detail` contains all the above except header bar.

**List view** `example-module:views/test/list` contains Record List view, header and Search row view.

**Record list view** `example-module:views/test/record/list` contains only rows of records.

### Composer file
Composer file in the module root directory creates configuration for composer which looks like:
```json
    {
        "name": "atrocore/example-module",
        "require": {
            "atrocore/core": "~2.1.3"
        },
        "autoload": {
            "psr-4": {
                "ExampleModule\\": "app/"
            }
        },
        "extra": {
            "atroId": "ExampleModule",
            "name": {
                "default": "ExampleModule"
            },
            "description": {
                "default": "Example Module."
            }
        }
    }
```

`atroId` contains the unique name of the module for its identification in the system. `name` and `description` are used to show the module on the `Administration > Maintenance > Updates & Modules` page.

### Module documentation

To make documentation available in the built-in docs portal, place a `docs/` folder in the module root directory. The folder must contain at least an `index.md` file — this is the entry point that the system checks to detect documentation.

The docs portal is powered by [Docsify](https://docsify.js.org) and serves all Markdown files from `docs/` via the `/api/docs` endpoint. Subdirectories are rendered as chapters in the sidebar. Numeric prefixes on folder names (e.g. `01.getting-started`) control the sort order and are stripped from the URL.

## Module Installation

Modules installation is carried out on the `Administration > Maintenance > Updates & Modules` page. To mark your module to be installed, you need to perform certain actions, which will be described below.

> Module installation in AtroCore is based on Composer. You can get detailed information about Composer by the following link https://getcomposer.org.

Module store shows all available modules, which are registered in our repository.
> In the future we will enable our solution partners to add your own modules to our module store. At this moment you can install your own module only by adding it as required in your composer.json file, that is stored in your project root directory.

In your git or other VCS repository add and commit the `composer.json` file. Structure of it described in this paragraph - [Composer file](#composer-file).

###  Creating the first module release

To be able to install the module you need to create its first release.

![Release create](./_assets/git-releases.png){.large}

Then you need to add the repository containing your module. If your module is stored in a public GitHub repository, add next block in `repositories` section in the `composer.json` file:

```json
    {
        "type": "git",
        "url": "https://github.com/atrocore/example-module"
    }
```

If you have a private repository you need to generate an access token for your GitHub account first.

> Follow the link https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/creating-a-personal-access-token to know about how create personal access token to GitHub.

When you will have the personal access token add the next section in `repositories` key:

```json
    {
        "type": "git",
        "url": "https://username:usertoken@github.com/atrocore/example-module"
    }
```

where `username` - is your GitHub username, `usertoken` - is your personal access token you have created in the previous step.

> Instead of using GitHub you can use any VCS. Follow the link to get more detailed information: https://getcomposer.org/doc/05-repositories.md#vcs

### Add the module as required

Now in the project `composer.json` file in `require` section add your module package name.

![Adding depandency](./_assets/adding-dependency-on-module.png){.large}

If you open the `Administration > Maintenance > Updates & Modules` page you will see that your module is prepared to be installed.

![Prepare for install](./_assets/module-manager-dependency.png){.large}

Click on the Update System button or run `php atrocore-installer.phar update` command from terminal to initiate the process. Your module will be installed and the system will be updated. If some error occurs during installation please check the logs in the folder `data/logs` for more detailed information.
