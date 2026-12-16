/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('views/fields/link-dropdown', 'views/fields/colored-enum', function (Dep) {
    return Dep.extend({

        type: 'link',

        nameName: null,

        idName: null,

        foreignScope: null,

        foreignName: null,

        originalName: null,

        selectBoolFilterList: [],

        boolFilterData: {},

        fieldsToPassInParams: [],

        setup: function () {
            if (this.nameName == null) {
                this.nameName = this.name + 'Name';
            }

            if (this.idName == null) {
                this.idName = this.name + 'Id';
            }

            if (this.options.customBoolFilterData) {
                this.boolFilterData = {...this.boolFilterData, ...this.options.customBoolFilterData}
            }

            if (this.options.customSelectBoolFilters) {
                this.options.customSelectBoolFilters.forEach(item => {
                    if (!this.selectBoolFilterList.includes(item)) {
                        this.selectBoolFilterList.push(item);
                    }
                });
            }

            this.prepareDefaultValue();

            this.foreignScope = this.options.foreignScope || this.foreignScope;
            this.foreignScope = this.foreignScope || this.model.getFieldParam(this.name, 'entity') || this.model.getLinkParam(this.name, 'entity');
            this.foreignName = this.foreignName || this.params.foreignName || this.model.getLinkParam(this.name, 'foreignName') || this.model.getFieldParam(this.name, 'foreignName') || 'name';
            this.originalName = this.name;
            this.name = this.idName;

            this.fieldsToPassInParams = this.model.getFieldParam(this.originalName, 'fieldsToPassInParams') || []

            // the list of the options is needed to select a value, to show the value of the record its own data and its
            // meta are enough
            if (this.isOptionsListRequired()) {
                this.prepareOptionsList();
            } else {
                this.prepareCurrentOption();
            }

            Dep.prototype.setup.call(this);

            this.reloadListener();
        },

        isOptionsListRequired() {
            return !['detail', 'list'].includes(this.mode);
        },

        // the option of the value of the record, with its color of the meta of the record
        prepareCurrentOption() {
            this.params.options = [];
            this.translatedOptions = {};
            this.params.optionColors = {};

            const id = this.model.get(this.idName);
            if (!id) {
                return;
            }

            const option = this.model.getMeta('linkOptions', this.originalName) || {};

            this.params.options.push(id);
            this.translatedOptions[id] = option.name || this.model.get(this.nameName) || id;
            this.params.optionColors[id] = option.color || null;
        },

        setMode(mode) {
            Dep.prototype.setMode.call(this, mode);

            // the options are loaded when the value can be changed
            if (this.foreignScope && this.isOptionsListRequired() && !this.optionsListPrepared) {
                this.prepareOptionsList();

                if (this.getBackgroundColor) {
                    this.hasColors = (this.params.options || []).some(item => !!this.getBackgroundColor(item));
                }
            }
        },

        reloadListener() {
            this.onModelReady(() => {
                // we reload the option list everytime any time a field to pass in param change
                if (this.model.getFieldParam(this.originalName, 'reloadListOnFieldParamChange')) {
                    this.fieldsToPassInParams.forEach(field => {
                        this.listenTo(this.model, `change:${field}`, () => {
                            this.notify('Loading..');
                            this.prepareOptionsList(true);
                            this.notify(false);
                            this.reRender();
                        });
                    });
                }
            });
        },

        prepareDefaultValue: function () {
            this.params.options = [];
            this.translatedOptions = {};

            if (this.model.has(this.idName)) {
                this.params.options.push(this.model.get(this.idName));
                this.translatedOptions[this.model.get(this.idName)] = this.model.get(this.nameName) || this.model.get(this.idName);
                this.params.default = this.model.get(this.idName);
            }
        },

        prepareOptionsList: function (clearCache = false) {
            this.optionsListPrepared = true;
            this.params.options = [];
            this.translatedOptions = {};
            this.params.optionColors = {};
            let name = this.foreignName
            if (!name || name === 'name') {
                name = this.getNameField(this.foreignScope)
            }
            const [localizedName] = this.getLocalizedFieldData(this.foreignScope, name);
            const params = {
                maxSize: 300,
                sortBy: localizedName,
                where: this.getWhereFilter()
            };
            for (const key of this.fieldsToPassInParams) {
                if (!params[key]) {
                    params[key] = this.model.get(key);
                }
            }
            this.params.linkOptions = this.params.linkOptions ?? this.getLinkOptions(this.foreignScope, params, clearCache);
            this.params.linkOptions.forEach(option => {
                if (option.id) {
                    this.params.options.push(option.id);
                    this.translatedOptions[option.id] = option[localizedName] || option[name] || option.id;
                    this.params.optionColors[option.id] = option.color || null;
                }
            })

            // if link options failed to load
            if (this.params.options.length === 0 && this.model.get(this.idName)) {
                this.params.options.push(this.model.get(this.idName))
                this.translatedOptions[this.model.get(this.idName)] = this.model.get(this.nameName) || this.model.get(this.idName);
            }
        },

        getValueForDisplay: function () {
            return this.model.get(this.idName);
        },

        getLabelText: function () {
            return this.options.labelText || this.translate(this.originalName, 'fields', this.model.name);
        },

        getWhereFilter() {
            return this.model.getFieldParam(this.originalName || this.name, 'where');
        },

        fetch: function () {
            let data = Dep.prototype.fetch.call(this);
            data[this.name + 'Name'] = this.translatedOptions[data[this.name]]
            return data;
        },

        getValueAttributeList: function () {
            return [this.name];
        },

    });
});