/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('views/record/panels/records-in-groups', ['views/record/panels/relationship', 'views/record/panels/bottom'],
    (Dep, BottomPanel) => Dep.extend({

        template: 'record/panels/records-in-groups',

        editableFields: ['value'],

        listInlineEditModeEnabled: false,

        checkboxes: false,

        massActionsEnabled: false,

        massActions: [],

        showMore: false,

        data() {
            return _.extend({
                groups: this.groups,
                groupScope: this.groupScope,
                loadingGroups: this.loadingGroups
            }, Dep.prototype.data.call(this));
        },

        getCreateLink() {
            return this.link;
        },

        getAclScope() {
            return this.scope;
        },

        setup() {
            let bottomPanel = new BottomPanel();
            bottomPanel.setup.call(this);

            this.link = this.link || this.defs.link || this.panelName;

            if (!this.scope && !(this.link in this.model.defs.links)) {
                throw new Error('Link \'' + this.link + '\' is not defined in model \'' + this.model.name + '\'');
            }
            this.title = this.title || this.translate(this.link, 'links', this.model.name);
            this.scope = this.scope || this.model.defs.links[this.link].entity;

            if ('listInlineEditModeEnabled' in this.options) {
                this.listInlineEditModeEnabled = this.options.listInlineEditModeEnabled;
            }

            if (!this.getConfig().get('scopeColorsDisabled')) {
                var iconHtml = this.getHelper().getScopeColorIconHtml(this.scope);
                if (iconHtml) {
                    if (this.defs.label) {
                        this.titleHtml = iconHtml + this.translate(this.defs.label, 'labels', this.scope);
                    } else {
                        this.titleHtml = iconHtml + this.title;
                    }
                }
            }

            this.filterList = this.defs.filterList || this.filterList || null;

            if (this.filterList && this.filterList.length) {
                this.filter = this.getStoredFilter();
            }

            if (!this.createDisabled && this.checkAclAction('create')) {
                this.buttonList.push({
                    title: 'Create',
                    action: this.defs.createAction || 'createRelated',
                    link: this.getCreateLink(),
                    acl: 'create',
                    aclScope: this.getAclScope(),
                    html: '<i class="ph ph-plus"></i>',
                    data: {
                        link: this.getCreateLink(),
                        tabId: this.defs.tabId
                    }
                });
            }

            if (!this.disableSelect && this.checkAclAction('create')) {
                var data = { link: this.defs.name };
                if (this.defs.selectPrimaryFilterName) {
                    data.primaryFilterName = this.defs.selectPrimaryFilterName;
                }
                if (this.defs.selectBoolFilterList) {
                    data.boolFilterList = this.defs.selectBoolFilterList;
                }
                data.boolFilterListCallback = 'getSelectBoolFilterList';
                data.boolFilterDataCallback = 'getSelectBoolFilterData';
                data.afterSelectCallback = this.afterSelectCallback;
                data.scope = this.selectScope;

                this.actionList.unshift({
                    label: 'Select',
                    action: this.defs.selectAction || 'selectRelated',
                    data: data,
                    acl: 'edit',
                    aclScope: this.model.name
                });

                if (this.getAcl().check(this.groupScope, 'read')) {
                    this.actionList.push({
                        label: this.selectLabel || 'selectGroup',
                        action: 'selectGroup'
                    });
                }
            }

            if (!this.disableDeleteAll && this.checkAclAction('delete')) {
                this.actionList.push({
                    label: 'deleteAll',
                    action: 'deleteAllRelationshipEntities',
                    data: {
                        "relationshipScope": this.scope
                    },
                    acl: 'delete',
                    aclScope: this.getAclScope()
                });
            }

            this.setupActions();

            var layoutName = 'list';
            this.setupListLayout();

            if (this.listLayoutName) {
                layoutName = this.listLayoutName;
            }

            var listLayout = null;
            var layout = this.defs.layout || null;
            if (layout) {
                if (typeof layout == 'string') {
                    layoutName = layout;
                } else {
                    layoutName = 'listRelationshipCustom';
                    listLayout = layout;
                }
            }

            this.layoutName = layoutName;
            this.listLayout = listLayout;

            this.wait(true);
            this.getCollectionFactory().create(this.scope, collection => {
                this.collection = collection;
                this.collection.url = this.getCollectionUrl();

                this.setFilter(this.filter);

                if (this.massActionsEnabled) {
                    this.wait(true);
                    this.setupMassActionRunner(() => this.wait(false));
                }

                this.listenTo(this.model, 'change:classificationId update-all after:relate after:unrelate', link => {
                    if (!link || this.getLinksForRefresh().includes(link)) {
                        this.getCollectionFactory().create(this.scope, collection => {
                            this.collection = collection;
                            this.collection.url = this.getCollectionUrl();
                            this.actionRefresh();
                        });
                    }
                });

                this.listenTo(this.model, 'overview-filters-changed', () => {
                    this.applyOverviewFilters();
                });

                this.loadingGroups = true
                this.once('after:render', () => {
                    this.fetchCollectionGroups(() => {
                        this.loadingGroups = false
                        this.reRender()
                    })
                })

                this.wait(false);
            });

            this.addToLanguageObservables();
            this.listenTo(this, 'change:disabled-languages', () => {
                this.actionRefresh()
            })

            this.editableFields = ['value'];
        },
        afterRender() {
            Dep.prototype.afterRender.call(this);
            Dep.prototype.setupTotal.call(this)

            this.mountCounterToolbar();

            this.buildGroups();

            if (this.mode === 'edit') {
                this.setEditMode();
            }
        },

        mountCounterToolbar() {
            const container = this.$el.find('.list-pagination-container')[0];

            if (this.svelteCounterToolbar) {
                try {
                    this.svelteCounterToolbar.$destroy();
                } catch (e) {
                }
                this.svelteCounterToolbar = null;
            }

            if (!container) {
                return;
            }

            const getProps = () => {
                const withMassActions = !!this.massActionsEnabled;
                const checkedItems = withMassActions ? this.getCheckedItems() : [];
                const shownCount = this.collection.length;

                return {
                    showPagination: false,
                    loading: this.collection.total === null,
                    shownCount: shownCount,
                    totalCount: this.collection.total,
                    selectedCount: checkedItems.length > 0 ? checkedItems.length : null,
                    scope: this.scope,
                    massActions: withMassActions ? this.massActions : [],
                    selected: checkedItems.length > 0 && checkedItems.length >= shownCount ? true : checkedItems.map(item => item.group.key + ':' + item.model.id),
                    hasSelectAllCheckbox: withMassActions && !!this.checkboxes,
                    executeMassAction: (action, data) => this.executeMassAction(action, data),
                    handleSelectAll: e => this.handleSelectAll(e)
                };
            };

            this.refreshCounterToolbar = () => {
                if (!this.svelteCounterToolbar) {
                    return;
                }

                this.svelteCounterToolbar.$set(getProps());

                $(container).toggleClass('hidden', !this.collection.length);
            };

            this.svelteCounterToolbar = new Svelte.PaginationToolbar({
                target: container,
                props: getProps()
            });

            $(container).toggleClass('hidden', !this.collection.length);

            this.listenTo(this.collection, 'update update-total', () => this.refreshCounterToolbar());
        },

        updateCounterToolbar() {
            if (this.refreshCounterToolbar) {
                this.refreshCounterToolbar();
            }
        },

        setupMassActionRunner(callback) {
            this.getCollectionFactory().create(this.scope, runnerCollection => {
                runnerCollection.fetch = () => {
                    runnerCollection.trigger('sync', runnerCollection, {}, {noRebuild: () => true});
                    this.afterMassAction();
                };

                this.massActionRunnerCollection = runnerCollection;

                this.createView('massActionRunner', this.defs.recordListView || 'views/record/list-in-groups', {
                    collection: runnerCollection,
                    scope: this.scope,
                    layoutName: this.layoutName,
                    listLayout: this.listLayout,
                    layoutRelatedScope: this.model.name + '.' + this.link,
                    checkboxes: true,
                    skipBuildRows: true,
                    pagination: false,
                    disableRefreshLayout: true,
                    disableRefreshOnLanguageChange: true,
                    ...(typeof this.getAdditionalListOptions === 'function' ? this.getAdditionalListOptions() : {})
                }, runner => {
                    const actions = [...this.getExtraMassActions(), ...runner.getMassActions()];
                    this.massActions = typeof this.filterMassActions === 'function' ? this.filterMassActions(actions) : actions;
                    this.checkboxes = this.massActions.length > 0;
                    callback();
                });
            });
        },

        getExtraMassActions() {
            return [];
        },

        filterMassActions(actions) {
            const panelActions = this.getMetadata().get(['clientDefs', this.model.name, 'relationshipPanels', this.link, 'actions']) || {};
            const rowActions = {remove: 'removeRelated', unlink: 'unlinkRelated'};

            return actions.filter(action => !(action in rowActions && (panelActions[rowActions[action]] || {}).disabled === true));
        },

        getCheckedItems() {
            const items = [];

            (this.groups || []).forEach(group => {
                const groupView = this.getView(group.key);
                if (!groupView || !groupView.checkedList) {
                    return;
                }

                groupView.checkedList.forEach(id => {
                    const model = groupView.collection.get(id);
                    if (model) {
                        items.push({ group: group, model: model });
                    }
                });
            });

            return items;
        },

        handleSelectAll(e) {
            const checked = $(e.currentTarget).prop('checked');

            (this.groups || []).forEach(group => {
                const groupView = this.getView(group.key);
                if (groupView && typeof groupView.selectAllHandler === 'function') {
                    groupView.selectAllHandler(checked);
                }
            });

            this.updateCounterToolbar();
        },

        executeMassAction(action, data) {
            const items = this.getCheckedItems();
            if (!items.length) {
                return;
            }

            const method = 'massAction' + Espo.Utils.upperCaseFirst(action);
            if (typeof this[method] === 'function') {
                this[method](data, items);
                return;
            }

            const runner = this.getView('massActionRunner');
            this.massActionRunnerCollection.reset(items.map(item => item.model), {silent: true});
            this.massActionRunnerCollection.total = items.length;
            runner.allResultIsChecked = false;
            runner.checkedList = items.map(item => item.model.id);
            runner.executeMassAction(action, data);
        },

        afterMassAction() {
            this.model.trigger('after:unrelate', this.link, this.defs);
            if (!this.getLinksForRefresh().includes(this.link)) {
                this.actionRefresh();
            }
        },

        getLinksForRefresh() {
            return [this.link, this.getCreateLink()]
        },

        getCollectionUrl() {
            return 'entityRelation?entityName=' + this.model.name + '&id=' + this.model.id + '&link=' + this.link;
        },

        fetchCollectionGroups(callback) {
            this.groups = []
            callback()
        },

        getSelectFields() {
            return this.baseSelectFields || [];
        },

        initGroupCollection(group, groupCollection, callback) {
            groupCollection.fetch().success(() => {
                groupCollection.forEach(item => {
                    if (this.collection.get(item.get('id'))) {
                        this.collection.remove(item.get('id'));
                    }
                    this.collection.add(item);
                });
                callback();
            });
        },

        getAdditionalListOptions() {
            return {}
        },

        buildGroups() {
            this.collection.reset()
            if (!this.groups || this.groups.length < 1) {
                this.afterGroupRender()
                return;
            }
            let count = 0;
            this.groups.forEach(group => {
                this.getCollectionFactory().create(this.scope, groupCollection => {
                    if (this.defs.sortBy) {
                        groupCollection.sortBy = this.defs.sortBy;
                    }
                    if (this.defs.asc) {
                        groupCollection.asc = this.defs.asc;
                    }
                    this.initGroupCollection(group, groupCollection, () => {
                        let viewName = this.defs.recordListView || 'views/record/list-in-groups';
                        let options = {
                            collection: groupCollection,
                            layoutName: this.layoutName,
                            listLayout: this.listLayout,
                            layoutRelatedScope: this.model.name + '.' + this.link,
                            checkboxes: this.checkboxes,
                            rowActionsView: this.defs.readOnly ? false : (this.defs.rowActionsView || this.rowActionsView),
                            buttonsDisabled: true,
                            el: `${this.options.el} .group[data-name="${group.key}"] .list-container`,
                            showMore: this.showMore,
                            groupId: group.id,
                            groupName: group.label,
                            groupScope: this.groupScope,
                            hierarchyEnabled: this.hierarchyEnabled,
                            disableSorting: true,
                            disableRefreshLayout: true,
                            disableRefreshOnLanguageChange: true,
                            listInlineEditModeEnabled: this.listInlineEditModeEnabled,
                            ...this.getAdditionalListOptions(group)
                        };

                        this.createView(group.key, viewName, options, view => {
                            view.listenTo(view, 'remove-group', (data) => this.unlinkGroup(data));
                            view.listenTo(view, 'remove-group-hierarchically', (data) => this.unlinkGroupHierarchy(data));
                            view.listenTo(view, 'check', () => this.updateCounterToolbar());
                            view.handleSelectAll = e => view.selectAllHandler($(e.currentTarget).prop('checked'));
                            view.render(() => {
                                count++;
                                if (typeof view.getEditableFields === 'function') {
                                    this.editableFields = view.getEditableFields() ?? ['value']
                                }
                                if (count === this.groups.length) {
                                    this.afterGroupRender()
                                    this.trigger('groups-rendered');
                                }

                                view.on('refresh-layout', () => {
                                    this.actionRefresh()
                                })
                            });
                        });
                    });
                });
            });
        },

        afterGroupRender() {
            this.collection.total = this.collection.length
            this.collection.trigger('update-total', this.collection)
        },

        applyOverviewFilters() {
            this.getCollectionFactory().create(this.scope, collection => {
                this.collection = collection;
                this.collection.url = this.getCollectionUrl();
                this.actionRefresh();
            });
        },

        isEmptyValue(value) {
            return value === null || value === '' || (Array.isArray(value) && !value.length);
        },

        isRequiredValue(view) {
            return view.model.get('isRequired') || false
        },


        getValueFields() {
            let fields = {};
            this.groups.forEach(group => {
                let groupView = this.getView(group.key);
                if (groupView) {
                    groupView.rowList.forEach(row => {
                        let rowView = groupView.getView(row);
                        if (rowView) {
                            let containerView = rowView.getView('valueField');
                            if (containerView) {
                                let fieldView = containerView.getView('valueField');
                                if (fieldView) {
                                    fieldView.groupKey = group.key;
                                    fields[row] = fieldView;
                                }
                            }
                        }
                    });
                }
            });
            return fields;
        },

        controlRowVisibility(fieldView, rowId, hide) {
            let groupView = this.getView(fieldView.groupKey);
            let rowView = groupView.getView(rowId);
            if (hide) {
                rowView.$el.addClass('hidden');
            } else {
                rowView.$el.removeClass('hidden');
            }
            this.controlGroupVisibility(groupView);
        },

        controlGroupVisibility(groupView) {
            if (groupView.$el.find('.list-row.hidden').size() === (groupView.rowList || []).length) {
                groupView.$el.parent().addClass('hidden');
            } else {
                groupView.$el.parent().removeClass('hidden');
            }
        },

        getSelectBoolFilterData(boolFilterList) {
            let data = {};
            if (Array.isArray(boolFilterList)) {
                boolFilterList.forEach(item => {
                    if (this.boolFilterData && typeof this.boolFilterData[item] === 'function') {
                        data[item] = this.boolFilterData[item].call(this);
                    }
                });
            }
            return data;
        },

        getSelectBoolFilterList() {
            return this.defs.selectBoolFilterList || null
        },

        actionRefresh() {
            this.fetchCollectionGroups(() => {
                this.reRender();
            });
        },
        setListMode() {
            this.mode = 'list';

            this.groups.forEach(group => {
                let groupView = this.getView(group.key);
                if (groupView && typeof groupView.setListMode === 'function') {
                    groupView.setListMode();
                }
            });

            this.reRender();
        },

        unlinkGroup(data) {

        },

        actionDeleteAllRelationshipEntities(data) {

        },

        getEditableFields() {
            return this.editableFields;
        },

        checkAclAction(action) {
            return this.getAcl().check(this.getAclScope(), action);
        },


        regulateTableSizes() {
            let thAndMawWidths = [];
            this.groups.forEach(group => {
                let $baseSelector = `.group[data-name="${group.key}"] .list-container table:not(".hidden")`;
                this.$el.find($baseSelector).find('th')
                    .each(function () {
                        let index = $(this).index();
                        let width = $(this).width();

                        if (!thAndMawWidths[index]) {
                            thAndMawWidths[index] = {
                                elements: [$(this)],
                                maxWidth: width
                            }
                        } else {
                            if (thAndMawWidths[index].maxWidth < width) {
                                thAndMawWidths[index].maxWidth = width;
                            }
                            thAndMawWidths[index].elements.push($(this));
                        }
                    });
            });
            thAndMawWidths.forEach((el, key) => {
                el.elements.forEach(th => {
                    th.css('width', el.maxWidth + 'px')
                });
            });

            this.groups.forEach(group => {
                const groupView = this.getView(group.key)
                if (groupView && typeof groupView.fullTableScroll === 'function') {
                    groupView.fullTableScroll()
                }
            })
        }
    })
);
