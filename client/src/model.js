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

Espo.define('model', [], function () {

    var Dep = Backbone.Model;

    var Model = Dep.extend({

        name: null,

        dateTime: null,

        _user: null,

        defs: null,

        defaults: {},

        dynamicActions: null,

        initialize: function () {
            this.urlRoot = this.urlRoot || this.name;

            this.defs = this.defs || {};
            this.defs.fields = this.defs.fields || {};
            this.defs.links = this.defs.links || {};
            this.defaults = {}
            this.dynamicActions = null
            Dep.prototype.initialize.call(this);
        },

        sync: function (method, model, options) {
            if (method === 'update') options.type = 'PATCH';
            if ((method === 'update' || method === 'create') && model.withRelationships) {
                var baseUrl = options.url || _.result(model, 'url');
                var sep = baseUrl.indexOf('?') === -1 ? '?' : '&';
                options.url = baseUrl + sep + 'withRelationships=' + encodeURIComponent(model.withRelationships);
            }
            return Dep.prototype.sync.call(this, method, model, options);
        },

        set: function (key, val, options) {
            if (typeof key === 'object') {
                var o = key;
                if (this.idAttribute in o) {
                    this.id = o[this.idAttribute];
                }
            } else if (key === 'id') {
                this.id = val;
            }
            return Dep.prototype.set.call(this, key, val, options);
        },

        get: function (key) {
            if (key === 'id' && this.id) {
                return this.id;
            }
            return Dep.prototype.get.call(this, key);
        },

        has: function (key) {
            var value = this.get(key);
            return (typeof value !== 'undefined');
        },

        isNew: function () {
            return !this.id;
        },

        setDefs: function (defs) {
            this.defs = defs || {};
            this.defs.fields = this.defs.fields || {};
        },

        getClonedAttributes: function () {
            var attributes = {};
            for (var name in this.attributes) {
                attributes[name] = Espo.Utils.cloneDeep(this.attributes[name]);
            }
            return attributes;
        },

        populateDefaults: function () {
            var defaultHash = {};

            let seed = false;

            if ('fields' in this.defs) {
                for (let field in this.defs.fields) {
                    if (this.getFieldParam(field, 'type') === 'varchar') {
                        const defaultValue = this.getFieldParam(field, 'default')
                        if (defaultValue && typeof defaultValue === 'string' && defaultValue.includes('{{') && defaultValue.includes('}}')) {
                            seed = $.ajax({
                                url: 'entityScriptDefaultFields?silent=true',
                                type: 'POST',
                                contentType: 'application/json',
                                data: JSON.stringify({entityName: this.name}),
                                dataType: 'json',
                                async: false,
                            }).responseJSON
                            this.defaults = seed
                            break;
                        }
                    }
                }
            }

            if ('fields' in this.defs) {
                for (var field in this.defs.fields) {
                    var defaultValue = this.getFieldParam(field, 'default');

                    // the current date replaces the default value of the field
                    var currentDate = this.getCurrentDateDefault(field);
                    if (currentDate !== null) {
                        defaultHash[field] = currentDate;
                        defaultValue = null;
                    }

                    if (defaultValue) {
                        if (this.getFieldParam(field, 'type') === "varchar" && typeof defaultValue === 'string') {
                            if (defaultValue.includes('{{') && defaultValue.includes('}}') && seed && seed[field] != null) {
                                defaultValue = seed[field]
                            }
                        } else if (this.getFieldParam(field, 'type') === "link") {
                            defaultHash[field + 'Id'] = defaultValue;
                        } else if (this.getFieldParam(field, 'type') === "linkMultiple") {
                            defaultHash[field + 'Ids'] = defaultValue;
                        } else {
                            defaultHash[field] = this.parseDefaultValue(defaultValue);
                        }
                    }

                    var defaultAttributes = this.getFieldParam(field, 'defaultAttributes');
                    if (defaultAttributes) {
                        for (var attribute in defaultAttributes) {
                            defaultHash[attribute] = defaultAttributes[attribute];
                        }
                    }
                }
            }

            defaultHash = Espo.Utils.cloneDeep(defaultHash);
            for (var attr in defaultHash) {
                if (this.has(attr)) {
                    delete defaultHash[attr];
                }
            }

            this.set(defaultHash, { silent: true });
        },

        /**
         * The current date of the user for a date field, the current date and time for a datetime field, when the
         * field starts with it.
         */
        getCurrentDateDefault: function (field) {
            if (!this.getFieldParam(field, 'defaultCurrentDate')) {
                return null;
            }

            const type = this.getFieldParam(field, 'type');
            if (type === 'date') {
                return this.getDateTime() ? this.getDateTime().getToday() : moment().format('YYYY-MM-DD');
            }
            if (type === 'datetime') {
                return moment.utc().format('YYYY-MM-DD HH:mm:ss');
            }

            return null;
        },

        parseDefaultValue: function (defaultValue) {
            if (typeof defaultValue == 'string' && defaultValue.indexOf('javascript:') === 0) {
                var code = defaultValue.substring(11);
                defaultValue = (new Function("with(this) { " + code + "}")).call(this);
            }
            return defaultValue;
        },

        getLinkMultipleColumn: function (field, column, id) {
            return ((this.get(field + 'Columns') || {})[id] || {})[column];
        },

        setRelate: function (data) {

            var setRelate = function (options) {
                var link = options.link;
                var model = options.model;
                const nameValueCallback = options.nameValueCallback || ((model) => model.get(model.nameField))

                if (!link || !model) {
                    throw new Error('Bad related options');
                }
                var type = this.defs.links[link].type;
                switch (type) {
                    case 'belongsToParent':
                        this.set(link + 'Id', model.id);
                        this.set(link + 'Type', model.name);
                        this.set(link + 'Name', nameValueCallback(model, 'name'));
                        break;
                    case 'belongsTo':
                        this.set(link + 'Id', model.id);
                        this.set(link + 'Name', nameValueCallback(model, 'name'));
                        break;
                    case 'hasMany':
                        var ids = [];
                        ids.push(model.id);
                        var names = {};
                        names[model.id] = nameValueCallback(model, 'name');
                        this.set(link + 'Ids', ids);
                        this.set(link + 'Names', names);
                        break;
                }
            }.bind(this);

            if (Object.prototype.toString.call(data) === '[object Array]') {
                data.forEach(function (options) {
                    setRelate(options);
                }.bind(this));
            } else {
                setRelate(data);
            }
        },

        getFieldType: function (field) {
            if (('defs' in this) && ('fields' in this.defs) && (field in this.defs.fields)) {
                return this.defs.fields[field].type || null;
            }
            return null;
        },

        getFieldParam: function (field, param) {
            if (('defs' in this) && ('fields' in this.defs) && (field in this.defs.fields)) {
                if (param in this.defs.fields[field]) {
                    return this.defs.fields[field][param];
                }
            }
            return null;
        },

        /**
         * Returns the filter of the records of a link or a multiple link: the "where" param of the field, the
         * placeholders of which are resolved for the record, and the rules of the "foreignFilterFields" of the field.
         * The placeholders can use the current values of the form as uiRecord, also for a record that is not saved yet;
         * the saved record is entity. The type of the relation ("link" or "linkMultiple") is the type of the field when it is
         * not given.
         */
        getLinkWhere: function (field, linkType) {
            let where = this.getFieldParam(field, 'where');

            if (where && JSON.stringify(where).includes('{{')) {
                const type = (linkType || this.getFieldParam(field, 'type')) === 'link' ? 'EntityFieldTypeLink' : 'EntityFieldTypeLinkMultiple';
                $.ajax({
                    url: type + '/' + this.name + '_' + field + '/where',
                    type: 'POST',
                    data: JSON.stringify({entityId: this.id || undefined, uiRecord: this.attributes}),
                    contentType: 'application/json',
                    async: false,
                    success: response => {
                        where = response?.where || where;
                    }
                });
            }

            return this.addForeignFilterFieldsWhere(field, where) || undefined;
        },

        /**
         * Adds the rules of the "foreignFilterFields" of the field to the filter of its records: the param maps the
         * attributes of the foreign records to the attributes of this record, e.g. the units of the measure of the
         * record. The rules are returned as a group of rules, so that they are shown as locked rules in the filter of
         * the selection dialog.
         */
        addForeignFilterFieldsWhere: function (field, where) {
            const filterFields = this.getFieldParam(field, 'foreignFilterFields') || {};
            const rules = [];

            Object.keys(filterFields).forEach(foreignAttribute => {
                const attribute = filterFields[foreignAttribute];
                const value = this.get(attribute);
                if (value === null || value === undefined || value === '') {
                    return;
                }

                const rule = {id: foreignAttribute, field: foreignAttribute, type: 'string', operator: 'equal', value: value};
                if (foreignAttribute.endsWith('Id')) {
                    rule.operator = 'in';
                    rule.value = [value];
                    const name = attribute.endsWith('Id') ? this.get(attribute.slice(0, -2) + 'Name') : null;
                    if (name) {
                        rule.data = {nameHash: {[value]: name}};
                    }
                }
                rules.push(rule);
            });

            if (rules.length) {
                where = (where || []).concat([{condition: 'AND', rules: rules, valid: true}]);
            }

            return where;
        },

        getLinkType: function (link) {
            if (('defs' in this) && ('links' in this.defs) && (link in this.defs.links)) {
                return this.defs.links[link].type || null;
            }
            return null;
        },

        getLinkParam: function (link, param) {
            if (('defs' in this) && ('links' in this.defs) && (link in this.defs.links)) {
                if (param in this.defs.links[link]) {
                    return this.defs.links[link][param];
                }
            }
            return null;
        },

        isFieldReadOnly: function (field) {
            return this.getFieldParam(field, 'readOnly') || false;
        },

        isRequired: function (field) {
            return this.getFieldParam(field, 'required') || false;
        },

        getLinkMultipleIdList: function (field) {
            return this.get(field + 'Ids') || [];
        },

        getTeamIdList: function () {
            return this.get('teamsIds') || [];
        },

        getDateTime: function () {
            return this.dateTime;
        },

        getUser: function () {
            return this._user;
        },

        hasField: function (field) {
            return ('defs' in this) && ('fields' in this.defs) && (field in this.defs.fields);
        },

        hasLink: function (link) {
            return ('defs' in this) && ('links' in this.defs) && (link in this.defs.links);
        },

        isEditable: function () {
            return true;
        },

        isRemovable: function () {
            return true;
        },

        setMeta: function (category, key, value) {
            var meta = this.get('_meta') || {};
            if (!meta[category]) {
                meta[category] = {};
            }
            meta[category][key] = value;
            this.set('_meta', meta);
        },

        getMeta: function (category, key) {
            var meta = this.get('_meta');
            if (!meta || !meta[category]) {
                return null;
            }
            if (key === undefined) {
                return meta[category];
            }
            return meta[category][key] ?? null;
        },

        getEntityType: function () {
            return this.name;
        },

        fetch: function (options) {
            if (this.withRelationships) {
                options = _.extend({}, options || {});
                options.data = _.extend({ withRelationships: this.withRelationships }, options.data || {});
            }
            this.lastXhr = Dep.prototype.fetch.call(this, options);
            return this.lastXhr;
        },

        abortLastFetch: function () {
            if (this.lastXhr && this.lastXhr.readyState < 4) {
                this.lastXhr.abort();
            }
        },

        resetDynamicActions: function () {
            this.dynamicActions = null
        },

        fetchDynamicActions: function (type, display) {
            this.lastDynamicActionXhr = $.ajax({
                url: `dynamicActions?entityName=${this.name}` + (this.id ? `&id=${this.id}` : '') + `&type=${type}` + (display ? `&display=${display}` : ''),
                type: 'GET'
            })
                .then(resp => {
                    this.dynamicActions = resp.sort((v1, v2) => {
                        return v1.label.localeCompare(v2.label);
                    })
                    return this.dynamicActions
                })

            return this.lastDynamicActionXhr
        }
    });

    return Model;

});
