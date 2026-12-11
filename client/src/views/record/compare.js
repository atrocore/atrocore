/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */


Espo.define('views/record/compare', ['view', 'views/record/list', 'collection'], function (Dep, ListView, Collection) {

    return Dep.extend({
        template: 'record/compare',

        panelDetailNavigation: null,

        fieldsPanelsView: 'views/record/compare/fields-panels',

        relationshipsPanelsView: 'views/record/compare/relationships-panels',

        panelNavigationView: 'views/record/compare/panel-navigation',

        overviewFilterView: 'views/modals/overview-filter',

        buttonList: [],

        fieldsArr: [],

        merging: false,

        selectedFilters: null,

        hideButtonPanel: false,

        hidePanelNavigation: false,

        disableModelFetch: true,

        // the comparison cannot be done without the data loaded by the entityCompare request, nothing is requested instead
        compareDataRequired: false,

        showOverlay: true,

        models: null,

        selectionModel: null,

        layoutData: null,

        inlineEditDisabled: false,

        recordActionView: false,

        showCompareHeaderCheckbox: false,

        events: {
            'change input[type="radio"][name="check-all"]': function (e) {
                e.stopPropagation();
                let id = e.currentTarget.value;
                $('input[type="radio"][data-id="' + id + '"]').prop('checked', true);
                this.model.trigger('select-model', id);
            },

            'change input.compare-header-checkbox': function (e) {
                e.stopPropagation();
                const id = e.currentTarget.dataset.id;
                if (e.currentTarget.checked) {
                    if (!this.checkedIds.includes(id)) {
                        this.checkedIds.push(id);
                    }
                } else {
                    this.checkedIds = this.checkedIds.filter(x => x !== id);
                }
                this.trigger('compare-check', this.checkedIds.slice());
            },

            'click a[data-action="openOverviewFilter"]': function () {
                this.openOverviewFilter();
            },

            'click a.action': function (e) {
                const $el = $(e.currentTarget);
                const name = $el.data('action');
                if (name) {
                    const functionName = 'action' + Espo.Utils.upperCaseFirst(name);
                    if (typeof this[functionName] === 'function') {
                        this[functionName]($(e.currentTarget).data(), e)
                    }
                }
            }
        },

        init() {
            Dep.prototype.init.call(this);
            this.nonComparableFields = this.getMetadata().get('scopes.' + this.scope + '.nonComparableFields') ?? [];
        },

        setup() {
            this.instanceComparison = this.options.instanceComparison ?? this.instanceComparison;
            this.merging = this.options.merging || this.merging;
            this.renderedPanels = [];
            this.checkedIds = [];
            this.hideButtonPanel = false;
            this.selectionModel = this.options.selectionModel || this.selectionModel;
            this.collection = this.options.collection;
            this.models = this.options.models || this.models;
            this.model = this.getModels().length ? this.getModels()[0] : null;
            this.scope = this.name = this.options.scope || this.model?.name;
            this.selectedFilters = this.selectedFilters || this.getStorage().get('compareFieldFilters', this.scope) || [];


            if (typeof this.options.inlineEditDisabled === 'boolean') {
                this.inlineEditDisabled = this.options.inlineEditDisabled;
            }

            this.wait(true);
            this.fetchCompareData(() => {
                this.setupFieldPanels();
                this.prepareFieldsData(() => {
                    // when the view is rendered by releasing the wait, its after render renders the panels
                    const rendered = this.isFullyRendered();
                    this.wait(false);
                    if (rendered) {
                        this.renderPanels();
                    }
                });
            });

            this.listenTo(this, 'switchToCompare', (dialog) => {
                this.setCompareMode();
            });

            this.listenTo(this, 'switchToMerge', (dialog) => {
                this.setMergeMode();
            });

            this.listenTo(this, 'cancel', (dialog) => {
                if (this.merging) {
                    this.setCompareMode();
                    return;
                }
                dialog.close();
            });

            this.listenTo(this, 'merge', (dialog) => {
                this.applyMerge(() => {
                    dialog.close()
                    if (this.options.mergeCallback) {
                        this.options.mergeCallback();
                    }
                });
            });

            this.listenTo(this, 'open-filter', () => {
                this.openOverviewFilter();
            });

            this.addToLanguageObservables();

            this.listenTo(this, 'change:disabled-languages', (value) => {
                this.getUser().set('disabledLanguages', value);
                this.layoutData = null;
                this.reRenderFieldsPanels();
            });
        },

        /**
         * The compared records and the data of all their relations are loaded with a single request, instead of one
         * request per record and relation. The comparison works the same way without it.
         */
        isCompareDataEnabled() {
            return !!this.options.compareDataEnabled
                && !this.instanceComparison
                && ['Base', 'Hierarchy'].includes(this.getMetadata().get(['scopes', this.scope, 'type']))
                && this.getModels().length > 0
                && (this.options.derivativeComparison || this.getModels().every(model => model.name === this.scope));
        },

        // the records to load, in the order of the models
        getCompareRecords() {
            return this.getModels().map(model => ({ entityName: model.name, id: model.id }));
        },

        /**
         * The records are loaded by the comparison itself when the opener only provides their ids.
         */
        loadCompareModels(done) {
            Promise.all(this.getModels().map(model => new Promise(resolve => {
                model.fetch({ success: resolve, error: resolve });
            }))).then(() => done());
        },

        fetchCompareData(callback) {
            this.compareData = null;

            const modelsLoaded = this.options.modelsLoaded !== false;

            const done = () => {
                // without the permission to merge the records, they are only compared
                if (!modelsLoaded && this.options.onCompareModelsLoaded?.() === false) {
                    this.merging = false;
                }
                callback();
            };

            const loadModels = () => modelsLoaded ? done() : this.loadCompareModels(done);

            if (!this.isCompareDataEnabled()) {
                loadModels();
                return;
            }

            this.prepareRelationshipPanels(panelList => {
                this.ajaxPostRequest('entityCompare', {
                    records: this.getCompareRecords(),
                    links: panelList.map(panel => panel.link)
                }).done(res => {
                    this.compareData = res.list || [];
                    if (!modelsLoaded || !this.disableModelFetch) {
                        // the records are not fetched one by one, the model of a version keeps the id of the version
                        this.compareData.forEach((item, key) => {
                            this.getModels()[key]?.set(item.versionId ? { ...item.record, id: item.versionId } : item.record, { silent: true });
                        });
                    }
                    done();
                }).fail(xhr => {
                    if (this.compareDataRequired) {
                        // the error is shown, there is nothing to compare
                        this.options.closeModal?.();
                        return;
                    }

                    // the records and the relations are requested one by one
                    xhr.errorIsHandled = true;
                    loadModels();
                });

                // requested after the data of the comparison, the browser runs only a few requests at once
                panelList.forEach(panel => {
                    this.getHelper().layoutManager.get(panel.scope, 'list', this.scope + '.' + panel.name, null, () => {});
                });
            });
        },

        setCompareMode() {
            if (this.merging) {
                let relationshipsPanels = this.getView('relationshipsPanels');
                this.merging = false;
                if (relationshipsPanels) {
                    relationshipsPanels.changeViewMode('detail');
                    relationshipsPanels.merging = false;
                    relationshipsPanels.reRender();
                }

                this.reRender();
                this.renderFieldsPanels();
                this.$el.find('div.compare-records').attr('data-mode', 'compare')
            }
        },

        setMergeMode() {
            if (!this.merging) {
                let relationshipsPanels = this.getView('relationshipsPanels');
                this.notify('Loading...')
                this.merging = true;
                if (relationshipsPanels) {
                    relationshipsPanels.merging = true;
                    relationshipsPanels.changeViewMode('edit');
                    relationshipsPanels.reRender();
                }

                this.reRender();
                this.renderFieldsPanels();

                this.$el.find('div.compare-records').attr('data-mode', 'merge')
            }
        },

        applyMerge(doneCallback) {
            let relationshipsPanels = this.getView('relationshipsPanels');
            if (!this.merging) {
                return;
            }

            this.notify('Loading...');

            let attributes = {};
            let relationshipData = {}


            for (const panel of this.fieldPanels) {
                let fieldsPanels = this.getView(panel.name);

                if (fieldsPanels.getUnresolvedFields().length > 0) {
                    this.notify(this.translate('resolveMergeConflictsBeforeMerging', 'messages'), 'error');
                    return;
                }

                if (fieldsPanels.validate()) {
                    this.notify(this.translate('fillEmptyFieldBeforeMerging', 'messages'), 'error');
                    return;
                }

                attributes = { ...attributes, ...fieldsPanels.fetch() };
            }

            $.each(attributes, (name, value) => {
                if (!this.model.defs['fields'][name]) {
                    return;
                }
                if (this.model.defs['fields'][name].attributeId) {
                    if (!attributes['__attributes']) {
                        attributes['__attributes'] = [this.model.defs['fields'][name].attributeId];
                    } else {
                        attributes['__attributes'].push(this.model.defs['fields'][name].attributeId);
                    }
                }
            });

            let buttons = this.getParentView().$el.find('.modal-footer button');

            if (relationshipsPanels) {
                relationshipData = relationshipsPanels.fetch();

                if (relationshipsPanels.validate()) {
                    this.notify(this.translate('fillEmptyFieldBeforeMerging', 'messages'), 'error');
                    return;
                }
            }

            let id = $('input[type="radio"][name="check-all"]:checked').val();
            buttons.addClass('disabled');
            this.handleRadioButtonsDisableState(true);
            $.ajax({
                url: this.getMergeUrl(),
                type: 'POST',
                selectionId: this.selectionModel?.id,
                data: JSON.stringify(this.getMergeData(id, attributes, relationshipData)),
                error: (xhr, status, error) => {
                    this.notify(false);
                    buttons.removeClass('disabled');
                    this.handleRadioButtonsDisableState(false);
                }
            }).done((result) => {
                this.notify(this.getMergeSuccessMessage(), 'success');
                this.trigger('merge-success', result);
                if (doneCallback) {
                    doneCallback(result);
                }
            });
        },

        getMergeUrl() {
            return 'entityMerge'
        },

        getMergeSuccessMessage() {
            return 'Merged';
        },

        getMergeData(targetId, attributes, relationshipData) {
            return {
                entityName: this.scope,
                attributes: {
                    input: attributes,
                    relationshipData: relationshipData
                },
                sourceIds: this.getModels().map(m => m.id),
            }
        },

        getOtherModelsForComparison(model) {
            return this.getModels().filter(model => model.id !== this.model.id);
        },

        setupFieldPanels() {
            this.fieldPanels = [{
                name: 'fieldsOverviews',
                title: this.translate('Fields'),
                hasLayoutEditor: true,
                filter: (field) => !field.attributeId
            }];

            this.putAttributesToModel();

            $.each((this.getConfig().get('referenceData')?.AttributePanel || {}), (code, panel) => {
                this.fieldPanels.push({
                    name: panel.id,
                    title: panel.name,
                    sortOrder: panel.sortOrder,
                    isAttributePanel: true,
                    filter: (field) => field.attributeId && field.attributePanelId === panel.id
                })

                this.fieldPanels.sort((a, b) => a.sortOrder < b.sortOrder ? -1 : 1);
            });

            this.originalFieldPanels = Espo.utils.cloneDeep(this.fieldPanels);
        },

        prepareFieldsData(callback) {
            this.fieldsArr = [];
            let modelCurrent = this.model;
            let modelOthers = this.getOtherModelsForComparison(this.model);

            let forbiddenList = this.getAcl().getScopeForbiddenFieldList(this.scope, 'read');

            let processFields = (fields) => {
                let forbiddenLangCode = this.getAcl().getForbiddenLanguageList('read') || [];

                for (const field of fields) {
                    if (forbiddenList.includes(field)) {
                        continue;
                    }

                    if (this.nonComparableFields.includes(field)) {
                        continue;
                    }

                    let fieldDef = this.model.defs.fields[field];

                    if (!fieldDef) {
                        continue;
                    }

                    if(fieldDef?.multilangLocale && forbiddenLangCode.includes(fieldDef?.multilangLocale)) {
                        continue;
                    }

                    const type = fieldDef['type'];

                    if ((!fieldDef['ignoreTypeForMerge'] && !this.isValidType(type, field))) {
                        continue;
                    }

                    if (!this.isAllowFieldUsingFilter(field, fieldDef, this.areEquals(modelCurrent, modelOthers, field, fieldDef))) {
                        continue;
                    }

                    if (this.merging && fieldDef['combinedField']) {
                        continue;
                    }

                    let forbiddenFieldList = this.getAcl().getScopeForbiddenFieldList(this.scope, 'read');

                    if (forbiddenFieldList.includes(field)) {
                        continue;
                    }

                    let fieldValueRows = [{
                        id: modelCurrent.id,
                        key: field + 'Current',
                        shouldNotCenter: ['text', 'wysiwyg', 'markdown'].includes(type) && !!modelCurrent.get(field),
                        class: 'current'
                    }];

                    modelOthers.forEach((element, index) => {
                        return fieldValueRows.push({
                            id: element.id,
                            key: field + 'Other' + index, index,
                            shouldNotCenter: ['text', 'wysiwyg', 'markdown'].includes(type) && !!element.get(field),
                            class: `other${index}`
                        })
                    });

                    this.fieldsArr.push({
                        field: field,
                        type: type,
                        label: fieldDef.detailViewLabel ?? fieldDef['label'] ?? this.translate(field, 'fields', this.scope),
                        fieldValueRows: fieldValueRows,
                        different: !this.areEquals(modelCurrent, modelOthers, field, fieldDef),
                        required: !!fieldDef['required'],
                        disabled: this.model.getFieldParam(field, 'readOnly') || field === 'id',
                        attributeId: fieldDef['attributeId'],
                        attributePanelId: fieldDef['attributePanelId'],
                        attributeGroup: fieldDef.attributeGroup,
                        sortOrder: fieldDef.sortOrder,
                        sortOrderInAttributeGroup: fieldDef.sortOrderInAttributeGroup ?? 0,
                        inlineEditDisabled: this.inlineEditDisabled
                    });
                }


                this.fieldPanels = this.originalFieldPanels.filter(panel => this.fieldsArr.filter(panel.filter).length > 0);
            }

            let addAllModelAttributes = (fields) => {
                let addedFields = new Set(fields);
                let userLanguages = this.getUserLanguages();

                this.getModels().forEach(model => {
                    let attributesDefs = model.get('attributesDefs') || {};
                    $.each(attributesDefs, (name, defs) => {
                        if (defs.layoutDetailDisabled || defs.compositedField || defs.multilangField) {
                            return;
                        }
                        if (defs.isMultilang) {
                            userLanguages.forEach(code => {
                                let fieldName = name + code;
                                if (!addedFields.has(fieldName) && attributesDefs[fieldName]) {
                                    fields.push(fieldName);
                                    addedFields.add(fieldName);
                                }
                            });
                            return;
                        }
                        if (!addedFields.has(name)) {
                            fields.push(name);
                            addedFields.add(name);
                        }
                    });
                });
            };

            if (this.layoutData) {
                let fields = this.layoutData.layout.map(row => row.name);
                if (!this.layoutData.layout.some(row => row.attributeId)) {
                    addAllModelAttributes(fields);
                }
                processFields(fields);
                if (callback) {
                    callback();
                }
            } else {
                this.getHelper().layoutManager.get(this.scope, 'selection', null, null, data => {
                    this.layoutData = data;
                    let fields = []
                    let hasAttributeInLayout = this.layoutData.layout.some(fieldData => fieldData.attributeId);

                    for (const fieldData of this.layoutData.layout) {
                        fields.push(fieldData.name);
                        if (fieldData.attributeId) {
                            this.getModels().forEach(model => {
                                model.defs.fields[fieldData.name] = fieldData.fieldDefs;
                                model.defs.fields[fieldData.name].disableAttributeRemove = true;
                            });
                        }
                    }

                    if (!hasAttributeInLayout) {
                        addAllModelAttributes(fields);
                    }

                    processFields(fields);

                    if (callback) {
                        callback();
                    }
                });
            }

        },

        renderFieldsPanels() {
            this.renderedPanels = this.renderedPanels.filter(panel => !this.fieldPanels.map(f => f.name).includes(panel));
            let count = 0;
            this.fieldPanels.forEach((panel, index) => {
                let fieldList = this.fieldsArr.filter(panel.filter);
                fieldList.sort((a, b) => a.sortOrder < b.sortOrder ? -1 : 1);
                let fieldListByGroup = {};
                fieldList.forEach((field) => {
                    let id = field.attributeGroup?.id ?? 'no-group'
                    if (!fieldListByGroup[id]) {
                        fieldListByGroup[id] = {
                            id: id,
                            name: field.attributeGroup?.name,
                            isInGroup: id !== 'no-group',
                            rowLength: this.getModels().length + 1,
                            mergeRowLength: this.getModels().length * 2 + 1,
                            fieldListInGroup: [],
                            sortOrder: field.attributeGroup?.sortOrder ?? -1,
                        };
                    }
                    fieldListByGroup[id].fieldListInGroup.push(field);
                });

                fieldListByGroup = Object.values(fieldListByGroup).sort((a, b) => a.sortOrder < b.sortOrder ? -1 : 1);
                for (let fieldListGroup of fieldListByGroup) {
                    if (fieldListGroup.isInGroup) {
                        fieldListGroup.fieldListInGroup.sort((a, b) => a.sortOrderInAttributeGroup < b.sortOrderInAttributeGroup ? -1 : 1);
                    }
                }

                this.createView(panel.name, this.fieldsPanelsView, {
                    panelTitle: panel.title,
                    scope: this.scope,
                    model: this.model,
                    fieldList: fieldListByGroup,
                    instances: this.instances,
                    columns: this.buildComparisonTableHeaderColumn(),
                    instanceComparison: this.instanceComparison,
                    derivativeComparison: this.options.derivativeComparison,
                    models: this.getModels(),
                    defaultModelId: this.getDefaultModelId(),
                    getDefaultModelIdForField: (field) => this.getDefaultModelIdForField(field),
                    isModelDisabled: model => this.isModelDisabled(model),
                    merging: this.merging,
                    hideCheckAll: index !== 0,
                    hasLayoutEditor: !!panel.hasLayoutEditor,
                    el: `${this.options.el} tbody[data-name="${panel.name}"]`
                }, view => {
                    this.listenTo(view, 'data:change', fieldDefs => {
                        this.prepareFieldsData();

                        for (let el of this.fieldsArr) {
                            if (fieldDefs.field === el.field) {
                                if (el.different) {
                                    this.$el.find(`tr[data-field="${el.field}"]`).addClass('danger');
                                } else {
                                    this.$el.find(`tr[data-field="${el.field}"]`).removeClass('danger');
                                }
                                break;
                            }
                        }
                    });

                    view.render(() => {
                        count++;
                        if (count === this.fieldPanels.length) {
                            // the fields can be selected without waiting for the relationship panels
                            this.handleRadioButtonsDisableState(false);
                            this.trigger('all-fields-panel-rendered')
                        }
                        this.handlePanelRendering(panel.name);
                        this.trigger('after:fields-panel-rendered', panel.name);
                        this.createView('layoutConfiguratorSelection', "views/record/layout-configurator", {
                            scope: this.scope,
                            viewType: 'selection',
                            layoutData: this.layoutData,
                            alignRight: true,
                            el: this.options.el + ` .panel-title .layout-editor-container`,
                        }, (view) => {
                            view.render()
                            view.on("refresh", () => this.trigger('layout-refreshed'));
                        });
                    });

                }, true);
            });
        },

        getDefaultModelId() {
            return this.getModels()[0].id;
        },

        /**
         * Per-field default model id for merge mode. Returns null when there is no default
         * (e.g. a conflict that must be explicitly resolved by the user) - no column is
         * pre-selected in that case. Falls back to the single whole-column default so every
         * other consumer of this generic compare view is unaffected.
         */
        getDefaultModelIdForField(field) {
            return this.getDefaultModelId();
        },

        isModelDisabled(model) {
            return false;
        },

        renderRelationshipsPanels() {
            if (this.isComparisonAcrossScopes()) {
                this.handlePanelRendering('relationshipsPanels');
                return;
            }

            this.prepareRelationshipPanels((panelList) => {
                if (panelList.length === 0) {
                    this.handlePanelRendering('relationshipsPanels');
                    return;
                }

                panelList.forEach(panel => {
                    this.$el.find('table').append(`<tbody class="panel-${panel.name}" id="panel-${panel.name}" data-name="${panel.name}"></tbody>`)
                })

                this.renderedPanels = this.renderedPanels.filter(panel => panel !== 'relationshipsPanels');

                this.notify('Loading...');
                this.createView('relationshipsPanels', this.relationshipsPanelsView, {
                    scope: this.scope,
                    model: this.model,
                    relationshipsPanels: panelList,
                    collection: this.collection,
                    models: this.getModels(),
                    distantModels: this.getDistantModels(),
                    instanceComparison: this.instanceComparison,
                    derivativeComparison: this.options.derivativeComparison,
                    columns: this.buildComparisonTableHeaderColumn(),
                    versionModel: this.options.versionModel,
                    merging: this.merging,
                    selectedFilters: this.selectedFilters,
                    compareData: this.compareData ?? null
                }, view => {

                    this.listenTo(view, 'all-panels-rendered', () => {
                        this.handlePanelRendering('relationshipsPanels');
                        this.trigger('after:relationship-panels-render')
                    });

                    view.render();

                }, true);
            });
        },

        prepareRelationshipPanels(callback) {
            if (this.isComparisonAcrossScopes()) {
                return [];
            }

            let processLinks = (links) => {
                let relationshipsPanels = [];

                for (let link of links) {

                    if (!this.isLinkEnabled(this.model, link) || this.nonComparableFields.includes(link) ||
                        !this.isComparableLink(link)) {
                        continue;
                    }

                    let relationDefs = this.getMetadata().get(['entityDefs', this.scope, 'links', link]) ?? {};
                    let relationScope = relationDefs['entity'];

                    if (!this.getAcl().check(relationScope, 'read')) {
                        continue;
                    }

                    let inverseRelationType = this.getMetadata().get(['entityDefs', relationScope, 'links', relationDefs['foreign'], 'type']);

                    let relationName = relationDefs['relationName'];

                    if (relationName) {
                        relationName = relationName.charAt(0).toUpperCase() + relationName.slice(1);
                        if (!this.getAcl().check(relationName, 'read')) {
                            continue;
                        }
                    }

                    let title = this.translate(link, 'fields', this.scope);

                    let panelData = {
                        label: title,
                        title: title,
                        scope: relationScope,
                        name: link,
                        type: relationDefs['type'],
                        inverseType: inverseRelationType,
                        foreign: relationDefs['foreign'],
                        relationName: relationName,
                        defs: {},
                        link: link
                    };

                    relationshipsPanels.push(panelData);
                }

                return relationshipsPanels;
            };

            if (this.relationLayoutData) {
                let links = this.relationLayoutData.layout.map(row => row.name);
                processLinks(links);
                let list = processLinks(links);
                if (callback) {
                    callback(list);
                }
            } else {
                this.getHelper().layoutManager.get(this.scope, 'selectionRelations', null, null, data => {
                    this.relationLayoutData = data;
                    let links = data.layout.map(row => row.name);
                    let list = processLinks(links);
                    if (callback) {
                        callback(list);
                    }
                });
            }
        },

        data() {
            let column = this.buildComparisonTableHeaderColumn()
            return {
                fieldPanels: this.originalFieldPanels,
                columns: column,
                columnLength: column.length,
                scope: this.scope,
                id: this.getId(),
                merging: this.merging,
                hideButtonPanel: this.hideButtonPanel,
                showOverlay: this.showOverlay,
                overlayLogo: this.getFavicon(),
                hasRecordAction: !!this.recordActionView,
                showCompareHeaderCheckbox: !!this.showCompareHeaderCheckbox,
                additionalHeaderHtml: this.getAdditionalHeaderHtml()
            };
        },

        getAdditionalHeaderHtml() {
            return '';
        },

        actionReset() {
            this.confirm(this.translate('confirmation', 'messages'), function () {

            }, this);
        },

        renderActionsContainer: function (container) {
            if (!container) {
                return;
            }

            const component = new Svelte.ListToolbar({
                target: container,
                props: {
                    scope: this.itemScope || this.scope,
                    selected: this.checkedIds.slice(),
                    massActions: this.getCompareMassActions(),
                    massActionStyle: 'primary',
                    isRelationship: true,
                    executeMassAction: (action, data) => {
                        this.executeCompareMassAction(action, data);
                    }
                }
            });

            this.listenTo(this, 'compare-check', (ids) => {
                component.$set({
                    selected: ids,
                    massActions: this.getCompareMassActions(),
                });
            });

            return component;
        },

        getCompareMassActions: function () {
            return [];
        },

        executeCompareMassAction: function (action, data) {
            const method = 'massAction' + Espo.Utils.upperCaseFirst(action);

            const scope = this.itemScope || this.scope;
            const items = this.getModels()
                .filter(m => this.checkedIds.includes(m.id))
                .map(m => m.item || m);

            const collection = new Collection();
            collection.name = scope;
            collection.url = scope;
            items.forEach(item => collection.add(item));

            const clone = Espo.Utils.clone(this);
            Object.setPrototypeOf(clone, ListView.prototype);
            clone.scope = scope;
            clone.entityType = scope;
            clone.collection = collection;
            clone.checkedList = items.map(m => m.id);
            clone.allResultIsChecked = false;
            clone.getModel = function (d) {
                if (d && d.cid) {
                    return this.collection.get(d.cid);
                }
                return this.collection.get(d && d.id);
            };

            if (typeof ListView.prototype[method] === 'function') {
                ListView.prototype[method].call(clone, data);
            } else {
                ListView.prototype.massAction.call(clone, action);
            }
        },

        areEquals(current, others, field, fieldDef) {
            current = current.clone();
            others = others.map(o => o.clone());
            let result = false;
            if (fieldDef['type'] === 'linkMultiple') {
                const fieldId = field + 'Ids';

                if (
                    (current.get(fieldId) && current.get(fieldId).length === 0)
                    && others.map(other => (other.get(fieldId) && other.get(fieldId).length === 0)).reduce((prev, curr) => prev && curr, true)) {
                    return true;
                }

                result = true;
                for (const other of others) {
                    result = result && current.get(fieldId)?.sort()?.toString() === other.get(fieldId)?.sort()?.toString();
                }
                return result
            }

            if (fieldDef['type'] === 'jsonArray' || this.getMetadata().get(['fields', fieldDef['type'], 'fieldDefs', 'type']) === 'jsonArray') {
                current.get(field)?.sort();
                others.forEach(o => o.get(field)?.sort());
            }

            if (['rangeFloat', 'rangeInt'].includes(fieldDef['type'])) {
                let result = this.areEquals(current, others, field + 'From', this.model.defs.fields[field + 'From'])
                    && this.areEquals(current, others, field + 'To', this.model.defs.fields[field + 'To']);

                if (fieldDef['measureId']) {
                    if (current.get(field + 'Unit') === "") {
                        current.set(field + 'Unit', null)
                    }
                    others.forEach(o => {
                        if (o.get(field + 'Unit') === "") {
                            o.set(field + 'Unit', null)
                        }
                    });
                    result = result && this.areEquals(current, others, field + 'Unit', this.model.defs.fields[field + 'Unit']);
                }

                return result;
            }

            if (fieldDef['combinedField']) {
                let mainField = fieldDef['mainField'];
                let mainFieldDef = this.model.defs.fields[mainField];

                if (fieldDef['measureId']){
                    let unitIdField = mainField + 'Unit'
                    let unitFieldDef = this.model.defs.fields[unitIdField];
                    if (!this.areEquals(current, others, unitIdField, unitFieldDef)){
                        return false
                    }
                }

                if (fieldDef['prefixEnabled']){
                    let prefixField = mainField + 'Prefix';
                    let prefixFieldDef = this.model.defs.fields[prefixField];
                    if (!this.areEquals(current, others, prefixField, prefixFieldDef)){
                        return false
                    }
                }


                if (mainField !== field) {
                    return this.areEquals(current, others, mainField, mainFieldDef);
                }
            }

            if (['link', 'file'].includes(fieldDef['type'])) {
                const fieldId = field + 'Id';
                const fieldName = field + 'Name'
                result = true;

                for (const other of others) {
                    result = result && current.get(fieldId) === other.get(fieldId) && current.get(fieldName) === other.get(fieldName);
                }

                return result;
            }

            result = true;
            for (const other of others) {
                result = result && current.get(field)?.toString() === other.get(field)?.toString();
            }

            return result;

        },

        actionDetailsComparison(data) {
            this.notify('Loading...');
            this.getModelFactory().create(data.scope, (model) => {
                model.id = data.id;
                this.listenToOnce(model, 'sync', function () {
                    let view = this.getMetadata().get(['clientDefs', data.scope, 'modalViews', 'compare']) || 'views/modals/compare'
                    this.createView('dialog', view, {
                        "model": model,
                        "scope": data.scope,
                        "mode": "details",
                    }, function (dialog) {
                        dialog.render();
                        this.notify(false)
                    })
                }, this);
                model.fetch({ main: true });
            });
        },

        buildComparisonTableHeaderColumn() {
            let columns = [];

            const model = this.getModels()[0];
            const nameField = model.nameField && model.hasField(model.nameField) ? model.nameField : 'id';
            columns.push({
                name: this.translate(nameField, 'fields'),
                isFirst: true,
            });

            this.getModels().forEach((model) => {
                let hasName = model.hasField(model.nameField)
                const name = hasName ? (this.getModelTitle(model) ?? 'None') : model.get('id')

                return columns.push({
                    id: model.id,
                    entityType: model.name,
                    selectionItemId: model.get('_selectionItemId'),
                    action: model.id + 'Action',
                    label: this.getModelTitle(model) ?? model.get('id'),
                    name: `<a href="#/${model.name}/view/${model.id}"  title="${name}" target="_blank"> ${name} </a>`,
                });
            });

            return columns;
        },

        isValidType(type, field) {
            if (this.merging && !this.getFieldManager().isMergeable(type)) {
                return false;
            }
            return type && !['composite'].includes(type);
        },

        isAllowFieldUsingFilter(field, fieldDef, equalValueForModels) {
            let fields = this.getFieldManager().getActualAttributeList(this.model.getFieldType(field), field);

            if (fieldDef['combinedField']) {
                let mainField = fieldDef['mainField'];
                fields = [mainField];

                if (fieldDef['measureId']) {
                    fields.push(mainField + 'UnitId')
                }
                if (fieldDef['prefixEnabled']) {
                    fields.push(mainField + 'PrefixId')
                }
            }

            let fieldValues = fields.map(field => this.model.get(field));


            for (const filter of this.selectedFilters) {
                let success = true;

                switch (filter) {
                    case 'filled':
                        success = !equalValueForModels || !fieldValues.every(value => this.isEmptyValue(value))
                        break;
                    case 'empty':
                        success = fieldValues.every(value => this.isEmptyValue(value)) && equalValueForModels
                        break;
                    case 'optional':
                        success = !this.model.getFieldParam(field, 'required')
                        break
                    case 'required':
                        success = this.model.getFieldParam(field, 'required')
                        break;
                    case 'withDifferences':
                        success = !equalValueForModels;
                        break;
                }

                if (!success) {
                    return false;
                }
            }

            return true;
        },

        isUniLingualField(name, fieldLanguage) {
            return !(this.model.getFieldParam(name, 'isMultilang') || fieldLanguage !== null);
        },

        isLinkEnabled(model, name) {
            return !model.getLinkParam(name, 'disabled') && !model.getLinkParam(name, 'layoutRelationshipsDisabled');
        },

        isComparableLink(link) {
            let relationDefs = this.getMetadata().get(['entityDefs', this.scope, 'links', link]) ?? {};

            if (relationDefs['isAssociateRelation']) {
                return true;
            }

            let relationScope = relationDefs['entity'];

            let inverseRelationType = this.getMetadata().get(['entityDefs', relationScope, 'links', relationDefs['foreign'], 'type']);

            return inverseRelationType === relationDefs['type'] && relationDefs['type'] === 'hasMany';
        },

        isEmptyValue(value) {
            return value === undefined || value === null || value === '' || (Array.isArray(value) && !value.length);
        },

        handlePanelRendering: function (name) {
            if (!this.renderedPanels.includes(name)) {
                this.renderedPanels.push(name);
            }

            if (this.renderedPanels.length === this.fieldPanels.length && this.options.hideLoaderOnFieldsLoaded) {
                this.$el.find('.overlay').addClass('hidden');
            }

            if (this.renderedPanels.length === this.fieldPanels.length + 1) {
                this.handleRadioButtonsDisableState(false);
                this.trigger('all-panels-rendered');
                this.notify(false);
                this.$el.find('.overlay').addClass('hidden');
            }
        },

        handleRadioButtonsDisableState(state) {
            let self = this;
            this.$el.find('input[type="radio"]').each(function () {
                let fieldData = self.fieldsArr.find(el => el.field === $(this).attr('name'));
                if (fieldData && fieldData.disabled) {
                    $(this).prop('disabled', true);
                } else {
                    $(this).prop('disabled', state)
                }
            });
        },

        getId() {
            return this.simpleHash(JSON.stringify(this.getModels().map(m => m.id)));
        },

        getModels() {
            return this.models ?? this.collection.models ?? [];
        },

        isComparisonAcrossScopes() {
            let scope = null;
            for (const model of this.getModels()) {
                if (scope === null) {
                    scope = model.name;
                }
                if (scope !== model.name) {
                    return true;
                }
            }
        },

        getDistantModels() {
            return null;
        },

        renderPanelNavigationView() {
            if (this.hidePanelNavigation) {
                return;
            }

            this.prepareRelationshipPanels(panelList => {
                panelList = this.getPanelWithFields().concat(panelList);

                if (this.anchorNavigation !== null) {
                    try {
                        this.anchorNavigation.$destroy();
                    } catch (e) {

                    }
                }

                let anchorContainer = this.getParentView().$el.find('.anchor-nav-container');
                if (!anchorContainer.length) {
                    let id = Math.floor(Math.random() * 10000);
                    anchorContainer = $(`<div class="anchor-nav-container" style="width: 100%;padding-top: 10px;position:sticky;left: 0;top: 0;z-index: 100;background: white"></div>`)
                    this.getParentView().$el.find('.modal-body').prepend(anchorContainer)
                }

                // only the last call builds the navigation, so it is never shown twice
                clearTimeout(this.anchorNavigationTimeout);
                this.anchorNavigationTimeout = setTimeout(() => {
                    if (this.anchorNavigation) {
                        try {
                            this.anchorNavigation.$destroy();
                        } catch (e) {

                        }
                    }
                    anchorContainer.empty();

                    this.anchorNavigation = new Svelte.AnchorNavigation({
                        target: anchorContainer.get(0),
                        props: {
                            items: panelList,
                            hasLayoutEditor: true,
                            afterOnMount: () => {
                                this.createLayoutConfigurator();
                                this.getParentView().$el.find('.modal-body').get(0)?.style.setProperty('--compare-anchor-nav-height', anchorContainer.outerHeight() + 'px');
                            },
                            scrollCallback: (name) => {
                                let panel = this.$el.find(`tbody[data-name="${name}"]`);
                                if (panel.size() > 0) {
                                    panel = panel.get(0);
                                    let content = this.getParentView().$el.find('.modal-body').get(0);
                                    const panelOffset = panel.getBoundingClientRect().top + content.scrollTop - content.getBoundingClientRect().top;
                                    const headerHeight = anchorContainer.outerHeight() + (this.$el.find('.compare-panel table > thead').outerHeight() || 0);
                                    content.scrollTo({
                                        top: panelOffset - headerHeight,
                                        behavior: "smooth"
                                    });
                                }
                            }
                        }
                    });
                }, 100)
            })
        },

        createLayoutConfigurator(selector = null) {
            this.createView('layoutConfigurator', "views/record/layout-configurator", {
                scope: this.scope,
                viewType: 'selectionRelations',
                layoutData: this.layoutData || {},
                el: selector || '.anchor-nav-container .panel-navigation .layout-editor-container',
            }, (view) => {
                view.render();
                view.on("refresh", () => this.trigger('layout-refreshed'));
            })
        },

        reRenderFieldsPanels() {
            this.notify('Loading...');

            this.prepareFieldsData(() => {
                this.renderFieldsPanels();
                this.toggleFieldPanels();
                this.renderPanelNavigationView();
            });

            if (this.merging) {
                this.handleRadioButtonsDisableState(false)
            }
        },

        afterRender() {
            Dep.prototype.afterRender.call(this);
            $('.compare-content-filter-container').remove()
            if (this.getParentView()) {
                const filterButton = $('<div class="compare-content-filter-container" style="display: inline-block;margin-left: 10px"><div></div></div>');
                this.getParentView().$el.find('.modal-footer').append(filterButton);
                new Svelte.FieldStateFilter({
                    target: filterButton.children().get(0),
                    props: {
                        scope: this.scope,
                        storageKey: 'compareFieldFilters',
                        allFilters: ['filled', 'empty', 'optional', 'required', 'withDifferences'],
                        onExecute: (evt, selectedFilters) => {
                            this.selectedFilters = selectedFilters;
                            this.model.trigger('overview-filters-changed', this.selectedFilters);
                            this.reRenderFieldsPanels();
                            this.notify(false)
                        },
                        style: 'padding-bottom: 0 !important;'
                    }
                });
            }

            this.renderPanels();
        },

        renderPanels() {
            this.notify('Loading...');
            this.renderedPanels = [];

            this.renderFieldsPanels();
            this.renderPanelNavigationView();
            this.renderRelationshipsPanels();
            this.toggleFieldPanels();
        },

        getModelsForAttributes() {

            return [...this.getModels(), this.model].filter((model) => {
                return this.getMetadata().get(`scopes.${model.name}.hasAttribute`);
            });
        },

        putAttributesToModel() {
            let hasAttributeValues = false;

            let models = this.getModelsForAttributes();

            if (models.length === 0) {
                return;
            }

            models.forEach(model => {
                // the records are loaded with the data of the comparison
                if (!this.disableModelFetch && !this.compareData) {
                    model.fetch({ async: false })
                }
                $.each(model.defs.fields, (name, defs) => {
                    if (defs.attributeId) {
                        delete this.model.defs.fields[name];
                    }
                })
            });
            models.forEach(model => {
                let attributesDefs = model.get('attributesDefs') || {};

                // prepare composited attributes
                $.each(attributesDefs, (name, defs) => {
                    if (defs.type === 'composite') {
                        (defs.childrenIds || []).forEach(attributeId => {
                            $.each(attributesDefs, (name1, defs1) => {
                                if (defs1.attributeId === attributeId) {
                                    attributesDefs[name1]['compositedField'] = true;
                                }
                            });
                        })
                    }
                });

                models.forEach(model => {
                    $.each(attributesDefs, (name, defs) => {
                        hasAttributeValues = true;
                        if (!model.defs['fields'][name]) {
                            model.defs['fields'][name] = defs;
                        }
                    });
                });
            });
            return hasAttributeValues;
        },

        getPanelWithFields() {
            return this.originalFieldPanels.filter(panel => this.fieldsArr.filter(panel.filter).length > 0)
        },

        toggleFieldPanels() {
            this.originalFieldPanels.forEach(panel => {
                let view = $(`${this.options.el} [data-name="${panel.name}"]`)
                if (this.fieldsArr.filter(panel.filter).length > 0) {
                    view.show();
                } else {
                    view.hide();
                }
            })
        },

        getUserLanguages() {
            const user = this.getUser();
            let disabledLanguages = user.get('disabledLanguages') || [];
            let userLocale = this.getConfig().get('locales')[user.get('localeId')];
            if (!userLocale) {
                userLocale = this.getConfig().get('locales')[this.getConfig().get('locale')];
            }

            const systemLanguages = this.getConfig().get('inputLanguageList').slice();
            let mainLocaleCode = '';
            for (const [code, language] of Object.entries(this.getConfig().get('referenceData').Language ?? {})) {
                if (language.role === 'main') {
                    mainLocaleCode = code;
                }
            }

            systemLanguages.push(mainLocaleCode);
            let languages = systemLanguages.filter(item => disabledLanguages.indexOf(item) === -1);

            if (userLocale && systemLanguages.includes(userLocale.language)) {
                languages.unshift(userLocale.language);
            } else {
                languages.unshift(mainLocaleCode);
            }

            languages = languages.filter((item, index) => languages.indexOf(item) === index);
            const result = [];
            languages.forEach(code => {
                if (systemLanguages.includes(code)) {
                    if (code === mainLocaleCode) {
                        result.push('');
                    } else {
                        result.push(code.split('_').map(part => Espo.utils.upperCaseFirst(part.toLowerCase())).join(''));
                    }
                }
            });

            if (result.length === 0) {
                result.push('');
            }

            const activeSuffixes = new Set();

            for (const model of this.getModels()) {
                if (!this.getMetadata().get(['scopes', model.name, 'hasActiveLanguages'])) {
                    return result;
                }
                const activeLanguages = model.get('activeLanguages');
                if (!activeLanguages || activeLanguages.length === 0) {
                    return result;
                }
                activeLanguages.forEach(code => {
                    if (code === mainLocaleCode) {
                        activeSuffixes.add('');
                    } else {
                        activeSuffixes.add(code.split('_').map(part => Espo.utils.upperCaseFirst(part.toLowerCase())).join(''));
                    }
                });
            }

            if (activeSuffixes.size > 0) {
                const filtered = result.filter(suffix => activeSuffixes.has(suffix));
                return filtered.length > 0 ? filtered : [''];
            }

            return result;
        },

        remove(dontEmpty) {
            clearTimeout(this.anchorNavigationTimeout);
            if (this.anchorNavigation !== null) {
                try {
                    this.anchorNavigation.$destroy();
                } catch (e) {

                }
            }
            Dep.prototype.remove.call(this, dontEmpty);
        },

        isPanelsLoading() {
            return this.renderedPanels.length < this.fieldPanels.length + 1;
        },

        showLoader() {
            this.$el.find('.overlay').removeClass('hidden');
        },
    });
});