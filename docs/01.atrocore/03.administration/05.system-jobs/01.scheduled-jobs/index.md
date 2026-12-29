---
title: Scheduled Jobs
---

A Scheduled Job executes an [Action](../../06.actions/) on a schedule. On every run it creates a [Job](../) that executes the action, the action does the work.

## Main functions

Every scheduled job has the following fields:

- **Name**: The name of the scheduled job.
- **Action**: The action to execute. Only the actions whose type can be executed by a scheduled job are available.
- **Scheduling**: The frequency of the runs in cron syntax. Press `i` to get the syntax. For example, `0 2 * * *` runs the action daily at 2:00 AM. The time used is system time.
- **Active**: Enables or disables the runs.

To execute the action immediately, regardless of the schedule, press the `Execute` button of the action. Every run of the action is shown in the `Executions` panel of the action, the runs of a scheduled job have the type `Scheduled Job`.

## Actions executed on a schedule

Any action can be executed by a scheduled job, unless its type does not allow it. The system creates the scheduled jobs of the system actions during the installation. An action of the types below exists once per system.

### Check system updates

The action of the type `Check System Updates` checks for available system updates. It does not install them.

### Update system automatically

The action of the type `Update System` starts the system update. The settings of the update are taken from the `Modules` menu, so it is essentially pressing the `Update` button.

### Scan Storage

The action of the type `Scan Storage` synchronizes the files and folders of the selected storage, e.g. [S3 Object Storage](https://store.atrocore.com/en/s3-object-storage/20216) or [Microsoft SharePoint](https://store.atrocore.com/en/microsoft-365-connector/20205), with the PIM. It updates the PIM with the files added, modified or deleted in the storage. The same scan is started manually by the `Scan` action of the storage.

### Import Feed

The action of the type `Import Feed` starts the selected import feed. The settings are taken from the feed, so it is essentially pressing the `Import` button.

### Export Feed

The action of the type `Export Feed` starts the selected export feed. The settings are taken from the feed, so it is essentially pressing the `Export` button.

### Update currency exchange via ECB

The action of the type `Update Currency Exchange via ECB` inserts the current exchange rates of the ECB into the AtroCore currencies. Only the currencies and rates supported by the ECB are affected.

### Clear deleted data

The action of the type `Clear Deleted Data` cleans the database of deleted records, relations with deleted records and records that have not been modified for a long time. It removes the garbage from all entities that have the required parameters set. It also cleans up the outdated Notifications, Action History, etc.

![Clear deleted data](./_assets/clear-data.png){.large}

The values of the parameters `Permanent deletion period, days` and `Auto-delete period, in days` are set in the [configuration](../../11.entity-management/index.md#configuration-fields) of each entity.

![Delete data parameters](_assets/delete-data-parameters.png){.medium}

With such settings, entity records are [deleted](../../../08.record-management/index.md#soft-delete) 21 days after the last modification and after another 35 days they are [deleted permanently](../../../08.record-management/index.md#permanent-delete) from the database.

### Find matches

The action of the type `Find Matches` evaluates the new and updated records against the [Blocking Rules](../../../18.master-data-management/17.matching/index.md#blocking-rules) and [Matching Rules](../../../18.master-data-management/17.matching/index.md#matching-rules) of the active Matchings.

![Find matches](_assets/Find-matches.png){.medium}

### Create clusters

The action of the type `Create Clusters` processes the matching results and manages the full lifecycle of [Clusters](../../../18.master-data-management/19.clusters/index.md) – it creates new clusters, updates existing ones and automatically consolidates single-item clusters.

On each run, the action:

- Creates clusters for entities that have a Matching configuration with active rules, based on the Matched Score data from the Matching entity.
- Adds new cluster items or reassigns existing ones if matching results have changed since the last run.
- Automatically consolidates cluster items where applicable.

### Calculate script fields

The action of the type `Calculate Script Fields` calculates the script fields and script attributes of the records that

- have an empty script value, or
- were changed since the last successful run of the action, for example by an import or a mass update.

A record is saved only if a calculated value is different. A change in a related record, for example a new name of the brand, does not select the records that use it.

The action is skipped while the jobs of its previous run are not finished.

### Send anonymous error reports

The action of the type `Send Anonymous Error Reports` sends the anonymous error reports to AtroCore. The reports are collected while the action is active.

### Actions of the modules

The modules add their own actions to execute on a schedule:

- **Calculate Data Quality** – with the [Data Quality](https://store.atrocore.com/en/data-quality/20218) module.
- **Refresh Cache for Dynamic Relations** – with the [Advanced Data Management](https://store.atrocore.com/en/advanced-data-management/20113) module.
- **Cleanup Old Versions** – with the Versioning module.
