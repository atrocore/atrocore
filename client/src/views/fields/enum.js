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

Espo.define('views/fields/enum', ['views/fields/base', 'lib!Selectize'], function (Dep) {

    return Dep.extend({

        type: 'enum',

        listTemplate: 'fields/enum/list',

        listLinkTemplate: 'fields/enum/list-link',

        detailTemplate: 'fields/enum/detail',

        editTemplate: 'fields/enum/edit',

        searchTemplate: 'fields/enum/search',

        translatedOptions: null,

        searchTypeList: ['anyOf', 'noneOf', 'isEmpty', 'isNotEmpty'],

        required: false,

        prohibitedScopes: ['Settings', 'EntityManager'],

        hasListenOptions: false,

        translatedGroups: null,

        hasColors: false,

        data: function () {
            for (let i = 0; i < this.params.options.length; i++) {
                let option = this.params.options[i];
                if(option === "" || option === '__empty__') {
                    this.params.options[i] = "__empty__"
                    this.translatedOptions["__empty__"] =  ' ';
                }
            }

            var data = Dep.prototype.data.call(this);
            data.translatedOptions = this.translatedOptions;
            data.hasGroups = this.hasGroups()
            if (this.hasGroups()) {
                data.translatedGroups = this.translatedGroups
                data.required = this.required
                data.groupOptions = this.getActiveGroups()
            }

            data.hasBackground = this.getBackgroundColor && !!this.getBackgroundColor(data.value);

            var value = this.model.get(this.name);

            if (this.model.has(this.name + 'OptionId')) {
                data.value = value = this.model.get(this.name + 'OptionId');
            }

            if (
                value !== null
                &&
                value !== undefined
                &&
                value !== ''
                ||
                value === '' && (value in (this.translatedOptions || {}) && (this.translatedOptions || {})[value] !== '')
            ) {
                data.isNotEmpty = true;
            }

            return data;
        },

        getActiveGroups() {
            const groupOptions = {}
            this.params.groupOptions.forEach(group => {
                const options = (group.options || []).filter(opt => this.params.options.includes(opt))
                if (options.length) {
                    groupOptions[group.name] = options
                }
            })
            return groupOptions
        },

        setup: function () {
            Dep.prototype.setup.call(this);

            if (!this.params.options) {
                var methodName = 'get' + Espo.Utils.upperCaseFirst(this.name) + 'Options';
                if (typeof this.model[methodName] == 'function') {
                    this.params.options = this.model[methodName].call(this.model);
                }
            }

            // a new record that is created from a link with a filter gets the options that the filter allows as its
            // original option list; the options that are disabled by conditions are taken off it as usual
            const presetOptions = this.model.isNew() ? this.model.get('_presetOptions')?.[this.name] : null;
            if (Array.isArray(presetOptions) && presetOptions.length && this.params.options) {
                this.params.options = this.params.options.filter(option => presetOptions.includes(option));
            }

            // prepare default
            if (this.mode === 'edit' && this.model.isNew() && this.params.default && this.params.options) {
                let index = this.params.options.indexOf(this.params.default);
                // set current value to default value only if current value is invalid
                if (!this.params.options.includes(this.model.get(this.name))) {
                    this.params.default = this.params.options[index];
                    this.model.set(this.name, this.params.options[index]);
                }
            }

            this.setupGroups()

            this.setupOptions();

            if ('translatedOptions' in this.options) {
                this.translatedOptions = this.options.translatedOptions;
            }

            if ('translatedOptions' in this.params) {
                this.translatedOptions = this.params.translatedOptions;
            }

            if ('translatedGroups' in this.params) {
                this.translatedGroups = this.params.translatedGroups;
            }

            if (this.translatedOptions === null && this.model.defs.fields[this.name] && this.model.defs.fields[this.name].translatedOptions) {
                this.translatedOptions = Espo.Utils.clone(this.model.defs.fields[this.name].translatedOptions);
            }

            this.setupTranslation();

            if (this.translatedOptions === null) {
                let translatedOptions = {};
                let hasOptionTranslate = false;
                (this.params.options || []).map(item => {
                    translatedOptions[item] = this.getLanguage().translateOption(item, this.name, this.model.name);
                    if (translatedOptions[item] !== item) {
                        hasOptionTranslate = true;
                    }
                });
                if (hasOptionTranslate) {
                    this.translatedOptions = translatedOptions;
                }
            }

            if (this.translatedOptions === null) {
                this.translatedOptions = {};
                (this.params.options || []).map(function (item) {
                    this.translatedOptions[item] = this.getLanguage().translate(item, 'labels', this.model.name) || item;
                }.bind(this));
            }

            if (this.params.isSorted && this.translatedOptions) {
                this.params.options = Espo.Utils.clone(this.params.options);
                this.params.options = this.params.options.sort(function (v1, v2) {
                    return (this.translatedOptions[v1] || v1).localeCompare(this.translatedOptions[v2] || v2);
                }.bind(this));
            }

            if (this.options.customOptionList) {
                this.setOptionList(this.options.customOptionList);
            }

            this.required = this.required || this.options.required || this.model.getFieldParam(this.name, 'required');

            this.setupOptionsRequest();

            this.disableOptions(this.getDisableOptionsViaConditions());
            this.listenTo(this.model, 'change', () => {
                this.disableOptions(this.getDisableOptionsViaConditions());
            });

            if (this.getBackgroundColor) {
                this.hasColors = (this.params.options || []).some(item => !!this.getBackgroundColor(item));
            }

            this.listenToOnce(this, 'remove', () => {
                if (this.selectizeEl && typeof this.selectizeEl.destroy === 'function') {
                    this.selectizeEl.destroy();
                }
            });
        },

        setupGroups() {
            this.params.groupOptions = this.params.groupOptions || this.model.getFieldParam(this.name, 'groupOptions')

            if (this.params.groupOptions) {
                const options = []
               this.params.groupOptions.forEach(group => {
                    options.push(...group.options)
                })
                this.params.options = options
            }
        },

        hasGroups() {
            return !!this.params.groupOptions
        },

        setupTranslation: function () {
            if (this.params.translation) {
                var translationObj;
                var data = this.getLanguage().data;
                var arr = this.params.translation.split('.');
                var pointer = this.getLanguage().data;
                arr.forEach(function (key) {
                    if (key in pointer) {
                        pointer = pointer[key];
                        translationObj = pointer;
                    }
                }, this);

                this.translatedOptions = null;
                var translatedOptions = {};
                if (this.params.options) {
                    this.params.options.forEach(function (item) {
                        if(item === '__empty__') {
                            translatedOptions[item] = ' '
                        }
                        if (typeof translationObj === 'object' && item in translationObj) {
                            translatedOptions[item] = translationObj[item];
                        } else {
                            translatedOptions[item] = item;
                        }
                    }, this);
                    var value = this.model.get(this.name);
                    if ((value || value === '') && !(value in translatedOptions)) {
                        if (typeof translationObj === 'object' && value in translationObj) {
                            translatedOptions[value] = translationObj[value];
                        }
                    }
                    this.translatedOptions = translatedOptions;
                }
            }

            if (this.params.groupTranslation) {
                this.translatedGroups = this.translate(...this.params.groupTranslation.split('.').reverse())
            }

            if (this.translatedGroups == null || typeof this.translatedGroups != 'object') {
                this.translatedGroups = this.translate(this.name, 'groupOptions', this.model?.name)
            }
        },

        setupOptions: function () {
            // the options can be the value of another field of the record, e.g. the default value of a list field
            const optionsField = this.model.getFieldParam(this.name, 'optionsField');
            if (optionsField) {
                this.params.options = Espo.Utils.clone(this.model.get(optionsField) || []);

                if (!this.optionsFieldListened) {
                    this.optionsFieldListened = true;
                    this.listenTo(this.model, 'change:' + optionsField, () => {
                        this.setupOptions();

                        // a value that is not one of the options anymore is cleared
                        const value = this.model.get(this.name);
                        if (value && !(this.params.options || []).includes(value)) {
                            this.model.set(this.name, null);
                        }

                        this.reRender();
                    });
                }
            }

            if (this.params.options) {
                let options = [];
                this.params.options.forEach(option => {
                    if(option === '') {
                        options.push('__empty__')
                    }else if (option.value) {
                        options.push(option.value);
                    } else {
                        options.push(option);
                    }
                });

                if (this.model.getFieldParam(this.name, 'optionsType') === 'entityName') {
                    this.params.translation = 'Global.scopeNames';
                    options.sort((v1, v2) => {
                        return this.translate(v1, 'scopeNames').localeCompare(this.translate(v2, 'scopeNames'));
                    });
                }

                this.params.options = options;
            }
        },

        /**
         * The options can be loaded from the server in the edit mode. The field defs describe the request:
         *
         * "optionsRequest": {
         *     "url": "Shipment/services",         // the route that returns a list of {id, name, ...properties}
         *     "method": "POST",                   // POST (default) or GET
         *     "params": {"carrier": "carrier"},   // request parameter => attribute of the record that holds its value
         *     "reloadOn": ["carrier"]             // attributes of the record, the options are reloaded when they change
         * }
         *
         * "optionsAttributes": {"supportsTracking": "supportsTracking"} // property of the selected option => attribute of the record
         */
        setupOptionsRequest: function () {
            const request = this.model.getFieldParam(this.name, 'optionsRequest');
            if (!request || !request.url) {
                return;
            }

            this.optionsRequest = request;
            this.params.options = this.params.options || [];

            // the field of a record in the detail view is switched to the edit mode without a new setup
            this.on('after:render', () => {
                if (this.mode === 'edit' && !this.optionsRequestStarted) {
                    this.optionsRequestStarted = true;
                    this.loadOptionsFromRequest();
                }
            });

            (request.reloadOn || []).forEach(attribute => {
                this.listenTo(this.model, 'change:' + attribute, () => {
                    clearTimeout(this.optionsRequestTimer);
                    if (this.mode === 'edit' && this.optionsRequestStarted) {
                        this.optionsRequestTimer = setTimeout(() => this.loadOptionsFromRequest(), 600);
                    }
                });
            });

            this.listenTo(this.model, 'change:' + this.name, () => {
                if (this.optionsRequestItems) {
                    this.setOptionsAttributes();
                }
            });

            this.listenToOnce(this, 'remove', () => clearTimeout(this.optionsRequestTimer));
        },

        loadOptionsFromRequest: function () {
            const request = this.optionsRequest;

            const data = {};
            $.each(request.params || {}, (param, attribute) => {
                const value = this.model.get(attribute);
                if (value !== undefined && value !== null && value !== '') {
                    data[param] = value;
                }
            });

            const requestId = this.optionsRequestId = (this.optionsRequestId || 0) + 1;
            const xhr = (request.method || 'POST').toUpperCase() === 'GET'
                ? this.ajaxGetRequest(request.url, data)
                : this.ajaxPostRequest(request.url, data);

            xhr.done(items => {
                if (requestId !== this.optionsRequestId || this.isRemoved() || !Array.isArray(items)) {
                    return;
                }

                const options = [];
                const translatedOptions = {};
                items.forEach(item => {
                    options.push(item.id);
                    translatedOptions[item.id] = item.name || item.id;
                });

                // the current value stays selectable even if the list does not contain it
                const current = this.model.get(this.name);
                if (current && !options.includes(current)) {
                    options.unshift(current);
                    translatedOptions[current] = current;
                }

                this.optionsRequestItems = items;
                this.params.options = options;
                this.originalOptionList = Espo.Utils.clone(options);
                this.translatedOptions = translatedOptions;

                this.setOptionsAttributes();

                this.reRender();
            });

            // the message of the server is shown by the application; the list of a previous request is not kept, the attributes of the options are not changed
            xhr.fail(() => {
                if (requestId !== this.optionsRequestId || this.isRemoved()) {
                    return;
                }

                const current = this.model.get(this.name);

                this.optionsRequestItems = null;
                this.params.options = current ? [current] : [];
                this.originalOptionList = Espo.Utils.clone(this.params.options);
                this.translatedOptions = current ? {[current]: current} : {};

                this.reRender();
            });
        },

        setOptionsAttributes: function () {
            const mapping = this.model.getFieldParam(this.name, 'optionsAttributes') || {};
            const selected = (this.optionsRequestItems || []).find(item => item.id === this.model.get(this.name));

            $.each(mapping, (property, attribute) => {
                const value = selected && selected[property] !== undefined ? selected[property] : null;
                this.model.set(attribute, Array.isArray(value) && !value.length ? null : value);
            });
        },

        disableOptions: function (disabledOptionList) {
            if (!this.originalOptionList) {
                this.originalOptionList = this.params.options;
            }

            const options = [];
            if (this.originalOptionList) {
                this.originalOptionList.forEach(option => {
                    if (disabledOptionList.includes(option)) {
                        return
                    }
                    options.push(option)
                })
            }

            this.setOptionList(options)
        },

        initElement: function () {
            if (!this.hasListenOptions) {
                Dep.prototype.initElement.call(this);

                this.hasListenOptions = true;
            } else {
                this.$element = this.$el.find('[name="' + this.name + '"]');

                if (this.mode === 'edit') {
                    this.$element.on('change', function () {
                        this.trigger('change');
                    }.bind(this));

                    this.$element.on('focus', function () {
                        this.trigger('focus', this.name);
                        this.model.trigger('focusField', this.name);
                    }.bind(this));
                }
            }
        },

        getSelectizeOptions: function () {
            const result = [];

            this.params.options.forEach((option, i) => {
                let label = this.getLanguage().translateOption(option, this.name, this.scope);
                if (this.translatedOptions) {
                    if (option in this.translatedOptions) {
                        label = this.translatedOptions[option];
                    }
                }

                let optgroup = null;
                if (this.params.groupOptions && option in this.params.groupOptions) {
                    optgroup = this.params.groupOptions[option];
                }

                result.push({
                    value: option,
                    text: label,
                    $order: i,
                    ...(optgroup ? { optgroup } : {})
                });
            })

            return result;
        },

        setOptionList: function (optionList) {
            if (!this.originalOptionList) {
                this.originalOptionList = this.params.options;
            }
            this.params.options = Espo.Utils.clone(optionList);

            if (this.mode === 'edit') {
                if (this.isRendered()) {
                    const newOptions = this.getSelectizeOptions();
                    if (!this.selectizeEl) {
                        return;
                    }

                    this.selectizeEl.addOption(newOptions);

                    this.originalOptionList.forEach(option => {
                        if (!this.params.options.includes(option)) {
                            this.selectizeEl.removeOption(option);
                        }
                    });

                    this.selectizeEl.refreshOptions(false);

                    if (!(this.params.options || []).includes(this.model.get(this.name) ?? '')) {
                        this.trigger('change');
                    }
                } else {
                    this.once('after:render', function () {
                        if (!(this.params.options || []).includes(this.model.get(this.name) ?? '')) {
                            this.trigger('change');
                        }
                    }, this);
                }
            }
        },

        resetOptionList: function () {
            if (this.originalOptionList) {
                this.params.options = Espo.Utils.clone(this.originalOptionList);
            }

            if (this.mode == 'edit') {
                if (this.isRendered()) {
                    this.reRender();
                }
            }
        },

        setupSearch: function () {
            this.events = _.extend({
                'change select.search-type': function (e) {
                    this.handleSearchType($(e.currentTarget).val());
                },
            }, this.events || {});
        },

        handleSearchType: function (type) {
            var $inputContainer = this.$el.find('div.input-container');

            if (~['anyOf', 'noneOf'].indexOf(type)) {
                $inputContainer.removeClass('hidden');
            } else {
                $inputContainer.addClass('hidden');
            }
        },

        updateLanguagesFields: function (model, value) {
            if (!this.getConfig().get('isMultilangActive')) {
                return;
            }

            // find key for selected option
            let key = null;
            (this.model.getFieldParam(this.name, 'options') || []).forEach((v, k) => {
                if (v === value) {
                    key = k;
                }
            });

            // collect fields that need to be updated
            let fields = [];
            let mainField = this.model.getFieldParam(this.name, 'multilangField') || this.name;
            if (mainField !== this.name) {
                fields.push(mainField);
            }
            $.each((this.getMetadata().get(`entityDefs.${this.model.urlRoot}.fields`) || {}), (field, defs) => {
                if (defs.multilangField && defs.multilangField === mainField && this.name !== field) {
                    fields.push(field);
                }
            });

            // update fields
            fields.forEach(field => {
                let options = this.model.getFieldParam(field, 'options') || this.model.getFieldParam(mainField, 'options');

                if (key && options[key]) {
                    this.model.set(field, options[key]);
                } else {
                    this.model.set(field, null);
                }
            });
        },

        getSearchOptions() {
            if (this.hasGroups()) {
                const options = [];
                const groupOptions = []
                this.params.groupOptions.forEach((group) => {
                    groupOptions.push({value: group.name, label: this.translatedGroups?.[group.name] || group.name});

                    (group.options || []).forEach(value => {
                        var label = this.getLanguage().translateOption(value, this.name, this.model?.name);
                        if (this.translatedOptions) {
                            if (value in this.translatedOptions) {
                                label = this.translatedOptions[value];
                            }
                        }
                        options.push({
                            value: value,
                            label: label,
                            group: group.name
                        });
                    })
                }, this);

                return {
                    options: options,
                    optgroups: groupOptions,
                    optgroupLabelField: 'label',
                    optgroupValueField: 'value',
                    optgroupField: 'group',
                }
            }

            const data = [];
            (this.params.options || []).forEach(function (value) {
                let label = this.getLanguage().translateOption(value, this.name, this.scope);
                if (this.translatedOptions) {
                    if (value in this.translatedOptions) {
                        label = this.translatedOptions[value];
                    }
                }
                data.push({
                    value: value,
                    label: label
                });
            }, this);

            return {options: data}
        },

        afterRender: function () {
            Dep.prototype.afterRender.call(this);

            if (this.mode === 'edit') {
                this.listenTo(this.model, 'change:' + this.name, (model, value) => {
                    this.updateLanguagesFields(model, value);
                });

                const plugins = [];

                if (Selectize && !this.required && !this.isRequired()) {
                    this.initSelectizeClearPlugin();

                    plugins.push('clear_button');
                }

                const select = this.$el.find('select');
                select.selectize({
                    valueField: 'value',
                    labelField: 'text',
                    searchField: ['text'],
                    plugins,
                    render: {
                        item: (item, escape) => {
                            let icon = '';
                            if (item.value && this.getBackgroundColor) {
                                const color = this.getBackgroundColor(item.value);
                                if (color) {
                                    icon = `<i style="background-color: ${color};"></i>`;
                                }
                            }

                            return `<div class="label colored-enum">${icon}<span>${escape(item.text)}</span></div>`;
                        },
                        option: (item, escape) => {
                            let icon = '';
                            if (this.hasColors) {
                                let style = '';
                                if (item.value && this.getBackgroundColor) {
                                    const color = this.getBackgroundColor(item.value);
                                    if (color) {
                                        style = `style="background-color: ${color}; border-color: ${color};"`;
                                    }

                                    icon = `<i ${style}></i>`;
                                }
                            }

                            return `<div class="option" ${(item.value === '' ? 'selectize-dropdown-emptyoptionlabel' : '')}><span class="label colored-enum">${icon}<span>${escape(item.text)}</span></span></div>`;
                        },
                    }
                });

                this.selectizeEl = select[0]?.selectize;
            }

            if (this.mode == 'search') {

                var $element = this.$element = this.$el.find('[name="' + this.name + '"]');

                var type = this.$el.find('select.search-type').val();
                this.handleSearchType(type);

                var valueList = this.getSearchParamsData().valueList || this.searchParams.value || [];
                this.$element.val(valueList.join(':,:'));


                this.$element.selectize({
                    ...this.getSearchOptions(),
                    delimiter: ':,:',
                    labelField: 'label',
                    valueField: 'value',
                    highlight: false,
                    searchField: ['label'],
                    plugins: ['remove_button'],
                    score: function (search) {
                        var score = this.getScoreFunction(search);
                        search = search.toLowerCase();
                        return function (item) {
                            if (item.label.toLowerCase().indexOf(search) === 0) {
                                return score(item);
                            }
                            return 0;
                        };
                    }
                });

                this.$el.find('.selectize-dropdown-content').addClass('small');
            }
        },

        validateRequired: function () {
            if (this.isRequired()) {
                if (!this.model.get(this.name)) {
                    var msg = this.translate('fieldIsRequired', 'messages').replace('{field}', this.getLabelText());
                    this.showValidationMessage(msg);
                    return true;
                }
            }
        },

        fetch: function () {
            var value = this.$el.find('[name="' + this.name + '"]').val();

            if (value) {
                value = value.replace(/~dbq~/g, '"');
            }

            if(value === "") {
                value = null;
            }

            if(value === "__empty__") {
                value = "";
            }

            var data = {};
            data[this.name] = value;
            return data;
        },

        parseItemForSearch: function (item) {
            return item;
        },

        clearSearch: function () {
            Dep.prototype.clearSearch.call(this);

            this.$element.get(0).selectize.clear();
        },

        fetchSearch: function () {
            var type = this.$el.find('[name="' + this.name + '-type"]').val();

            var list = this.$element.val().split(':,:');
            if (list.length === 1 && list[0] == '') {
                list = [];
            }

            list.forEach(function (item, i) {
                list[i] = this.parseItemForSearch(item);
            }, this);

            if (type === 'anyOf') {
                if (list.length === 0) {
                    return {
                        data: {
                            type: 'anyOf',
                            valueList: list
                        }
                    };
                }
                return {
                    type: 'in',
                    value: list,
                    data: {
                        type: 'anyOf',
                        valueList: list
                    }
                };
            } else if (type === 'noneOf') {
                if (list.length === 0) {
                    return {
                        data: {
                            type: 'noneOf',
                            valueList: list
                        }
                    };
                }
                return {
                    type: 'or',
                    value: [
                        {
                            type: 'isNull',
                            attribute: this.name
                        },
                        {
                            type: 'notIn',
                            value: list,
                            attribute: this.name
                        }
                    ],
                    data: {
                        type: 'noneOf',
                        valueList: list
                    }
                };
            } else if (type === 'isEmpty') {
                return {
                    type: 'or',
                    value: [
                        {
                            type: 'isNull',
                            attribute: this.name
                        },
                        {
                            type: 'equals',
                            value: '',
                            attribute: this.name
                        }
                    ],
                    data: {
                        type: 'isEmpty'
                    }
                };
            } else if (type === 'isNotEmpty') {
                return {
                    type: 'and',
                    value: [
                        {
                            type: 'isNotNull',
                            attribute: this.name
                        },
                        {
                            type: 'notEquals',
                            value: '',
                            attribute: this.name
                        }
                    ],
                    data: {
                        type: 'isNotEmpty'
                    }
                };
            }
        },

        getSearchType: function () {
            return this.getSearchParamsData().type || 'anyOf';
        },

        createQueryBuilderFilter() {
            const scope = this.model.urlRoot;

            let fieldName = this.originalName || this.name;

            if(this.fieldType === 'link') {
                if (!fieldName.includes('attr_')) {
                    fieldName = fieldName + 'Id'
                }
            }

            return {
                id: fieldName,
                label: this.getLanguage().translate(this.originalName || this.name, 'fields', scope),
                type: 'string',
                optgroup: this.getLanguage().translate('Fields'),
                operators: [
                    'in',
                    'not_in',
                    'is_null',
                    'is_not_null'
                ],
                input: (rule, inputName) => {
                    if (!rule || !inputName) {
                        return '';
                    }
                    this.filterValue = null;
                    this.getModelFactory().create(null, model => {

                        this.createView(inputName, 'views/fields/colored-multi-enum', {
                            name: 'value',
                            el: `#${rule.id} .field-container`,
                            model: model,
                            mode: 'edit',
                            defs: {
                                name: 'value',
                                params: {
                                    required: true,
                                }
                            },
                        }, view => {
                            view.params.options = this.params.attribute?.options ?? this.params.options ?? this.model.getFieldParam(this.name, 'options')
                            view.params.optionColors = this.params.attribute?.optionColors ?? this.params.optionColors ?? this.model.getFieldParam(this.name, 'optionColors');
                            view.translatedOptions = this.params.attribute?.translatedOptions ?? this.translatedOptions;

                            this.listenTo(view, 'change', () => {
                                this.filterValue = model.get('value');
                                rule.$el.find(`input[name="${inputName}"]`).trigger('change');
                            });
                            this.renderAfterEl(view, `#${rule.id} .field-container`);
                        });
                        this.listenTo(this.model, 'afterInitQueryBuilder', () => {
                            model.set('value', rule.value);
                        });
                    });
                    return `<div class="field-container"></div><input type="hidden" name="${inputName}" />`;
                },
                valueGetter: this.filterValueGetter.bind(this),
                validation: {
                    callback: function (value, rule) {
                        if(!Array.isArray(value) || value.length === 0) {
                            return 'bad enums';
                        }

                        return true;
                    }.bind(this),
                }
            };
        }
    });
});

