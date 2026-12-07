/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('views/action/record/panels/executions', 'views/record/panels/relationship',
    Dep => Dep.extend({

        setup() {
            this.defs.layout = this.getLayout();

            Dep.prototype.setup.call(this);

            this.onModelReady(() => {
                const listView = this.getView('list');
                if (listView) {
                    listView.listLayout = this.getLayout();
                    listView.reRender();
                }
            });
        },

        getLayout: function () {
            const layout = [
                {
                    "name": "name",
                    "link": true
                },
                {
                    "name": "type"
                },
                {
                    "name": "status"
                },
                {
                    "name": "startedAt"
                },
                {
                    "name": "finishedAt"
                }
            ];

            const filterableTypes = Object.entries(this.getMetadata().get('app.actionTypes') ?? {})
                .filter(([, data]) => data.filterable)
                .map(([type]) => type);
            // a custom action is filterable when its handler is a bulk one
            if (this.model.get('type') === 'custom' && this.getMetadata().get(['app', 'actionCustomHandlers', this.model.get('handler'), 'bulk'])) {
                filterableTypes.push('custom');
            }

            if (['create', 'createOrUpdate', 'createRendition'].includes(this.model.get('type'))) {
                layout.push({
                    "name": "createdCount",
                    "notSortable": true,
                    "width": 10
                });
            }

            if (['update', 'createOrUpdate', ...filterableTypes].includes(this.model.get('type'))) {
                layout.push({
                    "name": "updatedCount",
                    "notSortable": true,
                    "width": 10
                });
            }

            if (this.model.get('type') === 'delete') {
                layout.push({
                    "name": "deletedCount",
                    "notSortable": true,
                    "width": 10
                });
            }

            if (['create', 'update', 'createOrUpdate', 'createRendition', 'delete', ...filterableTypes].includes(this.model.get('type'))) {
                layout.push({
                    "name": "failedCount",
                    "notSortable": true,
                    "width": 10
                });
            }

            return layout;
        },

        actionAllLogs(data) {
            this.getStorage().set('listQueryBuilder', 'ActionExecutionLog', {
                textFilter: '',
                primary: null,
                presetName: null,
                bool: {},
                queryBuilder: {
                    condition: 'AND',
                    rules: [
                        {
                            id: 'actionExecutionId',
                            field: 'actionExecutionId',
                            type: 'string',
                            operator: 'in',
                            value: [data.id],
                            data: {
                                nameHash: {
                                    [data.id]: data.name
                                }
                            }
                        }
                    ],
                    valid: true
                },
                queryBuilderApplied: true
            });
            this.getStorage().set('treeSelectedNodes', 'ActionExecutionLog', []);

            window.open(`#ActionExecutionLog`, '_blank');
        },

    })
);
