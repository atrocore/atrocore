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

Espo.define('views/record/panels/relationship', ['views/record/panels/bottom', 'search-manager', 'conditions-checker', 'views/fields/link'], function (Dep, SearchManager, ConditionsChecker, Link) {

    return Dep.extend({

        template: 'record/panels/relationship',

        rowActionsView: 'views/record/row-actions/relationship',

        rowActionsColumnWidth: 25,

        url: null,

        scope: null,

        readOnly: false,

        fetchOnModelAfterRelate: false,

        dragableListRows: undefined,

        filtersLayoutLoaded: false,

        listInlineEditModeEnabled: false,

        boolFilterData: {
            notParents() {
                return this.model.get('id');
            },
            notChildren() {
                return this.model.get('id');
            }
        },

        isFileTypeRestricted() {
            if (this.model.urlRoot !== 'File') {
                return false;
            }

            let foreign = this.getMetadata().get(['entityDefs', 'File', 'links', this.link, 'foreign']);
            let fieldDefs = this.getMetadata().get(['entityDefs', this.scope, 'fields', foreign]);
            if (!fieldDefs || fieldDefs['type'] !== 'linkMultiple') {
                return false;
            }

            let fileTypes = fieldDefs['fileTypes'] ?? [];
            if (!fileTypes.length) {
                return false;
            }

            return !fileTypes.includes(this.model.get('typeId'));
        },

        refreshPanelHeading() {
            let parentView = this.getParentView();
            if (!parentView || typeof parentView.rebuildPanelHeading !== 'function' || !parentView.panelList) {
                return;
            }

            let panelDefs = parentView.panelList.find(p => p.name === this.panelName);
            if (!panelDefs) {
                return;
            }

            if ('getActionList' in this) {
                panelDefs.actionList = parentView.filterActions(this.getActionList());
            }
            if ('getButtonList' in this) {
                panelDefs.buttonList = parentView.filterActions(this.getButtonList());
            }

            parentView.rebuildPanelHeading(panelDefs);
        },

        init: function () {
            Dep.prototype.init.call(this);
        },

        setup: function () {
            Dep.prototype.setup.call(this);

            this.link = this.link || this.defs.link || this.panelName;

            if (this.getMetadata().get(`scopes.${this.model.name}.relationInheritance`) === true && this.model.get('_meta')?.hierarchy?.isRoot === false) {
                let unInheritedRelations = ['parents', 'children'];
                $.each((this.getMetadata().get(`entityDefs.${this.model.name}.fields`) || {}), (field, fieldDefs) => {
                    if (fieldDefs.inheritanceDisabled) {
                        unInheritedRelations.push(field);
                    }
                });
                if (!unInheritedRelations.includes(this.link)) {
                    this.rowActionsColumnWidth = 70;
                }
            }

            this.readOnly = this.getMetadata().get(['entityDefs', this.model.urlRoot, 'fields', this.link, 'readOnly'], false)

            if (!this.scope && !(this.link in this.model.defs.links)) {
                throw new Error('Link \'' + this.link + '\' is not defined in model \'' + this.model.name + '\'');
            }
            this.title = this.title || this.translate(this.link, 'fields', this.model.name);
            this.scope = this.scope || this.model.defs.links[this.link].entity;

            var iconHtml = this.getHelper().getScopeColorIconHtml(this.scope);
            if (iconHtml) {
                if (this.defs.label) {
                    this.titleHtml = iconHtml + this.translate(this.defs.label, 'labels', this.scope);
                } else {
                    this.titleHtml = iconHtml + this.title;
                }
            }

            var url = this.url || 'entityRelation?entityName=' + this.model.name + '&id=' + this.model.id + '&link=' + this.link;

            if (!this.readOnly && !this.defs.readOnly) {
                if (!('create' in this.defs)) {
                    this.defs.create = true;
                }
                if (!('select' in this.defs)) {
                    this.defs.select = true;
                }
            }

            if (!('checkboxes' in this.defs)) {
                this.defs.checkboxes = true;
            }

            if (this.scope === 'File') {
                this.defs.create = false;
            }

            if ('listInlineEditModeEnabled' in this.options) {
                this.listInlineEditModeEnabled = this.options.listInlineEditModeEnabled;
            }

            let canSelect = true;
            let canUnlink = true;
            let createButtonItem = null;
            let selectActionItem = null;
            let linkActionItems = [];

            let relationName = this.getMetadata().get(['entityDefs', this.model.urlRoot, 'links', this.link, 'relationName']);
            if (relationName) {
                let relationEntityName = relationName.charAt(0).toUpperCase() + relationName.slice(1);
                canSelect = this.getAcl().check(relationEntityName, 'create');
                canUnlink = this.getAcl().check(relationEntityName, 'delete');
            }else{
                let foreignEntity = this.getMetadata().get(['entityDefs', this.model.urlRoot, 'links', this.link, 'entity']);
                if(foreignEntity) {
                    canSelect = this.getAcl().check(foreignEntity, 'edit');
                    canUnlink = this.getAcl().check(foreignEntity, 'edit');
                }
            }

            if (this.readOnly) {
                canUnlink = false;
                canSelect = false
            }

            let forbiddenFieldsList = this.getAcl().getScopeForbiddenFieldList(this.model.urlRoot, 'edit');
            if (Array.isArray(forbiddenFieldsList) && forbiddenFieldsList.length) {
                if (forbiddenFieldsList.includes(this.link)) {
                    canUnlink = false;
                    canSelect = false;
                }
            }

            this.filterList = this.defs.filterList || this.filterList || null;

            if (this.filterList && this.filterList.length) {
                this.filter = this.getStoredFilter();
            }

            let createAclScope = this.scope;
            if (this.getMetadata().get(['scopes', this.scope, 'hasSubtypes'])) {
                const subtypes = Object.values(this.getMetadata().get(['scopes', this.scope, 'subtypeScopes']) || {});
                createAclScope = subtypes.find(subtype => this.getAcl().check(subtype, 'create')) || this.scope;
            }

            if (
                this.defs.create
                && this.getAcl().check(createAclScope, 'create')
                && !~['User', 'Team'].indexOf()
                && !(this.scope === 'EntityField' && [this.model.name, this.getMetadata().get(['scopes', this.model.name, 'supertypeId'])].includes('Entity') && this.getMetadata().get(`scopes.${this.model.id}.customizable`) === false)
            ) {
                createButtonItem = {
                    title: 'Create',
                    action: this.defs.createAction || 'createRelated',
                    link: this.link,
                    acl: 'create',
                    aclScope: createAclScope,
                    html: '<i class="ph ph-plus"></i>',
                    data: {
                        link: this.link,
                    }
                };
                if (!this.isFileTypeRestricted()) {
                    this.buttonList.push(createButtonItem);
                }
            }

            if (this.defs.select) {
                var data = { link: this.link };
                if (this.defs.selectPrimaryFilterName) {
                    data.primaryFilterName = this.defs.selectPrimaryFilterName;
                }
                if (this.defs.selectBoolFilterList) {
                    data.boolFilterList = this.defs.selectBoolFilterList;
                }

                if (canSelect) {
                    selectActionItem = {
                        label: 'Link',
                        action: this.defs.selectAction || 'selectRelated',
                        data: data,
                        acl: 'edit',
                        aclScope: this.model.name
                    };
                    linkActionItems.push(selectActionItem);

                    debugger
                    const relationData = this.getRelationWithDetails();
                    if (relationData) {
                        linkActionItems.push({
                            label: 'linkOneWithDetails',
                            action: 'linkOneWithDetails',
                            data: { link: this.link },
                            acl: 'create',
                            aclScope: relationData.scope
                        });
                    }

                    if (!this.isFileTypeRestricted()) {
                        this.actionList.unshift(...linkActionItems);
                    }
                }
            }

            if (!this.defs.hideShowFullList && !this.getPreferences().get('hideShowFullList')) {
                let foreign = this.model.getLinkParam(this.link, 'foreign');
                let entity = this.model.getLinkParam(this.link, 'entity')
                if (foreign) {
                    if (this.getMetadata().get(['clientDefs', entity, 'kanbanViewMode'])) {
                        this.actionList.unshift({
                            label: 'showKanban',
                            action: 'showKanban',
                            data: {
                                modelId: this.model.get('id'),
                                modelName: this.getModelTitle(this.model)
                            }
                        });
                    }

                    this.actionList.unshift({
                        label: 'showFullList',
                        action: this.defs.showFullListAction || 'showFullList',
                        data: {
                            modelId: this.model.get('id'),
                            modelName: this.getModelTitle(this.model)
                        }
                    });
                }
            }

            if (canSelect && this.isInheritingRelation() && this.model.get('_meta')?.hierarchy?.isRoot !== true) {
                this.actionList.push({
                    label: 'inheritAll',
                    action: 'inheritAll',
                    data: data,
                    acl: 'edit',
                    aclScope: this.model.name
                });
            }

            if (canUnlink && this.defs.select === true && this.defs.unlinkAll !== false) {
                this.actionList.push({
                    label: 'unlinkAll',
                    action: 'unlinkAllRelated',
                    data: data,
                    acl: 'edit',
                    aclScope: this.model.name
                });
            }

            if (this.model.urlRoot === 'File' && (createButtonItem || linkActionItems.length)) {
                this.listenTo(this.model, 'sync after:save after:inlineEditSave', () => {
                    let changed = false;
                    const restricted = this.isFileTypeRestricted();

                    if (createButtonItem) {
                        const included = this.buttonList.includes(createButtonItem);
                        if (restricted && included) {
                            this.buttonList = this.buttonList.filter(item => item !== createButtonItem);
                            changed = true;
                        } else if (!restricted && !included) {
                            this.buttonList.push(createButtonItem);
                            changed = true;
                        }
                    }

                    if (linkActionItems.length) {
                        const included = this.actionList.includes(linkActionItems[0]);
                        if (restricted && included) {
                            this.actionList = this.actionList.filter(item => !linkActionItems.includes(item));
                            changed = true;
                        } else if (!restricted && !included) {
                            this.actionList.unshift(...linkActionItems);
                            changed = true;
                        }
                    }

                    if (changed) {
                        if (this.isRendered()) {
                            this.refreshPanelHeading();
                        } else {
                            this.once('after:render', () => this.refreshPanelHeading());
                        }
                    }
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

            var sortBy = this.defs.sortBy || null;
            var asc = null;
            if ('asc' in this.defs) {
                asc = !!this.defs.asc;
            }

            if (this.defs.orderBy) {
                sortBy = this.defs.orderBy;
                asc = true;
                if (this.defs.orderDirection) {
                    if (this.defs.orderDirection && (this.defs.orderDirection === true || this.defs.orderDirection.toLowerCase() === 'DESC')) {
                        asc = false;
                    }
                }
            }

            this.wait(true);
            this.getCollectionFactory().create(this.scope, function (collection) {
                collection.maxSize = this.getMetadata().get(`clientDefs.${this.model.name}.relationshipPanels.${this.link}.limit`) || this.getConfig().get('recordsPerPageSmall') || 5;

                if (this.defs.filters) {
                    var searchManager = new SearchManager(collection, 'listRelationship', false, this.getDateTime());
                    searchManager.setAdvanced(this.defs.filters);
                    collection.where = searchManager.getWhere();
                } else if (this.defs.where) {
                    collection.where = this.defs.where;
                }

                if (this.defs.showArchivedRecords && this.getMetadata().get(['scopes', this.scope, 'hasArchive'])) {
                    collection.where = [...(collection.where || []), {type: 'bool', value: ['withArchived']}];
                }

                collection.url = collection.urlRoot = url;
                if (sortBy) {
                    collection.sortBy = sortBy;
                    collection.defaultSortBy = sortBy;
                }
                if (asc !== null) {
                    collection.asc = asc;
                    collection.defaultAsc = asc;
                }

                collection.isRelation = true;
                const foreignLink = this.model.defs.links[this.link]?.foreign
                if (foreignLink) {
                    collection.whereForRelation = [
                        {
                            attribute: foreignLink,
                            type: 'linkedWith',
                            value: [this.model.id],
                        }
                    ]
                }


                this.collection = collection;

                this.listenTo(collection, 'request', () => {
                    this.setRefreshButtonLoading(true);
                });
                this.listenTo(collection, 'sync error', () => {
                    this.setRefreshButtonLoading(false);
                });

                this.model.trigger('init-collection:' + this.link, collection);

                this.setFilter(this.filter);

                if (this.fetchOnModelAfterRelate) {
                    this.listenTo(this.model, 'after:relate', function () {
                        collection.fetch();
                    }, this);
                }

                this.listenTo(this.model, 'update-all', function () {
                    collection.fetch();
                }, this);

                this.listenTo(this.model, 'after:dragDrop', function (link, options) {
                    if (link === this.link && options?.fromField) {
                        collection.fetch();
                    }
                }, this);

                this.listenTo(this, 'refresh', () => {
                    collection.fetch();
                });

                var viewName = this.defs.recordListView || this.getMetadata().get('clientDefs.' + this.scope + '.recordViews.list') || 'Record.List';

                this.once('after:render', function () {
                    this.createView('list', viewName, {
                        collection: collection,
                        layoutName: layoutName,
                        layoutRelatedScope: this.getLayoutRelatedScope(),
                        listLayout: listLayout,
                        checkboxes: this.defs.checkboxes,
                        rowActionsView: (this.defs.readOnly || this.readOnly) ? false : (this.defs.rowActionsView || this.rowActionsView),
                        rowActionsColumnWidth: this.rowActionsColumnWidth,
                        buttonsDisabled: true,
                        el: this.options.el + ' .list-container',
                        skipBuildRows: true,
                        dragableListRows: this.dragableListRows,
                        panelView: this,
                        openInTab: !!this.defs.isInSmallView,
                        canUnlink: canUnlink,
                        hasLayoutEditor: this.defs.hasLayoutEditor ?? true,
                        listInlineEditModeEnabled: this.listInlineEditModeEnabled,
                        disableSorting: !!this.defs.disableSorting,
                        pagination: 'bottom'
                    }, (view) => {
                        view.listenTo(view, 'after:render', () => this.markNotReadyRows());

                        view.getSelectAttributeList(function (selectAttributeList) {
                            if (selectAttributeList) {
                                collection.data.select = selectAttributeList.join(',');
                            }
                            collection.fetch();
                        }.bind(this));

                        view.mountPaginationToolbar(() => this.$el.find('.list-pagination-container')[0], {showPagination: false});
                    });
                    this.setupTotal.call(this);
                }, this);
                this.wait(false);
            }, this);

            this.setupFilterActions();

            if (selectActionItem) {
                selectActionItem.data = {
                    link: this.link,
                    scope: this.scope,
                    boolFilterListCallback: 'getSelectBoolFilterList',
                    boolFilterDataCallback: 'getSelectBoolFilterData',
                    primaryFilterName: this.defs.selectPrimaryFilterName || null
                };
            }

            if (this.scope === 'File' && this.defs.upload !== false) {
                this.actionList.unshift({
                    label: this.translate('upload'),
                    action: 'upload',
                    data: {
                        link: this.link
                    },
                    acl: 'create',
                    aclScope: 'File'
                });
            }

            this.listenTo(this.model, 'after:change-mode', (mode) => this.mode = mode)
        },

        getLayoutRelatedScope() {
            return this.model.name + '.' + this.link
        },

        setupTotal() {
            this.listenTo(this.collection, 'update update-total', () => {
                let $btnGroup = this.$el.parent().find('.panel-heading .btn-group');
                $btnGroup.find('.list-total').remove();

                const $buttonHtml = $('<button type="button" style="width: auto" class="btn hidden btn-default btn-sm action list-total"><span style="line-height: 0px"></span></button>');
                $btnGroup.prepend($buttonHtml);

                const total = this.collection.total;
                if (total === null) {
                    $buttonHtml.find('span').html('<img class="preloader" style="height:12px;" src="client/img/atro-loader.svg" />')
                    $buttonHtml.removeClass('hidden')
                } else {
                    $buttonHtml.attr('title', `${this.translate('Total', 'labels', 'Global')}: ${total}`)
                    $buttonHtml.find('span').html(total);
                    $buttonHtml.removeClass('hidden')
                }
            })
        },

        actionLayoutEditor: function (data, event) {
            event.stopPropagation();
            this.getView('list').showLayoutEditorModal()
        },

        setupListLayout: function () {
        },

        setupActions: function () {
        },

        setupFilterActions: function () {
            if (this.filterList && this.filterList.length) {
                if (this.actionList.length) {
                    this.actionList.unshift(false);
                }
                this.filterList.slice(0).reverse().forEach(function (item) {
                    var selected = false;
                    if (item == 'all') {
                        selected = !this.filter;
                    } else {
                        selected = item === this.filter;
                    }
                    this.actionList.unshift({
                        action: 'selectFilter',
                        html: '<i class="ph ph-check pull-right' + (!selected ? ' hidden' : '') + '"></i>' + this.translate(item, 'presetFilters', this.scope),
                        data: {
                            name: item
                        }
                    });
                }, this);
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
            if (this.scope === 'File' && !data['onlyType']) {
                let typeIds = this.getMetadata().get(['entityDefs', this.model.urlRoot, 'fields', this.link, 'fileTypes'], []);
                if (typeIds && typeIds.length) {
                    data['onlyType'] = typeIds;
                }
            }

            return data;
        },

        getSelectBoolFilterList() {
            if (this.scope === 'File') {
                return _.extend(this.defs.selectBoolFilterList ?? [], ['onlyType'])
            }
            return this.defs.selectBoolFilterList || null
        },

        actionShowFullList(data) {
            let entity = this.model.getLinkParam(this.link, 'entity');
            let foreign = this.model.getLinkParam(this.link, 'foreign');
            let defs = this.getMetadata().get(['entityDefs', entity, 'fields', foreign]) || {};
            let type = defs.type;

            let queryBuilder = {};
            if (type === 'link') {
                queryBuilder = {
                    condition: 'AND',
                    rules: [
                        {
                            id: foreign + 'Id',
                            field: foreign + 'Id',
                            value: [this.model.id],
                            type: 'string',
                            operator: 'in',
                            data: {
                                nameHash: {
                                    [this.model.id]: this.getModelTitle(this.model)
                                }
                            }

                        }
                    ],
                    valid: true
                }

            } else if (type === 'linkMultiple') {
                queryBuilder = {
                    condition: 'AND',
                    rules: [
                        {
                            id: foreign,
                            field: foreign,
                            value: [this.model.id],
                            type: 'string',
                            operator: 'linked_with',
                            data: {
                                nameHash: {
                                    [this.model.id]: this.getModelTitle(this.model)
                                }
                            }
                        }
                    ],
                    valid: true
                }
            }

            let params = {
                queryBuilder: queryBuilder,
                queryBuilderApplied: true
            };

            this.getStorage().set('listQueryBuilder', this.scope, params);
            this.getStorage().set('treeSelectedNodes', this.scope, []);
            if (this.getMetadata().get(['clientDefs', this.scope, 'kanbanViewMode']) && data.isKanban) {
                window.open(`#${this.scope}/kanban`, '_blank');
                return;
            }
            window.open(`#${this.scope}`, '_blank');
        },

        actionShowKanban: function (data) {
            data.isKanban = true;
            this.actionShowFullList(data);
        },

        afterRender() {
            Dep.prototype.afterRender.call(this);

            this.toggleVisibilityViaConditions();
            this.toggleReadinessMarker();

            if (!this.readinessMarkerListened) {
                this.readinessMarkerListened = true;
                this.listenTo(this.model, 'change', () => {
                    this.toggleReadinessMarker();
                    this.toggleVisibilityViaConditions();
                });
                this.listenTo(this.model, 'change:_meta', () => this.markNotReadyRows());
            }
        },

        markNotReadyRows() {
            const missing = this.model.get('_meta')?.readiness?.missing;
            const item = Array.isArray(missing) ? missing.find(i => i.field === this.link && Array.isArray(i.ids)) : null;
            const ids = item ? item.ids : [];

            this.$el.find(`.list-container a[href^="#${this.scope}/view/"]`).each((index, anchor) => {
                const $anchor = $(anchor);
                $anchor.next('.not-ready-flag').remove();

                if (ids.includes($anchor.attr('href').split('/').pop())) {
                    $anchor.after(`<i class="ph ph-flag not-ready-flag" title="${this.translate('linkedRecordNotReady', 'labels', 'Global')}"></i>`);
                }
            });
        },

        isRequiredForReadiness() {
            if (!this.link || !this.getMetadata().get(['scopes', this.model.name, 'hasReadiness'])) {
                return false;
            }

            const defs = this.getMetadata().get(['entityDefs', this.model.name, 'fields', this.link]);
            if (defs?.requiredForReadiness) {
                return true;
            }

            const conditions = defs?.conditionalProperties?.requiredForReadiness?.conditionGroup;

            return !!conditions && !!new ConditionsChecker(this).checkConditionGroup(conditions);
        },

        toggleReadinessMarker() {
            const $title = this.$el.parent().find('.panel-heading .panel-title-text').first();
            if (!$title.length) {
                return;
            }

            let $sign = $title.find('.readiness-sign');
            if (this.isRequiredForReadiness()) {
                if (!$sign.length) {
                    $title.append(`<i class="ph ph-plus readiness-sign pressable-icon" style="margin-left: 6px" title="${this.translate('requiredForReadiness', 'labels', 'Global')}"></i>`);
                    $title.find('.readiness-sign').click(e => {
                        e.stopPropagation();
                        this.model.trigger('toggle-readiness-fields-highlight');
                    });
                } else {
                    $sign.show();
                }
            } else {
                $sign.hide();
            }
        },

        toggleVisibilityViaConditions() {
            if (this.link) {
                const conditions = this.getMetadata().get(`entityDefs.${this.model.name}.fields.${this.link}.conditionalProperties.visible.conditionGroup`);
                if (conditions) {
                    if (new ConditionsChecker(this).checkConditionGroup(conditions)) {
                        this.$el.parent().show();
                    } else {
                        this.$el.parent().hide();
                    }
                }
            }
        },

        getUnInheritedRelations: function () {
            const scope = this.model.urlRoot;

            let unInheritedRelations = [];

            (this.getMetadata().get(`app.nonInheritedFields`) || []).forEach(field => {
                unInheritedRelations.push(field);
            });

            (this.getMetadata().get(`scopes.${scope}.mandatoryUnInheritedFields`) || []).forEach(field => {
                unInheritedRelations.push(field);
            });

            $.each((this.getMetadata().get(`entityDefs.${scope}.fields`) || {}), (field, fieldDefs) => {
                if (fieldDefs.inheritanceDisabled) {
                    unInheritedRelations.push(field);
                }
            });

            $.each(this.getMetadata().get(`entityDefs.${scope}.links`), (link, linkDefs) => {
                if (linkDefs.type && linkDefs.type === 'hasMany') {
                    if (!linkDefs.relationName) {
                        unInheritedRelations.push(link);
                    }
                }
            });

            return unInheritedRelations;
        },

        isInheritingRelation: function () {
            const scope = this.model.urlRoot;
            const link = this.link;

            if (this.isHierarchical() && this.getMetadata().get(`scopes.${scope}.relationInheritance`) === true) {
                let unInheritedRelations = this.getUnInheritedRelations();
                if (!unInheritedRelations.includes(link) && this.getMetadata().get(['entityDefs', scope, 'links', link, 'relationName'])) {
                    return true;
                }
            }

            return false;
        },

        isHierarchical() {
            const scope = this.model.urlRoot;
            return this.getMetadata().get(`scopes.${scope}.type`) === 'Hierarchy';
        },

        getStoredFilter: function () {
            var key = 'panelFilter' + this.scope + '-' + this.panelName;
            return this.getStorage().get('state', key) || null;
        },

        storeFilter: function (filter) {
            var key = 'panelFilter' + this.scope + '-' + this.panelName;
            if (filter) {
                this.getStorage().set('state', key, filter);
            } else {
                this.getStorage().clear('state', key);
            }
        },

        setFilter: function (filter) {
            this.collection.data.primaryFilter = null;
            if (filter) {
                this.collection.data.primaryFilter = filter;
            }
        },

        actionSelectFilter: function (data) {
            var filter = data.name;
            var filterInternal = filter;
            if (filter == 'all') {
                filterInternal = false;
            }
            this.storeFilter(filterInternal);
            this.setFilter(filterInternal);

            this.filterList.forEach(function (item) {
                var $el = this.$el.closest('.panel').find('[data-name="' + item + '"] span');
                if (item === filter) {
                    $el.removeClass('hidden');
                } else {
                    $el.addClass('hidden');
                }
            }, this);
            this.collection.reset();
            this.collection.fetch();
        },

        actionRefresh: function () {
            this.collection.fetch();
        },

        setRefreshButtonLoading: function (loading) {
            var $button = this.$el.closest('.panel').find('[data-action="refresh"]');
            $button.attr('disabled', loading);
            $button.find('i').toggleClass('ph-spin', loading);
        },

        actionViewRelated: function (data, evt) {
            const model = this.getModel(data, evt)
            const id = model.id;
            const scope = model.name;

            var viewName = this.getMetadata().get('clientDefs.' + scope + '.modalViews.detail') || 'views/modals/detail';

            this.notify('Loading...');
            this.createView('quickDetail', viewName, {
                scope: scope,
                id: id,
                model: model,
            }, function (view) {
                view.once('after:render', function () {
                    Espo.Ui.notify(false);
                });
                view.render();
                view.once('after:save', function () {
                    this.collection.fetch();
                }, this);
            }.bind(this));
        },

        actionCreateRelated: function (data) {
            data = data || {};

            let link = data.link;
            let scope = this.model.defs['links'][link].entity;
            let foreignLink = this.model.defs['links'][link].foreign;

            this.model.defs['_relationName'] = link;

            let viewName = this.getMetadata().get('clientDefs.' + scope + '.modalViews.edit') || 'views/modals/edit';

            let attributes = { _entityFrom: _.extend(this.model.attributes, { _entityName: this.model.name }) };
            if (this.getMetadata().get(['scopes', scope, 'hasOwner'])) {
                attributes.ownerUserId = this.getUser().id;
                attributes.ownerUserName = this.getUser().get('name');
            }
            if (this.getMetadata().get(['scopes', scope, 'hasAssignedUser'])) {
                attributes.assignedUserId = this.getUser().id;
                attributes.assignedUserName = this.getUser().get('name');
            }
            if (this.getMetadata().get(['scopes', scope, 'hasTeam'])) {
                attributes.teamsIds = this.model.get('teamsIds') || null;
                attributes.teamsNames = this.model.get('teamsNames') || null;
            }

            _.extend(attributes, Link.prototype.getCreateAttributes.call({
                model: this.model,
                name: link,
                foreignScope: scope,
                getMetadata: () => this.getMetadata(),
                ajaxGetRequest: (...args) => this.ajaxGetRequest(...args)
            }));

            this.model.trigger('prepareAttributesForCreateRelated', attributes, link, preparedAttributes => {
                attributes = preparedAttributes;
            });

            if (this.getMetadata().get(['scopes', scope, 'type']) === 'Hierarchy') {
                if (foreignLink === 'parent') {
                    if (this.model.get('id')) {
                        attributes.parentId = this.model.get('id');
                    }
                    if (this.getModelTitle(this.model)) {
                        attributes.parentName = this.getModelTitle(this.model);
                    }
                }
            }

            this.notify('Loading...');
            this.createView('quickCreate', viewName, {
                scope: scope,
                fullFormDisabled: this.getMetadata().get('clientDefs.' + scope + '.modalFullFormDisabled') || false,
                relate: foreignLink ? {
                    model: this.model,
                    link: foreignLink,
                    panelName: this.panelName
                } : null,
                layoutRelatedScope: this.getLayoutRelatedScope(),
                attributes: attributes,
            }, view => {
                view.render();
                view.notify(false);
                this.listenToOnce(view, 'after:save', model => {
                    if (foreignLink) {
                        this.afterCreateRelated(link);
                        return;
                    }

                    this.ajaxPostRequest('entityRelation', {
                        entityName: this.model.name,
                        id: this.model.get('id'),
                        link: link,
                        ids: [model.id]
                    }).success(() => {
                        this.afterCreateRelated(link);
                    });
                });
            });
        },

        getRelationWithDetails: function () {
            const linkDefs = this.model.defs.links?.[this.link] || {};
            if (!linkDefs.relationName || linkDefs.isAssociateRelation) {
                return null;
            }

            const scope = Espo.Utils.upperCaseFirst(linkDefs.relationName);
            if (this.getMetadata().get(['scopes', scope, 'type']) !== 'Relation') {
                return null;
            }

            const fields = this.getMetadata().get(['entityDefs', scope, 'fields']) || {};
            const hasDetails = Object.values(fields).some(defs => !defs.relationField && !defs.notStorable && !defs.readOnly);
            if (!hasDetails) {
                return null;
            }

            let relationFields = Object.keys(fields).filter(field => fields[field].relationField);
            if (linkDefs.midKeys?.length === 2) {
                relationFields = relationFields.filter(field => field + 'Id' === linkDefs.midKeys[1]);
            } else {
                relationFields = relationFields.filter(field => this.getMetadata().get(['entityDefs', scope, 'links', field, 'entity']) !== linkDefs.entity);
            }

            return relationFields.length === 1 ? { scope: scope, field: relationFields[0] } : null;
        },

        actionLinkOneWithDetails: function (data) {
            const relationData = this.getRelationWithDetails();
            if (!relationData) {
                return;
            }

            const link = data.link || this.link;
            const viewName = this.getMetadata().get(['clientDefs', relationData.scope, 'modalViews', 'edit']) || 'views/modals/edit';

            this.notify('Loading...');
            this.createView('linkOneWithDetails', viewName, {
                scope: relationData.scope,
                fullFormDisabled: true,
                attributes: {
                    [relationData.field + 'Id']: this.model.id,
                    [relationData.field + 'Name']: this.getModelTitle(this.model)
                }
            }, view => {
                view.render();
                view.notify(false);
                this.listenToOnce(view, 'after:save', () => this.afterCreateRelated(link));
            });
        },

        afterCreateRelated: function (link) {
            this.model.trigger('updateRelationshipPanel', link);
            if (this.mode !== 'edit') {
                this.model.trigger('after:relate', link);
            }
        },

        actionEditRelated: function (data, evt) {
            const model = this.getModel(data, evt)
            const id = model.id;
            const scope = model.name;

            const viewName = this.getMetadata().get('clientDefs.' + scope + '.modalViews.edit') || 'views/modals/edit';

            this.notify('Loading...');
            this.createView('quickEdit', viewName, {
                scope: scope,
                id: id
            }, function (view) {
                view.once('after:render', function () {
                    Espo.Ui.notify(false);
                });
                view.render();
                view.once('after:save', function () {
                    this.collection.fetch();
                }, this);
            }.bind(this));
        },

        actionInheritRelated: function (data) {
            this.notify('Saving...');
            this.ajaxPostRequest(`${this.model.urlRoot}/${this.model.id}/inheritRelation`, {
                relationName: this.panelName,
                relationId: data.id,
            }).then(() => {
                this.notify('Saved', 'success');
                this.collection.get(data.id).trigger('after:save');
                this.collection.fetch();
            });
        },

        actionNotInheritRelated: function (data) {
            this.confirm({
                message: this.translate('notInheritRecordConfirmation', 'messages'),
                confirmText: this.translate('Not Inherit'),
            }, () => {
                this.notify('Saving...');
                this.ajaxPostRequest(`${this.model.urlRoot}/${this.model.id}/notInheritRelation`, {
                    relationName: this.panelName,
                    relationId: data.id,
                }).then(() => {
                    this.notify('Done', 'success');
                    this.collection.fetch();
                    if (this.mode !== 'edit') {
                        this.model.trigger('after:unrelate', this.link, this.defs);
                    }
                });
            });
        },

        getModel(data, evt) {
            if (data.cid) {
                return this.collection.get(data.cid)
            }
            return this.collection.get(data.id)
        },

        actionUnlinkRelated: function (data, evt) {
            const model = this.getModel(data, evt)
            let id = model.id;
            let scope = this.model.name;
            let link = this.link;
            let message = this.translate('unlinkRecordConfirmation', 'messages');

            const unlinkConfirm = this.getMetadata().get(`clientDefs.${scope}.relationshipPanels.${link}.unlinkConfirm`) || false;
            if (unlinkConfirm) {
                let parts = unlinkConfirm.split('.');
                message = this.translate(parts[2], parts[1], parts[0]);
            }

            this.confirm({
                message: message,
                confirmText: this.translate('Unlink')
            }, () => {
                this.notify('Unlinking...');

                let url = this.collection.url;

                let relationName = this.getMetadata().get(['entityDefs', this.model.urlRoot, 'links', this.panelName, 'relationName']);
                if (relationName) {
                    const relationModel = model.relationModel;
                    let relEntity = relationModel.name;
                    if (relEntity) {
                        let relId = relationModel.get('id');
                        if (relId) {
                            url = `${relEntity}/${relId}`;
                        }
                    }
                }

                let customUrl = this.getMetadata().get(`clientDefs.${this.model.name}.relationshipPanels.${link}.actions.unlinkRelated.url`);
                if (customUrl) {
                    url = customUrl.replace('{{id}}', id);
                }

                $.ajax({
                    url: url,
                    type: 'DELETE',
                    data: JSON.stringify({
                        id: id
                    }),
                    contentType: 'application/json',
                    success: () => {
                        this.notify('Unlinked', 'success');
                        this.collection.fetch();
                        if (this.mode !== 'edit') {
                            this.model.trigger('after:unrelate', this.link, this.defs);
                        }
                    },
                    error: () => {
                        this.notify('Error occurred', 'error');
                    },
                });
            });
        },

        actionRemoveRelated: function (data, evt) {
            const model = this.getModel(data, evt);

            let link = this.link;

            let message = 'Global.messages.removeRecordConfirmation';
            if (this.isHierarchical()) {
                message = 'Global.messages.removeRecordConfirmationHierarchically';
            }

            let scopeMessage = this.getMetadata().get(`clientDefs.${this.scope}.deleteConfirmation`);
            if (scopeMessage) {
                message = scopeMessage;
            }

            let parts = message.split('.');

            this.confirm({
                message: (this.translate(parts.pop(), parts.pop(), parts.pop())).replace('{{name}}', this.getModelTitle(model)),
                confirmText: this.translate('Remove')
            }, () => {
                this.notify('removing');

                let url = `${model.name}/${model.id}`;

                let customUrl = this.getMetadata().get(`clientDefs.${this.model.name}.relationshipPanels.${link}.actions.removeRelated.url`);
                if (customUrl) {
                    $.each(model.attributes || {}, (key, value) => {
                        customUrl = customUrl.replace(`{{${key}}}`, value);
                    });
                    url = customUrl;
                }

                $.ajax({
                    url: url,
                    type: 'DELETE',
                    data: JSON.stringify({
                        id: model.id
                    }),
                    contentType: 'application/json',
                    success: () => {
                        this.notify('Removed', 'success');
                        this.collection.fetch();
                        if (this.mode !== 'edit') {
                            this.model.trigger('after:unrelate', this.link, this.defs);
                        }
                    },
                    error: () => {
                        this.notify('Error occurred', 'error');
                    },
                });
            });
        },

        actionUniversalAction(data) {
            data = data || {};
            let id = data.id;
            let name = data.name;
            let parentScope = data['parentScope'];
            let relationName = data['relationName'];

            if (!id || !name || !parentScope) return;

            let model = null;

            if (this.collection) {
                model = this.collection.get(id);
            }

            if (!model) {
                return;
            }

            let actionDefs = this.getMetadata().get(['clientDefs', parentScope, 'relationshipPanels', relationName, 'actions', name]) || {};

            if (!actionDefs || !actionDefs.url) {
                return;
            }

            let runAction = () => {
                const data = { action: name, scope: model.name, id: id }
                if (model.relationModel) {
                    data.relationScope = model.relationModel.name;
                    data.relationId = model.relationModel.get('id');
                }

                let url = actionDefs.url;
                if (url) {
                    $.each(model.attributes || {}, (key, value) => {
                        url = url.replaceAll(`{{${key}}}`, value);
                    });
                }

                if (actionDefs.modalSelectEntity) {
                    let entityType = actionDefs.modalSelectEntity;
                    let selectedRecords = [];

                    $.each(model.attributes || {}, (key, value) => {
                        entityType = entityType.replace(`{{${key}}}`, value);
                    });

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
                        dialog.render(() => {
                            this.notify(false);
                        });

                        dialog.once('select', model => {
                            if (!Array.isArray(model)) {
                                model = [model];
                            }
                            model.forEach(m => {
                                selectedRecords.push({
                                    entityName: m.name,
                                    entityId: m.id
                                })
                            });

                            this.notify(this.translate('Loading...'));

                            if (actionDefs.modalSelectResultParam) {
                                data[actionDefs.modalSelectResultParam] = actionDefs.modalSelectMultiple
                                    ? selectedRecords.map(r => r.entityId)
                                    : selectedRecords[0]?.entityId;
                            } else {
                                data.selectedRecords = selectedRecords;
                            }
                            this.ajaxRequest(url, actionDefs.method || 'POST', JSON.stringify(data))
                                .then(response => {
                                    this.notify(this.translate('Done'), 'success');
                                    if (actionDefs.refresh) {
                                        this.trigger('refresh');
                                    }
                                });
                        });
                    });
                } else {
                    this.notify(this.translate('Loading...'));
                    this.ajaxRequest(url, actionDefs.method || 'POST', JSON.stringify(data))
                        .then(response => {
                            this.notify(this.translate('Done'), 'success');
                            if (actionDefs.refresh) {
                                this.trigger('refresh');
                            }
                        });
                }
            }

            if (actionDefs.confirm) {
                this.confirm({
                    message: this.translate(name, 'actionConfirms', parentScope),
                    confirmText: this.translate('Apply')
                }, function () {
                    runAction();
                }, this);
            } else {
                runAction();
            }
        },

        actionInheritAll: function (data) {
            this.confirm(this.translate('inheritAllConfirmation', 'messages'), function () {
                this.notify('Please wait...');
                $.ajax({
                    url: `${this.model.name}/${this.model.id}/inheritLink`,
                    type: 'POST',
                    data: JSON.stringify({
                        link: data.link,
                    }),
                }).done(function () {
                    this.notify(false);
                    this.notify('Linked', 'success');
                    this.collection.fetch();
                    this.model.trigger('after:relate', data.link);
                }.bind(this));
            }, this);
        },

        actionUnlinkAllRelated: function (data) {
            this.confirm(this.translate('unlinkAllConfirmation', 'messages'), function () {
                this.notify('Please wait...');

                const total = this.collection.total;
                const threshold = this.getConfig().get('maxMassUnlinkCount') || 20;
                const onDone = () => {
                    this.collection.fetch();
                    this.model.trigger('after:unrelate', this.link, this.defs);
                };

                if (total !== undefined && total < threshold) {
                    this.ajaxRequest(
                        'entityRelation?entityName=' + this.model.name + '&id=' + this.model.id + '&link=' + data.link + '&all=true',
                        'DELETE'
                    ).then(() => {
                        this.notify(false);
                        this.notify('Unlinked', 'success');
                        onDone();
                    });
                } else {
                    const foreignLink = this.model.defs?.links?.[data.link]?.foreign;
                    const foreignWhere = foreignLink
                        ? [{type: 'linkedWith', attribute: foreignLink, value: [this.model.id]}]
                        : [{type: 'isNotNull', attribute: 'id'}];
                    this.ajaxRequest('entityRelationBulkAsync', 'DELETE', JSON.stringify({
                        entityName: this.model.name,
                        link: data.link,
                        where: [{type: 'equals', attribute: 'id', value: this.model.id}],
                        foreignWhere: foreignWhere,
                    })).then(response => {
                        this.notify(false);
                        if (response.jobId) {
                            Espo.Ui.notify(this.translate('massActionDelegatedToJm'), 'success');
                        } else {
                            this.notify('Unlinked', 'success');
                        }
                        onDone();
                    });
                }
            }, this);
        },

        actionUpload(data) {
            const link = data.link;

            let createAttributes = this.options.createAttributes || {};

            if (this.model.name === 'Folder') {
                createAttributes.folderId = this.model.get('id');
                createAttributes.folderName = this.model.get('name');
            }

            if (this.model.name === 'FileType') {
                createAttributes.typeId = this.model.get('id');
                createAttributes.typeName = this.model.get('name');
            }

            if (this.model.name === 'Storage' && this.model.get('folderId')) {
                createAttributes.folderId = this.model.get('folderId');
                createAttributes.folderName = this.model.get('folderName');
            }

            if (this.getMetadata().get(['scopes', 'File', 'hasOwner'])) {
                createAttributes.ownerUserId = this.getUser().id;
                createAttributes.ownerUserName = this.getUser().get('name');
            }
            if (this.getMetadata().get(['scopes', 'File', 'hasAssignedUser'])) {
                createAttributes.assignedUserId = this.getUser().id;
                createAttributes.assignedUserName = this.getUser().get('name');
            }
            if (this.getMetadata().get(['scopes', 'File', 'hasTeam'])) {
                createAttributes.teamsIds = this.model.get('teamsIds') || null;
                createAttributes.teamsNames = this.model.get('teamsNames') || null;
            }

            createAttributes._uploadForEntityData = {
                scope: this.model.urlRoot,
                link: this.link
            }

            this.notify('Loading...');
            this.createView('upload', 'views/file/modals/upload', {
                scope: 'File',
                fullFormDisabled: true,
                layoutName: 'upload',
                multiUpload: true,
                attributes: createAttributes,
            }, view => {
                view.once('after:render', () => {
                    this.notify(false);
                });
                view.render();

                view.listenTo(view.model, 'after:file-upload', entity => {
                    this.ajaxPostRequest('entityRelation', { entityName: this.model.name, id: this.model.get('id'), link: link, ids: [entity.id] }).success(() => {
                        this.model.trigger('after:relate', link);
                        this.actionRefresh();
                    });
                });

                view.listenTo(view.model, 'after:file-delete', () => {
                    this.actionRefresh();
                });
            });

        },

    });
});

