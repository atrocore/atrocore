---
title: Understanding UI
---

The AtroCore system comes with a user-friendly configurable [interface](../03.administration/13.user-interface/index.md) that includes a number of views and panels, where **entity records** are displayed and managed.

Views can be shown in the main or pop-up window. They consist of the panels, which can be configured by the administrator. Usually these are structured in a way to provide you with key information on the record management.

> If you want to make changes to some entity (e.g. add new fields, modify its views or relations), please, contact your administrator.

## List View

The list view is a default view page that appears when any entity is selected in the navigation menu, where the records belonging to this entity are displayed. It has its own layout, which can be configured by the administrator.

The list view page shows a table of records with main fields configured for each entity and includes:

- *[left sidebar](#left-sidebar) (1);*
- *[taskbar](../05.toolbar/index.md) (2);*
- *[breadcrumb navigation](#breadcrumb-navigation) including the page name (3);*
- *[search and filtering panel](../11.search-and-filtering/index.md) (4);*
- *records list (5).*

![Default List View](./_assets/default-list-view-core.png){.large}

Here you can change entity records order in the list by clicking any sortable column title; this will sort the column either ascending or descending. Users can adjust the size of the columns. Please, note that the default order of entity records is predefined in the Entity Manager. To change it, please, contact the administrator.

Next to the `More` button, additional buttons may appear depending on the entity and your permissions – a star to add or remove the entity from [Favorites](../05.toolbar/02.favorites/index.md), a link to a related contributor entity, and a tour button (?) that opens a guided walkthrough of the page:

![List view header buttons](./_assets/list-header-buttons.png){.medium}

### Pagination Toolbar

Below the records list, the pagination toolbar brings together the tools for navigating and organizing the list:

![Pagination Toolbar](./_assets/pagination-toolbar.png){.large}

- **Actions** – [mass actions](../12.mass-actions/index.md) for the records selected via the checkbox to the left; the button is enabled once at least one record is selected.
- **Sort** – click the sort icon to choose a field and direction to sort by. The dropdown groups fields into *Default* – the entity's predefined order, selectable at any time to reset custom sorting – and *Fields*.
- **Page size** – the number of records shown per page.
- **Load next** – loads the next batch of records into the current page, showing how many records remain to be loaded.
- Page numbers – jump directly to any page.
- Record counters – *Shown* and *Total* display the number of currently loaded and total entity records; *Selected* appears next to them once at least one record is selected via the checkbox.

On the list view page, you can perform actions with separate or multiple entity records at once via the [single record](#single-record-actions) and [mass actions](#mass-actions) menus correspondingly.

To edit the fields data on the list view page, use [in-line editing](../08.record-management/index.md#in-line-editing).

If they are allowed to edit layouts or create custom layouts, users can configure what they can see in the list view by clicking the edit button and entering [layout management](../03.administration/13.user-interface/02.layouts/index.md#list).

Users can edit records and add or delete attributes via list view using [in-line editing](../../01.atrocore/08.record-management/index.md#in-line-editing).

![add or delete attributes via list view](_assets/add-or-delete-attributes.png){.medium}

## Plate View

The plate view is a variant of the [list view](#list-view), in which all entity records are displayed as plates:

![Plate view](./_assets/plate-view.jpg){.large}

To switch to this view, click the plates icon located in the upper right corner of the list view page of entity records.

The [mass actions](#mass-actions) and [singe record actions](#single-record-actions) are also available here, just like for the list view.

You can configure the plate view layout by selecting the desired item number to be displayed in a row (1–6) and defining the record field to be used for sorting via the corresponding drop-down menus:

![Plate view cfg](./_assets/plate-view-cfg.jpg){.large}

Within the AtroPIM system the plate view is available only for [products](../../05.pim/03.products/).

## Kanban View

> Available with [Projects](https://store.atrocore.com/en/projects/20225) module.

The Kanban view is a variant of the [list view](#list-view) that displays records as cards organized by their current status.

To switch to this view, click the grid icon in the upper right corner of the list view page.

![Kanban view button](_assets/kanban_view_button.png){.medium}

### Mass Actions

Mass actions allow you to perform operations on multiple selected entity records simultaneously, improving efficiency when managing large datasets. You can select records using checkboxes and apply various operations like removal, updates, exports, and relationship management.

> For detailed information about record selection methods, available mass actions, and step-by-step instructions, see the [Mass Actions](../12.mass-actions/) documentation.

### Single Record Actions

To see the actions available for separate records in the list, click the single record actions menu icon located on the right of the record:

![Single Record Actions](./_assets/single-record-actions.png){.small}

Each record has a three-dot button (⋮) that provides access to various operations via a dropdown menu. The available actions depend on the entity type and your user permissions.

#### Quick Actions

For frequently used actions, icon shortcuts can be displayed directly in the list row on hover, next to the three-dot button. These quick actions allow you to trigger common operations without opening the dropdown.

![Quick Actions](./_assets/quick-actions.png){.small}

Quick actions are always visible for [Hierarchy](../03.administration/11.entity-management/01.entity-types/index.md#hierarchy) entity records that are inherited from a parent — in that case, the "Not Inherit" icon is shown by default. For other entities, quick actions must be configured by an administrator.

> For detailed information about what each action does and when to use them, see the [Single Record Actions](../08.record-management/index.md#single-record-actions) section in Record Management.

> To configure which actions appear as quick actions, contact your administrator. See [Entity Configuration](../03.administration/11.entity-management/index.md#configuration-fields) for details.

## Small List View

Small list views are panels and pop-up windows with data on the entities related to the given entity record, shown in the main window always together with the [detail view](#detail-view). Each entity may have as many related entities as needed in accordance with the administrator's configurations. Users can adjust the size of the columns.

![Single Record Actions](./_assets/small-list.png){.medium}

The following actions are available for the small list view panels:

- **General actions** – applicable to all records on the related entities panel:

  ![Related entity global actions](./_assets/related-entity-actions-global.png){.small}

  - *Refresh* – to refresh the related entities list on the panel; the button is disabled and shows a loading indicator while the refresh is in progress;
  - *Create* – to create a new record for the related entity;
  - *Select* – to create a relation between the entity record, which is opened in the main window and the entity record, which was chosen in the pop-up window.

*Please, keep in mind that choosing some record in the pop-up window will reassign it to the entity record, which is opened in the main window. The previous relation will be dropped, if the relation is one-to-many.*

- **Single record actions** – applicable to each record of the related entities separately. The list of actions here is usually the same as on the list view for this entity.
    ![Related entity single actions](./_assets/related-entity-actions-single.png){.medium}

- [**Mass actions**](../12.mass-actions) – actions that are performed on multiple or all records in a list simultaneously. In a small list, the same mass actions are available as those accessible to the user in a list view.

Below the records, a [pagination toolbar](#pagination-toolbar) is available with the *Actions* button, *Sort*, and *Load next*, same as on the [list view](#pagination-toolbar); page size and page numbers are not shown here.

![Small List Pagination Toolbar](./_assets/small-list-pagination-toolbar.png){.medium}

> If drag-and-drop record reordering is enabled for the panel, it is only available while the list is sorted by the field and direction that define the drag-and-drop order; sorting by anything else disables reordering until the sort order matching drag-and-drop is restored.

Users can edit records and add or delete attributes via small list view using [in-line editing](../../01.atrocore/08.record-management/index.md#in-line-editing).

![add or delete attributes via small list view](_assets/add-or-delete-attributes-small.png){.medium}

## Detail View

> [Deleted](../08.record-management/index.md#deleting-records) records are not accessible through the standard record view and their detailed information remains unavailable until the record is [restored](../08.record-management/index.md#restoring-records).

The detail view page appears when the  entity record name is clicked in the corresponding list of records or from the `Full Form` button in [Small List View](#small-list-view). It has its own layout, which can be configured by the administrator.

The detail view page shows detailed information about the selected entity record and all its relations and includes:

- *[Left sidebar](#left-sidebar) (1);*
- *[taskbar](../05.toolbar/) (2);*
- *[breadcrumb navigation](#breadcrumb-navigation) including the page name (3);*
- *actions and tabs panel (4);*
- *record details, where detailed information about the currently open entity record is displayed (5).*

![Detail View](./_assets/detail-view-core.png){.large}

The detail view page may also include:

- the `OVERVIEW` panel and some other panels that are either default for a certain entity or configured by the administrator:

  ![Overview panel](./_assets/overview-panel.png){.medium}

- several [small list views](#small-list-view) for the related records, if these were configured by the administrator:

  ![Related Entity Panel](./_assets/related-entity-panel.png){.medium}

- [side view](#side-view) with additional information concerning record management and activity stream, if activated for the entity.

  ![side view Panel](./_assets/side-view.png){.medium}

Navigation through the existing entity records can be done on the detail view pages using the corresponding buttons:

![Record navigation buttons](./_assets/record-navigation-buttons.png){.small}

To edit the fields data on the detail view page, use [in-line editing](../08.record-management/index.md#in-line-editing).

### Panel Navigation

Below the [breadcrumb navigation](#breadcrumb-navigation), a horizontal strip of tabs lets you jump directly to any panel on the detail view page:

![Panel navigation tabs](./_assets/panel-navigation-tabs.png){.medium}

Click a tab to scroll the page to the corresponding panel. As you scroll the page manually, the tab of the panel currently in view is highlighted automatically:

![Active panel tab highlighted](./_assets/panel-navigation-active-tab.png){.medium}

If there are more tabs than fit the available width, scroll the strip using the mouse wheel, a trackpad gesture, or the scrollbar.

The dropdown button at the start of the strip opens a list of all panels on the page, including those currently outside the visible area of the strip. Click the button, or hover over it, to open the list:

![Panel navigation dropdown](./_assets/panel-navigation-dropdown.png){.small}

### Main Actions

The following actions are available for all entity records by default on the detail view page:

![Main actions](./_assets/main-actions.png){.small}

- **Edit** – click the `Edit` button to make changes in the given record.
- **Delete** – select the `Delete` option from the actions menu to remove the given record.
- **Duplicate** – select the `Duplicate` option from the actions menu to go to the record creation page and enter the unique values for the record fields to be used for duplication.

Some actions, such as **Translate** and  **Compare** are added by modules. In this case by [Translations](https://store.atrocore.com/en/translations/20191) module.

### Create View

The Create View page is used to create entity records and has the same layout as the Detail View page, with minor system-configured exceptions. To access the Create Entity page, click the Create button on the entity records [List View](#list-view) page and enter the record details.

![Create view](./_assets/quick-create-view.png){.large}

Click the `Save` button to complete the record creation, `Save and Edit` to complete the record creation and open the new record in edit mode, `Save and Create` to complete the record creation and start a new one or `Cancel` to abort the operation.

In all other cases, i.e. when the `+` button is used, you will be taken to the [quick create view](#quick-create-view) page that will be opened in a pop-up window.

### Edit View

The edit view page is shown in the main window and uses the layout of the [detail view](#detail-view) page. To access it, click the `Edit` button on the detail view page:

![Edit view](./_assets/edit-view.png){.medium}

> For detailed information about editing processes and workflows, see the [Editing Records](../08.record-management/index.md#editing-records) section in Record Management.

## Quick Detail View (Small Detail View)

The quick detail view is shown in a pop-up window:

![Small List Views](./_assets/small-list-view.png){.medium}

It is typically used to display the details of a record for a related entity, or when the 'View' option is selected from the 'Single record actions' menu on the 'List view' page. It uses the same layout as the [detail view](#detail-view) page, but with some restrictions.

In the quick detail pop-up, click the `Full Form` button to open the common [detail view](#detail-view) page.

![`Full Form` button](./_assets/Full-Form.png){.small}

### Quick Create View

The quick create view is shown in a pop-up window and uses the layout of the [quick detail view](#quick-detail-view-small-detail-view) page. It is usually applicable for creating records for the related entities:

![Quick create view](./_assets/create-view2.png){.large}

Click the `Full Form` button in the quick create pop-up to get to the [create view](#create-view) page.

### Quick Edit View

The quick edit view is shown in a pop-up window and uses the same layout as the [detail view](#detail-view) page. It is primarily used for editing related records from another record's detail view.

For example, when viewing a Classification's detail view, you can edit its related Products by clicking the three-dot menu in the Products panel and selecting 'Edit'.

> For detailed information about quick edit workflows, see the [Editing Records](../08.record-management/index.md#editing-records) section in Record Management.

## Side View

The side view panel shows additional information and is always displayed in the main window, alongside the [Detail](#detail-view) or [List View](#list-view) panels.

The panel contains a list of tabs that depends on the current view.

### Detail View tabs

#### Insights tab

The Insights tab contains panels with information about the record. By default, it includes the **Summary** panel and the **Access Management** panel (if available for the entity). Additional panels may be added by modules or features. If you need a different set or order of panels, ask your administrator to adjust it.

![Side view panel](./_assets/side-view.png){.medium}

The **Summary** panel typically shows basic record information, such as:

- **Created** – when (and by whom) the record was created.
- **Modified** – when the record was last updated.
- **Followers** – users who follow changes to the record.

> If a record is created or modified by an [action](../03.administration/06.actions/index.md) or [import](../../02.data-exchange/01.import-feeds/index.md), the **Created** or **Modified** field displays System < User, indicating that the operation was executed by the system on behalf of the specified user. When changes are made manually in the UI, the field displays only the user link without the System mention.

The **Access Management** panel (if available) typically shows who is responsible for the record and who can access it, such as:

- **Owner** – the person responsible for the record.
- **Assigned User** – the user expected to work on the record.
- **Teams** – teams that can access the record.

The exact set of panels and fields depends on the entity and enabled features. An administrator can configure both the Insights layout (which panels are shown and in which order) and the Summary panel contents (which fields are displayed).

#### Activities tab

The Activities tab is enabled or disabled by the administrator for each entity. This tab allows you to track changes to the record and/or leave and read comments.

 ![Activities](./_assets/activities.png){.medium}

Some functions, such as **Discussions** are added by modules. In this case by [Discussions](https://store.atrocore.com/en/discussions/20128) module.

#### Cluster Information tab

If the record belongs to a [Cluster](../../01.atrocore/18.master-data-management/19.clusters/index.md#cluster-information-in-record-detail-view), a dedicated **Cluster Information** tab appears in the side view. It shows the cluster status, last modification date, and lists of linked Master and Contributor Records.

 ![Activities](./_assets/cluster-tab.png){.medium}

### List View tabs

#### Filter tab

The Filter tab is used to filter the records. For more information, please refer to [Search and filtering](../11.search-and-filtering/).

 ![Filter tab](./_assets/filter.png){.medium}

#### Activities tab

The Activities tab allows you to track changes to the entity and leave and read comments.

 ![Activities tab](./_assets/activities2.png){.medium}

Other modules can add more panels to the side view panel. Please, visit our [store](https://store.atrocore.com/en/) to learn more about modules available for you.

## Left sidebar

The left sidebar is used to navigate and filter records. It contains a tree of the current entity's records, tabs for its Link and Multiple Link fields, [Bookmarks](../05.toolbar/01.bookmarks/index.md), [Last viewed](#last-viewed-tab) and, for the entities involved in master data management, [Data Lineage](../18.master-data-management/index.md#data-lineage-tab).

Clicking a record in the tree opens it – the record you are viewing stays highlighted, and the search box above the tree filters the tree by name. Filtering the list by the related fields is described in [search and filtering](../11.search-and-filtering/).

Which tabs appear is configured per entity – see [Navigation](../03.administration/13.user-interface/02.layouts/index.md#navigation).

 ![Left sidebar](./_assets/left.png){.medium}

#### Last viewed tab

The Last viewed tab displays a list of records from the currently opened entity that were most recently accessed by the user.

This tab provides quick access to records that the user has recently opened, allowing them to easily return to previously viewed items without performing an additional search or navigating through lists.

The list is automatically updated by the system and reflects the most recent viewing activity of the current user within the selected entity. Each record in the list can be opened directly by clicking its name or id.

 ![Last viewed tab](./_assets/Last-viewed-tab.png){.medium}

## Breadcrumb Navigation

AtroCore comes with breadcrumb navigation on each page in the system. Breadcrumb navigation is a form of a path-style clickable navigation, which links the user back to the prior website page in the overall online route. It reveals the path the user took to arrive to the given page. The `>` symbol separates out the hierarchical search order from beginning to end and may look something like:
`Home Page > Section Page > Subsection Page`.
