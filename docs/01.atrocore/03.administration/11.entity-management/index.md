---
title: Entity Management
---

AtroCore offers highly flexible, scalable and configurable mechanisms that enable customers to manage and use their data efficiently without being tied to rigid structures.
You have the opportunity to create your own data structure on your environment according to your own needs. This is what the Entity Manager is for.
It allows you to create and delete new entities (tables) and relationships between them, add fields to entities, and configure entity parameters.

## Entity configuration

To manage entities, go to `Administration / Entities`. Here you can create new entities and configure existing ones.

![entity-details](./_assets/entity-details.png){.large}

For an entity, the following record actions are available:

- **Delete** - only for custom entities. An entity that has [subtypes](01.entity-types/index.md#subtype) is deleted after its subtypes, a subtype is deleted after its records.
- **Duplicate** - all fields of the entity are copied as well, except for fields of the [Multiple Link](02.data-types/index.md#multiple-link) type. Not available for derived entities.
- **Reset to default** - only for the entities of AtroCore and its modules. The configuration of the entity returns to the one delivered by AtroCore or the module. A custom entity has no default configuration, so the action is not offered for it.

### Required fields

Creating an entity starts with choosing its type in the **Entity: Select type** dialog: [Base](01.entity-types/index.md#base), [Hierarchy](01.entity-types/index.md#hierarchy) or [Subtype](01.entity-types/index.md#subtype). The form of the entity opens after that. The following fields must be filled:

| **Field Name** | **Description**                                                                         |
| -------------- | --------------------------------------------------------------------------------------- |
| Type           | Type of the entity, chosen in the dialog                                                |
| Supertype      | Only for a Subtype: the entity the subtype extends                                      |
| Code           | Entity name. The code of a subtype starts with the code of its supertype followed by `Type`, e.g. `ProductTypeBundle` |
| Name Singular  | Singular name of the entity that will be displayed in the interface                     |
| Name Plural    | The name of the entity in the plural that will be displayed in the interface            |

> Type, Supertype and Code cannot be changed after entity creation.

For detailed information about entity types and their capabilities, see [Entity Types](../11.entity-management/01.entity-types/).

### Configuration fields

After creating an entity, you can configure the following fields in the Details panel:

<!-- TODO: enhance Status field description -->

| **Field Name**                             | **Description**                                                                                                                                                                    |
| ------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Disabled                                   | This option makes the entity unavailable for editing. When it is activated, the entity is available only in view mode                                                              |
| Disable Activities                         | Disable [activity](../../06.activities/) tracking for this entity                                                                                                                  |
| Disable action logging                     | Disable [action](../14.access-management/04.action-history/) logging for this entity                                                                                               |
| Icon                                       | Icon to be displayed before the entity name in the [navigation menu](../13.user-interface/01.navigation/) and [favorites](../../05.toolbar/02.favorites/). If not set, the first letter of the entity name is used. See [User interface](../13.user-interface/) for how to enable or disable this. |
| Archivable                                 | Enable this option to be able to archive entity records (the "Archive" field of the Boolean type is automatically added)                                                           |
| Activable                                  | This property allows you to activate and deactivate entity records (the "Active" field of the Boolean type is automatically added)                                                 |
| Default order field                        | A field by which records are sorted in the list view. By default records are sorted by [ID](../11.entity-management/02.data-types/index.md#identifiers)                             |
| Default order direction                    | Order of sorting, possible options: Ascending, Descending (by default)                                                                                                             |
| Status field                               | Updates of this field are logged in stream                                                                                                                                         |
| Delete without confirmation                | If checked, the individual record is deleted without user confirmation. Deletion of multiple records is still to be confirmed                                                      |
| Enable Tree                                | Available for [Base](01.entity-types/index.md#base) entities. Adds the "Parent" and "Children" relations of the entity to itself and shows the records as a tree in the left sidebar. See [Base](01.entity-types/index.md#base) for details. |
| Permanent deletion period, days            | Records for this entity are permanently deleted XX days after the deletion date. This field is not used in [Relation](../../03.administration/11.entity-management/01.entity-types/index.md#relation) entity type. See [Scheduled Jobs](../05.system-jobs/01.scheduled-jobs/index.md#clear-deleted-data) for details. |
| Auto-delete period, in days                | Records that exist longer than the specified period will be deleted from the system. This field is used in [Archive](../../03.administration/11.entity-management/01.entity-types/index.md#archive) entity type. See Scheduled Jobs for details.                                                                |
| Duplicatable relations                     | Select the relationships that should be duplicated when duplicating an entity                                                                                                      |
| Hide field type filters                    | Hide field type filters in the interface                                                                                                                                           |
| Text Filter fields                         | Fields used for [searching records in list views](../../11.search-and-filtering/index.md#search) and [global search](../../05.toolbar/index.md#global-search). Fields of the String, Text, Email, URL, HTML, Markdown, Integer, Float, Auto-increment, List, Multi-value List and Link types can be selected. If left empty, all fields of these types are searched. The ID is always searched. Link fields are searched by the linked record – see [Searching in Linked Records](../../11.search-and-filtering/index.md#searching-in-linked-records). |
| Non Comparable Fields                      | Fields that should not be used for [comparison](../../09.comparison-and-merge/index.md#compare-records)                                                                             |
| Quick Actions                              | Select actions to display as icon shortcuts directly next to the three-dot button in list rows. Configured quick actions allow users to trigger the most common operations without opening the dropdown menu. Available options: View, Edit, Remove. For more information, see [Quick Actions](../../04.understanding-ui/index.md#quick-actions). |
| No record activity logging for fields      | Disable activity logging for specific fields                                                                                                                                       |
| Log record activity for relations          | Enable activity logging for specific relations                                                                                                                                     |
| Has Attributes                             | Enable [attributes](../12.attribute-management/) for this entity                                                                                                                   |
| Has Associates                             | Enable [associations](../11.entity-management/08.associations/) for this entity |
| Has Active Languages                       | Limit the multilingual fields and attribute values of a record to its active languages. Values of inactive languages are hidden in the user interface, left out of API responses and dropped from API input. The main language is always active. Available for [Base](01.entity-types/index.md#base) and [Hierarchy](01.entity-types/index.md#hierarchy) entities |
| Active Languages Link                      | The link that defines the active languages of a record. The list contains the links of the entity to Languages and the links to Languages of the related entities, e.g. `Channels.Languages` for products. The active languages of a record are the languages reached through this link, plus the main language. Without a link only the main language is active. Only shown when `Has Active Languages` is enabled |
| Has Classifications                        | Enable [Classifications](../12.attribute-management/04.classifications/index.md) for this entity. See [Classifications](../12.attribute-management/04.classifications/index.md#enabling-classifications-for-an-entity) for the additional options this unlocks. |
| Disable direct attribute linking           | When enabled, [attributes](../12.attribute-management/) can only be added to records via classification and not manually. Only shown when `Has Classifications` is enabled. See [Classifications](../12.attribute-management/04.classifications/index.md#enabling-classifications-for-an-entity)                                                                                            |
| Link Attributes with the Classification automatically           | When an [attribute](../12.attribute-management/index.md) is directly linked to a record that is already assigned to a Classification, it is also automatically added to that Classification. Only available when Has Attributes is enabled and Disable direct attribute linking is disabled. See [Classifications](../12.attribute-management/04.classifications/index.md#enabling-classifications-for-an-entity) for details.                                                                                            |
| Single Classification only           | When enabled, only one [classification](../12.attribute-management/04.classifications/index.md) can be added to record. See [Classifications](../12.attribute-management/04.classifications/index.md#enabling-classifications-for-an-entity) |

### Access Management panel

In this panel, you configure access control settings for the entity:

| **Field Name**       | **Description**                                                                        |
| -------------------- | -------------------------------------------------------------------------------------- |
| Enable Owner         | Enable owner-based [access control](../14.access-management/03.roles/) for this entity |
| Enable Assigned User | Enable assigned user-based access control for this entity                              |
| Enable Teams         | Enable [team](../14.access-management/02.teams/)-based access control for this entity  |

### Hierarchy Management panel

For Hierarchy type entities, an additional panel is available:

![hierarchy-management](../11.entity-management/01.entity-types/_assets/hierarchy-management.png)

See [Hierarchy Entity Type](../11.entity-management/01.entity-types/index.md#hierarchy) for details.

### Fields panel

The Fields panel allows you to add and configure fields for the entity.

![fields](./_assets/fields.png)

For detailed information about field types, configuration, and management, see [Fields and Attributes](../11.entity-management/03.fields-and-attributes/).

### Unique Indexes panel

The Unique Indexes panel is available for [Base](01.entity-types/index.md#base) and [Hierarchy](01.entity-types/index.md#hierarchy) entities. It lists the unique indexes of the entity and lets you create your own.

A unique index enforces the uniqueness of a **combination** of values: no two records of the entity may hold the same set of values in the selected fields. To make a single field unique, use the **Unique** option of that field instead — see [Data Types](02.data-types/index.md).

#### Creating a unique index

| **Field Name** | **Description**                                                                                                                                                                                                                                                 |
| -------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Name           | Identifier of the index. It is filled in automatically from the selected fields (`unique_sku_brand`) and can be adjusted. Lowercase Latin letters, digits and underscores are allowed. The name must be unique within the entity and cannot be changed afterwards |
| Fields         | The fields the index consists of. At least two fields are required                                                                                                                                                                                              |
| Entity         | The entity the index belongs to                                                                                                                                                                                                                                 |

The following field types can be part of a unique index: Boolean, String, Integer, Float, List, Link, File, Date, Date-time, Email and URL. The record ID is not offered, because it is unique on its own.

> The index name is what the database reports when the index is violated, so give it a name that identifies the rule.

#### Behavior

-   The index is created in the database as soon as the record is saved. If the entity already contains records that violate it, the index is not created and the conflicting values are listed in the error message.
-   [Soft-deleted](../../08.record-management/index.md#soft-delete) records are indexed separately from active ones, so a deleted record never blocks the creation of a new record with the same values.
-   A field that is part of a unique index cannot be deleted. Delete the index first.
-   Unique indexes shipped with AtroCore and its modules are listed in the panel as well, but cannot be edited or deleted.

### Attributes panel

The Attributes panel allows you to add and configure attributes for the entity.

![attributes](./_assets/attributes.png)

For detailed information about attribute types and configuration, see [Fields and Attributes](../11.entity-management/03.fields-and-attributes/).

## Navigating entities and fields

The left sidebar provides a tree for moving between entities and their fields without returning to the list.

On an entity page the tree lists all entities. On a field page it lists the fields of the entity the field belongs to, so you can step from one field to another directly. In both cases the record you are viewing is highlighted in the tree, and the search box above it filters the tree by name.

Breadcrumbs on a field page show the path `Entities / Entity Name / Field Name`, where each part is a link.

Fields are always opened in the context of their entity – from the [Fields panel](#fields-panel) or from the tree. A standalone list of all fields is not available.

## Working with entity records

For information about creating, editing, and deleting records within entities, see the [Record Management](../../08.record-management/) documentation.
