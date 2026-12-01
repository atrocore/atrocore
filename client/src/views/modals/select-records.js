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

Espo.define('views/modals/select-records', ['views/modal', 'search-manager', 'model', 'lib!JsTree', 'lib!QueryBuilder', 'lib!Interact'], function (Dep, SearchManager, Model) {

    return Dep.extend({

        cssName: 'select-modal',

        multiple: false,

        header: false,

        template: 'modals/select-records',

        createButton: true,

        searchPanel: true,

        scope: null,

        noCreateScopeList: ['User', 'Team', 'Role'],

        className: 'dialog dialog-record dialog-select-record full-page-modal',

        boolFilterData: {},

        disableSavePreset: false,

        layoutName: "list",

        listLayout: null,


        selectedItems: [],

        selectedItemsNames: {},

        lastTextFilter: null,

        offsets: {},

        currentNode: null,

        maxSize: null,

        fullHeight: true,

        hasRightSideView: true,

        listInlineEditModeEnabled: true,

        data: function () {
            return {
                hasTree: this.isHierarchical(),
                hasTotalCount: this.getConfig().get('displayListViewRecordCount') && this.multiple,
                totalCount: this.collection.total,
                hasExtraFields: !!(this.extraFields && Object.keys(this.extraFields).length),
            };
        },

        events: {
            'click [data-action="create"]': function () {
                this.create();
            },
            'click .list a': function (e) {
                e.preventDefault();
            },
            'click .change-view': function (e) {
                this.trigger('change-view', e);
            },
        },

        setup: function () {
            this.extraFields = this.options.extraFields || null;
            this.extraFieldsModel = this.extraFields ? new Model() : null;
            if (this.extraFieldsModel) {
                this.extraFieldsModel.name = 'ExtraFields';
                this.extraFieldsModel.defs.fields = this.extraFields
            }

            this.boolFilterData = this.options.boolFilterData || this.boolFilterData;
            this.disableSavePreset = this.options.disableSavePreset || this.disableSavePreset;
            this.layoutName = this.options.layoutName || this.layoutName;
            this.listLayout = this.options.listLayout || this.listLayout;
            this.rowActionsDisabled = this.options.rowActionsDisabled || this.rowActionsDisabled;

            this.filters = this.options.filters || {};
            this.boolFilterList = this.options.boolFilterList || [];
            this.primaryFilterName = this.options.primaryFilterName || null;
            this.scope = this.entityType = this.options.scope || this.scope;
            this.selectDuplicateEnabled = !!this.options.selectDuplicateEnabled;
            this.showFilter = this.searchPanel && this.getMetadata().get(['scopes', this.scope, 'type']) !== 'ReferenceData';
            this.selectAllByDefault = this.options.selectAllByDefault;
            this.additionalBoolFilterList = this.options.additionalBoolFilterList;

            if ('listInlineEditModeEnabled' in this.options) {
                this.listInlineEditModeEnabled = this.options.listInlineEditModeEnabled;
            }

            if ('multiple' in this.options) {
                this.multiple = this.options.multiple;
            }

            if (this.isHierarchical() && this.getMetadata().get(`scopes.${this.scope}.multiParents`) !== true) {
                if (this.options.boolFilterList && this.options.boolFilterList.includes('notChildren')) {
                    this.multiple = false;
                }
            }

            if ('createButton' in this.options) {
                this.createButton = this.options.createButton;
            }

            this.massRelateEnabled = this.options.massRelateEnabled;

            this.buttonList = [
                {
                    name: 'cancel',
                    label: 'Cancel'
                }
            ];

            if (this.selectDuplicateEnabled) {
                this.buttonList.unshift({
                    name: 'selectDuplicate',
                    style: 'primary',
                    label: 'Duplicate and Select',
                    disabled: true,
                    onClick: function (dialog) {
                        this.handleOnSelect(true);
                        dialog.close();
                    }.bind(this),
                });
            }

            if (this.multiple) {
                (this.options.additionalButtons || []).slice().reverse().forEach(btn => {
                    this.buttonList.unshift({
                        name: btn.name,
                        style: btn.style || 'default',
                        label: btn.label,
                        disabled: true,
                        onClick: (dialog) => {
                            this.handleOnSelectWithEvent(btn.name);
                            dialog.close();
                        }
                    });
                });

                this.buttonList.unshift({
                    name: 'select',
                    style: 'primary',
                    label: this.options.selectLabel || 'Select',
                    disabled: true,
                    onClick: function (dialog) {
                        this.handleOnSelect();
                        dialog.close();
                    }.bind(this),
                });
            }

            if (this.noCreateScopeList.indexOf(this.scope) !== -1) {
                this.createButton = false;
            }

            if (this.createButton) {
                if (
                    !this.getAcl().check(this.scope, 'create')
                    ||
                    this.getMetadata().get(['clientDefs', this.scope, 'createDisabled'])
                ) {
                    this.createButton = false;
                }
            }

            this.header = '';
            var iconHtml = this.getHelper().getScopeColorIconHtml(this.scope);
            this.header += this.options.headerText || this.getLanguage().translate(this.scope, 'scopeNamesPlural');
            this.header = iconHtml + this.header;

            this.waitForView('list');

            this.getCollectionFactory().create(this.scope, function (collection) {
                collection.maxSize = this.options.selectPageSize || this.getMetadata().get(`clientDefs.${this.scope}.limit`) || this.getConfig().get('recordsPerPage') || 5;
                this.collection = collection;

                if (this.options.sortBy) {
                    collection.sortBy = this.options.sortBy;
                }
                if (this.options.sortAsc != null) {
                    collection.asc = this.options.sortAsc;
                }

                this.defaultSortBy = collection.sortBy;
                this.defaultAsc = collection.asc;

                this.setupSearch();
                this.wait(true);
                this.loadList();
            }, this);


            this.maxSize = this.getConfig().get('recordsPerPage', 200);

            this.listenTo(this.collection, 'sync', () => {
                this.findInTree();
            });

            this.listenTo(this.collection, 'update-total', () => {
                this.$el.find('.for-tree-view .total-count-span').html(this.collection.total);
                this.$el.find('.for-tree-view .shown-count-span').html(this.collection.total);
            });

            this.listenTo(this, 'cancel, close', () => {
                this.destroySveltePanels();
            });

            if (this.extraFields && this.multiple) {
                var selectBtn = this.buttonList.find(b => b.name === 'select');
                if (selectBtn) {
                    var origOnClick = selectBtn.onClick;
                    selectBtn.onClick = (dialog) => {
                        if (this.validateExtraFields()) return;
                        origOnClick(dialog);
                    };
                }
            }
        },

        changeView(e) {
            let $current = $(e.currentTarget);

            $('a.change-view').removeClass('btn-primary').addClass('btn-default');
            $current.removeClass('btn-default').addClass('btn-primary');

            this.getStorage().set('list-small-view-type', this.scope, $current.data('view'));

            // refresh tree selections
            this.selectedItems = [];
            this.selectedItemsNames = {};
            this.setupTree();

            // refresh list selections
            this.$el.find('.checkbox-all:checked').click();
            this.$el.find('input.record-checkbox:checked').click();

            this.disableButton('select');

            this.toggleViewType();
        },

        setupSearch: function () {
            var searchManager = this.searchManager = new SearchManager(this.collection, 'listSelect', null, this.getDateTime());
            searchManager.emptyOnReset = true;
            searchManager.boolFilterData = this.boolFilterData
            if (this.filters) {
                searchManager.update({ queryBuilderApplied: true, ...this.filters });
            }

            var boolFilterList = this.boolFilterList || this.getMetadata().get('clientDefs.' + this.scope + '.selectDefaultFilters.boolFilterList');
            if (boolFilterList) {
                var d = searchManager.getBool();
                boolFilterList.forEach(function (item) {
                    d[item] = true;
                });
                searchManager.setBool(d);
            }

            // the filter that the caller applies (for example the filter of a link field) is part of the filter of the
            // dialog: it is shown as rules that the user cannot change, and the user can add rules of their own
            let preset = this.options.whereAdditional || [];
            let lockedGroups = preset.filter(item => item && item.condition && Array.isArray(item.rules));
            if (lockedGroups.length) {
                searchManager.setLockedWhere(lockedGroups);
                searchManager.update({
                    queryBuilder: searchManager.mergeLockedRules(searchManager.getQueryBuilder()),
                    queryBuilderApplied: true
                });
            }

            this.collection.where = searchManager.getWhere();

            // the items that are no groups of rules stay a hidden addition to the filter
            this.collection.whereAdditional = preset.filter(item => !lockedGroups.includes(item));

            this.listenTo(this, 'change-view', e => {
                this.getView('list')?.svelteFilter?.reset();
                this.changeView(e);
            });
        },

        loadList: function (callback = null) {
            let viewName = this.getMetadata().get('clientDefs.' + this.scope + '.recordViews.listSelect') ||
                this.getMetadata().get('clientDefs.' + this.scope + '.recordViews.list') ||
                'views/record/list';

            const options = {
                collection: this.collection,
                el: this.containerSelector + ' .list-container',
                selectable: true,
                checkboxes: this.multiple,
                massActionsDisabled: true,
                rowActionsView: false,
                layoutName: this.layoutName,
                searchManager: this.searchManager,
                buttonsDisabled: true,
                skipBuildRows: true,
                listInlineEditModeEnabled: this.listInlineEditModeEnabled,
                pagination: 'bottom'
            }

            if (typeof this.options.allowSelectAllResult === 'boolean') {
                options.allowSelectAllResult = this.options.allowSelectAllResult;
            }

            this.createView('list', viewName, options, view => {
                if (callback) {
                    callback(view);
                }

                view.mountPaginationToolbar(() => {
                    return this.dialog
                        ? document.querySelector('#' + this.dialog.id + ' .modal-dialog .list-pagination-container')
                        : null;
                }, {onShowMore: null});

                this.listenTo(view, 'select', function (model) {
                    if (this.extraFields && this.validateExtraFields()) return;
                    this.trigger('select', model);
                    this.close();
                }.bind(this));

                if (this.multiple) {
                    this.listenTo(view, 'check', function () {
                        if (view.checkedList.length) {
                            this.enableButton('select');
                            this.enableButton('selectDuplicate');
                            (this.options.additionalButtons || []).forEach(btn => this.enableButton(btn.name));
                        } else {
                            this.disableButton('select');
                            this.disableButton('selectDuplicate');
                            (this.options.additionalButtons || []).forEach(btn => this.disableButton(btn.name));
                        }
                    }, this);
                    this.listenTo(view, 'select-all-results', function () {
                        this.enableButton('select');
                        this.enableButton('selectDuplicate');
                        (this.options.additionalButtons || []).forEach(btn => this.enableButton(btn.name));
                    }, this);
                }

                if (this.options.forceSelectAllAttributes || this.forceSelectAllAttributes) {
                    this.listenToOnce(view, 'after:build-rows', function () {
                        this.wait(false);
                        if (this.selectAllByDefault) {
                            view.selectAllResult();
                        }
                    }, this);
                    this.putSubtypeFieldsToSelect();
                    this.collection.fetch();
                } else {
                    view.getSelectAttributeList(function (selectAttributeList) {
                        // the list view has no list of attributes to select when it has no scope
                        if (selectAttributeList) {
                            if (!~selectAttributeList.indexOf('name')) {
                                selectAttributeList.push('name');
                            }

                            var mandatorySelectAttributeList = this.options.mandatorySelectAttributeList || this.mandatorySelectAttributeList || [];
                            mandatorySelectAttributeList.forEach(function (attribute) {
                                if (!~selectAttributeList.indexOf(attribute)) {
                                    selectAttributeList.push(attribute);
                                }
                            }, this);

                            this.collection.data.select = selectAttributeList.join(',');
                        }
                        this.putSubtypeFieldsToSelect();
                        this.listenToOnce(view, 'after:build-rows', function () {
                            this.wait(false);
                            if (this.selectAllByDefault) {
                                view.selectAllResult();
                            }
                        }, this);
                        this.collection.fetch();
                    }.bind(this));
                }
            });
        },

        /**
         * The fields of the subtypes (e.g. "AttributeTypeLink_entityType") that the records are requested with, in addition
         * to the ones of the columns of the list.
         */
        putSubtypeFieldsToSelect: function () {
            const subtypeFields = this.options.subtypeFields || [];
            if (!subtypeFields.length) {
                return;
            }

            const current = (this.collection.data.subtypeFields || '').split(',').filter(name => name);
            this.collection.data.subtypeFields = _.union(current, subtypeFields).join(',');
        },

        renderFilterPanel(view) {
            if (!this.dialog) {
                return;
            }

            if (window['SvelteFilterSearchBar' + this.dialog.id]) {
                try {
                    window['SvelteFilterSearchBar' + this.dialog.id].$destroy();
                } catch (e) {
                }
            }

            const container = document.querySelector('#' + this.dialog.id + ' .modal-dialog .list-buttons-container');
            if (container) {
                window['SvelteFilterSearchBar' + this.dialog.id] = view.renderActionsContainer(container);
            }
        },

        destroySveltePanels() {
            [
                'SvelteFilterSearchBar' + this.dialog.id,
                'SvelteFilterSearchBar' + this.dialog.id + 'tree',
                'SvelteEntityContextPanel' + this.dialog.id
            ]
                .forEach(key => {
                    if (window[key]) {
                        try {
                            window[key].$destroy();
                            delete window[key];
                        } catch (e) {
                        }
                    }
                });
        },

        afterRender() {
            Dep.prototype.afterRender.call(this);

            let html = '';

            html = this.buildTreeButtons(html);

            if (this.createButton) {
                let buttonLabel = this.translate('Create');
                html += `<a href="javascript:" data-action="create" ${html ? 'style="margin-left: 15px"' : ''} class="btn action btn-primary">${buttonLabel}</a>`
            }

            if (html) {
                this.$el.find('.modal-footer').append(`<div class="btn-group main-btn-group pull-right">
                    <div class="page-header" style="margin-top: 0">
                    <div class="header-buttons"><div class="header-items">${html}</div></div>
                    </div>
                    </div>`
                );
            }

            this.buildSveltePanels();

            this.dialog.$el.on('hidden.bs.modal', (e) => {
                this.destroySveltePanels();
            });

            if (this.extraFields) {
                var container = this.$el.find('.extra-fields-container');
                Object.keys(this.extraFields).forEach(fieldName => {
                    var defs = this.extraFields[fieldName];
                    var labelText = defs.labelText || fieldName;
                    container.append(
                        '<div class="cell form-group col-sm-6 col-xs-12" data-name="' + fieldName + '">' +
                        '<label class="control-label">' + labelText + '</label>' +
                        '<div class="field" data-name="' + fieldName + '"></div>' +
                        '</div>'
                    );
                });
                Object.keys(this.extraFields).forEach(fieldName => {
                    var defs = this.extraFields[fieldName];
                    var viewName = defs.view || ('views/fields/' + (defs.type || 'base'));
                    this.createView('extraField_' + fieldName, viewName, {
                        model: this.extraFieldsModel,
                        name: fieldName,
                        el: this.getSelector() + ' .extra-fields-container .field[data-name="' + fieldName + '"]',
                        mode: 'edit',
                        params: { required: !!defs.required },
                        defs: defs,
                        labelText: defs.labelText,
                    }, view => view.render());
                });
            }
        },

        buildTreeButtons(html) {
            if (!this.isHierarchical()) {
                return html;
            }
            let treeButtonClass = 'btn-primary';
            let tableButtonClass = 'btn-default';

            if (this.getSelectedViewType() === 'list') {
                treeButtonClass = 'btn-default';
                tableButtonClass = 'btn-primary';
            }

            html += `<a href="javascript:" class="btn action ${treeButtonClass} change-view action" data-view="tree"><i class="ph ph-tree-view"></i></a>`
            html += `<a href="javascript:" class="btn action ${tableButtonClass} change-view action" data-view="list"><i class="ph ph-table"></i></a>`;

            this.setupTree();
            this.toggleViewType();

            const modalBody = this.$el.find('.modal-body');
            if (modalBody.length) {
                modalBody.off('scroll');
                modalBody.on('scroll', function () {
                    if (this.getSelectedViewType() === 'tree' && modalBody.outerHeight() + modalBody.scrollTop() >= modalBody.get(0).scrollHeight - 50) {
                        const btnMore = modalBody.find('.jqtree-tree > .show-more span');

                        if (btnMore.length) {
                            btnMore.click();
                        }
                    }
                }.bind(this));
            }
            return html;

        },

        buildSveltePanels() {
            let hiddenBoolFilters = this.getMetadata().get(['clientDefs', this.scope, 'hiddenBoolFilterList']) || []
            this.searchManager.mandatoryBoolFilterList = this.boolFilterList.filter(filter => {
                return hiddenBoolFilters.includes(filter);
            });
            this.searchManager.boolFilterData = this.boolFilterData;
            this.searchManager.additionalBoolFilterList = Array.isArray(this.additionalBoolFilterList) ? this.additionalBoolFilterList : [];

            const listView = this.getView('list');
            if (listView && !listView.canRenderSearch()) {
                listView.showFilter = this.showFilter;
                listView.showSearch = this.searchPanel;
                listView.searchManager = this.searchManager;
                listView.uniqueKey = this.dialog.id;

                this.listenToOnce(listView, 'after:render', view => this.renderFilterPanel(view));
                listView.reRender();
            }

            const treeSearch = document.querySelector('#' + this.dialog.id + ' .modal-dialog .list-container.for-tree-view .filter-container');
            if (this.isHierarchical() && treeSearch) {
                const searchBarOptions = {
                    showFilter: false,
                    showSearchPanel: this.searchPanel,
                    scope: this.scope,
                    searchManager: this.searchManager,
                    uniqueKey: this.dialog.id
                }

                if (!window['SvelteFilterSearchBar' + this.dialog.id + 'tree']) {
                    window['SvelteFilterSearchBar' + this.dialog.id + 'tree'] = new Svelte.FilterSearchBar({
                        target: treeSearch,
                        props: searchBarOptions
                    });
                } else {
                    window['SvelteFilterSearchBar' + this.dialog.id + 'tree'].$set(searchBarOptions)
                }
            }

            const rightContainer = document.querySelector('#' + this.dialog.id + ' .modal-dialog .main-content .right-content');
            if (this.showFilter && rightContainer) {
                const rightViewOption = {
                    scope: this.scope,
                    model: this.model ?? new Model(),
                    mode: 'list',
                    isCollapsed: false,
                    useStorage: false,
                    searchManager: this.searchManager,
                    createView: this.createView.bind(this),
                    showFilter: true,
                    uniqueKey: this.dialog.id
                }
                if (!window['SvelteEntityContextPanel' + this.dialog.id]) {

                    window['SvelteEntityContextPanel' + this.dialog.id] = new Svelte.EntityContextPanel({
                        target: rightContainer,
                        props: rightViewOption
                    });

                    $(rightContainer).addClass('for-table-view');
                    if (this.getSelectedViewType() === 'tree') {
                        $(rightContainer).hide();
                    }
                } else {
                    window['SvelteEntityContextPanel' + this.dialog.id].$set(rightViewOption)
                }
            }
        },

        isHierarchical() {
            return this.getMetadata().get(`scopes.${this.scope}.type`) === 'Hierarchy';
        },

        getSelectedViewType() {
            if (!this.isHierarchical()) {
                return 'list';
            }
            return this.getStorage().get('list-small-view-type', this.scope) || 'tree';
        },

        findInTree() {
            if (this.getSelectedViewType() !== 'tree') {
                return;
            }

            let textFilter = null;
            if (this.collection.where) {
                this.collection.where.forEach(item => {
                    if (item.type && item.type === 'textFilter') {
                        textFilter = item.value;
                    }
                });
            }

            if (textFilter === this.lastTextFilter) {
                return;
            }

            this.lastTextFilter = textFilter;

            let $shown = this.$el.find('.for-tree-view .shown-count-span');
            let $total = this.$el.find('.for-tree-view .total-count-span');

            $shown.parent().show();

            if (textFilter === null) {
                $shown.html(this.collection.total);
                $total.html(this.collection.total);
                this.setupTree();
                return;
            }

            if (this.collection.total === 0) {
                $shown.parent().hide();
                this.setupTree([]);
                return;
            }

            let ids = [];
            this.collection.models.forEach(model => {
                ids.push(model.get('id'));
            });

            this.ajaxGetRequest(`${this.scope}/treeData`, { ids: ids }).then(response => {
                $shown.html(response.total);
                $total.html(response.total);
                this.setupTree(response.tree);
            });
        },

        generateUrl(node) {
            let queryParameters = {
                entityName: this.scope,
                sortBy: this.collection.sortBy,
                asc: this.collection.asc,
                where: this.collection.getWhere(),
            };
            let url = 'entityTree?' + $.param(queryParameters);
            let id = 'root';

            if (node && node.id) {
                url += '&node=' + node.id;
                id = node.id;
            }

            if (!(id in this.offsets)) {
                this.offsets[id] = 0;
            }
            url += '&offset=' + this.offsets[id] + '&maxSize=' + this.maxSize;

            return url;
        },

        loadMore(node, previous) {
            this.ajaxGetRequest(this.generateUrl(node)).then(function (response) {
                if (response['list']) {
                    const id = node ? node.id : 'root';
                    response['list'] = this.filterResponse(id, response);
                    const tree = this.$el.find('.records-tree');

                    response['list'].reverse().forEach(item => {
                        tree.tree('addNodeAfter', item, previous)
                    });
                }
            }.bind(this));
        },

        filterResponse(id, response) {
            let offset = this.offsets[id] || 0;

            if (offset + this.maxSize < response['total']) {
                this.offsets[id] += this.maxSize;

                response['list'].push({
                    id: 'show-more',
                    name: this.getLanguage().translate('Show more')
                });
            }

            return response['list'];
        },

        isRootNode(node) {
            return !node.parent.getLevel();
        },

        setupTree(data) {
            if (this.getSelectedViewType() !== 'tree') {
                return;
            }
            this.offsets = { root: 0 };

            const $tree = this.$el.find('.records-tree');
            let treeData = {
                selectable: true,
                dragAndDrop: false,
                useContextMenu: false,
                closedIcon: $('<i class="ph ph-caret-right"></i>'),
                openedIcon: $('<i class="ph ph-caret-down"></i>'),
                onCreateLi: function (node, $li, isSelected) {
                    if (node.disabled) {
                        $li.addClass('disabled');
                    } else {
                        $li.removeClass('disabled');
                    }

                    let search = $('.filter-search-bar .text-filter').val();
                    if (search.length > 0) {
                        search = search.replace(/\*/g, '');
                        if (search.length > 0) {
                            let $title = $li.find('.jqtree-title');
                            let name = $title.html();
                            let matches = name.match(new RegExp(search, 'ig'));
                            if (matches) {
                                let processed = [];
                                matches.forEach(v => {
                                    if (!processed.includes(v)) {
                                        processed.push(v);
                                        $title.html(name.replace(new RegExp(v, 'g'), `<b>${v}</b>`));
                                    }
                                });
                            }
                        }
                    }

                    if (node.id === 'show-more') {
                        $li.removeClass('jqtree-selected');

                        if (this.isRootNode(node)) {
                            $li.addClass('show-more');
                            $li.find('.jqtree-element').addClass('btn btn-default btn-block');
                            $li.find('.jqtree-title').addClass('more-label');
                        }
                    }

                    const $element = $li.find('> .jqtree-element');

                    if ($element.children('.jqtree-toggler').length === 0) {
                        $element.prepend('<i class="jqtree-toggler jqtree_common jqtree-toggler-left" role="presentation"></i>')
                    }
                }.bind(this)
            };
            if (data) {
                treeData['data'] = data;
                treeData['autoOpen'] = true;
            } else {
                treeData['dataUrl'] = function (node) {
                    this.currentNode = node;

                    return this.generateUrl(node);
                }.bind(this);
                treeData['dataFilter'] = function (response) {
                    const currentNode = this.currentNode ? this.currentNode.id : 'root';

                    return this.filterResponse(currentNode, response);
                }.bind(this);
            }

            $tree.tree('destroy');
            $tree.tree(treeData).on('tree.click', e => {
                if (e.node.disabled) {
                    e.preventDefault();
                    return false;
                }

                let selected_node = e.node;
                this.currentNode = null;

                if (selected_node.id === 'show-more') {
                    const previous = selected_node.getPreviousSibling(),
                        parent = selected_node.parent && selected_node.parent.id ? selected_node.parent : null;

                    this.$el.find('.records-tree').tree('removeNode', selected_node);
                    selected_node = null;
                    return this.loadMore(parent, previous);
                }

                this.offsets = { root: 0 };

                if (this.multiple) {
                    e.preventDefault();

                    if ($tree.tree('isNodeSelected', selected_node)) {
                        $tree.tree('removeFromSelection', selected_node);
                    } else {
                        $tree.tree('addToSelection', selected_node);
                    }
                    this.selectedItems = [];
                    ($tree.tree('getSelectedNodes') || []).forEach(node => {
                        this.selectedItems.push(node.id);
                        this.selectedItemsNames[node.id] = node.name;
                    });

                    if (this.selectedItems.length) {
                        this.enableButton('select');
                        this.enableButton('selectDuplicate');
                        (this.options.additionalButtons || []).forEach(btn => this.enableButton(btn.name));
                    } else {
                        this.disableButton('select');
                        this.disableButton('selectDuplicate');
                        (this.options.additionalButtons || []).forEach(btn => this.disableButton(btn.name));
                    }
                } else {
                    this.getModelFactory().create(this.scope, model => {
                        model.set('id', e.node.id);
                        model.set('name', e.node.name);
                        model.fetch().then(() => {
                            this.trigger('select', model);
                            this.close();
                        })
                    });
                }
            });
        },

        toggleViewType() {
            let viewType = this.getSelectedViewType();

            if (viewType === 'tree') {
                this.$el.find('.for-table-view').hide();
                this.$el.find('.for-tree-view').show();
            } else {
                this.$el.find('.for-table-view').show();
                this.$el.find('.for-tree-view').hide();
            }

            this.trigger('after:toggleViewType', viewType);

            const list = this.getView('list');
            if (list) {
                this.renderFilterPanel(list);
            }
        },

        create: function () {
            var self = this;

            this.notify('Loading...');
            this.createView('quickCreate', 'views/modals/edit', {
                scope: this.scope,
                fullFormDisabled: true,
                attributes: this.options.createAttributes,
            }, function (view) {
                view.once('after:render', function () {
                    self.notify(false);
                });
                view.render();

                self.listenToOnce(view, 'leave', function () {
                    view.close();
                    self.close();
                });
                self.listenToOnce(view, 'after:save', function (model) {
                    view.close();
                    self.trigger('select', model);
                    setTimeout(function () {
                        self.close();
                    }, 10);

                }.bind(this));
            });
        },

        validateExtraFields() {
            var hasError = false;
            Object.keys(this.extraFields).forEach(fieldName => {
                var view = this.getView('extraField_' + fieldName);
                if (view) {
                    view.fetchToModel();
                    if (this.extraFields[fieldName].required && view.validate && view.validate()) {
                        hasError = true;
                    }
                }
            });
            return hasError;
        },

        handleOnSelect(duplicate = false) {
            if (this.getSelectedViewType() === 'tree') {
                let ids = [];
                this.selectedItems.forEach(id => {
                    ids.push({ id: id, name: this.selectedItemsNames[id] });
                });
                this.trigger('select', ids, duplicate);
            } else {
                let listView = this.getView('list');
                if (listView.allResultIsChecked) {
                    var where = this.collection.where;
                    this.trigger('select', {
                        massRelate: true,
                        where: where
                    }, duplicate);
                } else {
                    var list = listView.getSelected();
                    if (list.length) {
                        this.trigger('select', list, duplicate);
                    }
                }
            }
        },

        handleOnSelectWithEvent(eventName) {
            if (this.getSelectedViewType() === 'tree') {
                let ids = [];
                this.selectedItems.forEach(id => {
                    ids.push({ id: id, name: this.selectedItemsNames[id] });
                });
                this.trigger(eventName, ids);
            } else {
                let listView = this.getView('list');
                if (listView.allResultIsChecked) {
                    this.trigger(eventName, { massRelate: true, where: this.collection.where });
                } else {
                    let list = listView.getSelected();
                    if (list.length) {
                        this.trigger(eventName, list);
                    }
                }
            }
        }
    });
});

