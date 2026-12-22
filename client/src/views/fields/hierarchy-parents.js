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

Espo.define('views/fields/hierarchy-parents', 'views/fields/link-multiple',
    Dep => Dep.extend({

        setup() {
            Dep.prototype.setup.call(this);

            if (this.model.isNew() && this.getMetadata().get(['scopes', this.model.name, 'fieldValueInheritance'])) {
                this.listenTo(this.model, 'change:parentsIds', () => {
                    const parentsIds = this.model.get('parentsIds') || [];
                    if (parentsIds.length === 1) {
                        this.loadParentData(parentsIds[0]);
                    }
                });
            }
        },

        loadParentData(parentId) {
            setTimeout(() => {
                let scope = this.model.urlRoot;

                let nonInheritedFields = ['parentsIds', 'parentId'];
                (this.getMetadata().get('app.nonInheritedFields') || []).forEach(field => {
                    this.pushFieldViaType(scope, field, nonInheritedFields);
                });
                (this.getMetadata().get(['scopes', scope, 'mandatoryUnInheritedFields']) || []).forEach(field => {
                    this.pushFieldViaType(scope, field, nonInheritedFields);
                });
                $.each((this.getMetadata().get(`entityDefs.${scope}.fields`) || {}), (field, fieldDefs) => {
                    if (fieldDefs.inheritanceDisabled) {
                        this.pushFieldViaType(scope, field, nonInheritedFields);
                    }
                });

                this.ajaxGetRequest(`entityDuplicateValues`, {id: parentId, entityName: scope}).then(data => {
                    const attributesDefs = data.attributesDefs || {};
                    $.each(attributesDefs, (field, defs) => {
                        const mainDefs = attributesDefs[defs.mainField || defs.multilangField] || {};
                        if (defs.inheritanceDisabled || mainDefs.inheritanceDisabled) {
                            ['', 'Id', 'Name', 'Ids', 'Names'].forEach(suffix => nonInheritedFields.push(field + suffix));
                        }
                    });

                    $.each(data, (field, value) => {
                        if (!nonInheritedFields.includes(field) && !this.model.get(field)) {
                            this.model.set(field, value);
                        }
                    });
                });
            }, 300);
        },

        pushFieldViaType(scope, field, nonInheritedFields) {
            let type = this.getMetadata().get(['entityDefs', scope, 'fields', field, 'type']);
            if (type === 'link') {
                nonInheritedFields.push(field + 'Id');
            } else if (type === 'linkMultiple') {
                nonInheritedFields.push(field + 'Ids');
            } else {
                nonInheritedFields.push(field);
            }
        },

    })
);