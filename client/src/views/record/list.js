/*
 * This file is part of EspoCRM and/or AtroCore.
 *
 * EspoCRM - Open Source CRM application.
 * Copyright (C) 2014-2019 Yuri Kuznetsov, Taras Machyshyn, Oleksiy Avramenko
 * Website: http://www.espocrm.com
 *
 * AtroCore is EspoCRM-based Open Source application.
 * Copyright (C) 2020 AtroCore GmbH.
 *
 * AtroCore as well as EspoCRM is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * AtroCore as well as EspoCRM is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with EspoCRM. If not, see http://www.gnu.org/licenses/.
 *
 * The interactive user interfaces in modified source and object code versions
 * of this program must display Appropriate Legal Notices, as required under
 * Section 5 of the GNU General Public License version 3.
 *
 * In accordance with Section 7(b) of the GNU General Public License version 3,
 * these Appropriate Legal Notices must retain the display of the "EspoCRM" word
 * and "AtroCore" word.
 */

Espo.define('views/record/list', ['view', 'conditions-checker'], function (Dep, ConditionsChecker) {

    return Dep.extend({

        template: 'record/list', /**
         * @param {String} Type of the list. Can be 'list'.
         */
        type: 'list',

        name: 'list',

        presentationType: 'table', /**
         * @param {Bool} If true checkboxes will be shown.
         */
        checkboxes: true, /**
         * @param {Bool} If true clicking on the record link will trigger 'select' event with model passed.
         */
        selectable: false,

        rowActionsView: 'views/record/row-actions/default',

        rowActionsDisabled: false,

        scope: null,

        _internalLayoutType: 'list-row',

        listContainerEl: '.list > table > tbody',

        showCount: true,

        rowActionsColumnWidth: 25,

        buttonList: [],

        headerDisabled: false,

        massActionsDisabled: false,

        enabledFixedHeader: false,

        checkedAll: false,

        dragndropEventName: null,

        massRelationView: 'views/modals/select-entity-and-records',

        baseWidth: [],

        layoutData: null,

        layoutProfileId: null,

        searchManager: null,

        showFilter: false,

        showSearch: false,

        uniqueKey: 'default',

        listInlineEditModeEnabled: false,

        resizable: true,

        events: {
            'click a.link': function (e) {
                e.stopPropagation();
                if (e.ctrlKey || !this.scope || this.selectable) {
                    return;
                }
                e.preventDefault();
                var id = $(e.currentTarget).data('id');
                var model = this.collection.get(id);

                var scope = this.getModelScope(id);

                var options = {
                    id: id,
                    model: model
                };
                if (this.options.keepCurrentRootUrl) {
                    options.rootUrl = this.getRouter().getCurrentUrl();
                }

                this.getRouter().navigate('#' + scope + '/view/' + this.getUrlId(id, model, scope));
                this.getRouter().dispatch(scope, 'view', options);
            },
            'click [data-action="showMore"]': function () {
                this.showMoreRecords();
            },
            'click a.sort': function (e) {
                var field = $(e.currentTarget).data('name');
                this.toggleSort(field);
            },
            'click .pagination a': function (e) {
                var page = $(e.currentTarget).data('page');
                if ($(e.currentTarget).parent().hasClass('disabled')) {
                    return;
                }
                this.notify('Please wait...');
                this.collection.once('sync', function () {
                    this.notify(false);
                }.bind(this));

                if (page == 'current') {
                    this.collection.fetch();
                } else {
                    this.collection[page + 'Page'].call(this.collection);
                    this.trigger('paginate');
                }
                this.deactivate();
            },
            'click .record-checkbox': function (e) {
                const $target = $(e.currentTarget);
                const id = $target.data('id');

                if ($target.prop('checked')) {
                    this.checkRecord(id, $target);
                    this.checkIntervalRecords(e, $target);
                } else {
                    this.uncheckRecord(id, $target);
                }
            },
            'click .select-all': function (e) {
                this.handleSelectAll(e);
            },
            'click .action': function (e) {
                var $el = $(e.currentTarget);
                var action = $el.data('action');
                var method = 'action' + Espo.Utils.upperCaseFirst(action);
                if (typeof this[method] == 'function') {
                    var data = $el.data();

                    if (data.parentScope && action === 'universalAction') {
                        // Universal actions should be handled by relationship view
                        return
                    }

                    this[method](data, e);
                    e.preventDefault();
                }
            },
            'click tr': function (e) {
                if ((e.target.tagName === 'TD' && e.target.dataset.name === 'r-checkbox') && !this.allResultIsChecked) {
                    const row = $(e.currentTarget);
                    const id = row.data('id');
                    const $target = row.find('.record-checkbox');

                    if ($target) {
                        if (!$target.prop('checked')) {
                            this.checkRecord(id);
                            this.checkIntervalRecords(e, $target);
                        } else {
                            this.uncheckRecord(id);
                        }
                    }
                }
            }
        },

        handleSelectAll(e) {
            if (e.shiftKey) {
                let checked = $(e.currentTarget).prop('checked');

                if (this.allResultIsChecked) {
                    this.unselectAllResult();
                }

                this.$el.find('.record-checkbox').each(function (i, elem) {
                    if (checked) {
                        this.checkRecord($(elem).data('id'), $(elem));
                    } else {
                        this.uncheckRecord($(elem).data('id'), $(elem));
                    }
                }.bind(this));
            } else {
                if (this.allResultIsChecked) {
                    this.unselectAllResult();
                } else {
                    this.selectAllResult();
                }
            }
        },

        executeMassAction(action, data) {
            const method = 'massAction' + Espo.Utils.upperCaseFirst(action);
            if (method in this) {
                this[method](data);
            } else {
                this.massAction(action);
            }
        },

        refreshLayout() {
            this.listLayout = null
            this._internalLayout = null
            this.notify('Loading...')
            this.getInternalLayout(() => {
                this.getSelectAttributeList(selectAttributeList => {
                    if (selectAttributeList) {
                        this.collection.data.select = selectAttributeList.join(',');
                    }
                    this.collection.fetch({ keepSelected: true })
                    this.collection.once('sync', () => {
                        this.notify(false);
                    })
                });
            })
        },

        checkIntervalRecords(e, $target) {
            const checked = this.$el.find('.record-checkbox:checked');
            const allCheckboxes = this.$el.find('.record-checkbox');
            if (e.shiftKey && checked.length > 1) {
                const elementIndexInArray = allCheckboxes.index($target);
                const firstCheckedElementIndexInArray = allCheckboxes.index(checked.eq(0));
                const lastCheckedElementIndexInArray = allCheckboxes.index(checked.eq(checked.length - 1));

                //set cycle indexes for checking interval records
                let startIndex = elementIndexInArray;
                let endIndex = lastCheckedElementIndexInArray;
                if (elementIndexInArray !== firstCheckedElementIndexInArray) {
                    startIndex = firstCheckedElementIndexInArray;
                    endIndex = elementIndexInArray;
                }

                for (let i = startIndex; i <= endIndex; i++) {
                    let checkbox = allCheckboxes.eq(i);
                    this.checkRecord(checkbox.data('id'), checkbox);
                }
            }
        },

        /**
         * The rows can be dragged when the order of the records is kept in a field: in the "sortField" of the link
         * for the records of a relation, in the "collection.sortField" of the entity for all records of the entity.
         * A relationship panel disables the dragging with "dragDropDisabled".
         */
        setupDraggableParams() {
            this.dragableListRows = this.dragableListRows || this.options.dragableListRows;
            const params = new URLSearchParams((this.collection.url || '').split('?')[1]);

            const mainScope = params.get('entityName');
            this.relationName = params.get('link');

            this.sortOrderRequest = null;
            if (mainScope && this.relationName) {
                const sortField = this.getMetadata().get(['entityDefs', mainScope, 'links', this.relationName, 'sortField']);
                const dragDropDisabled = this.getMetadata().get(['clientDefs', mainScope, 'relationshipPanels', this.relationName, 'dragDropDisabled']);
                if (sortField && !dragDropDisabled && (this.dragableListRows || typeof this.dragableListRows === 'undefined')) {
                    this.dragableListRows = true;
                    // the sort field of a many-to-many relation is a field of the relation entity
                    const relationName = this.getMetadata().get(['entityDefs', mainScope, 'links', this.relationName, 'relationName']);
                    this.dragableSortBy = relationName
                        ? relationName.replace(/(?!^)[A-Z]/g, '_$&').toLowerCase() + '_mm.' + sortField
                        : sortField;
                    this.sortOrderRequest = {
                        url: 'entityRelationSortOrder',
                        data: {entityName: mainScope, id: params.get('id'), link: this.relationName}
                    };
                }
            } else if (this.dragableListRows) {
                const scope = this.options.scope || this.collection.name;
                const sortField = this.getMetadata().get(['entityDefs', scope, 'collection', 'sortField']);
                if (sortField) {
                    this.dragableSortBy = sortField;
                    this.sortOrderRequest = {
                        url: 'entitySortOrder',
                        data: {entityName: scope}
                    };
                }
            }

            if (!this.sortOrderRequest) {
                this.dragableListRows = false;
            }

            if (this.dragableListRows) {
                this.collection.sortBy = this.collection.defaultSortBy = this.dragableSortBy;
                this.collection.asc = this.collection.defaultAsc = true;
                this.listenTo(this.collection, 'listSorted', () => this.collection.fetch());
            }
        },

        toggleSort: function (field) {
            var asc = true;
            if (field === this.collection.sortBy && this.collection.asc) {
                asc = false;
            }
            this.applySort(field, asc);
        },

        resetSort: function () {
            this.applySort(this.collection.defaultSortBy, this.collection.defaultAsc);
        },

        applySort: function (field, asc) {
            this.notify('Please wait...');
            this.collection.once('sync', function () {
                this.notify(false);
                this.trigger('sort', { sortBy: field, asc: asc });
            }, this);
            var maxSizeLimit = this.getConfig().get('recordListMaxSizeLimit') || 200;
            while (this.collection.length > maxSizeLimit) {
                this.collection.pop();
            }
            this.collection.sort(field, asc);
            this.deactivate();
        },

        selectAllHandler: function (isChecked) {
            this.checkedList = [];

            var $actionsButton = this.$el.find('.actions-button');

            if (isChecked) {
                this.$el.find('input.record-checkbox').prop('checked', true);
                $actionsButton.removeAttr('disabled');
                this.collection.models.forEach(function (model) {
                    this.checkedList.push(model.id);
                }, this);
                this.$el.find('.list > table tbody tr').addClass('active');
            } else {
                if (this.allResultIsChecked) {
                    this.unselectAllResult();
                }
                this.$el.find('input.record-checkbox').prop('checked', false);
                $actionsButton.attr('disabled', true);
                this.$el.find('.list > table tbody tr').removeClass('active');
            }

            this.trigger('check');
        }, /**
         * @param {string} or {bool} ['both', 'top', 'bottom', false, true] Where to display paginations.
         */
        pagination: false, /**
         * @param {bool} To dispaly table header with column names.
         */
        header: true,

        showMore: true,

        massActionList: ['remove', 'compare', 'merge', 'select', 'update', 'export'],

        checkAllResultMassActionList: ['remove', 'update', 'export'],

        quickDetailDisabled: false,

        quickEditDisabled: false, /**
         * @param {array} Columns layout. Will be convered in 'Bull' typed layout for a fields rendering.
         *
         */
        listLayout: null,

        _internalLayout: null,

        checkedList: null,

        buttonsDisabled: false,

        allResultIsChecked: false,

        hasLayoutEditor: false,

        data: function () {
            const fixedHeaderRow = this.isFixedListHeaderRow();

            return {
                scope: this.scope,
                header: this.header,
                headerDefs: this._getHeaderDefs(),
                paginationEnabled: this.pagination,
                showMoreActive: this.collection.offset + this.collection.length < this.collection.total || this.collection.total == -1,
                showMoreEnabled: this.showMore && !this.options.panelView,
                showCount: this.showCount && this.collection.total > 0,
                moreCount: this.collection.total - (this.collection.offset + this.collection.length),
                checkboxes: this.checkboxes,
                allowSelectAllResult: this.isAllowedSelectAllResult(),
                disableSelectAllResult: this.isSelectAllResultDisabled(),
                massActionList: this.massActionList,
                rowList: this.rowList,
                buttonList: this.buttonList,
                displayTotalCount: this.displayTotalCount && (this.collection.total == null || this.collection.total >= 0),
                totalLoading: this.collection.total == null,
                countLabel: this.getShowMoreLabel(),
                showNoData: !this.collection.length && !fixedHeaderRow,
                listInlineEditModeEnabled: this.listInlineEditModeEnabled,
                resizable: this.resizable,
            };
        },

        isSelectAllResultDisabled() {
            if (this.options.disableSelectAllResult ?? true) {
                if (this.getParentView() && this.getParentView().getParentView()) {
                    let view = this.getParentView().getParentView();

                    if (view.fieldType && view.fieldType === 'linkMultiple') {
                        if (view.mode === 'search') {
                            return false;
                        }
                    }
                }

                return this.collection.models.length === 0
            }

            return false
        },

        isAllowedSelectAllResult() {
            if (this.options.allowSelectAllResult === false) {
                return false;
            }

            if (this.getParentView() && this.getParentView().getParentView()) {
                let view = this.getParentView().getParentView();

                if (view.panelName && this.getMetadata().get(`clientDefs.${view.model.name}.relationshipPanels.${view.panelName}.disabledSelectAllResult`)) {
                    return false;
                }

                if (view.fieldType && view.fieldType === 'linkMultiple') {
                    if (!view.mode || view.mode !== 'search') {
                        return false;
                    }
                }
            }

            return true;
        },

        hasExternalSelectAllCheckbox() {
            return false;
        },

        isFixedListHeaderRow() {
            let parent = this.getParentView();

            if (!parent) {
                return false;
            }

            // check for entity list view
            if (parent.$el.is('#main') && this.checkboxes) {
                return true;
            }

            // check for entity list modal view
            return parent.$el.is('.modal-container') || parent.$el.is('.modal-body');
        },

        getShowMoreLabel() {
            if (this.collection.total !== null) {
                this.lastKnownTotal = this.collection.total;
            }
            let total = this.collection.total !== null ? this.collection.total : this.lastKnownTotal;

            let label = this.getLanguage().translate('Load next');

            if (this.showCount && total > 0) {
                let limit = this.collection.maxSize;
                let add = total - (this.collection.offset + this.collection.length + this.collection.lengthCorrection);

                if (limit < add) {
                    add = limit;
                }

                label = this.getLanguage().translate('Load next %s').replace('%s', add);
            }

            return label;
        },

        init: function () {
            this.listLayout = this.options.listLayout || this.listLayout;
            this.layoutData = this.options.layoutData || this.layoutData
            this.type = this.options.type || this.type;

            this.layoutName = this.options.layoutName || this.layoutName || this.type;

            this.headerDisabled = this.options.headerDisabled || this.headerDisabled;
            if (!this.headerDisabled) {
                this.header = _.isUndefined(this.options.header) ? this.header : this.options.header;
            } else {
                this.header = false;
            }
            this.pagination = _.isUndefined(this.options.pagination) ? this.pagination : this.options.pagination;
            this.checkboxes = _.isUndefined(this.options.checkboxes) ? this.checkboxes : this.options.checkboxes;
            this.selectable = _.isUndefined(this.options.selectable) ? this.selectable : this.options.selectable;
            this.rowActionsView = _.isUndefined(this.options.rowActionsView) ? this.rowActionsView : this.options.rowActionsView;
            this.rowActionsColumnWidth = _.isUndefined(this.options.rowActionsColumnWidth) ? this.rowActionsColumnWidth : this.options.rowActionsColumnWidth;
            this.showMore = _.isUndefined(this.options.showMore) ? this.showMore : this.options.showMore;

            this.massActionsDisabled = this.options.massActionsDisabled || this.massActionsDisabled;

            if (this.massActionsDisabled && !this.selectable) {
                this.checkboxes = false;
            }

            this.rowActionsDisabled = this.options.rowActionsDisabled || this.rowActionsDisabled;

            if ('buttonsDisabled' in this.options) {
                this.buttonsDisabled = this.options.buttonsDisabled;
            }
        },

        getModelScope: function (id) {
            return this.scope;
        },

        /**
         * Returns the value to use in a record URL: the entity's code field value if one is
         * configured and set on the model, otherwise falls back to the given id.
         */
        getUrlId: function (id, model, scope) {
            if (!model) {
                return id;
            }

            scope = scope || model.name || this.scope;

            var fields = this.getMetadata().get(['entityDefs', scope, 'fields']) || {};
            for (var field in fields) {
                if (fields[field].isSlug) {
                    var value = model.get(field);
                    return (value !== null && value !== undefined && value !== '') ? value : id;
                }
            }

            return id;
        },

        selectAllResult: function () {
            this.allResultIsChecked = true;
            this.checkedList = [];

            this.$el.find('input.record-checkbox').prop('checked', true).attr('disabled', 'disabled');
            this.$el.find('input.select-all').prop('checked', true);

            this.$el.find('.list > table tbody tr').removeClass('active');

            this.trigger('select-all-results');
        },

        unselectAllResult: function () {
            this.allResultIsChecked = false;
            this.checkedList = [];

            this.$el.find('input.record-checkbox').prop('checked', false).removeAttr('disabled');
            this.$el.find('input.select-all').prop('checked', false);

            this.trigger('unselect-all-results');
        },

        deactivate: function () {
            if (this.$el) {
                this.$el.find(".pagination li").addClass('disabled');
                this.$el.find("a.sort").addClass('disabled');
            }
        },

        massActionExport: function () {
            let data = {};
            if (this.allResultIsChecked) {
                data.where = this.collection.getWhereForCheckedRecords();
                data.selectData = this.collection.data || {};
                data.byWhere = true;
            } else {
                data.ids = this.checkedList;
            }

            let o = {
                scope: this.entityType,
                entityFilterData: data
            };

            var layoutFieldList = [];
            (this.listLayout || []).forEach(function (item) {
                if (item.name) {
                    layoutFieldList.push(item.name);
                }
            }, this);
            o.fieldList = layoutFieldList;

            this.createView('dialogExport', 'views/export/modals/export', o, function (view) {
                view.render();
            }, this);
        },

        massAction: function (name) {
            if (this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', name])) {
                this.massActionUsingDefs(name);
                return;
            }
            var actionDefs = this.getMetadata().get(['clientDefs', this.scope, 'massActions', name]);

            if (actionDefs) {
                var buildData = function () {
                    var idList = [];
                    var data = {};

                    if (this.allResultIsChecked) {
                        data.where = this.collection.getWhereForCheckedRecords();
                        data.selectData = this.collection.data || {};
                        data.byWhere = true;
                    } else {
                        data.idList = idList;
                    }

                    for (var i in this.checkedList) {
                        idList.push(this.checkedList[i]);
                    }

                    data.entityType = this.entityType;
                    return data;
                }.bind(this);

                var runMassAction = function (extraData) {
                    Espo.Ui.notify(this.translate('pleaseWait', 'messages', this.scope));

                    var url = actionDefs.url;
                    var data = Object.assign(buildData(), extraData || {});

                    this.ajaxRequest(url, actionDefs.method || 'POST', JSON.stringify(data)).then(function (result) {
                        this.trigger('refresh');
                        this.collection.fetch().then(function () {
                            var message = this.translate(name, 'massActionSuccessMessages', this.scope);
                            if (typeof result === 'object' && 'count' in result) {
                                message = message.replace('{count}', result.count);
                            }
                            Espo.Ui.success(message);
                        }.bind(this));
                    }.bind(this));
                }.bind(this);

                var proceed = function () {
                    if (actionDefs.modalSelectEntity) {
                        let entityType = actionDefs.modalSelectEntity;
                        let whereAdditional = actionDefs.modalSelectWhere || [];
                        const viewName = this.getMetadata().get(['clientDefs', entityType, 'modalViews', 'select']) || 'views/modals/select-records';
                        this.notify('Loading...');
                        this.createView('select', viewName, {
                            scope: entityType,
                            createButton: false,
                            multiple: !!actionDefs.modalSelectMultiple,
                            whereAdditional: whereAdditional,
                        }, (dialog) => {
                            dialog.render(() => this.notify(false));
                            dialog.once('select', selected => {
                                const list = Array.isArray(selected) ? selected : [selected];
                                const payload = actionDefs.modalSelectResultParam
                                    ? { [actionDefs.modalSelectResultParam]: actionDefs.modalSelectMultiple ? list.map(m => m.id) : list[0].id }
                                    : { selectedRecords: list.map(m => ({ entityName: m.name, entityId: m.id })) };
                                runMassAction(payload);
                            });
                        });
                    } else {
                        runMassAction();
                    }
                }.bind(this);

                var confirmMessage = this.translate(name, 'massActionConfirmMessages', this.scope);
                if (confirmMessage && confirmMessage !== name) {
                    this.confirm(confirmMessage, proceed, this);
                } else {
                    proceed();
                }
            }
        },
        massActionUsingDefs: function (name) {
            var selectScope = this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', name, 'selectScope']);
            if (selectScope) {
                var url = this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', name, 'url']) || name;
                var selectedParam = this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', name, 'selectedParam']) || 'selectedIds';
                var extraFields = this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', name, 'extraFields']) || null;
                var whereAdditional = this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', name, 'whereAdditional']) || [];
                var selectLabel = this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', name, 'selectLabel']) || null;
                this.notify('Loading...');
                this.createView('dialog', 'views/modals/select-records', {
                    scope: selectScope,
                    multiple: true,
                    createButton: false,
                    massRelateEnabled: false,
                    allowSelectAllResult: true,
                    extraFields: extraFields,
                    whereAdditional: whereAdditional,
                    selectLabel: selectLabel,
                }, dialog => {
                    dialog.render();
                    this.notify(false);
                    dialog.once('select', models => {
                        this.notify(this.translate('pleaseWait', 'messages'));
                        var data = {entityName: this.scope};
                        if (Array.isArray(models)) {
                            data[selectedParam] = {idList: models.map(m => m.id)};
                        } else {
                            data[selectedParam] = {where: (models.where ?? []).concat(whereAdditional), byWhere: true};
                        }
                        if (dialog.extraFieldsModel) {
                            Object.assign(data, dialog.extraFieldsModel.attributes);
                        }
                        var threshold = this.getConfig().get('massUpdateMaxCountWithoutJob') || 200;
                        var isAsync = this.allResultIsChecked || !this.checkedList || this.checkedList.length > threshold;
                        var finalUrl = isAsync ? url + 'Async' : url;
                        if (isAsync) {
                            data.where = this.allResultIsChecked
                                ? this.collection.getWhereForCheckedRecords()
                                : [{attribute: 'id', type: 'in', value: [...this.checkedList]}];
                        } else {
                            data.idList = [...this.checkedList];
                        }
                        this.ajaxPostRequest(finalUrl, data).then(result => {
                            result.sync = !isAsync;
                            this.processMassActionResult(result);
                            this.collection.fetch();
                        }).fail(() => {
                            this.notify('Error occurred', 'error');
                        });
                    });
                });
                return;
            }

            var bypassConfirmation = this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', name, 'bypassConfirmation']);
            var confirmationMsg = this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', name, 'confirmationMessage']) || 'confirmation';

            var proceed = function () {
                var acl = this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', name, 'acl']);
                var aclScope = this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', name, 'aclScope']);

                if (acl || aclScope) {
                    if (!this.getAcl().check(aclScope || this.scope, acl)) {
                        this.notify('Access denied', 'error');
                        return;
                    }
                }

                var idList = [];
                var data = {};

                if (this.allResultIsChecked) {
                    data.where = this.collection.getWhereForCheckedRecords();
                    data.selectData = this.collection.data || {};
                    data.byWhere = true;
                } else {
                    data.idList = idList;
                }

                for (var i in this.checkedList) {
                    idList.push(this.checkedList[i]);
                }

                data.entityType = this.entityType;

                var waitMessage = this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', name, 'waitMessage']) || 'pleaseWait';
                Espo.Ui.notify(this.translate(waitMessage, 'messages', this.scope));

                var url = this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', name, 'url']);

                this.ajaxPostRequest(url, data).then(function (result) {
                    var successMessage = result.successMessage || this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', name, 'successMessage']) || 'done';

                    this.collection.fetch().then(function () {
                        var message = this.translate(successMessage, 'messages', this.scope);
                        if (typeof result === 'object' && 'count' in result) {
                            message = message.replace('{count}', result.count);
                        }
                        Espo.Ui.success(message);
                    }.bind(this));
                }.bind(this));
            }

            if (!bypassConfirmation) {
                this.confirm(this.translate(confirmationMsg, 'messages', this.scope), proceed, this);
            } else {
                proceed.call(this);
            }
        },

        getDynamicActionDefs(id) {
            for (let key of ['dynamicRecordActions', 'dynamicEntityActions']) {
                let defs = (this.getMetadata().get(['clientDefs', this.entityType, key]) || []).find(defs => defs.id === id)
                if (defs) {
                    return defs
                }
            }
            return null
        },

        massActionDynamicMassAction: function (data) {
            const defs = this.getDynamicActionDefs(data.id)

            if (defs && defs.type) {
                const method = 'massActionDynamicAction' + Espo.Utils.upperCaseFirst(defs.type);
                if (typeof this[method] == 'function') {
                    this[method].call(this, data);
                    return
                }
            }

            this.executeDynamicMassActionRequest(data)
        },

        executeDynamicMassActionRequest(data, callback) {
            let requestData = {
                ...(data.requestData || {})
            };

            if (this.allResultIsChecked) {
                requestData.where = this.collection.getWhereForCheckedRecords();
                requestData.massAction = true;
            } else if (this.checkedList && this.checkedList.length > 0) {
                requestData.where = [{ type: "in", attribute: "id", value: this.checkedList }];
                requestData.massAction = true;
            }

            this.notify(this.translate('pleaseWait', 'messages'));

            const defs = this.getDynamicActionDefs(data.id)
            const type = defs?.type
            return this.ajaxPostRequest(`${this.getActionSubtype(type)}/${data.id}/${this.getActionRouteName(data.id, type)}Async`, requestData).success(response => {
                if (response.jobId) {
                    this.notify(this.translate('jobAdded', 'messages'), 'success');
                    setTimeout(() => {
                        this.collection.fetch();
                    }, 3000);
                } else {
                    if (response.success) {
                        this.notify(response.message, 'success');
                    } else {
                        this.notify(response.message, 'error');
                    }
                    this.collection.fetch();
                }
                if (callback) {
                    callback()
                }
            });
        },

        massActionRemove: function (data, permanently = false) {
            if (!this.getAcl().check(this.entityType, 'delete')) {
                this.notify('Access denied', 'error');
                return false;
            }

            let action = () => {
                this.notify(this.translate('removing', 'labels', 'Global'));

                const threshold = this.getConfig().get('massDeleteMaxCountWithoutJob') || 200;
                const isAsync = this.allResultIsChecked || !this.checkedList || this.checkedList.length > threshold;
                const url = isAsync ? 'entityMassDeleteAsync' : 'entityMassDelete';

                var ids = [];
                for (var i in this.checkedList) {
                    ids.push(String(this.checkedList[i]));
                }

                var requestData = { entityName: this.entityType, permanently: permanently };
                if (isAsync) {
                    requestData.where = this.collection.getWhereForCheckedRecords();
                } else {
                    requestData.ids = ids;
                }

                $.ajax({
                    url: url,
                    type: 'POST',
                    data: JSON.stringify(requestData)
                }).done(function (result) {
                    result.sync = !isAsync;
                    this.notify(false)
                    this.processMassActionResult(result)
                    this.collection.fetch();
                }.bind(this));
            }
            if (!permanently && this.getMetadata().get(['scopes', this.scope, 'deleteWithoutConfirmation'])
                && ((!this.allResultIsChecked && this.checkedList.length === 1) || this.collection.length === 1)) {
                action();
                return;
            }

            this.confirm({
                message: this.prepareRemoveSelectedRecordsConfirmationMessage(permanently ? 'deletePermanentlyRecordsConfirmation' : 'removeSelectedRecordsConfirmation'),
                confirmText: this.translate('Remove')
            }, function () {

                action();

            }, this);
        },

        massActionDeletePermanently() {
            this.massActionRemove(null, true);
        },

        massActionRestore: function () {
            if (!this.getAcl().check(this.entityType, 'edit')) {
                this.notify('Access denied', 'error');
                return false;
            }

            this.confirm({
                message: this.prepareRestoreSelectedRecordsConfirmationMessage(),
                confirmText: this.translate('Restore')
            }, function () {
                this.notify(this.translate('restoring', 'labels', 'Global'));

                const threshold = this.getConfig().get('massRestoreMaxCountWithoutJob') || 200,
                    isAsync = this.allResultIsChecked || !this.checkedList || this.checkedList.length > threshold,
                    url = isAsync ? 'entityRestoreAsync' : 'entityRestore';

                let ids = [];
                for (let i in this.checkedList) {
                    ids.push(this.checkedList[i]);
                }

                let requestData = { entityName: this.entityType };
                if (isAsync) {
                    requestData.where = this.collection.getWhereForCheckedRecords();
                } else {
                    requestData.ids = ids;
                }

                $.ajax({
                    url: url,
                    type: 'POST',
                    data: JSON.stringify(requestData)
                }).done(function (result) {
                    result.sync = !isAsync;
                    this.notify(false);
                    this.processMassActionResult(result);
                    this.collection.fetch();
                }.bind(this));
            }, this);
        },

        prepareRemoveSelectedRecordsConfirmationMessage: function (key) {
            let scopeMessage = this.getMetadata()
                .get(`clientDefs.${this.scope}.${key}`)
                ?.split('.');
            let message = this.translate(key, 'messages');
            if (scopeMessage?.length > 0) {
                message = this.translate(scopeMessage.pop(), scopeMessage.pop(), scopeMessage.pop());
                var selectedIds = this.checkedList;
                var selectedNames = this.collection.models
                    .filter(function (model) {
                        return selectedIds.includes(model.id);
                    })
                    .map(function (model) {
                        return "'" + model.attributes['name'] + "'";
                    })
                    .join(", ");
                message = message.replace('{{selectedNames}}', selectedNames);
            }
            return message;
        },
        prepareRestoreSelectedRecordsConfirmationMessage: function () {
            let scopeMessage = this.getMetadata()
                .get(`clientDefs.${this.scope}.restoreSelectedRecordsConfirmation`)
                ?.split('.');
            let message = this.translate('restoreSelectedRecordsConfirmation', 'messages');
            if (scopeMessage?.length > 0) {
                message = this.translate(scopeMessage.pop(), scopeMessage.pop(), scopeMessage.pop());
                var selectedIds = this.checkedList;
                var selectedNames = this.collection.models
                    .filter(function (model) {
                        return selectedIds.includes(model.id);
                    })
                    .map(function (model) {
                        return "'" + model.attributes['name'] + "'";
                    })
                    .join(", ");
                message = message.replace('{{selectedNames}}', selectedNames);
            }
            return message;
        },

        massActionFollow: function () {
            var count = this.checkedList.length;

            var ids = [];
            var data = {};
            if (this.allResultIsChecked) {
                data.where = this.collection.getWhereForCheckedRecords();
                data.selectData = this.collection.data || {};
                data.byWhere = true;
            } else {
                data.ids = ids;
            }

            for (var i in this.checkedList) {
                ids.push(this.checkedList[i]);
            }

            var confirmMsg = this.translate('confirmMassFollow', 'messages').replace('{count}', count.toString());
            this.confirm({
                message: confirmMsg,
                confirmText: this.translate('Follow')
            }, function () {
                Espo.Ui.notify(this.translate('pleaseWait', 'messages'));
                this.ajaxPostRequest('entitySubscription', Object.assign({ entityName: this.entityType }, data)).then(function (result) {
                    var resultCount = result.count || 0;
                    var msg = 'massFollowResult';
                    if (resultCount) {
                        if (resultCount === 1) {
                            msg += 'Single';
                        }
                        Espo.Ui.success(this.translate(msg, 'messages').replace('{count}', resultCount));
                    } else {
                        Espo.Ui.warning(this.translate('massFollowZeroResult', 'messages'));
                    }
                }.bind(this));
            }, this);
        },

        massActionUnfollow: function () {
            var count = this.checkedList.length;

            var ids = [];
            var data = {};
            if (this.allResultIsChecked) {
                data.where = this.collection.getWhereForCheckedRecords();
                data.selectData = this.collection.data || {};
                data.byWhere = true;
            } else {
                data.ids = ids;
            }

            for (var i in this.checkedList) {
                ids.push(this.checkedList[i]);
            }

            var confirmMsg = this.translate('confirmMassUnfollow', 'messages').replace('{count}', count.toString());
            this.confirm({
                message: confirmMsg,
                confirmText: this.translate('Unfollow')
            }, function () {
                Espo.Ui.notify(this.translate('pleaseWait', 'messages'));
                this.ajaxDeleteRequest('entitySubscription', Object.assign({ entityName: this.entityType }, data)).then(function (result) {
                    var resultCount = result.count || 0;
                    var msg = 'massUnfollowResult';
                    if (resultCount) {
                        if (resultCount === 1) {
                            msg += 'Single';
                        }
                        Espo.Ui.success(this.translate(msg, 'messages').replace('{count}', resultCount));
                    } else {
                        Espo.Ui.warning(this.translate('massUnfollowZeroResult', 'messages'));
                    }
                }.bind(this));
            }, this);
        },

        massActionMerge: function (data, e) {
            return this.massActionCompare(data, e, true);
        },

        massActionSelect: function (data, e) {
            if (!this.getAcl().check(this.entityType, 'read')) {
                this.notify('Access denied', 'error');
                return false;
            }

            const currentSelectionId = this.getUser().get('currentSelectionId');

            if (this.checkedList.length < 2 && !currentSelectionId) {
                this.notify(this.translate('selectTwoOrMoreRecords', 'messages'), 'error');
                return;
            }

            if (this.checkedList.length > 10) {
                this.notify(this.translate('selectNoMoreThan', 'messages').replace('{count}', 10), 'error');
                return;
            }

            this.notify(this.translate('Loading'))

            const payload = {
                    entityName: this.entityType,
                    entityIds: this.checkedList.map(id => String(id))
                },
                url = currentSelectionId ? 'Selection/' + currentSelectionId + '/updateWithItems' : 'Selection/createWithItems';

            this.ajaxPostRequest(url, payload).then(result => {
                if (!currentSelectionId) {
                    this.getUser().set('currentSelectionId', result.id);
                    this.getUser().save();

                }
                window.dispatchEvent(new Event('selection:refresh'));

                this.notify(this.translate('Success'), 'success');
            });
        },

        processMassActionResult(result) {
            if (result.sync) {
                if (result.errors && result.errors.length > 0) {
                    let error = result.errors.slice(0, 19).join('<br>');
                    if (result.errors.length > 20) {
                        error += '<br> ' + (result.errors.length - 20) + ' more errors'
                    }
                    Espo.Ui.notify(false);
                    Espo.ui.error(error);
                } else {
                    Espo.Ui.success(this.translate('Done'));
                }
            } else {
                Espo.Ui.success(this.translate('massActionDelegatedToJm'));
                if (result.jobId) {
                    this.checkMassActionJob(result.jobId);
                }
            }
        },

        massActionUpdate: function () {
            if (!this.getAcl().check(this.entityType, 'edit')) {
                this.notify('Access denied', 'error');
                return false;
            }

            Espo.Ui.notify(this.translate('loading', 'messages'));
            var ids = false;
            var allResultIsChecked = this.allResultIsChecked;
            if (!allResultIsChecked) {
                ids = this.checkedList;
            }

            let massUpdateView = this.getMetadata().get(['clientDefs', this.scope, 'massUpdateView']) || 'views/modals/mass-update';

            this.createView('update', massUpdateView, {
                scope: this.entityType,
                ids: ids,
                where: this.collection.getWhereForCheckedRecords(),
                selectData: this.collection.data,
                byWhere: this.allResultIsChecked
            }, function (view) {
                view.render();
                view.notify(false);
                view.once('after:update', function (result) {
                    view.close();
                    this.listenToOnce(this.collection, 'sync', function () {
                        this.processMassActionResult(result)
                        if (allResultIsChecked) {
                            this.selectAllResult();
                        } else {
                            ids.forEach(function (id) {
                                this.checkRecord(id);
                            }, this);
                        }
                    }.bind(this));
                    this.collection.fetch();
                }, this);
            }.bind(this));
        },

        massActionUpdateFromSource: function (data) {
            this.massActionTransform(data);
        },

        massActionTransform: function (data) {
            const isTarget = data.action === 'updateFromSource';
            const url = isTarget ? 'DataPipeline/updateFromSourceAsync' : 'DataPipeline/transformAsync';
            const payload = {
                entityName: this.entityType,
                where: this.allResultIsChecked
                    ? this.collection.getWhereForCheckedRecords()
                    : [{type: 'in', attribute: 'id', value: this.checkedList}]
            };
            if (!isTarget) {
                payload.targetEntityName = data.id;
            }

            this.confirm({
                message: this.translate(isTarget ? 'updateFromSourceConfirmation' : 'transformConfirmation', 'messages', 'DataPipeline'),
                confirmText: this.translate('Apply')
            }, () => {
                this.notify(this.translate('pleaseWait', 'messages'));
                this.ajaxPostRequest(url, payload).then(result => {
                    this.processMassActionResult({sync: false, jobId: result.jobId});
                });
            });
        },

        massActionCompare: function (data, e, merging = false) {
            if (!this.getAcl().check(this.entityType, 'read')) {
                this.notify('Access denied', 'error');
                return false;
            }

            if (this.checkedList.length < 2) {
                this.notify(this.translate('selectTwoOrMoreRecords', 'messages'), 'error');
                return;
            }

            let maxComparableItem = this.getConfig().get('maxComparableItem') || 10;

            if (this.checkedList.length > maxComparableItem) {
                this.notify(this.translate('selectNoMoreThan', 'messages').replace('{count}', maxComparableItem), 'error');
                return;
            }

            this.notify(this.translate('Loading'));

            let view = this.getMetadata().get(['clientDefs', this.entityType, 'modalViews', 'compare']) || 'views/modals/compare'

            // the records are loaded by the comparison with all their relations in a single request
            const scopeDefs = this.getMetadata().get(['scopes', this.entityType]) || {};
            const compareDataSupported = ['Base', 'Hierarchy'].includes(scopeDefs.type)
                && !scopeDefs.primaryEntityId
                && !this.getMetadata().get(['clientDefs', this.entityType, 'modalViews', 'compare']);

            if (compareDataSupported) {
                Promise.all(this.checkedList.map(id => new Promise(resolve => {
                    this.getModelFactory().create(this.entityType, model => {
                        model.id = id;
                        resolve(model);
                    });
                }))).then(models => {
                    this.createView('dialog', view, {
                        models: models,
                        scope: this.entityType,
                        merging: merging,
                        modelsLoaded: false
                    }, function (dialog) {
                        this.listenTo(dialog, 'merge-success', () => this.collection.fetch());
                        dialog.render();
                    });
                });
                return;
            }

            this.getCollectionFactory().create(this.entityType, collection => {
                collection.where = [{
                    attribute: 'id',
                    type: 'in',
                    value: this.checkedList
                }];

                collection.maxSize = 10;

                if (this.getMetadata().get(['scopes', this.entityType, 'hasAttribute'])) {
                    collection.data.completeAttrDefs = true;
                }

                this.getHelper().layoutManager.get(this.scope, 'selection', null, null, data => {
                    let other = Espo.Utils.clone(this);
                    other.listLayout = data.layout;
                    other.collection = collection;
                    other.putAttributesToSelect();
                    collection.data.select = other.fetchAttributeListFromLayout().join(',');
                    let hasAttributeInLayout = data.layout.some(fieldData => fieldData.attributeId);
                    if (!hasAttributeInLayout) {
                        collection.data.allAttributes = true
                    }

                    collection.fetch().then(() => {
                        this.createView('dialog', view, {
                            models: collection.models,
                            scope: this.entityType,
                            merging: merging
                        }, function (dialog) {
                            this.listenTo(dialog, 'merge-success', () => this.collection.fetch());
                            dialog.render();
                        })
                    });
                });
            });
        },

        removeMassAction: function (item) {
            var index = this.massActionList.indexOf(item);
            if (~index) {
                this.massActionList.splice(index, 1);
            }

            this.trigger('mass-actions-updated');
        },

        addMassAction: function (item, allResult) {
            this.massActionList.push(item);
            if (allResult) {
                this.checkAllResultMassActionList.push(item);
            }

            this.trigger('mass-actions-updated');
        },

        setup: function () {
            this.setupDraggableParams();
            if (typeof this.collection === 'undefined') {
                throw new Error('Collection has not been injected into Record.List view.');
            }

            this.layoutLoadCallbackList = [];

            this.entityType = this.collection.name || null;
            this.scope = this.options.scope || this.entityType;
            this.events = Espo.Utils.clone(this.events);
            this.massActionList = Espo.Utils.clone(this.massActionList);
            this.buttonList = Espo.Utils.clone(this.buttonList);
            this.relationScope = this.getRelationScope()

            if ('listInlineEditModeEnabled' in this.options) {
                this.listInlineEditModeEnabled = this.options.listInlineEditModeEnabled;
            }

            if (!this.header) {
                this.resizable = false;
            } else if (typeof this.options.resizable === 'boolean') {
                this.resizable = this.options.resizable;
            }

            if (this.getMetadata().get(['scopes', this.scope, 'type']) === 'Archive') {
                this.massActionList = ['export'];
            }

            if (this.options.searchManager) {
                this.searchManager = this.options.searchManager;
            }

            if (typeof this.options.showFilter === 'boolean') {
                this.showFilter = this.options.showFilter;
            }

            if (typeof this.options.showSearch === 'boolean') {
                this.showSearch = this.options.showSearch;
            }

            if (typeof this.options.searchUniqueKey === 'string') {
                this.uniqueKey = this.options.searchUniqueKey;
            }

            this.viewMode = this.options.viewMode;
            this.onViewModeChange = this.options.onViewModeChange;

            if (this.getMetadata().get(['scopes', this.getModelScope(), 'disabled'])) {
                this.checkboxes = false;
            }

            if (!this.getAcl().checkScope(this.entityType, 'delete')) {
                this.removeMassAction('remove');
            }

            if (!this.getAcl().checkScope(this.entityType, 'create')) {
                this.removeMassAction('merge');
            }

            if (!this.getAcl().checkScope('Selection', 'read')) {
                this.removeMassAction('select');
            }

            if (!this.getAcl().checkScope(this.entityType, 'edit')) {
                this.removeMassAction('update');
            }

            if (this.getMetadata().get(['scopes', this.entityType, 'selectionDisabled'])) {
                this.removeMassAction('select');
                this.removeMassAction('compare');
                this.removeMassAction('merge');
            }

            if (this.getMetadata().get(['scopes', this.entityType, 'mergeDisabled'])) {
                this.removeMassAction('merge');
            }

            (this.getMetadata().get(['clientDefs', this.scope, 'massActionList']) || []).forEach(function (item) {
                if (['dataPipelineTransformSource', 'dataPipelineUpdateFromSource'].includes(item)) {
                    this.addDataPipelineMassAction(item);
                    return;
                }
                var defs = this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', item]) || {};
                var acl = defs.acl;
                var aclScope = defs.aclScope;
                if (acl || aclScope) {
                    if (!this.getAcl().check(aclScope || this.scope, acl)) {
                        return;
                    }
                }
                var configCheck = defs.configCheck;
                if (configCheck) {
                    var arr = configCheck.split('.');
                    if (!this.getConfig().getByPath(arr)) {
                        return;
                    }
                }
                this.massActionList.push(item);
            }, this);

            var checkAllResultMassActionList = [];
            this.checkAllResultMassActionList.forEach(function (item) {
                if (~this.massActionList.indexOf(item)) {
                    checkAllResultMassActionList.push(item);
                }
            }, this);
            this.checkAllResultMassActionList = checkAllResultMassActionList;

            (this.getMetadata().get(['clientDefs', this.scope, 'checkAllResultMassActionList']) || []).forEach(function (item) {
                if (~this.massActionList.indexOf(item)) {
                    var defs = this.getMetadata().get(['clientDefs', this.scope, 'massActionDefs', item]) || {};
                    var acl = defs.acl;
                    var aclScope = defs.aclScope;
                    if (acl || aclScope) {
                        if (!this.getAcl().check(aclScope || this.scope, acl)) {
                            return;
                        }
                    }
                    var configCheck = defs.configCheck;
                    if (configCheck) {
                        var arr = configCheck.split('.');
                        if (!this.getConfig().getByPath(arr)) {
                            return;
                        }
                    }
                    this.checkAllResultMassActionList.push(item);
                }
            }, this);

            $.each(this.getMetadata().get(['clientDefs', this.scope, 'massActions']) || {}, (actionName, actionData) => {
                this.massActionList.push(actionName);
                this.checkAllResultMassActionList.push(actionName);
            });

            if (
                !this.massFollowDisabled &&
                this.getMetadata().get(['scopes', this.entityType, 'stream']) &&
                !this.getMetadata().get(['scopes', this.entityType, 'followDisabled']) &&
                this.getAcl().check(this.entityType, 'stream')
            ) {
                this.addMassAction('follow', true);
                this.addMassAction('unfollow', true);
            }

            this.setupMassActionItems();

            let dynamicActions = [];
            (this.getMetadata().get(['clientDefs', this.entityType, 'dynamicRecordActions']) || []).forEach(dynamicAction => {
                if (this.getAcl().check(dynamicAction.acl.scope, dynamicAction.acl.action) && dynamicAction.massAction) {
                    let obj = {
                        action: "dynamicMassAction",
                        label: dynamicAction.name,
                        id: dynamicAction.id
                    };
                    dynamicActions.push(obj)
                }
            });
            if (dynamicActions.length > 0) {
                dynamicActions = dynamicActions.sort((v1, v2) => {
                    return v1.label.localeCompare(v2.label);
                })
                dynamicActions.unshift({ divider: true })
                this.massActionList.push(...dynamicActions);
                this.checkAllResultMassActionList.push(...dynamicActions);
            }

            //remove disabled
            $.each(this.getMetadata().get(['clientDefs', this.scope, 'massActions']) || {}, (actionName, actionData) => {
                if (actionData.disabled) {
                    const exclude = item => {
                        if (typeof item === 'string') return item !== actionName;
                        if (item && item.id) return item.id !== actionName;
                        return true;
                    };
                    this.massActionList = this.massActionList.filter(exclude);
                    this.checkAllResultMassActionList = this.checkAllResultMassActionList.filter(exclude);
                }
            });

            if (this.selectable) {
                this.events['click .list a.link'] = function (e) {
                    e.preventDefault();
                    var id = $(e.target).data('id');
                    if (id) {
                        var model = this.collection.get(id);
                        if (this.checkboxes) {
                            var list = [];
                            list.push(model);
                            this.trigger('select', list);
                        } else {
                            this.trigger('select', model);
                        }
                    }
                    e.stopPropagation();
                };
            }

            if ('showCount' in this.options) {
                this.showCount = this.options.showCount;
            }
            this.displayTotalCount = this.showCount && this.getConfig().get('displayListViewRecordCount');

            if ('displayTotalCount' in this.options) {
                this.displayTotalCount = this.options.displayTotalCount;
            }

            const scopeType = this.getMetadata().get(['scopes', this.scope, 'type']);
            if (this.options.massActionsDisabled || scopeType === 'ReferenceData') {
                this.massActionList = [];
            }

            if (!this.massActionList.length && !this.selectable) {
                this.checkboxes = false;
            }

            const collectionCallback = (c, r, options) => {
                if (this.hasView('modal') && this.getView('modal').isRendered()) return;
                if (this.noRebuild) {
                    this.noRebuild = null;
                    return;
                }

                if (options && typeof options.noRebuild == 'function') {
                    if (options.noRebuild()) {
                        return;
                    }
                }

                if (!options || !options.keepSelected) {
                    this.checkedList = [];
                    this.allResultIsChecked = false;
                }

                this.buildRows(function () {
                    this.render();
                }.bind(this));
            };

            //After investigation,  sometimes listenTo doesn't work so listening directly works, I can't explain why
            this.collection.on('sync', collectionCallback);

            this.listenToOnce(this, 'remove', () => {
                this.collection.off('sync', collectionCallback);
            });

            this.checkedList = [];
            if (!this.options.skipBuildRows) {
                this.buildRows();
            }

            this.enabledFixedHeader = this.options.enabledFixedHeader || this.enabledFixedHeader;
            this.baseWidth = [];

            if (this.options?.hasLayoutEditor === false) {
                this.hasLayoutEditor = false;
            } else {
                this.hasLayoutEditor = !!this.getMetadata().get(['scopes', this.scope, 'layouts']) && 'list' === this.layoutName && this.getAcl().check('LayoutProfile', 'read');
            }

            this.listenTo(this, 'after:save', () => {
                this.afterSave();
            });

            this.listenTo(this.collection, 'sync', () => {
                this.trigger('update-counters');
            });
            this.listenTo(this.collection, 'request', () => {
                this.trigger('pagination-toolbar-update', {showMoreLoading: true});
            });
            this.listenTo(this.collection, 'sync error', () => {
                this.trigger('pagination-toolbar-update', {showMoreLoading: false});
            });
            this.listenTo(this, 'check select-all-results unselect-all-results mass-actions-updated', () => {
                this.trigger('pagination-toolbar-update');
            });
            this.listenTo(this.collection, 'update-total', () => {
                if (this.collection.offset + this.collection.length < this.collection.total || this.collection.total === -1) {
                    this.$el.find('.show-more').removeClass('hidden')
                    this.$el.find('.show-more .more-label').text(this.getShowMoreLabel())
                } else {
                    this.$el.find('.show-more').addClass('hidden')
                }

                this.trigger('pagination-toolbar-update');
                this.trigger('update-counters');
            });

            this.listenTo(this, 'pagination-toolbar-update', function (extraProps) {
                if (this.tableShowMorePlaceholder) {
                    var props = this.getPaginationToolbarProps();
                    this.tableShowMorePlaceholder.$set(Object.assign({
                        visible: props.showMoreVisible,
                        label: props.showMoreLabel,
                        loading: false,
                        onClick: props.onShowMore
                    }, extraProps && 'showMoreLoading' in extraProps ? {loading: extraProps.showMoreLoading} : {}));
                }

                this.updatePaginationToolbar(extraProps);
            }.bind(this));

            this.listenToOnce(this, 'remove', () => {
                if (this.tableShowMorePlaceholder) {
                    try {
                        this.tableShowMorePlaceholder.$destroy();
                    } catch (e) {
                    }
                    this.tableShowMorePlaceholder = null;
                }

                this.destroyPaginationToolbar();
            });

            $(window).on(`keydown.${this.cid} keyup.${this.cid}`, e => {
                document.onselectstart = function () {
                    return !e.shiftKey;
                }
            });

            this.dragndropEventName = `resize.drag-n-drop-table-${this.cid}`;
            this.listenToOnce(this, 'remove', () => {
                $(window).off(this.dragndropEventName);
                $(window).off(`keydown.${this.cid} keyup.${this.cid}`);
            });


            if (!this.options.disableRefreshOnLanguageChange) {
                this.addToLanguageObservables();
                this.listenTo(this, 'change:disabled-languages', () => {
                    this.refreshLayout()
                })
            }

            if (this.listInlineEditModeEnabled) {
                this._inlineEditRowAttrs = {};
                this.listenTo(this.collection, 'sync', () => {
                    this._inlineEditRowAttrs = {};
                });
            }
        },

        afterSave: function () {
            this.collection.fetch();
        },

        renderActionsContainer: function (container) {
            if (!container) {
                return;
            }

            const className = this.getActionsComponent()
            const component = new className({
                target: container,
                props: this.getActionsProperties()
            });

            this.listenTo(this, 'select-all-results', () => {
                component.$set({
                    massActions: this.getMassActions(),
                    selected: true,
                });
            });

            this.listenTo(this, 'unselect-all-results', () => {
                component.$set({
                    massActions: this.getMassActions(),
                    selected: false
                });
            });

            this.listenTo(this, 'check', () => {
                component.$set({
                    massActions: this.getMassActions(),
                    selected: this.checkedList
                });
            });

            this.listenTo(this, 'mass-actions-updated', () => {
                component.$set({
                    massActions: this.getMassActions(),
                });
            });

            return component;
        },

        getActionsProperties: function (component) {
            return {
                showSearch: !!this.showSearch,
                showFilter: !!this.showFilter,
                searchManager: this.searchManager,
                uniqueKey: this.uniqueKey,
                scope: this.scope,
                viewMode: this.viewMode,
                onViewModeChange: this.onViewModeChange,
                selected: this.allResultIsChecked ? true : this.checkedList,
                massActions: this.getMassActions(),
                isRelationship: !!this.options.panelView,
                hasSelectAllCheckbox: this.hasExternalSelectAllCheckbox() && this.isAllowedSelectAllResult(),
                executeMassAction: (action, data) => {
                    this.executeMassAction(action, data)
                },
                handleSelectAll: (e) => {
                    this.handleSelectAll(e);
                    component.$set({ selected: this.allResultIsChecked });
                }
            };
        },

        getActionsComponent: function () {
            return Svelte.ListToolbar;
        },

        getMassActions: function () {
            if (!this.checkboxes) {
                return [];
            }

            if (this.allResultIsChecked) {
                return (this.massActionList || []).filter(item => ~this.checkAllResultMassActionList.indexOf(item));
            }

            return this.massActionList;
        },

        isListLoading: function () {
            return this.collection.total === null;
        },

        canRenderSearch: function () {
            return this.searchManager && (this.showSearch || this.showFilter)
        },

        afterRender: function () {
            this.createLayoutConfigurator();
            this.renderTableShowMorePlaceholder();
            this.trigger('pagination-toolbar-update');

            if (this.allResultIsChecked) {
                this.selectAllResult();
            } else {
                if (this.checkedList.length) {
                    this.checkedList.forEach(function (id) {
                        this.checkRecord(id);
                    }, this);
                }
            }

            let list = $('#main .list-container > .list');
            if (!list) {
                return;
            }

            if (this.dragableListRows && !((this.getParentView() || {}).defs || {}).readOnly) {
                let allowed = true;
                (this.collection.models || []).forEach(model => {
                    if (this.getAcl().checkModel(model, 'edit') === false) {
                        allowed = false;
                    }
                });

                // the rows can be dragged only when the records are shown in their order
                if ((this.collection.sortBy || null) !== this.dragableSortBy || !this.collection.asc) {
                    allowed = false;
                }

                if (!allowed) {
                    $("td[data-name='draggableIcon'] span").remove();
                }

                if (allowed) {
                    this.initDraggableList();
                    $(window).off(this.dragndropEventName).on(this.dragndropEventName, () => {
                        this.initDraggableList();
                    });
                }
            }

            if (this.showMore) {
                setTimeout(function () {
                    if (this.$el.parent().hasClass('modal-body')) {
                        let parent = this.$el.parent();

                        parent.off('scroll');
                        parent.on('scroll', parent, function () {
                            if (this.collection.offset + this.collection.length + this.collection.lengthCorrection < this.collection.total && parent.scrollTop() + parent.outerHeight() >= parent.get(0).scrollHeight - 50) {
                                let type = 'list';
                                if (this.isHierarchical()) {
                                    type = this.getStorage().get('list-small-view-type', this.scope) || 'tree'
                                }

                                let btn = parent.find('a[data-action="showMore"]');
                                if (type === 'tree') {
                                    btn = parent.find('li.show-more > div.btn');
                                }

                                this.loadMore(btn);
                            }
                        }.bind(this));
                    } else if (this.$el.parent().prop('id') === 'main' || (this.$el.parent().prop("tagName") || '').toLowerCase() === 'main') {
                        const content = this.$el.parent();

                        content.off('scroll', this.$el);
                        content.on('scroll', this.$el, function () {
                            if (this.collection.offset + this.collection.length + this.collection.lengthCorrection < this.collection.total && content.scrollTop() + content.height() >= content.get(0).scrollHeight - 50) {
                                this.loadMore(this.$el.find('a[data-action="showMore"]'));
                            }
                        }.bind(this));
                    }
                }.bind(this), 50)
            }

            if (this.showFilter) {
                const filters = this.getStorage().get('listQueryBuilder', this.scope);
                if (filters && filters?.bool?.onlyDeleted === true && !this.massActionList.includes('restore')) {
                    this.massActionListBackup = this.massActionList;
                    this.checkAllResultMassActionListBackup = this.checkAllResultMassActionList;
                    this.massActionList = ['restore', 'deletePermanently'];
                    this.checkAllResultMassActionList = ['restore', 'deletePermanently'];
                    this.reRender();
                }

                if (filters && filters?.bool?.onlyDeleted !== true && this.massActionList.includes('restore')) {
                    this.massActionList = this.massActionListBackup;
                    this.checkAllResultMassActionList = this.checkAllResultMassActionListBackup
                    this.reRender()
                }
            }

            if (this.resizable) {
                const initResizable = () => {
                    this.$el.find('table[data-resizable=true] th:not([data-name="r-checkbox"]):not([data-name="draggableIcon"]):not([data-name="installed"]):not(.table-spacer):not(:last-child)').each((i, el) => {
                        const $th = $(el);
                        const name = $th.data('name');
                        let widthData = this.getStorage().get('list-column-width', this.getColumnWidthKey());
                        if (!widthData || typeof widthData !== 'object') {
                            widthData = {};
                        }

                        if (name && widthData[name]) {
                            $th.width(widthData[name]);
                        } else {
                            $th.width($th.outerWidth() - 40);
                        }

                        $th.attr('width', null);

                        if ($th.find('.resizer').length) {
                            return;
                        }

                        const $resizer = $('<div class="resizer"></div>');
                        $th.append($resizer);

                        let startX;
                        let startWidth;

                        $resizer.on('mousedown', e => {
                            if (e.which !== 1) {
                                return;
                            }

                            startX = e.pageX;
                            startWidth = $th.outerWidth();

                            $(document).on('mousemove.tableResize', function (e) {
                                const delta = e.pageX - startX;
                                const newWidth = Math.min(800, Math.max(50, startWidth + delta));

                                $th.width(newWidth - 40);
                            });

                            $(document).on('mouseup.tableResize', () => {
                                $(document).off('.tableResize');

                                const width = $th.width() - 20;
                                if (!name) {
                                    return;
                                }

                                const key = this.getColumnWidthKey();
                                let widthData = this.getStorage().get('list-column-width', key);
                                if (!widthData || typeof widthData !== 'object') {
                                    widthData = {};
                                }

                                widthData[name] = width;

                                this.getStorage().set(`list-column-width`, key, widthData);
                            });

                            e.preventDefault();
                            e.stopPropagation();
                        });
                    });
                };

                const table = this.$el.find('table[data-resizable=true]')[0];
                if (table && table.offsetParent !== null) {
                    initResizable();
                } else if (table) {
                    const observer = new IntersectionObserver(entries => {
                        if (entries[0].isIntersecting) {
                            observer.disconnect();
                            initResizable();
                        }
                    });
                    observer.observe(table);
                    this.listenToOnce(this, 'remove', () => observer.disconnect());
                }
            }
        },

        getColumnWidthKey: function () {
            let key = this.scope;
            if (this.relationName) {
                key += `.${this.relationName}`;
            }
            if (this.layoutData?.selectedProfileId) {
                key = `${this.layoutData.selectedProfileId}.${key}`;
            }

            return key;
        },

        isHierarchical() {
            return this.getMetadata().get(`scopes.${this.scope}.type`) === 'Hierarchy';
        },

        loadMore(btn) {
            if (btn.length && !btn.hasClass('disabled')) {
                btn.click();
            }
        },

        initDraggableList() {
            if (this.getAcl().check(this.scope, 'edit')) {
                this.$el.find(this.listContainerEl).sortable({
                    handle: window.innerWidth < 768 ? '.cell[data-name="draggableIcon"]' : false,
                    delay: 150,
                    update: function (e, ui) {
                        this.saveListItemOrder(e, ui);
                    }.bind(this),
                    helper: "clone",
                    start: (e, ui) => {
                        const widthData = {};

                        ui.placeholder.children().each(function (i, cell) {
                            widthData[i] = $(this).outerWidth();
                        });
                        ui.helper.children().each(function (i, cell) {
                            let width = widthData[i] ?? $(this).outerWidth();
                            $(this).css('width', width);
                        });
                    },
                    stop: (e, ui) => {
                        ui.item.children().each(function (i, cell) {
                            $(this).css('width', '');
                        });
                    }
                });
            }
        },

        saveListItemOrder(e, ui) {
            if (!this.sortOrderRequest) {
                return;
            }

            const parentModel = this.getParentView()?.model;
            const data = Object.assign({}, this.sortOrderRequest.data, {
                ids: this.getIdsFromDom(),
                offset: this.collection.offset || 0
            });

            this.ajaxPatchRequest(this.sortOrderRequest.url, data)
                .then(() => {
                    this.notify('Saved', 'success', 3000);
                    if (parentModel && this.relationName) {
                        parentModel.trigger('after:dragDrop', this.relationName);
                    }
                })
                .always(() => this.collection.trigger('listSorted'));
        },

        getIdsFromDom() {
            return $.map(this.$el.find(`${this.listContainerEl} tr`), function (item) {
                return $(item).data('id');
            });
        },

        fullTableScroll() {
        },

        addDataPipelineMassAction(name) {
            if (name === 'dataPipelineTransformSource') {
                (this.getMetadata().get(['scopes', this.entityType, 'dataPipelineTargets']) || []).forEach(targetEntity => {
                    if (this.getAcl().check(targetEntity, 'edit')) {
                        const item = {
                            action: 'transform',
                            id: targetEntity,
                            label: this.translate('transformTo', 'labels', 'DataPipeline').replace('{entity}', this.translate(targetEntity, 'scopeNames'))
                        };
                        this.massActionList.push(item);
                        this.checkAllResultMassActionList.push(item);
                    }
                });
            }

            if (name === 'dataPipelineUpdateFromSource' && this.getAcl().check(this.entityType, 'edit')) {
                this.massActionList.push('updateFromSource');
                this.checkAllResultMassActionList.push('updateFromSource');
            }
        },

        setupMassActionItems() {
            if (this.isAddRemoveRelationEnabled()) {
                let foreignEntities = this.getForeignEntities();
                if (foreignEntities.length) {
                    this.massActionList = Espo.Utils.clone(this.massActionList);
                    this.checkAllResultMassActionList = Espo.Utils.clone(this.checkAllResultMassActionList);
                    this.massActionList.push('addRelation');
                    this.massActionList.push('removeRelation');
                    this.checkAllResultMassActionList.push('addRelation');
                    this.checkAllResultMassActionList.push('removeRelation');
                }
            }

            if (this.getMetadata().get(['scopes', this.scope, 'hasAttribute']) && !this.getMetadata().get(['scopes', this.scope, 'disableAttributeLinking'])) {
                this.massActionList.push('removeAttribute');
                this.checkAllResultMassActionList.push('removeAttribute');
            }

            if (
                this.isHierarchical()
                && !this.getMetadata().get(['scopes', this.scope, 'multiParents'])
                && this.getAcl().check(this.scope, 'edit')
            ) {
                this.massActionList.push('inheritAllFromParent');
                this.checkAllResultMassActionList.push('inheritAllFromParent');
            }

            if (
                this.isHierarchical()
                && !this.getMetadata().get(['scopes', this.scope, 'multiParents'])
                && (this.getMetadata().get(['scopes', this.scope, 'fieldValueInheritance']) || this.getMetadata().get(['scopes', this.scope, 'relationInheritance']))
                && this.getAcl().check(this.scope, 'edit')
            ) {
                this.massActionList.push('fillFromChildren');
                this.checkAllResultMassActionList.push('fillFromChildren');
            }
        },

        isAddRemoveRelationEnabled() {
            let result = false;

            if (this.getMetadata().get(['scopes', this.scope, 'addRelationEnabled']) !== false) {
                let scope = this.getMetadata().get(['scopes', this.scope]);

                if (scope && scope.type && scope.type !== 'Relation' && scope.entity === true && scope.customizable !== false) {
                    result = true;
                }
            }

            return result;
        },

        getForeignEntities() {
            let foreignEntities = [];
            if (this.scope && this.getAcl().check(this.scope, 'edit')) {
                let links = this.getMetadata().get(['entityDefs', this.scope, 'links']) || {};
                let linkList = Object.keys(links).sort(function (v1, v2) {
                    return v1.localeCompare(v2);
                }.bind(this));

                linkList.forEach(link => {
                    let defs = links[link];

                    if ((defs?.foreign || this.isManyToManyWithoutForeignLink(defs)) && defs.entity && this.getAcl().check(defs.entity, 'edit') && !defs.readOnly) {
                        let foreignType = this.getMetadata().get(['entityDefs', defs.entity, 'links', defs.foreign, 'type']);
                        if ((this.checkRelationshipType(defs.type, foreignType) || this.isManyToManyWithoutForeignLink(defs))
                            && (this.getMetadata().get(['scopes', defs.entity, 'entity']) || defs.addRelationCustomDefs)
                            && !this.getMetadata().get(['scopes', defs.entity, 'disableMassRelation'])
                            && !defs.disableMassRelation) {
                            foreignEntities.push({
                                link: link,
                                entity: defs.entity,
                                addRelationCustomDefs: defs.addRelationCustomDefs
                            });
                        }
                    }
                });
            }
            return foreignEntities;
        },

        isManyToManyWithoutForeignLink: function (defs) {
            return defs?.type === 'hasMany'
                && !defs.foreign
                && !!defs.relationName
                && this.getMetadata().get(['scopes', Espo.utils.upperCaseFirst(defs.relationName), 'type']) === 'Relation';
        },

        checkRelationshipType: function (type, foreignType) {
            if (type === 'hasMany') {
                if (foreignType === 'hasMany') {
                    return 'manyToMany';
                } else if (foreignType === 'belongsTo') {
                    return 'oneToMany';
                }
            }
        },

        massActionRemoveAttribute() {
            this.notify('Loading...');
            this.createView('dialog', 'views/modals/select-records', {
                scope: 'Attribute',
                multiple: true,
                createButton: false,
                massRelateEnabled: false,
                allowSelectAllResult: true,
                boolFilterData: {
                    onlyForEntity: this.scope
                },
                boolFilterList: ['onlyForEntity'],
            }, dialog => {
                dialog.render();
                this.notify(false);
                dialog.once('select', models => {
                    this.notify('Loading...');
                    let attributeWhere = Array.isArray(models)
                        ? [{ type: 'in', attribute: 'id', value: models.map(m => m.id) }]
                        : (models.where ?? []);

                    let recordWhere = this.allResultIsChecked
                        ? this.collection.getWhere()
                        : [{ type: 'in', attribute: 'id', value: this.checkedList }];

                    $.ajax({
                        url: this.scope + '/massRemoveAttributeAsync',
                        type: 'POST',
                        data: JSON.stringify({ attributeWhere, recordWhere }),
                        success: (result) => {
                            this.notify('A job is created to remove attributes', 'success');
                            this.checkMassActionJob(result.jobId);
                        },
                        error: () => {
                            this.notify('Error occurred', 'error');
                        }
                    });
                });
            });
        },

        massActionInheritAllFromParent() {
            this.confirm({
                message: this.translate('confirmInheritAllFromParent', 'messages'),
                confirmText: this.translate('Apply')
            }, function () {
                let where = this.allResultIsChecked
                    ? this.collection.getWhere()
                    : [{type: 'in', attribute: 'id', value: this.checkedList}];

                this.notify(this.translate('pleaseWait', 'messages'));

                this.ajaxPostRequest(`${this.entityType}/inheritAllFromParentAsync`, {where}).then(function () {
                    this.notify(this.translate('jobAdded', 'messages'), 'success');
                    this.collection.fetch();
                }.bind(this));
            }, this);
        },

        massActionFillFromChildren() {
            this.confirm({
                message: this.translate('confirmMassFillFromChildren', 'messages'),
                confirmText: this.translate('Apply')
            }, () => {
                let where = this.allResultIsChecked
                    ? this.collection.getWhere()
                    : [{type: 'in', attribute: 'id', value: this.checkedList}];

                this.notify(this.translate('pleaseWait', 'messages'));

                this.ajaxPostRequest(`${this.entityType}/fillFromChildrenAsync`, {where}).then(() => {
                    this.notify(this.translate('jobAdded', 'messages'), 'success');
                });
            });
        },

        checkMassActionJob(jobId) {
            let iteration = 1
            const handler = () => {
                $.ajax({
                    url: 'Job/' + jobId + '/massActionStatus',
                    type: 'GET',
                    success: (result) => {
                        if (result.done) {
                            if (result.errors) {
                                this.notify(result.message + '\n' + result.errors, 'error', 6000)
                            } else {
                                this.notify(result.message, 'success');
                                this.collection.fetch();
                            }

                            return
                        }

                        if (iteration < 3) {
                            iteration++
                            setTimeout(handler, 4000)
                        }
                    }
                });
            }

            setTimeout(handler, 3000)
        },

        massActionUpdateRelation(type) {
            let foreignEntities = this.getForeignEntities();
            if (!foreignEntities.length) {
                return;
            }

            this.notify('Loading...');
            this.getModelFactory().create(null, model => {
                model.set({
                    mainEntity: this.scope,
                    selectedLink: foreignEntities[0].link,
                    foreignEntities: foreignEntities
                });

                let view = this.getMetadata().get(['clientDefs', this.scope, 'massRelationView']) || this.massRelationView;
                this.createView('dialog', view, {
                    model: model,
                    mainCollection: this.collection,
                    multiple: true,
                    createButton: false,
                    scope: (foreignEntities[0].addRelationCustomDefs || {}).entity || foreignEntities[0].entity,
                    type: type,
                    checkedList: this.checkedList,
                    where: this.collection.getWhereForCheckedRecords(),
                    allResultIsChecked: this.allResultIsChecked
                }, view => {
                    view.render(() => {
                        this.notify(false);
                    });
                });
            });
        },

        massActionAddRelation() {
            this.massActionUpdateRelation('addRelation');
        },

        massActionRemoveRelation() {
            this.massActionUpdateRelation('removeRelation');
        },

        getParentModel() {
            let parentView = this.getParentView();
            return parentView?.options?.model
        },

        filterListLayout: function (listLayout) {
            if (this.dragableListRows && !((this.getParentView() || {}).defs || {}).readOnly && listLayout
                && Array.isArray(listLayout) && !listLayout.find(item => item.name === 'draggableIcon')) {
                listLayout = Espo.Utils.cloneDeep(listLayout);
                listLayout.unshift({
                    widthPx: '40',
                    align: 'center',
                    notSortable: true,
                    customLabel: '',
                    name: 'draggableIcon',
                    view: 'views/fields/draggable-list-icon'
                });
            }

            let parentModel = this.getParentModel();

            let entityType = null;
            let entityId = null;

            if (parentModel) {
                entityType = parentModel.urlRoot;
                entityId = parentModel.get('id');
            }

            listLayout = Espo.Utils.cloneDeep(listLayout);

            // remove relation virtual fields
            if (entityType) {
                let toRemove = [];
                listLayout.forEach((item, k) => {
                    let parts = item.name.split('__');
                    if (parts.length === 2) {
                        toRemove.push({ number: k, relEntity: parts[0] });
                    }
                });

                let relEntity = null;
                if (entityType) {
                    let relationName = this.getMetadata().get(['entityDefs', entityType, 'links', this.relationName, 'relationName']);
                    if (relationName) {
                        relEntity = relationName.charAt(0).toUpperCase() + relationName.slice(1);
                    }
                }

                toRemove.forEach(item => {
                    if (!relEntity || item.relEntity !== relEntity) {
                        listLayout.splice(item.number, 1);
                    }
                });
            }

            let filteredListLayout = [];

            listLayout.forEach(item => {
                let skip = this.getMetadata().get(`entityDefs.${this.entityType}.fields.${item.name}.listLayoutSkip`);

                if (skip) {
                    return;
                }

                if (entityType && this.getMetadata().get(`entityDefs.${this.entityType}.links.${item.name}.type`) === 'belongsTo') {
                    if (this.getMetadata().get(`entityDefs.${this.entityType}.links.${item.name}.entity`) !== entityType || skip === false) {
                        filteredListLayout.push(item);
                    }
                } else {
                    filteredListLayout.push(item);
                }
            });

            let forbiddenFieldList = this.getAcl().getScopeForbiddenFieldList(this.entityType, 'read');
            if (!forbiddenFieldList.length) {
                return filteredListLayout;
            }

            let checkedViaAclListLayout = [];
            filteredListLayout.forEach(item => {
                if (item.name && forbiddenFieldList.indexOf(item.name) < 0) {
                    checkedViaAclListLayout.push(item);
                }
            });

            return checkedViaAclListLayout;
        },

        _loadListLayout: function (callback) {
            this.layoutLoadCallbackList.push(callback);

            if (this.layoutIsBeingLoaded) return;

            this.layoutIsBeingLoaded = true;

            var layoutName = this.layoutName;

            this._helper.layoutManager.get(this.collection.name, layoutName, this.options.layoutRelatedScope ?? null, null, function (data) {
                this.layoutData = data
                var filteredListLayout = this.filterListLayout(data.layout);
                this.layoutLoadCallbackList.forEach(function (callbackItem) {
                    callbackItem(filteredListLayout);
                    this.layoutLoadCallbackList = [];
                    this.layoutIsBeingLoaded = false;
                }, this);
            }.bind(this));
        },

        putAttributesToSelect() {
            let attributesIds = [];
            (this.listLayout || []).forEach(item => {
                let conditionFieldItems = this.getConditionGroupFields(item);
                if (conditionFieldItems.length) {
                    for (const conditionFieldItem of conditionFieldItems) {
                        if (conditionFieldItem.attributeId && !attributesIds.includes(conditionFieldItem.attributeId)) {
                            attributesIds.push(conditionFieldItem.attributeId);
                        }
                    }
                }

                if (item.attributeId && !attributesIds.includes(item.attributeId)) {
                    attributesIds.push(item.attributeId);
                }
            })

            if (attributesIds.length > 0) {
                this.collection.data.attributes = attributesIds.join(',');
                this.collection.data.completeAttrDefs = true
            }
        },

        /**
         * A column may ask for the parameters of the list request it needs, giving them in fieldDefs.requestData, or in
         * the requestData of its field. The values that columns give for the same parameter are joined by comma.
         */
        putColumnsRequestDataToSelect() {
            for (const key of this.columnsRequestDataKeys || []) {
                delete this.collection.data[key];
            }

            const requestData = {};
            for (const item of this.listLayout || []) {
                const itemRequestData = item.fieldDefs?.requestData
                    || this.getMetadata().get(['entityDefs', this.scope, 'fields', item.name, 'requestData'])
                    || {};
                for (const key in itemRequestData) {
                    requestData[key] = requestData[key] || [];
                    if (!requestData[key].includes(itemRequestData[key])) {
                        requestData[key].push(itemRequestData[key]);
                    }
                }
            }

            this.columnsRequestDataKeys = Object.keys(requestData);
            for (const key of this.columnsRequestDataKeys) {
                this.collection.data[key] = requestData[key].join(',');
            }
        },

        getSelectAttributeList: function (callback) {
            if (this.scope == null || this.rowHasOwnLayout) {
                callback(null);
                return;
            }

            if (this.listLayout) {
                var attributeList = this.fetchAttributeListFromLayout();
                this.putAttributesToSelect();
                this.putColumnsRequestDataToSelect();
                callback(attributeList);
                return;
            } else {
                this._loadListLayout(function (listLayout) {
                    this.listLayout = listLayout;
                    var attributeList = this.fetchAttributeListFromLayout();
                    this.putAttributesToSelect();
                    this.putColumnsRequestDataToSelect();
                    callback(attributeList);
                }.bind(this));
                return;
            }
        },

        fetchAttributeListFromLayout: function () {
            let list = [];
            this.listLayout.forEach(function (item) {
                if (!item.name) return;
                const fields = [item.name];
                let conditionFieldItems = this.getConditionGroupFields(item);

                if (conditionFieldItems.length) {
                    for (const conditionFieldItem of conditionFieldItems) {
                        if (conditionFieldItem.attributeId) {
                            continue;
                        }
                        if (!fields.includes(conditionFieldItem.name)) {
                            if (this.getMetadata().get(['entityDefs', this.scope, 'fields', conditionFieldItem.name, 'type'])) {
                                fields.push(conditionFieldItem.name);
                            } else if (conditionFieldItem.name.endsWith('Id') && this.getMetadata().get(['entityDefs', this.scope, 'fields', conditionFieldItem.name.replace(/Id$/, ""), 'type'])) {
                                fields.push(conditionFieldItem.name.replace(/Id$/, ""));
                            } else if (conditionFieldItem.name.endsWith('Name') && this.getMetadata().get(['entityDefs', this.scope, 'fields', conditionFieldItem.name.replace(/Name$/, ""), 'type'])) {
                                fields.push(conditionFieldItem.name.replace(/Name$/, ""));
                            } else if (conditionFieldItem.name.endsWith('Ids') && this.getMetadata().get(['entityDefs', this.scope, 'fields', conditionFieldItem.name.replace(/Ids$/, ""), 'type'])) {
                                fields.push(conditionFieldItem.name.replace(/Ids$/, ""));
                            } else if (conditionFieldItem.name.endsWith('Names') && this.getMetadata().get(['entityDefs', this.scope, 'fields', conditionFieldItem.name.replace(/Ids$/, ""), 'type'])) {
                                fields.push(conditionFieldItem.name.replace(/Names$/, ""));
                            }
                        }
                    }
                }

                fields.forEach(field => {
                    const fieldType = this.getMetadata().get(['entityDefs', this.scope, 'fields', field, 'type']);
                    if (!fieldType) return;
                    this.getFieldManager().getAttributeList(fieldType, field).forEach(function (attribute) {
                        if (list.includes(attribute)) {
                            return;
                        }
                        if (fieldType === 'link' || fieldType === 'linkMultiple') {
                            const foreignEntity = this.getMetadata().get(['entityDefs', this.scope, 'links', field, 'entity']);
                            let foreignName = this.getMetadata().get(['entityDefs', this.scope, 'fields', field, 'foreignName']);
                            if (foreignEntity && this.getMetadata().get(['entityDefs', foreignEntity, 'fields', 'name'])) {
                                foreignName = 'name';
                            }

                            if (!foreignName && (attribute.endsWith('Name') || attribute.endsWith('Names'))) {
                                return;
                            }
                        }
                        list.push(attribute);
                    }, this);
                })


            }, this);

            let selectList = [];
            if (this.scope && !this.getMetadata().get(['clientDefs', this.scope, 'disabledSelectList'])) {
                selectList = list;
                selectList = this.modifyAttributeList(selectList);
            }

            return selectList;
        },

        getConditionGroupFields(item) {
            let list = [];
            let conditionChecker = new ConditionsChecker(this);
            ['required', 'visible', 'protected', 'readOnly'].forEach((type) => {
                let defs = item.fieldDefs ?? this.getMetadata().get(['entityDefs', this.scope, 'fields', item.name])
                let conditions = defs?.['conditionalProperties']?.[type]?.['conditionGroup'];
                if (!conditions) {
                    return;
                }

                for (let field of conditionChecker.getConditionGroupFields(conditions)) {
                    if (!list.includes(field)) {
                        list.push(field);
                    }
                }
            });

            return list;

        },

        modifyAttributeList(attributeList) {
            return _.union(attributeList, this.getMetadata().get(['clientDefs', this.scope, 'additionalSelectAttributes']));
        },

        _getHeaderDefs: function () {
            var defs = [];

            for (var i in this.listLayout) {
                var width = false;

                if ('width' in this.listLayout[i] && this.listLayout[i].width !== null) {
                    width = this.listLayout[i].width + '%';
                } else if ('widthPx' in this.listLayout[i]) {
                    width = this.listLayout[i].widthPx;
                    if (!this.header) {
                        // set in pixels for col groups
                        width = width + 'px';
                    }
                }

                var item = {
                    name: this.listLayout[i].name,
                    sortable: !(this.listLayout[i].notSortable || false) && !this.options.disableSorting,
                    width: width,
                    align: ('align' in this.listLayout[i]) ? this.listLayout[i].align : false,
                };

                let fieldType = this.getMetadata().get(['entityDefs', this.scope, 'fields', item.name, 'type']);
                if (this.getMetadata().get(['fields', fieldType, 'notSortable'])) {
                    item.sortable = false;
                }

                if ('customLabel' in this.listLayout[i]) {
                    item.customLabel = this.listLayout[i].customLabel;
                    item.hasCustomLabel = true;
                }

                if (this.isRelationField(item.name)) {
                    const name = item.name.split('__')[1]
                    item.label = this.translate(name, 'fields', this.relationScope) + ' (' + this.translate('Relation', 'labels') + ')'
                } else {
                    item.label = this.translate(item.name, 'fields', this.collection.name)
                }

                if (this.listLayout[i].label) {
                    item.label = this.listLayout[i].label;
                }

                // a column of a field of a subtype shows the subtype by its icon, the label is the one of the field
                const subtype = this.listLayout[i].fieldDefs?.subtype;
                if (subtype) {
                    item.subtypeIcon = this.getTabIcon(subtype) || this.getDefaultTabIcon(subtype);
                    const type = this.getMetadata().get(['entityDefs', subtype, 'fields', 'type', 'default']);
                    item.subtypeLabel = `${this.translate('Subtype')}: ${this.getLanguage().translateOption(type, 'type', this.scope)}`;
                    item.label = this.translate(this.listLayout[i].fieldDefs.subtypeField, 'fields', subtype);
                }


                if (item.sortable) {
                    item.sorted = this.collection.sortBy === this.listLayout[i].name;
                    if (item.sorted) {
                        item.asc = this.collection.asc;
                    }
                }
                defs.push(item);
            }

            if (this.resizable) {
                defs.push({
                    name: 'table-spacer',
                    resizeSpacer: true,
                    width: 0
                });
            }

            if (this.rowActionsView && !this.rowActionsDisabled) {
                defs.push({
                    width: this.rowActionsColumnWidth,
                    layoutEditor: this.hasLayoutEditor
                });
            }

            let model = this.collection.model.prototype;
            defs.forEach(item => {
                // the records of a draggable list are shown in their order
                if (this.dragableListRows || item.name && ['wysiwyg', 'wysiwygMultiLang'].includes(model.getFieldType(item.name))) {
                    item.sortable = false;
                }
            });

            return defs;
        },

        _convertLayout: function (listLayout, model) {
            model = model || this.collection.model.prototype;
            var layout = [];

            if (this.checkboxes) {
                layout.push({
                    name: 'r-checkboxField',
                    columnName: 'r-checkbox',
                    template: 'record/list-checkbox'
                });
            }

            let hasLink = false;

            for (var i in listLayout) {
                var col = listLayout[i];

                if (!col.name) {
                    continue;
                }
                let item;

                // put defs to model if it's attribute
                if (col.fieldDefs) {
                    model.defs['fields'][col.fieldDefs.name] = col.fieldDefs;
                    if (col.fieldDefs.layoutDetailView) {
                        model.defs['fields'][col.fieldDefs.name]['view'] = col.fieldDefs.layoutDetailView;
                    }
                }

                if (this.isRelationField(col.name)) {
                    const name = col.name.split('__')[1]
                    const type = col.type || this.getMetadata().get(['entityDefs', this.relationScope, 'fields', name, 'type']) || 'base';
                    item = {
                        columnName: col.name,
                        name: col.name + 'Field',
                        view: col.view || model.getFieldParam(col.name, 'view') || this.getMetadata().get(['entityDefs', this.relationScope, 'fields', name, 'view']) || this.getFieldManager().getViewName(type),
                        options: {
                            useRelationModel: true,
                            defs: {
                                name: name,
                                params: col.params || {}
                            },
                            mode: 'list'
                        }
                    }
                } else {
                    const type = col.type || model.getFieldType(col.name) || 'base';
                    item = {
                        columnName: col.name,
                        name: col.name + 'Field',
                        view: col.view || model.getFieldParam(col.name, 'view') || this.getFieldManager().getViewName(type),
                        options: {
                            defs: {
                                name: col.name,
                                params: col.params || {}
                            },
                            mode: 'list'
                        }
                    };
                }

                if (col.width) {
                    item.options.defs.width = col.width;
                }
                if (col.widthPx) {
                    item.options.defs.widthPx = col.widthPx;
                }

                const type = col.type || model.getFieldType(col.name)

                if (['bool', 'link', 'linkMultiple', 'script'].includes(type)) {
                    delete col.link;
                }

                if (col.link) {
                    hasLink = true;
                    item.options.mode = 'listLink';
                    item.options.statusIconsCallback = this.getStatusIcons;
                }
                if (col.align) {
                    item.options.defs.align = col.align;
                }
                layout.push(item);
            }

            if (!hasLink && layout[this.checkboxes ? 1 : 0]) {
                layout[this.checkboxes ? 1 : 0].options.statusIconsCallback = this.getStatusIcons;
            }

            if (this.resizable) {
                layout.push({
                    columnName: 'table-spacer',
                    name: 'table-spacer'
                });
            }

            if (this.rowActionsView && !this.rowActionsDisabled) {
                layout.push(this.getRowActionsDefs());
            }

            return layout;
        },

        checkRecord: function (id, $target, isSilent) {
            $target = $target || this.$el.find('.record-checkbox[data-id="' + id + '"]');

            if (!$target.size()) return;

            $target.get(0).checked = true;

            var index = this.checkedList.indexOf(id);
            if (index == -1) {
                this.checkedList.push(id);
            }

            $target.closest('tr').addClass('active');

            this.handleAfterCheck(isSilent);
        },

        uncheckRecord: function (id, $target, isSilent) {
            $target = $target || this.$el.find('.record-checkbox[data-id="' + id + '"]');
            if ($target.get(0)) {
                $target.get(0).checked = false;
            }

            var index = this.checkedList.indexOf(id);
            if (index != -1) {
                this.checkedList.splice(index, 1);
            }

            if ($target.get(0)) {
                $target.closest('tr').removeClass('active');
            }

            this.handleAfterCheck(isSilent);
        },

        handleAfterCheck: function (isSilent) {
            if (this.checkedList.length) {
                this.$el.find('.actions-button').removeAttr('disabled');
                this.$el.find('.selected-count').removeClass('hidden');
            } else {
                this.$el.find('.actions-button').attr('disabled', true);
                this.$el.find('.selected-count').addClass('hidden');
            }

            this.$el.find('.selected-count > .selected-count-span').text(this.checkedList.length);

            if (this.checkedList.length == this.collection.models.length) {
                this.$el.find('.select-all').prop('checked', true);
            } else {
                this.$el.find('.select-all').prop('checked', false);
            }

            if (!isSilent) {
                this.trigger('check');
            }
        },

        getRowActionsDefs: function () {
            return {
                columnName: 'buttons',
                name: 'buttonsField',
                view: this.rowActionsView,
                options: {
                    parentModelName: this.getParentModel()?.name ?? this.options.parentModelName,
                    relationName: this.relationName ?? this.options.relationName ?? this.options.panelView?.panelName,
                    defs: {
                        params: {}
                    }
                }
            };
        }, /**
         * Returns checked models.
         * @return {Array} Array of models
         */
        getSelected: function () {
            var list = [];
            this.$el.find('input.record-checkbox:checked').each(function (i, el) {
                var id = $(el).data('id');
                var model = this.collection.get(id);
                list.push(model);
            }.bind(this));
            return list;
        },

        getInternalLayoutForModel: function (callback, model) {
            var scope = model.name;
            if (this._internalLayout == null) {
                this._internalLayout = {};
            }
            if (!(scope in this._internalLayout)) {
                this._internalLayout[scope] = this._convertLayout(this.listLayout[scope], model);
            }
            callback(this._internalLayout[scope]);
        },

        getInternalLayout: function (callback, model) {
            if (this.scope == null || this.rowHasOwnLayout) {
                if (!model) {
                    callback(null);
                    return;
                } else {
                    this.getInternalLayoutForModel(callback, model);
                    return;
                }
            }
            if (this._internalLayout !== null) {
                callback(this._internalLayout);
                return;
            }
            if (this.listLayout !== null) {
                this._internalLayout = this._convertLayout(this.listLayout);
                callback(this._internalLayout);
                return;
            }
            this._loadListLayout(function (listLayout) {
                this.listLayout = listLayout;
                this._internalLayout = this._convertLayout(listLayout);
                callback(this._internalLayout);
                return;
            }.bind(this));
        },

        getItemEl: function (model, item) {
            return this.options.el + ' tr[data-id="' + model.id + '"] td.cell[data-name="' + item.columnName + '"]';
        },

        prepareInternalLayout: function (internalLayout, model) {
            internalLayout.forEach(function (item) {
                item.el = this.getItemEl(model, item);
            }, this);
        },

        getRelationScope() {
            const entityType = (this.options.layoutRelatedScope ?? '').split('.')[0]
            if (entityType) {
                return Espo.utils.upperCaseFirst(this.getMetadata().get(['entityDefs', entityType, 'links', this.relationName, 'relationName']))
            }
            return null
        },

        isRelationField(name) {
            if (!name) return false
            return name.split('__').length === 2
        },

        buildRow: function (i, model, callback) {
            var key = model.id;

            this.rowList.push(key);

            // the fields of the subtype of the record come in the meta, the columns of these fields read them from the model
            const subtypeFields = model.getMeta('subtypeFields');
            if (subtypeFields) {
                model.set(subtypeFields, {silent: true});
            }

            this.getInternalLayout(function (internalLayout) {
                internalLayout = Espo.Utils.cloneDeep(internalLayout);
                this.prepareInternalLayout(internalLayout, model);

                const entityDisabled = this.getMetadata().get(['scopes', model.name, 'disabled'])
                var acl = {
                    edit: entityDisabled ? false : this.getAcl().checkModel(model, 'edit'),
                    delete: entityDisabled ? false : this.getAcl().checkModel(model, 'delete'),
                    unlink: this.options.canUnlink
                };

                let getRelationModel = (callback) => {
                    if (model.getMeta('relationRecord')) {
                        this.getModelFactory().create(this.relationScope, relModel => {
                            relModel.set(model.getMeta('relationRecord'));
                            model.relationModel = relModel
                            callback(relModel)
                        })
                    } else {
                        callback(null)
                    }
                }

                getRelationModel((relModel) => {
                    this.createView(key, 'views/base', {
                        model: model,
                        relationModel: relModel,
                        acl: acl,
                        el: this.options.el + ' .list-row[data-id="' + key + '"]',
                        optionsToPass: ['acl', 'scope'],
                        scope: this.scope,
                        noCache: true,
                        _layout: {
                            type: this._internalLayoutType,
                            layout: internalLayout
                        },
                        name: this.type + '-' + model.name,
                        setViewBeforeCallback: this.options.skipBuildRows && !this.isRendered()
                    }, callback);
                })


            }.bind(this), model);
        },

        createLayoutConfigurator() {
            $(this.getSelector() + ' .layout-editor-container').each((idx, el) => {
                this.createView('layoutConfigurator' + idx, "views/record/layout-configurator", {
                    scope: this.scope,
                    viewType: this.layoutName,
                    relatedScope: this.options.layoutRelatedScope,
                    layoutData: this.layoutData,
                    el: el,
                    alignRight: true
                }, (view) => {
                    view.on("refresh", () => {
                        if (this.options.disableRefreshLayout) {
                            this.trigger('refresh-layout')
                        } else {
                            this.refreshLayout()
                        }
                    })
                    view.render()
                })
            })
        },

        buildRows: function (callback) {
            this.destroyInlineMultiToolbar();
            this.currentInlineFieldView = null;

            this.rowList = [];


            if (this.collection.length > 0) {
                var i = 0;
                var c = 1;
                var func = function () {
                    i++;
                    if (i == c) {
                        if (typeof callback == 'function') {
                            callback();
                        }
                    }
                }

                this.wait(true);

                var modelList = this.collection.models;
                var count = modelList.length;
                var built = 0;
                modelList.forEach(function (model) {
                    this.buildRow(i, model, function (view) {

                        this.initListenToInlineMode(view);

                        this.listenToOnce(view, 'after:render', () => {
                            if (!view.$el) {
                                return;
                            }

                            let el = view.$el.find('a.link[data-id]');
                            if (el.size() === 0) {
                                el = view.$el.find('td:not([data-name=draggableIcon]):not([data-name=r-checkbox]):first-child > *');
                            }

                            el?.parent().find('.icons-container').remove();
                            const icons = $('<sup class="status-icons icons-container"></sup>');
                            (this.getStatusIcons(view.model) || []).forEach(el => icons.append(el));
                            this.afterRenderStatusIcons(icons, view.model);
                            el?.parent().append(icons);
                        })

                        built++;
                        if (built == count) {
                            func();
                            this.wait(false);
                            this.trigger('after:build-rows');
                        }
                    }.bind(this));
                }, this);
            } else {
                if (typeof callback == 'function') {
                    callback();
                    this.trigger('after:build-rows');
                }
            }
        },

        hasPaginationToolbar: function () {
            if (!this.pagination) {
                return false;
            }

            if (this.options.panelView && !this.collection.length) {
                return false;
            }

            var props = this.getPaginationToolbarProps();

            return props.totalPages > 1
                || props.showMoreVisible
                || props.controls.length > 0
                || props.selectedCount != null
                || props.shownCount != null
                || props.totalCount != null
                || props.hasSelectAllCheckbox
                || (props.massActions || []).length > 0;
        },

        getSortFieldsList: function () {
            var fields = [];
            var fieldDefs = this.getMetadata().get(['entityDefs', this.scope, 'fields']);
            for (var field in fieldDefs) {
                if (field !== 'id'
                    && !fieldDefs[field].disabled
                    && !fieldDefs[field].layoutListDisabled
                    && !fieldDefs[field].notStorable
                    && !fieldDefs[field].unitIdField
                    && !fieldDefs[field].prefixIdField
                    && !this.getMetadata().get(['fields', fieldDefs[field].type, 'notSortable'])
                ) {
                    fields.push(field);
                }
            }

            fields.sort(function (v1, v2) {
                return this.translate(v1, 'fields', this.scope).localeCompare(this.translate(v2, 'fields', this.scope));
            }.bind(this));

            return fields;
        },

        relationSortNotSupportedTypes: ['link', 'file', 'image', 'linkParent', 'measure', 'foreign'],

        getRelationSortFieldsList: function () {
            if (!this.relationScope) {
                return [];
            }

            var fields = [];
            var fieldDefs = this.getMetadata().get(['entityDefs', this.relationScope, 'fields']);
            for (var field in fieldDefs) {
                if (field !== 'id'
                    && !fieldDefs[field].disabled
                    && !fieldDefs[field].relationField
                    && !fieldDefs[field].layoutListDisabled
                    && !fieldDefs[field].notStorable
                    && !fieldDefs[field].unitIdField
                    && !fieldDefs[field].prefixIdField
                    && !this.relationSortNotSupportedTypes.includes(fieldDefs[field].type)
                    && !this.getMetadata().get(['fields', fieldDefs[field].type, 'notSortable'])
                ) {
                    fields.push(field);
                }
            }

            fields.sort(function (v1, v2) {
                return this.translate(v1, 'fields', this.relationScope).localeCompare(this.translate(v2, 'fields', this.relationScope));
            }.bind(this));

            return fields;
        },

        getRelationSortAlias: function () {
            if (!this.relationScope) {
                return null;
            }

            return this.relationScope.replace(/(?!^)[A-Z]/g, '_$&').toLowerCase() + '_mm';
        },

        getSortFieldInfo: function (sortByValue) {
            if (!sortByValue) {
                return null;
            }

            var relationAlias = this.getRelationSortAlias();
            if (relationAlias && sortByValue.indexOf(relationAlias + '.') === 0) {
                return {scope: this.relationScope, field: sortByValue.slice(relationAlias.length + 1)};
            }

            if (this.isRelationField(sortByValue)) {
                return {scope: this.relationScope, field: sortByValue.split('__')[1]};
            }

            if (
                this.relationScope
                && !this.getMetadata().get(['entityDefs', this.scope, 'fields', sortByValue])
                && this.getMetadata().get(['entityDefs', this.relationScope, 'fields', sortByValue])
            ) {
                return {scope: this.relationScope, field: sortByValue};
            }

            return {scope: this.scope, field: sortByValue};
        },

        getSortToolbarControl: function () {
            if (this.options.disableSorting) {
                return null;
            }

            var fields = this.getSortFieldsList();
            var relationFields = this.getRelationSortFieldsList();
            if (!fields.length && !relationFields.length) {
                return null;
            }

            var options = [];
            var defaultFieldInfo = this.collection.defaultSortBy ? this.getSortFieldInfo(this.collection.defaultSortBy) : null;

            if (defaultFieldInfo) {
                var defaultFieldLabel = this.translate(defaultFieldInfo.field, 'fields', defaultFieldInfo.scope);
                var defaultArrowIcon = this.collection.defaultAsc ? 'ph-arrow-up' : 'ph-arrow-down';
                options.push({
                    value: '__default__',
                    group: this.getLanguage().translate('Default'),
                    label: defaultFieldLabel + '<i class="ph ' + defaultArrowIcon + '" style="color: #777; margin-left: 6px; font-size: 14px;"></i>',
                    disabled: this.collection.sortBy === this.collection.defaultSortBy && this.collection.asc === this.collection.defaultAsc,
                    onClick: function () {
                        this.resetSort();
                    }.bind(this)
                });
            }

            var fieldsGroupLabel = this.getLanguage().translate('Fields');
            fields.forEach(function (field) {
                options.push({
                    value: field,
                    label: this.translate(field, 'fields', this.scope),
                    hidden: !!defaultFieldInfo && defaultFieldInfo.scope === this.scope && defaultFieldInfo.field === field,
                    group: fieldsGroupLabel
                });
            }, this);

            var relationAlias = this.getRelationSortAlias();
            var relationFieldsGroupLabel = this.getLanguage().translate('Relation Fields');
            relationFields.forEach(function (field) {
                var value = relationAlias + '.' + field;
                options.push({
                    value: value,
                    label: this.translate(field, 'fields', this.relationScope),
                    hidden: !!defaultFieldInfo && defaultFieldInfo.scope === this.relationScope && defaultFieldInfo.field === field,
                    group: relationFieldsGroupLabel
                });
            }, this);

            if (this.collection.sortBy && !options.some(option => option.value === this.collection.sortBy)) {
                var currentFieldInfo = this.getSortFieldInfo(this.collection.sortBy);
                options.push({
                    value: this.collection.sortBy,
                    label: currentFieldInfo ? this.translate(currentFieldInfo.field, 'fields', currentFieldInfo.scope) : this.collection.sortBy,
                    hidden: true
                });
            }

            return {
                key: 'sort',
                iconClass: this.collection.asc ? 'ph ph-sort-descending' : 'ph ph-sort-ascending',
                iconTitle: this.getLanguage().translateOption(this.collection.asc ? 'asc' : 'desc', 'sortDirection', 'Entity'),
                iconClickable: true,
                onIconClick: function () {
                    this.toggleSort(this.collection.sortBy);
                }.bind(this),
                value: this.collection.sortBy,
                options: options,
                onSelect: function (field) {
                    this.toggleSort(field);
                }.bind(this)
            };
        },

        pageSizeMultipliers: [0.5, 1, 2, 5],

        getPageSizeOptions: function () {
            var base = this.collection.defaultMaxSize || this.collection.maxSize;

            var options = this.pageSizeMultipliers.map(function (multiplier) {
                return Math.max(1, Math.round(base * multiplier));
            });

            return options.filter(function (value, index) {
                return options.indexOf(value) === index;
            });
        },

        getPageSizeToolbarControl: function () {
            var options = this.getPageSizeOptions().map(function (size) {
                return {value: size, label: String(size)};
            });

            return {
                key: 'pageSize',
                iconClass: 'ph ph-rows',
                iconTitle: this.translate('pageSize', 'labels'),
                value: this.collection.maxSize,
                options: options,
                onSelect: function (size) {
                    this.setPageSize(parseInt(size, 10));
                }.bind(this)
            };
        },

        setPageSize: function (size) {
            if (this.collection.maxSize === size) {
                return;
            }

            this.notify('Please wait...');
            this.collection.maxSize = size;
            this.collection.offset = 0;
            this.getStorage().set('listPageSize', this.scope, size);
            this.collection.fetch({
                maxSize: size,
                success: function () {
                    this.notify(false);
                    this.trigger('pagination-toolbar-update');
                }.bind(this)
            });
        },

        getToolbarControls: function () {
            var controls = [];
            var sortControl = this.getSortToolbarControl();
            if (sortControl) {
                controls.push(sortControl);
            }
            if (!this.options.panelView) {
                controls.push(this.getPageSizeToolbarControl());
            }
            return controls;
        },

        getPaginationToolbarProps: function () {
            var maxSize = this.collection.maxSize || 1;
            var currentPage = this.pendingPage != null
                ? this.pendingPage
                : Math.floor((this.collection.offset + Math.max(this.collection.length, 1) - 1) / maxSize) + 1;

            if (this.collection.total !== null) {
                this.lastKnownTotal = this.collection.total;
            }
            var total = this.collection.total !== null ? this.collection.total : this.lastKnownTotal;
            var totalPages = total == null
                ? currentPage
                : Math.max(Math.ceil(total / maxSize), currentPage);
            const showMoreVisible = this.pendingPage == null && !!this.showMore && (
                total == null
                || this.collection.offset + this.collection.length + this.collection.lengthCorrection < total
                || total === -1
            );
            return {
                currentPage: currentPage,
                totalPages: totalPages,
                onPageChange: function (page) {
                    this.notify('Please wait...');
                    this.pendingPage = page;
                    this.collection.offset = (page - 1) * maxSize;
                    this.collection.fetch({
                        maxSize: maxSize,
                        success: function () {
                            this.notify(false);
                            this.pendingPage = null;
                            this.trigger('pagination-toolbar-update');
                        }.bind(this)
                    });
                }.bind(this),
                showMoreVisible: showMoreVisible,
                showMoreLabel: this.getShowMoreLabel(),
                showMoreLoading: false,
                onShowMore: showMoreVisible ? function () {
                    this.showMoreRecords();
                }.bind(this) : null,
                controls: this.getToolbarControls(),
                scope: this.scope,
                selectedCount: this.checkedList?.length > 0
                    ? this.checkedList.length
                    : (this.allResultIsChecked ? this.collection.total : null),
                shownCount: this.displayTotalCount ? (this.collection.length + (this.collection.lengthCorrection || 0)) : null,
                totalCount: this.displayTotalCount ? this.collection.total : null,
                loading: this.isListLoading(),
                massActions: this.getMassActions(),
                selected: this.allResultIsChecked ? true : this.checkedList,
                hasSelectAllCheckbox: !!this.checkboxes && this.isAllowedSelectAllResult(),
                executeMassAction: function (action, data) {
                    this.executeMassAction(action, data);
                }.bind(this),
                handleSelectAll: function (e) {
                    this.handleSelectAll(e);
                }.bind(this)
            };
        },

        renderTableShowMorePlaceholder: function () {
            var container = this.$el.find('.table-show-more-container')[0];
            if (!container) {
                this.tableShowMorePlaceholder = null;
                return;
            }

            var props = this.getPaginationToolbarProps();
            this.tableShowMorePlaceholder = new Svelte.ShowMoreButton({
                target: container,
                props: {
                    visible: props.showMoreVisible,
                    label: props.showMoreLabel,
                    loading: false,
                    onClick: props.onShowMore
                }
            });
        },

        mountPaginationToolbar: function (containerOrGetter, propsOverride) {
            this.paginationToolbarContainerGetter = containerOrGetter;
            this.paginationToolbarPropsOverride = propsOverride || {};
            this.updatePaginationToolbar();
        },

        getPaginationToolbarContainer: function () {
            if (!this.paginationToolbarContainerGetter) {
                return null;
            }

            return typeof this.paginationToolbarContainerGetter === 'function'
                ? this.paginationToolbarContainerGetter()
                : this.paginationToolbarContainerGetter;
        },

        updatePaginationToolbar: function (extraProps) {
            var container = this.getPaginationToolbarContainer();
            if (!container) {
                return;
            }

            if (!this.hasPaginationToolbar()) {
                this.destroyPaginationToolbar();
                $(container).addClass('hidden');
                return;
            }

            if (this.sveltePaginationToolbar && this.paginationToolbarMountedContainer !== container) {
                this.destroyPaginationToolbar();
            }

            $(container).removeClass('hidden');

            var props = Object.assign(this.getPaginationToolbarProps(), this.paginationToolbarPropsOverride, extraProps || {});

            if (!this.sveltePaginationToolbar) {
                // A list view of a page the user has left is kept alive by the controller cache and still
                // resolves its container against the live DOM, so the toolbar of the previous page has to be
                // dropped before a new one is mounted into the same container.
                if (container.sveltePaginationToolbar) {
                    try {
                        container.sveltePaginationToolbar.$destroy();
                    } catch (e) {
                    }
                }

                this.sveltePaginationToolbar = new Svelte.PaginationToolbar({
                    target: container,
                    props: props
                });
                container.sveltePaginationToolbar = this.sveltePaginationToolbar;
                this.paginationToolbarMountedContainer = container;
                return;
            }

            this.sveltePaginationToolbar.$set(props);
        },

        destroyPaginationToolbar: function () {
            var container = this.paginationToolbarMountedContainer;
            if (container) {
                $(container).addClass('hidden');

                if (container.sveltePaginationToolbar === this.sveltePaginationToolbar) {
                    container.sveltePaginationToolbar = null;
                }
            }

            if (this.sveltePaginationToolbar) {
                try {
                    this.sveltePaginationToolbar.$destroy();
                } catch (e) {
                }
                this.sveltePaginationToolbar = null;
            }
            this.paginationToolbarMountedContainer = null;
        },

        afterRenderStatusIcons(icons, model) {
            // do something
        },

        showMoreRecords: function (collection, $list, $showMore, callback) {
            collection = collection || this.collection;

            if (collection.lastXhr && collection.lastXhr.readyState < 4) {
                return;
            }

            $showMore = $showMore || this.$el.find('.show-more');
            $list = $list || this.$el.find(this.listContainerEl);

            $showMore.children('a').addClass('disabled');
            this.trigger('pagination-toolbar-update', { showMoreLoading: true });

            Espo.Ui.notify(this.translate('loading', 'messages'));

            var final = function () {
                $showMore.parent().append($showMore);
                if (
                    (collection.offset + collection.length + collection.lengthCorrection < collection.total || collection.total == -1)
                ) {
                    $showMore.find('span.more-label').text(this.getShowMoreLabel());
                    $showMore.removeClass('hidden');
                }
                $showMore.children('a').removeClass('disabled');

                this.trigger('pagination-toolbar-update');

                if (this.allResultIsChecked) {
                    this.$el.find('input.record-checkbox').attr('disabled', 'disabled').prop('checked', true);
                }

                Espo.Ui.notify(false);

                if (callback) {
                    callback.call(this);
                }
            }.bind(this);

            var initialCount = collection.length;

            var success = function () {
                Espo.Ui.notify(false);
                $showMore.addClass('hidden');

                var rowCount = collection.length - initialCount;
                var rowsReady = 0;
                if (collection.length <= initialCount) {
                    final();
                }
                for (var i = initialCount; i < collection.length; i++) {
                    var model = collection.at(i);
                    this.buildRow(i, model, function (view) {
                        var model = view.model;
                        view.getHtml(function (html) {
                            var $row = $(this.getRowContainerHtml(model.id));
                            $row.append(html);
                            $list.append($row);
                            rowsReady++;
                            if (rowsReady == rowCount) {
                                final();
                            }
                            view._afterRender();
                            if (view.options.el) {
                                view.setElement(view.options.el);
                            }
                        }.bind(this));
                    });
                }
                this.noRebuild = true;
            }.bind(this);

            this.listenToOnce(collection, 'update', function (collection, o) {
                if (o.changes.merged.length) {
                    collection.lengthCorrection += o.changes.merged.length;
                }
            }, this);

            collection.fetch({
                success: success,
                remove: false,
                more: true
            });
        },

        getRowContainerHtml: function (id) {
            return '<tr data-id="' + id + '" class="list-row"></tr>';
        },

        getStatusIcons: function (model) {
        },

        actionSelect: function (data) {
            if (!data.id || !this.collection) {
                this.notify('Wrong input data', 'error');
            }

            this.ajaxPostRequest('SelectionItem/createOnCurrentSelection', {
                entityName: this.collection.name,
                entityId: data.id
            }).then(_ => {
                this.notify(this.translate('Success'), 'success')
            })
        },

        actionQuickView: function (data) {
            data = data || {};
            var id = data.id;
            if (!id) return;

            var model = null;
            if (this.collection) {
                model = this.collection.get(id);
            }
            if (!data.scope && !model) {
                return;
            }

            model.defs['_relationName'] = this.relationName;

            var scope = data.scope || model.name || this.scope;

            var viewName = this.getMetadata().get('clientDefs.' + scope + '.modalViews.detail') || 'views/modals/detail';

            if (this.options.openInTab) {
                window.open(`/#${scope}/view/${this.getUrlId(id, model, scope)}`, "_blank");
                return
            }

            if (!this.quickDetailDisabled) {
                Espo.Ui.notify(this.translate('loading', 'messages'));

                var layoutRelatedScope = this.options.layoutRelatedScope;
                var options = {
                    scope: scope,
                    layoutRelatedScope: layoutRelatedScope,
                    model: model,
                    id: id,
                    htmlStatusIcons: this.getStatusIcons(model) || []
                };
                if (this.options.keepCurrentRootUrl) {
                    options.rootUrl = this.getRouter().getCurrentUrl();
                }

                var openModal = function () {
                    this.createView('modal', viewName, options, function (view) {
                        this.listenToOnce(view, 'after:render', function () {
                            Espo.Ui.notify(false);
                        });
                        view.render();

                        this.listenToOnce(view, 'remove', function () {
                            this.clearView('modal');
                        }, this);

                        this.listenToOnce(view, 'after:edit-cancel', function () {
                            // the record of an entity with subtypes is shown via its subtype record
                            if (view.model.name !== scope) {
                                this.actionQuickView(data);
                                return;
                            }
                            this.actionQuickView({ id: view.model.id, scope: view.model.name });
                        }, this);

                        this.listenToOnce(view, 'after:save', function (model) {
                            this.trigger('after:save', model);
                        }, this);
                    }, this);
                }.bind(this);

                var lm = this._helper.layoutManager;
                if (lm && layoutRelatedScope && this.getMetadata().get(['scopes', scope, 'layouts'])) {
                    var fieldDefs = this.getMetadata().get(['entityDefs', scope, 'fields']) || {};
                    var seen = {}, fields = [], pending = 2;

                    function collectFromRaw(rawLayout) {
                        (rawLayout || []).forEach(function (panel) {
                            (panel.rows || []).forEach(function (row) {
                                row.forEach(function (cell) {
                                    if (!cell || !cell.name || seen[cell.name]) return;
                                    seen[cell.name] = true;
                                    var type = (fieldDefs[cell.name] || {}).type;
                                    if (type === 'linkMultiple') {
                                        fields.push(cell.name);
                                    }
                                });
                            });
                        });
                    }

                    function doneLayouts() {
                        if (--pending === 0) {
                            model.withRelationships = fields.length ? fields.join(',') : null;
                            openModal();
                        }
                    }

                    lm.get(scope, 'detail', layoutRelatedScope, function (data) { collectFromRaw((data || {}).layout || []); doneLayouts(); });
                    lm.get(scope, 'summary', layoutRelatedScope, function (data) { collectFromRaw((data || {}).layout || []); doneLayouts(); });
                } else {
                    openModal();
                }
            } else {
                this.getRouter().navigate('#' + scope + '/view/' + this.getUrlId(id, model, scope), { trigger: true });
            }
        },

        actionOpenInTab: function (data) {
            window.open(data.url, "_blank");
        },

        actionReupload: function (data) {
            if (!data.id || !this.collection) {
                this.notify('Wrong input data', 'error');
            }

            let model = this.collection.get(data.id);

            this.notify('Loading...');
            this.createView('upload', 'views/file/modals/upload', {
                scope: 'File',
                fullFormDisabled: true,
                layoutName: 'upload',
                multiUpload: false,
                attributes: _.extend(model.attributes, { reupload: model.id }),
            }, view => {
                view.render();
                this.notify(false);
                this.listenTo(view.model, 'after:file-upload', entity => {
                    model.trigger('reuploaded');
                });
                this.listenToOnce(view, 'close', () => {
                    this.clearView('upload');
                });
            });
        },

        actionQuickEdit: function (data) {
            data = data || {}
            var id = data.id;
            if (!id) return;

            var model = null;
            if (this.collection) {
                model = this.collection.get(id);
            }
            if (!data.scope && !model) {
                return;
            }

            model.defs['_relationName'] = this.relationName;

            if (this.options.useRelationModelOnEdit) {
                model = model.relationModel
            }

            var scope = data.scope || model.name || this.scope;

            var viewName = this.getMetadata().get('clientDefs.' + scope + '.modalViews.edit') || 'views/modals/edit';

            if (this.options.openInTab) {
                window.open(`/#${scope}/edit/${id}`, "_blank");
                return
            }

            if (!this.quickEditDisabled) {
                Espo.Ui.notify(this.translate('loading', 'messages'));
                var options = {
                    scope: scope,
                    layoutRelatedScope: this.options.layoutRelatedScope,
                    id: id,
                    model: model,
                    fullFormDisabled: this.getMetadata().get('clientDefs.' + scope + '.modalFullFormDisabled') || false,
                    htmlStatusIcons: this.getStatusIcons(model) || [],
                    returnUrl: this.getRouter().getCurrentUrl(),
                    returnDispatchParams: {
                        controller: scope,
                        action: null,
                        options: {
                            isReturn: true
                        }
                    }
                };
                if (this.options.keepCurrentRootUrl) {
                    options.rootUrl = this.getRouter().getCurrentUrl();
                }
                this.createView('modal', viewName, options, function (view) {
                    view.once('after:render', function () {
                        Espo.Ui.notify(false);
                    });

                    view.render();

                    this.listenToOnce(view, 'remove', function () {
                        this.clearView('modal');
                    }, this);

                    this.listenToOnce(view, 'after:save', function (m) {
                        var model = this.collection.get(m.id);
                        if (model) {
                            model.set(m.getClonedAttributes());
                        }

                        this.trigger('after:save', m);
                    }, this);
                }, this);
            } else {
                var options = {
                    id: id,
                    model: this.collection.get(id),
                    returnUrl: this.getRouter().getCurrentUrl(),
                    returnDispatchParams: {
                        controller: scope,
                        action: null,
                        options: {
                            isReturn: true
                        }
                    }
                };
                if (this.options.keepCurrentRootUrl) {
                    options.rootUrl = this.getRouter().getCurrentUrl();
                }
                this.getRouter().navigate('#' + scope + '/edit/' + id, { trigger: false });
                this.getRouter().dispatch(scope, 'edit', options);
            }
        },

        actionDynamicAction: function (data) {
            const defs = (this.getMetadata().get(['clientDefs', this.entityType, 'dynamicRecordActions']) || []).find(defs => defs.id === data.action_id)
            if (defs && defs.type) {
                const method = 'actionDynamicAction' + Espo.Utils.upperCaseFirst(defs.type);
                if (typeof this[method] == 'function') {
                    this[method].call(this, data);
                    return
                }
            }

            const rowModel = this.collection.get(data.entity_id)
            const dynamicActionData = (rowModel?.dynamicActions || []).find(a => a.data?.action_id === data.action_id)
            this.executeActionRequest({
                actionId: data.action_id,
                entityId: data.entity_id,
                actionType: defs?.type || dynamicActionData?.type,
                inBackground: dynamicActionData?.inBackground ?? false
            })
        },

        /**
         * The execution routes of an action belong to the subtype of its type.
         */
        getActionSubtype: function (type) {
            const scopes = this.getMetadata().get('scopes') || {};

            return Object.keys(scopes).find(scope => scopes[scope].supertypeId === 'Action'
                && this.getMetadata().get(['entityDefs', scope, 'fields', 'type', 'default']) === type);
        },

        /**
         * The name of the execution route of an action: a custom action is executed by the route of its handler.
         */
        getActionRouteName: function (actionId, type) {
            if (type !== 'custom') {
                return type;
            }

            for (const key of ['dynamicRecordActions', 'dynamicEntityActions', 'dynamicFieldActions', 'dynamicOnRecordLoadActions']) {
                const defs = (this.getMetadata().get(['clientDefs', this.entityType, key]) || []).find(defs => defs.id === actionId);
                if (defs) {
                    return `custom${defs.handler || ''}`;
                }
            }

            return type;
        },

        executeActionRequest: function (payload, callback) {
            this.notify(this.translate('pleaseWait', 'messages'));
            const { actionId, actionType, inBackground, ...body } = payload;
            const routeName = this.getActionRouteName(actionId, actionType);
            const urlSuffix = inBackground ? `${routeName}Async` : routeName;
            return this.ajaxPostRequest(`${this.getActionSubtype(actionType)}/${actionId}/${urlSuffix}?silent=true`, body).success(response => {
                if (response.link) {
                    window.open(response.link, '_blank');
                    this.collection.fetch();
                }
                if (response.jobId) {
                    this.notify(this.translate('jobAdded', 'messages'), 'success');

                    if (callback) {
                        callback();
                    }
                } else {
                    if (response.success) {
                        this.notify(response.message, 'success');
                        if (response.redirect) {
                            this.getRouter().navigate('#' + response.scope + '/view/' + response.entityId, { trigger: false });
                            this.getRouter().dispatch(response.scope, 'view', {
                                id: response.entityId,
                            })
                            return;
                        }
                        if (callback) {
                            callback();
                        }
                    } else {
                        this.notify(response.message, 'error');
                    }
                }
                this.collection.fetch();
            })
                .error(error => {
                    let message = error.responseText
                    if (!message && error.status === 403) {
                        message = this.translate('Action Forbidden', 'labels')
                    }
                    this.notify(message, 'error')
                })
        },

        getRowSelector: function (id) {
            return 'tr[data-id="' + id + '"]';
        },

        actionBookmark: function (data) {
            data = data || {}
            let id = data.entity_id;
            let bookmarkId = data.bookmark_id;
            if (!id) return;
            let model = null;
            if (this.collection) {
                model = this.collection.get(id);
            }
            if (!model) {
                return;
            }
            model.set('bookmarkId', bookmarkId);
            const hasOnlyBookmarkedFilter = (this.collection.where ?? []).some(where =>
                where.type === 'bool' && (where.value ?? []).includes('onlyBookmarked')
            );
            if (bookmarkId) {
                this.notify(this.translate('Unbookmarking') + '...');
                $.ajax({
                    url: `Bookmark/${bookmarkId}`,
                    type: 'DELETE',
                    headers: {
                        'permanently': true
                    }
                }).done(function (result) {
                    this.notify(this.translate('Done'), 'success')
                    this.trigger('unbookmarked-' + model.urlRoot, model.get('bookmarkId'))
                    model.set('bookmarkId', null)

                    if (hasOnlyBookmarkedFilter) {
                        this.collection.fetch()
                    }
                }.bind(this));
            } else {
                this.notify(this.translate('Bookmarking') + '...');
                $.ajax({
                    url: 'Bookmark',
                    type: 'POST',
                    data: JSON.stringify({
                        entityType: this.entityType,
                        entityId: model.id
                    })
                }).done(function (result) {

                    model.set('bookmarkId', result.id)
                    this.notify(this.translate('Done'), 'success')
                    this.trigger('bookmarked-' + model.urlRoot, model.get('bookmarkId'))

                    if (hasOnlyBookmarkedFilter) {
                        this.collection.fetch()
                    }

                }.bind(this));
            }
        },

        actionQuickRemove: function (data) {
            data = data || {}
            var id = data.id;
            if (!id) return;

            var model = this.collection.get(id);
            if (!this.getAcl().checkModel(model, 'delete')) {
                this.notify('Access denied', 'error');
                return false;
            }

            let message = 'Global.messages.removeRecordConfirmation';
            if (this.isHierarchical()) {
                message = 'Global.messages.removeRecordConfirmationHierarchically';
            }

            let scopeMessage = this.getMetadata().get(`clientDefs.${this.scope}.deleteConfirmation`);
            if (scopeMessage) {
                message = scopeMessage;
            }

            let parts = message.split('.');

            let action = () => {
                this.collection.trigger('model-removing', id);
                this.collection.remove(model);
                this.notify('removing');
                model.destroy({
                    wait: true,
                    success: function () {
                        this.notify('Removed', 'success');
                        this.removeRecordFromList(id);
                    }.bind(this),
                    error: function () {
                        this.notify('Error occured', 'error');
                        this.collection.push(model);
                    }.bind(this)
                });
            }

            if (this.getMetadata().get(['scopes', this.scope, 'deleteWithoutConfirmation'])) {
                action();
                return;
            }

            this.confirm({
                message: (this.translate(parts.pop(), parts.pop(), parts.pop())).replace('{{name}}', this.getModelTitle(model)),
                confirmText: this.translate('Remove')
            }, function () {
                action();
            }, this);
        },

        actionUniversalAction(data) {
            data = data || {};
            let id = data.id;
            let name = data.name;

            if (!id || !name) return;

            let model = null;

            if (this.collection) {
                model = this.collection.get(id);
            }

            if (!model) {
                return;
            }

            const scope = model.name || this.scope;
            let actionDefs = this.getMetadata().get(['clientDefs', scope, 'listActions', name]) || {};

            if (!actionDefs || !actionDefs.url) {
                return;
            }

            let url = actionDefs.url;
            if (url && model) {
                $.each(model.attributes || {}, (key, value) => {
                    url = url.replaceAll(`{{${key}}}`, value);
                });
            }

            let runAction = (extraData) => {
                this.notify(this.translate('Loading...'));
                const data = Object.assign({ action: name, scope: scope, id: id }, extraData || {});
                this.ajaxRequest(url, actionDefs.method || 'POST', JSON.stringify(data))
                    .then(response => {
                        if (actionDefs.resultField && response && response[actionDefs.resultField]) {
                            this.showActionResult(name, scope, String(response[actionDefs.resultField]));
                        } else {
                            this.notify(this.translate('Done'), 'success');
                        }
                        if (actionDefs.refresh) {
                            this.collection.fetch();
                        }
                    });
            }

            let proceed = (extraData) => {
                if (actionDefs.modalSelectEntity) {
                    let entityType = actionDefs.modalSelectEntity;
                    let whereAdditional = [];
                    if (actionDefs.modalSelectWhere) {
                        let whereStr = JSON.stringify(actionDefs.modalSelectWhere);
                        $.each(this.model?.attributes || {}, (key, value) => {
                            whereStr = whereStr.replaceAll(`{{${key}}}`, value);
                        });
                        whereAdditional = JSON.parse(whereStr);
                    }
                    const viewName = this.getMetadata().get(['clientDefs', entityType, 'modalViews', 'select']) || 'views/modals/select-records';
                    this.notify('Loading...');
                    this.createView('select', viewName, {
                        scope: entityType,
                        createButton: false,
                        multiple: !!actionDefs.modalSelectMultiple,
                        whereAdditional: whereAdditional,
                    }, (dialog) => {
                        dialog.render(() => this.notify(false));
                        dialog.once('select', selected => {
                            const list = Array.isArray(selected) ? selected : [selected];
                            const payload = actionDefs.modalSelectResultParam
                                ? { [actionDefs.modalSelectResultParam]: actionDefs.modalSelectMultiple ? list.map(m => m.id) : list[0].id }
                                : { selectedRecords: list.map(m => ({ entityName: m.name, entityId: m.id })) };
                            runAction(Object.assign(payload, extraData || {}));
                        });
                    });
                } else {
                    runAction(extraData);
                }
            }

            if (actionDefs.confirm) {
                this.confirm({
                    message: this.translate(name, 'actionConfirms', scope),
                    confirmText: this.translate('Apply')
                }, function () {
                    proceed();
                }, this);
            } else {
                proceed();
            }
        },

        actionQuickRestore: function (data) {
            data = data || {}
            var id = data.id;
            if (!id) return;

            var model = this.collection.get(id);
            if (!this.getAcl().checkModel(model, 'delete')) {
                this.notify('Access denied', 'error');
                return false;
            }

            let message = 'Global.messages.restoreRecordConfirmation';

            let scopeMessage = this.getMetadata().get(`clientDefs.${this.scope}.restoreConfirmation`);
            if (scopeMessage) {
                message = scopeMessage;
            }

            let parts = message.split('.');

            this.confirm({
                message: (this.translate(parts.pop(), parts.pop(), parts.pop())).replace('{{name}}', this.getModelTitle(model)),
                confirmText: this.translate('Restore')
            }, function () {
                this.collection.trigger('model-removing', id);
                this.collection.remove(model);
                this.notify('restoring');
                $.ajax({
                    url: 'entityRestore',
                    type: 'POST',
                    data: JSON.stringify({ entityName: this.entityType, ids: [id] })
                }).done(function (result) {
                        result.sync = true;
                        this.processMassActionResult(result);
                        this.collection.fetch();
                    }.bind(this)
                )
            }, this);
        },

        actionDeletePermanently(data) {
            let id = (data || { id: null }).id;
            if (!id) {
                return;
            }

            let model = this.collection.get(id);
            if (!this.getAcl().checkModel(model, 'delete')) {
                this.notify('Access denied', 'error');
                return;
            }

            this.confirm({
                message: this.translate('deletePermanentlyRecordConfirmation', 'messages'),
                confirmText: this.translate('Delete')
            }, () => {
                this.collection.trigger('model-removing', id);
                this.collection.remove(model);
                this.notify('removing');
                $.ajax({
                    url: `${this.entityType}/${id}`,
                    type: 'DELETE',
                    headers: {
                        permanently: 'true'
                    }
                }).done(result => {
                    this.notify('Removed', 'success');
                    this.removeRecordFromList(id);
                }).fail(() => {
                    this.notify('Error occured', 'error');
                    this.collection.push(model);
                });
            });
        },

        removeRecordFromList: function (id) {
            this.collection.remove(id);
            this.$el.find('.total-count-span').text(this.collection.total.toString());

            var index = this.checkedList.indexOf(id);
            if (index != -1) {
                this.checkedList.splice(index, 1);
            }

            this.removeRowHtml(id);
            var key = id;
            this.clearView(key);
            var index = this.rowList.indexOf(key);
            if (~index) {
                this.rowList.splice(index, 1);
            }
        },

        removeRowHtml: function (id) {
            this.$el.find(this.getRowSelector(id)).remove();
            if (this.collection.length == 0 && (this.collection.total == 0 || this.collection.total === -2)) {
                this.reRender();
            }
        },

        actionQuickCompare: function (data) {
            data = data || {}
            var id = data.id;
            if (!id) return;
            var model = null;
            if (this.collection) {
                model = this.collection.get(id);
            }
            if (!data.scope && !model) {
                return;
            }
            if (!this.getAcl().check(data.scope, 'read')) {
                this.notify('Access denied', 'error');
                return false;
            }
            this.notify('Loading...');

            this.getModelFactory().create(data.scope, function (model) {
                model.id = data.id;
                this.listenToOnce(model, 'sync', function () {
                    let view = this.getMetadata().get(['clientDefs', data.scope, 'modalViews', 'compare']) || 'views/modals/compare'
                    this.createView('recordCompareInstance', view, {
                        model: model,
                        scope: data.scope,
                        instanceComparison: true,
                        mode: "details",
                    }, function (dialog) {
                        dialog.render();
                        this.notify(false)
                    });
                }, this);
                model.fetch({ main: true });
            }, this);
        },

        actionShowPdfDialog: function (data) {
            data = data || {};

            let id = data.id;
            if (!id) {
                return;
            }

            let model = this.collection.get(id);

            const scope = model.name || this.scope;

            let defs = this.getMetadata().get(['clientDefs', scope, 'additionalPdfGeneratorRowActionItem']) || {
                actionViewPath: 'pdf-generator:views/record/actions/show-pdf-generator',
                action: 'showPdfGenerator'
            }

            this.createView('action', defs.actionViewPath, {
                model: model,
                scope: model.name
            }, view => view[defs.action]());
        },

        setConfirmLeaveOut: function (value) {
            this.getRouter().confirmLeaveOut = value;
        },

        setIsChanged: function () {
            this.isChanged = true;
            this.setConfirmLeaveOut(true);
        },

        setIsNotChanged: function () {
            this.isChanged = false;
            this.setConfirmLeaveOut(false);
        },

        save() {
            if (!this.listInlineEditModeEnabled) {
                this.trigger('cancel:save');
                return;
            }

            const rowViews = this._getRowViewsWithEditFields();
            if (!rowViews.length) {
                this.trigger('cancel:save');
                return;
            }

            const changedRows = this._collectChangedRows(rowViews, false),
                changedRelationRows = this._collectChangedRows(rowViews, true),
                allRows = [...changedRows, ...changedRelationRows]

            if (!changedRows.length && !changedRelationRows.length) {
                Espo.Ui.warning(this.translate('notModified', 'messages'));
                this.trigger('cancel:save');
                return;
            }

            if (this._validateRows(changedRows) || this._validateRows(changedRelationRows)) {
                this.trigger('cancel:save');
                return;
            }

            rowViews.filter(row => !allRows.map(r => r.rowView.cid).includes(row.cid)).forEach(row => this._closeRowInlineEdit(row));

            this.notify('Saving...');
            this.setInlineToolbarSaving(true);

            const upsertPayload = allRows.map(({ model, initialAttrs, changedAttrs }) => {
                const _prev = {};
                Object.keys(changedAttrs).forEach(field => {
                    _prev[field] = initialAttrs[field];
                });
                return {
                    entity: model.name,
                    payload: Object.assign({ id: model.id, _prev, _silentMode: true }, changedAttrs),
                };
            });

            this.ajaxPostRequest('upsert', upsertPayload)
                .success(results => {
                    let anySuccess = false,
                        closedRows = [];

                    (results || []).forEach((result, i) => {
                        const { rowView, model, mainModel, changedAttrs } = allRows[i];
                        if (result.status === 'Failed') {
                            this._markRowFieldsInvalid(rowView, result.message);
                        } else {
                            model.set(changedAttrs);
                            if (!_.isEmpty(changedAttrs._lockedFields)) {
                                const lockedMeta = Espo.Utils.cloneDeep(model.get('_meta') || {});
                                lockedMeta.locked = lockedMeta.locked || {};
                                lockedMeta.locked.fields = {...(lockedMeta.locked.fields || {}), ...changedAttrs._lockedFields};
                                model.set('_meta', lockedMeta);
                            }
                            model.unset('_lockedFields', {silent: true});
                            if (model !== mainModel) {
                                const meta = mainModel.get('_meta') || {};
                                mainModel.set('_meta', {...meta, relationRecord: Object.assign({}, meta.relationRecord || {}, changedAttrs)});
                            }
                            if (!closedRows.includes(mainModel.id)) {
                                if (this._inlineEditRowAttrs) {
                                    delete this._inlineEditRowAttrs[mainModel.id];
                                }
                                mainModel.trigger('after:inlineEditSave');
                                this._closeRowInlineEdit(rowView);
                                closedRows.push(mainModel.id);
                            }
                            anySuccess = true;
                        }
                    });

                    const stillOpenField = this._getFirstOpenEditField();
                    if (stillOpenField) {
                        stillOpenField.initSaveAfterOutsideClick();
                    }

                    this.notify(anySuccess ? 'Saved' : false, anySuccess ? 'success' : undefined);
                    this.setInlineToolbarSaving(false);
                })
                .error(xhr => {
                    xhr.errorIsHandled = true;
                    const statusReason = xhr.responseJSON?.reason || xhr.responseText || '';
                    Espo.Ui.notify(
                        `${this.translate('Error')} ${xhr.status}: ${statusReason}`,
                        'error', 1000 * 60 * 60 * 2, true
                    );
                    this.setInlineToolbarSaving(false);
                });
        },

        _collectChangedRows(rowViews, useRelationModel) {
            let changedRows = [];

            rowViews.forEach(rowView => {
                const mainModel = rowView.model,
                    model = useRelationModel && mainModel.relationModel ? mainModel.relationModel : mainModel,
                    attrs = (this._inlineEditRowAttrs || {})[mainModel.id] || {},
                    initialAttrs = useRelationModel ? (attrs['_meta']?.relationRecord || {}) : attrs;

                if (!model) return;

                const fetchedData = {};
                const lockableViews = [];
                for (const key in rowView.nestedViews) {
                    const fv = rowView.nestedViews[key];
                    if (fv.mode === 'edit' && !fv.disabled && !fv.readOnly && fv.isFullyRendered()) {
                        if (!!fv.options?.useRelationModel === useRelationModel) {
                            const fetched = fv.fetch();
                            Object.assign(fetchedData, fetched);
                            if (!useRelationModel && typeof fv.hasLockedControls === 'function' && fv.hasLockedControls() && !fv.isLocked()) {
                                lockableViews.push({ field: fv.getLockedFieldName(), attributes: fv.getValueAttributeList() });
                            }
                        }
                    }
                }

                const changedAttrs = {};
                let hasChanges = false;
                Object.keys(fetchedData).forEach(key => {
                    if (!_.isEqual(initialAttrs[key], fetchedData[key])) {
                        changedAttrs[key] = fetchedData[key];
                        hasChanges = true;
                    }
                });

                const lockedFields = {...(useRelationModel ? {} : (model.get('_lockedFields') || {}))};
                lockableViews.forEach(({ field, attributes }) => {
                    if (!(field in lockedFields) && attributes.some(attribute => attribute in changedAttrs)) {
                        lockedFields[field] = true;
                    }
                });

                if (!_.isEmpty(lockedFields)) {
                    changedAttrs._lockedFields = lockedFields;
                    hasChanges = true;
                }

                if (hasChanges) {
                    changedRows.push({ rowView, model, mainModel, initialAttrs, changedAttrs });
                }
            });

            return changedRows;
        },

        _validateRows(changedRows) {
            let notValid = false;
            changedRows.forEach(({ rowView }) => {
                for (const key in rowView.nestedViews) {
                    const fv = rowView.nestedViews[key];
                    if (fv.disabled || fv.readOnly || typeof fv.validate !== 'function') continue;
                    if (fv.$el && fv.$el.hasClass('hidden')) continue;
                    const fieldInvalid = fv.validate();
                    if (fieldInvalid) {
                        notValid = true;
                        if (fv.mode !== 'edit' && typeof fv.inlineEdit === 'function') {
                            fv.inlineEdit();
                        }
                    }
                }
            });
            return notValid;
        },

        _getRowViewsWithEditFields() {
            const result = [];
            (this.rowList || []).forEach(key => {
                const rowView = this.getView(key);
                if (!rowView) return;
                const hasEdit = Object.values(rowView.nestedViews || {}).some(fv => fv.mode === 'edit');
                if (hasEdit) result.push(rowView);
            });
            return result;
        },

        _closeRowInlineEdit(rowView) {
            for (const key in rowView.nestedViews) {
                const fv = rowView.nestedViews[key];
                if (fv.mode === 'edit' && typeof fv.inlineEditClose === 'function') {
                    fv.inlineEditClose(true);
                }
            }
        },

        _markRowFieldsInvalid(rowView, message) {
            let first = true;
            for (const key in rowView.nestedViews) {
                const fv = rowView.nestedViews[key];
                if (fv.mode !== 'edit') continue;
                fv.trigger('invalid');
                if (first && message && typeof fv.showValidationMessage === 'function') {
                    fv.showValidationMessage(message);
                    first = false;
                }
            }
        },

        _getFirstOpenEditField() {
            for (const rowKey of (this.rowList || [])) {
                const rv = this.getView(rowKey);
                if (!rv) continue;
                for (const key in rv.nestedViews) {
                    const fv = rv.nestedViews[key];
                    if (fv.mode === 'edit' && typeof fv.initSaveAfterOutsideClick === 'function') {
                        return fv;
                    }
                }
            }
            return null;
        },

        initListenToInlineMode(view) {
            let readOnlyFieldList = this.getAcl().getScopeForbiddenFieldList(this.entityType, 'edit');
            let relationScopeEditable = !!this.relationScope && this.getAcl().check(this.relationScope, 'edit');
            let relationReadOnlyFieldList = this.relationScope ? this.getAcl().getScopeForbiddenFieldList(this.relationScope, 'edit') : [];

            this.listenTo(view.model, 'change', () => {
                if (this.inlineEditModeIsOn) {
                    this.setIsChanged();
                }
            });

            this.listenTo(view, 'after:render', () => {
                let fieldInEditMode = null;
                for (let field in view.nestedViews) {
                    let fieldView = view.nestedViews[field];

                    if (typeof fieldView.setReadOnly !== 'function') {
                        continue;
                    }

                    if (!fieldView.readOnly && (!this.getAcl().checkModel(view.model, 'edit', true) || readOnlyFieldList.includes(fieldView.name))) {
                        fieldView.setReadOnly(true);
                    }

                    if (!fieldView.readOnly && fieldView.options?.useRelationModel) {
                        if (!relationScopeEditable || !this.getAcl().checkModel(fieldView.model, 'edit', true) || relationReadOnlyFieldList.includes(fieldView.name)) {
                            fieldView.setReadOnly(true);
                        }
                    }

                    this.listenTo(fieldView, 'edit', function (view) {
                        fieldInEditMode = view;
                    }, this);

                    this.listenTo(fieldView, 'inline-edit-on', function () {
                        this.inlineEditModeIsOn = true;
                        if (this.listInlineEditModeEnabled && this._inlineEditRowAttrs && !this._inlineEditRowAttrs[view.model.id]) {
                            this._inlineEditRowAttrs[view.model.id] = view.model.getClonedAttributes();
                        }
                        this.setCurrentInlineField(fieldView);
                    }, this);
                    this.listenTo(fieldView, 'inline-edit-off', function () {
                        const stillHasEdit = (this.rowList || []).some(rowKey => {
                            const rv = this.getView(rowKey);
                            if (!rv) return false;
                            return Object.values(rv.nestedViews || {}).some(fv => fv !== fieldView && fv.mode === 'edit');
                        });
                        if (!stillHasEdit) {
                            this.inlineEditModeIsOn = false;
                            this.setIsNotChanged();
                        }
                        if (this.currentInlineFieldView === fieldView) {
                            this.currentInlineFieldView = null;
                        }
                        this.refreshInlineMultiToolbar(fieldView);
                    }, this);

                    fieldView.$el.off('focusin.inlineEditMultiToolbar').on('focusin.inlineEditMultiToolbar', () => {
                        if (fieldView.mode !== 'edit') {
                            return;
                        }
                        this.setCurrentInlineField(fieldView);
                    });
                }
            })
        },

        getOpenInlineFieldViews: function (excludeFieldView) {
            const fields = [];
            (this.rowList || []).forEach(rowKey => {
                const rowView = this.getView(rowKey);
                if (!rowView || !rowView.nestedViews) {
                    return;
                }
                Object.values(rowView.nestedViews).forEach(fv => {
                    if (fv && fv !== excludeFieldView && fv.mode === 'edit') {
                        fields.push(fv);
                    }
                });
            });

            fields.sort((a, b) => (a.$el.offset() ? a.$el.offset().top : 0) - (b.$el.offset() ? b.$el.offset().top : 0));

            return fields;
        },

        setCurrentInlineField: function (fieldView) {
            if (this.currentInlineFieldView === fieldView) {
                return;
            }
            this.currentInlineFieldView = fieldView;
            this.refreshInlineMultiToolbar();
        },

        refreshInlineMultiToolbar: function (excludeFieldView) {
            const fields = this.getOpenInlineFieldViews(excludeFieldView);
            const count = fields.length;

            if (this.svelteInlineEditToolbar) {
                this.svelteInlineEditToolbar.$destroy();
                this.svelteInlineEditToolbar = null;
            }

            if (count < 1) {
                this.currentInlineFieldView = null;
                this.markFocusedInlineCell(null);
                this.stopInlineToolbarLivenessCheck();
                return;
            }

            if (!this.inlineToolbarContainer || !document.body.contains(this.inlineToolbarContainer)) {
                this.inlineToolbarContainer = document.createElement('div');
                document.body.appendChild(this.inlineToolbarContainer);
            }

            let currentIndex = fields.indexOf(this.currentInlineFieldView);
            if (currentIndex === -1) {
                currentIndex = 0;
                this.currentInlineFieldView = fields[0];
            }

            this.markFocusedInlineCell(this.currentInlineFieldView);

            this.svelteInlineEditToolbar = new Svelte.InlineEditMultiToolbar({
                target: this.inlineToolbarContainer,
                props: {
                    current: currentIndex + 1,
                    total: count,
                    saving: !!this.inlineToolbarSaving,
                    onPrev: this.navigateInlineField.bind(this, -1),
                    onNext: this.navigateInlineField.bind(this, 1),
                    onSaveAll: this.saveAllInlineFields.bind(this),
                    onCancelAll: this.cancelAllInlineFields.bind(this)
                }
            });

            this.startInlineToolbarLivenessCheck();
        },

        startInlineToolbarLivenessCheck: function () {
            if (this.inlineToolbarLivenessInterval) {
                return;
            }
            this.inlineToolbarLivenessInterval = setInterval(() => {
                if (!this.el || !document.body.contains(this.el)) {
                    this.destroyInlineMultiToolbar();
                }
            }, 1000);
        },

        stopInlineToolbarLivenessCheck: function () {
            if (this.inlineToolbarLivenessInterval) {
                clearInterval(this.inlineToolbarLivenessInterval);
                this.inlineToolbarLivenessInterval = null;
            }
        },

        navigateInlineField: function (delta) {
            const fields = this.getOpenInlineFieldViews();
            const count = fields.length;
            if (!count) {
                return;
            }

            let currentIndex = fields.indexOf(this.currentInlineFieldView);
            if (currentIndex === -1) {
                currentIndex = 0;
            }
            const nextIndex = ((currentIndex + delta) % count + count) % count;

            this.currentInlineFieldView = fields[nextIndex];

            const view = this.currentInlineFieldView;
            if (typeof view.inlineEditFocusing === 'function') {
                view.inlineEditFocusing(true);
            }
            if (view.$el[0]) {
                view.$el[0].scrollIntoView({behavior: 'smooth', block: 'center'});
            }

            this.refreshInlineMultiToolbar();
        },

        saveAllInlineFields: function () {
            this.save();
        },

        setInlineToolbarSaving: function (value) {
            this.inlineToolbarSaving = value;
            this.refreshInlineMultiToolbar();
        },

        cancelAllInlineFields: function () {
            this.getOpenInlineFieldViews().forEach(function (view) {
                view.inlineEditClose();
            });
        },

        destroyInlineMultiToolbar: function () {
            this.stopInlineToolbarLivenessCheck();
            this.markFocusedInlineCell(null);
            this.inlineToolbarSaving = false;
            if (this.svelteInlineEditToolbar) {
                this.svelteInlineEditToolbar.$destroy();
                this.svelteInlineEditToolbar = null;
            }
            if (this.inlineToolbarContainer) {
                this.inlineToolbarContainer.remove();
                this.inlineToolbarContainer = null;
            }
        },

        markFocusedInlineCell: function (fieldView) {
            if (this._focusedInlineCellEl) {
                $(this._focusedInlineCellEl).removeAttr('data-inline-focused');
                this._focusedInlineCellEl = null;
            }

            if (fieldView && typeof fieldView.getCellElement === 'function') {
                const $cell = fieldView.getCellElement();
                if ($cell && $cell[0]) {
                    $cell.attr('data-inline-focused', 'true');
                    this._focusedInlineCellEl = $cell[0];
                }
            }
        },

        remove: function (dontEmpty) {
            this.destroyInlineMultiToolbar();
            return Dep.prototype.remove.call(this, dontEmpty);
        }
    });
});
