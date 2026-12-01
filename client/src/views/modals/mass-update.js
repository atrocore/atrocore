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

Espo.define('views/modals/mass-update', 'views/modal', function (Dep) {

    return Dep.extend({

        cssName: 'mass-update',

        header: false,

        template: 'modals/mass-update',

        fullHeight: true,

        data: function () {
            return {
                scope: this.scope,
                fields: this.fields
            };
        },

        events: {
            'click button[data-action="update"]': function () {
                this.update();
            },
            'click .btn-select-field': function (e) {
                this.selectField();
            },
            'click .btn-select-attribute': function (e) {
                this.selectAttribute();
            },
            'click .btn-select-subtype-field': function (e) {
                this.selectSubtypeField();
            }
        },

        setup: function () {
            this.buttonList = [
                {
                    name: 'update',
                    label: 'Update',
                    style: 'danger',
                    disabled: true
                },
                {
                    name: 'cancel',
                    label: 'Cancel'
                },
                {
                    name: 'selectField',
                    label: 'Select Field',
                    className: 'btn-select-field'
                }
            ];

            this.scope = this.options.scope;
            this.ids = this.options.ids;
            this.where = this.getWhere();
            this.selectData = this.options.selectData;
            this.byWhere = this.options.byWhere;

            this.header = this.translate(this.scope, 'scopeNamesPlural') + ' &raquo ' + this.translate('Mass Update');

            if (this.getMetadata().get(`scopes.${this.scope}.hasAttribute`)) {
                this.buttonList.push({
                    name: 'selectAttribute',
                    label: 'Select Attribute',
                    className: 'btn-select-attribute'
                });
            }

            // a record is updated via its subtype, so the fields of the subtypes can be updated too
            if (this.getMetadata().get(`scopes.${this.scope}.hasSubtypeFields`)) {
                this.buttonList.push({
                    name: 'selectSubtypeField',
                    label: 'Select Subtype Field',
                    className: 'btn-select-subtype-field'
                });
            }

            this.getModelFactory().create(this.scope, function (model) {
                this.model = model;
                this.model.set({ ids: this.ids });
                let forbiddenFieldList = this.getAcl().getScopeForbiddenFieldList(this.scope) || [];

                this.fields = [];
                $.each((this.getMetadata().get(`entityDefs.${this.scope}.fields`) || {}), (field, row) => {
                    if (~forbiddenFieldList.indexOf(field)) return;
                    if (row.layoutMassUpdateDisabled) return;
                    if (row.massUpdateDisabled) return;
                    this.fields.push(field);
                });
                this.fields.sort()
            }.bind(this));

            this.fieldList = [];
        },

        selectField() {
            this.notify('Loading...');
            this.createView('dialog', 'views/modals/select-records', {
                scope: 'EntityField',
                multiple: true,
                createButton: false,
                massRelateEnabled: false,
                allowSelectAllResult: false,
                boolFilterList: [
                    "fieldsFilter",
                    "notLingual",
                    "massUpdatable"
                ],
                boolFilterData: {
                    fieldsFilter: {
                        entityId: this.scope
                    }
                }
            }, dialog => {
                dialog.render();
                this.notify(false);
                dialog.once('select', models => {
                    if (models.massRelate) {
                        models = dialog.collection.models;
                    }

                    this.notify('Loading...');
                    models.forEach(model => {
                        let name = model.get('code');
                        let type = model.get('type');
                        let label = this.translate(name, 'fields', this.scope);

                        if (['int', 'float', 'varchar'].includes(type) && this.model.getFieldParam(name, 'measureId')) {
                            label = this.translate('combined' + this.ucfirst(name), 'fields', this.scope);
                            this.model.defs['fields'][name]['view'] = `views/fields/unit-${type}`;
                        }

                        this.addField(name, label);

                        if (this.getMetadata().get(['entityDefs', this.scope, 'fields', name, 'isMultilang'])) {
                            $.each(this.getMetadata().get(`entityDefs.${this.scope}.fields`) || {}, (field, fieldDefs) => {
                                if (fieldDefs.multilangField === name) {
                                    this.addField(field, this.translate(field, 'fields', this.scope));
                                }

                                if ((fieldDefs.multilangField === name || field === name) && !this.isFieldForbidden(field)) {
                                    const statusField = field + 'TranslationStatus';
                                    if (this.getMetadata().get(`entityDefs.${this.scope}.fields.${statusField}`)) {
                                        this.addField(statusField, this.translate(statusField, 'fields', this.scope));
                                    }
                                }
                            })
                        }
                    })
                    this.notify(false);
                });
            });
        },

        selectAttribute() {
            this.notify('Loading...');
            this.createView('dialog', 'views/modals/select-records', {
                scope: 'Attribute',
                multiple: true,
                createButton: false,
                massRelateEnabled: false,
                allowSelectAllResult: false,
                boolFilterData: {
                    onlyForEntity: this.scope
                },
                boolFilterList: ['onlyForEntity', 'notCompositeType'],
            }, dialog => {
                dialog.render();
                this.notify(false);
                dialog.once('select', models => {
                    if (models.massRelate) {
                        models = dialog.collection.models;
                    }

                    let attributesIds = [];
                    models.forEach(model => {
                        attributesIds.push(model.get('id'));
                    });
                    this.notify('Loading...');
                    let data = {
                        attributesIds: attributesIds,
                        entityName: this.model.name
                    };
                    this.ajaxGetRequest('Attribute/attributesDefs', data).success(res => {
                        $.each(res, (name, defs) => {
                            if (!defs.layoutDetailDisabled) {
                                this.model.defs['fields'][name] = defs;
                                this.addField(name, defs.label);
                                if ((defs.multilangField || defs.isMultilang) && !this.isFieldForbidden(name)) {
                                    const statusField = name + 'TranslationStatus';
                                    if (res[statusField]) {
                                        this.model.defs['fields'][statusField] = res[statusField];
                                        this.addField(statusField, res[statusField].label);
                                    }
                                }
                            }
                        })
                    })
                    this.notify(false);
                });
            });
        },

        selectSubtypeField() {
            this.notify('Loading...');
            this.createView('dialog', 'views/modals/select-subtype-field', {
                entityName: this.scope,
                multiple: true,
                boolFilterList: ['notLingual', 'massUpdatable']
            }, this.onSubtypeFieldDialogCreated.bind(this));
        },

        onSubtypeFieldDialogCreated(dialog) {
            dialog.render();
            this.notify(false);
            dialog.once('add', this.addSubtypeFields, this);
            // the dialog stays a child of the modal until cleared
            dialog.once('add close', this.clearSubtypeFieldDialog, this);
        },

        clearSubtypeFieldDialog() {
            this.clearView('dialog');
        },

        /**
         * The dialog gives the fields named "<Subtype>_<field>", each one is applied only to the records of its
         * subtype. A multilingual field comes with its fields of the languages.
         */
        addSubtypeFields(items) {
            items.forEach(item => {
                const pos = item.name.indexOf('_');
                const subtype = item.name.substring(0, pos);
                const field = item.name.substring(pos + 1);

                this.addSubtypeField(subtype, field);

                if (this.getMetadata().get(['entityDefs', subtype, 'fields', field, 'isMultilang'])) {
                    $.each(this.getMetadata().get(['entityDefs', subtype, 'fields']) || {}, (name, fieldDefs) => {
                        if (fieldDefs.multilangField === field) {
                            this.addSubtypeField(subtype, name);
                        }
                    });
                }
            });
        },

        addSubtypeField(subtype, field) {
            const name = `${subtype}_${field}`;
            const defs = Espo.Utils.cloneDeep(this.getMetadata().get(['entityDefs', subtype, 'fields', field]) || {});
            if (!defs.type || defs.massUpdateDisabled) {
                return;
            }

            // the own view and the conditions of the field refer to the other fields of the subtype
            delete defs.view;
            delete defs.conditionalProperties;
            delete defs.required;
            delete defs.default;

            const linkEntity = this.getMetadata().get(['entityDefs', subtype, 'links', field, 'entity']);
            if (linkEntity && !defs.entity) {
                defs.entity = linkEntity;
            }

            if (['int', 'float', 'varchar'].includes(defs.type) && defs.measureId) {
                defs.view = `views/fields/unit-${defs.type}`;

                // the view of the value with the unit uses the unit field of the same name
                const unitDefs = Espo.Utils.cloneDeep(this.getMetadata().get(['entityDefs', subtype, 'fields', field + 'Unit']) || {});
                delete unitDefs.default;
                delete unitDefs.required;
                unitDefs.entity = 'Unit';
                this.model.defs['fields'][name + 'Unit'] = unitDefs;
            }

            this.model.defs['fields'][name] = defs;
            this.addField(name, this.translate(name, 'fields', this.scope));
        },

        isFieldForbidden(name) {
            return (this.getAcl().getScopeForbiddenFieldList(this.scope, 'edit') || []).includes(name);
        },

        addField(name, label) {
            if (this.fieldList.includes(name)) {
                return;
            }

            if (this.isFieldForbidden(name)) {
                return;
            }

            let cellHtml = `<div class="cell form-group col-sm-6" data-name="${name}"><div class="pull-right inline-actions"></div><label class="control-label">${label}</label><div class="field" data-name="${name}" /></div>`;
            let $container = this.$el.find('.fields-container');
            let $lastRow = $container.children('.row').last();
            if ($lastRow.length === 0 || $lastRow.children('.cell').length >= 2) {
                $lastRow = $('<div class="row"></div>');
                $container.append($lastRow);
            }
            $lastRow.append(cellHtml);

            let type = this.model.getFieldType(name);

            let viewName = this.model.getFieldParam(name, 'view') || this.model.getFieldParam(name, 'layoutDetailView') || this.getFieldManager().getViewName(type);

            this.createView(name, viewName, {
                model: this.model,
                el: this.getSelector() + ' .field[data-name="' + name + '"]',
                disableConditions: true,
                defs: {
                    name: name,
                    isMassUpdate: true
                },
                mode: 'edit'
            }, view => {
                this.fieldList.push(name);

                if (view.hasLockedControls() && !view.readOnly && !view.isLocked()) {
                    const lockedField = view.getLockedFieldName();
                    this.model.set('_lockedFields', {...(this.model.get('_lockedFields') || {}), [lockedField]: true});
                    view.setLockedMeta(lockedField, true);
                }

                view.render(() => {
                    this.initRemoveField(view);
                    this.enableButton('update');
                });
            });
        },

        initRemoveField(view) {
            const $cell = view.$el.parent();
            const $inlineActions = $cell.find('.inline-actions');
            $cell.find('.ph.ph-x').parent().remove();

            const $link = $(`<a href="javascript:" title="${this.translate('Cancel')}"><i class="ph ph-x"></i></a>`);

            $inlineActions.prepend($link);

            $link.on('click', () => {
                this.clearView(view);
                const $cell = this.$el.find('.cell[data-name="' + view.name + '"]');
                const $row = $cell.parent('.row');
                $cell.remove();
                if ($row.children('.cell').length === 0) {
                    $row.remove();
                }

                this.model.unset(view.name);

                let fieldList = [];
                this.fieldList.forEach(field => {
                    if (field !== view.name) {
                        fieldList.push(field);
                    }
                });
                this.fieldList = fieldList;

                if (this.fieldList.length === 0) {
                    this.disableButton('update');
                }
            });
        },

        actionUpdate: function () {
            let attributes = this.prepareData();
            this.model.set(attributes);
            if (!this.isValid()) {
                this.notify('Saving...');
                let toConfirm = false;
                $.each(attributes, (field, value) => {
                    if (value === '' || value === null) {
                        toConfirm = true;
                    }
                })

                if (toConfirm) {
                    this.confirm(this.translate('someFieldsEmptyOnMassUpdate', 'confirmations'), () => {
                        this.massUpdate(attributes);
                    });
                } else {
                    this.massUpdate(attributes);
                }
            } else {
                this.notify('Not valid', 'error');
                this.enableButton('update');
            }
        },

        ucfirst(val) {
            return String(val).charAt(0).toUpperCase() + String(val).slice(1);
        },

        massUpdate(attributes) {
            this.disableButton('update');
            const threshold = this.getConfig().get('massUpdateMaxCountWithoutJob') || 200;
            const isAsync = this.byWhere || !this.ids || this.ids.length > threshold;
            const url = isAsync ? 'entityMassUpdateAsync' : 'entityMassUpdate';
            $.ajax({
                url: url,
                type: 'PATCH',
                data: JSON.stringify({
                    entityName: this.scope,
                    values: attributes,
                    ids: this.ids || null,
                    where: (!this.ids || this.ids.length == 0) ? this.options.where : null,
                    selectData: (!this.ids || this.ids.length == 0) ? this.options.selectData : null,
                    byWhere: this.byWhere
                }),
                success: (result) => {
                    result.sync = !isAsync;
                    this.trigger('after:update', result);
                },
                error: () => {
                    this.notify('Error occurred', 'error');
                    this.enableButton('update');
                }
            });
        },

        prepareData() {
            const attributes = {};
            const attributeIds = []
            const lockedFields = {};

            this.fieldList.forEach(function (field) {
                var view = this.getView(field);
                _.extend(attributes, view.fetch());

                if (view.hasLockedControls() && view.isLocked()) {
                    lockedFields[view.getLockedFieldName()] = true;
                }

                const attributeId = this.model.defs.fields[field]?.attributeId
                if (attributeId && !attributeIds.includes(attributeId)) {
                    attributeIds.push(attributeId)
                }
            }.bind(this));

            // attribute should be created if they do not exist
            if (attributeIds.length) {
                attributes.__attributes = attributeIds
            }

            if (Object.keys(lockedFields).length) {
                attributes._lockedFields = lockedFields;
            }

            return attributes;
        },

        isValid() {
            var notValid = false;
            this.fieldList.forEach(function (field) {
                var view = this.getView(field);
                notValid = view.validate() || notValid;
            }.bind(this));

            return notValid;
        },

        getWhere() {
            let where = this.options.where;
            let cleanWhere = (where) => {
                where.forEach(wherePart => {
                    if (['in', 'notIn'].includes(wherePart['type'])) {
                        if ('value' in wherePart && !(wherePart['value'] ?? []).length) {
                            delete wherePart['value']
                        }
                    }

                    if (['and', 'or'].includes(wherePart['type']) && Array.isArray(wherePart['value'] ?? [])) {
                        cleanWhere(wherePart['value'] ?? [])
                    }
                })
            };
            cleanWhere(where);
            return where;
        }
    });
});
