/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */
Espo.define('views/modals/compare', 'views/modal', function (Modal) {

    return Modal.extend({

        cssName: 'quick-compare',

        header: false,

        template: 'modals/compare',

        size: '',

        backdrop: true,

        recordView: 'views/record/compare',

        buttonList: [],

        buttons: [],

        instanceComparison: false,

        hideRelationship: false,

        className: 'full-page-modal',

        fullHeight: true,

        selectionModel: null,

        setup: function () {
            this.model = this.options.model;
            this.scope = this.options.scope ?? this.model.urlRoot;
            this.className = this.options.className ?? this.className;
            this.mode = this.options.mode ?? 'detail'

            // the current mode of the comparison: the record view is created again when the version changes, it has to keep the mode
            this.merging = !!this.options.merging;

            this.instances = this.getMetadata().get(['app', 'comparableInstances']);
            this.instanceComparison = this.options.instanceComparison ?? this.instanceComparison;

            this.versionComparison = this.options.versionComparison ?? false;
            this.versions = this.options.versions ?? [];
            this.currentVersion = this.options.initialVersionId ?? this.versions[0]?.id

            this.derivativeComparison = this.options.derivativeComparison ?? false;

            // the data of the compared records is not loaded yet when the opener provides only their ids
            this.modelsReady = this.options.modelsLoaded !== false;

            this.collection = this.options.collection ?? this.collection;
            this.models = this.options.models || this.models;
            this.selectionModel = this.options.selectionModel || this.selectionModel;

            Modal.prototype.setup.call(this)

            if (this.instanceComparison) {
                this.recordView = this.options.recordView ?? this.getMetadata().get(['clientDefs', this.scope, 'recordViews', 'compareInstance']) ?? 'views/record/compare-instance'
                this.header = this.options.header ?? (this.getLanguage().translate('Record Compare with') + ' ' + this.instances[0].name);
            } else if (this.versionComparison) {
                this.recordView = this.options.recordView ?? this.getMetadata().get(['clientDefs', this.scope, 'recordViews', 'compareVersion']) ?? 'versioning:views/record/compare-version'
                this.header = this.options.header ?? (this.getLanguage().translate('Version comparison'));
            } else if (this.derivativeComparison) {
                this.recordView = this.options.recordView ?? this.getMetadata().get(['clientDefs', this.scope, 'recordViews', 'compareVersion']) ?? 'versioning:views/record/compare-derivative'
                this.header = this.options.header ?? (this.getLanguage().translate('Change Request comparison'));
            } else {
                this.recordView = this.options.recordView ?? this.getMetadata().get(['clientDefs', this.scope, 'recordViews', 'compare']) ?? this.recordView ?? 'view/record/compare'
                this.header = this.options.header ?? (this.options.merging ? this.getLanguage().translate('Merge Records') : this.getLanguage().translate('Record Comparison'));
            }

            this.listenTo(this, 'after:render', () => {
                this.$el.find('.modal-body.body').css('overflow-y', 'hidden');

                // move buttons to the right
                let $compareButtonContainer = $('#compare-button-container');
                if ($compareButtonContainer.length === 0) {
                    $compareButtonContainer = $('<div id="compare-button-container" style="display: inline-block; vertical-align: bottom"></div>');
                    this.$el.find('.modal-footer').append($compareButtonContainer);
                    this.$el.find('.modal-footer').find('[data-name="switchToCompare"]').appendTo($compareButtonContainer);
                    this.$el.find('.modal-footer').find('[data-name="switchToMerge"]').appendTo($compareButtonContainer);
                }

                this.setupRecord();
            });

            // the record view can be created again (e.g. another version), so the events are passed to the current one
            this.listenTo(this, 'merge', (dialog) => {
                this.getView('modalRecord')?.trigger('merge', dialog);
            });

            this.listenTo(this, 'switchToMerge', (dialog) => {
                this.getView('modalRecord')?.trigger('switchToMerge', dialog);
                if (!this.versionComparison && !this.options.disableSelection) {
                    this.ajaxPostRequest('Selection/createWithItems', {
                        entityName: this.scope,
                        entityIds: this.getModels().map(m => String(m.id))
                    });
                }
            });

            this.listenTo(this, 'cancel', (dialog) => {
                const view = this.getView('modalRecord');
                view?.trigger('cancel', dialog);
                if (view) {
                    this.merging = !!view.merging;
                }
            });

            this.buttonList = [];

            if (this.canMerge()) {
                this.buttonList.push({
                    name: 'merge',
                    style: 'primary',
                    label: 'Merge',
                    disabled: true,
                    hidden: !this.options.merging,
                    onClick: (dialog) => {
                        this.trigger('merge', dialog)
                    }
                });
            }

            if (!this.versionComparison && !this.options.disableSelection && this.getAcl().check('Selection', 'create') && this.getAcl().check('Selection', 'read')) {
                this.buttonList.push({
                    name: "createSelection",
                    label: this.translate('createSelection', 'labels', 'Selection'),
                    disabled: true,
                    onClick: (dialog) => {
                        this.ajaxPostRequest('Selection/createWithItems', {
                            entityName: this.scope,
                            entityIds: this.getModels().map(m => String(m.id))
                        }).then(result => {
                            this.getModelFactory().create('Selection', (selectionModel) => {
                                selectionModel.set(result);
                                const link = '#Selection/view/' + result.id + '/selectionViewMode=' + (this.getView('modalRecord').merging ? 'merge' : 'compare');
                                this.getRouter().navigate(link, { trigger: false });
                                this.getRouter().dispatch('Selection', 'view', {
                                    id: result.id,
                                    model: selectionModel,
                                    selectionViewMode: this.getView('modalRecord').merging ? 'merge' : 'compare',
                                });
                                dialog.close();
                                this.clearView('modalRecord');
                            });
                        });
                    }
                })
            }

            (this.options.additionalButtons || []).forEach(button => this.buttonList.push(button))

            this.buttonList.push({
                name: 'close',
                label: 'Close',
                onClick: (dialog) => {
                    dialog.close();
                }
            });

            if (this.canMerge()) {
                this.buttonList.push({
                    name: 'switchToCompare',
                    style: this.options.merging ? '' : 'primary',
                    label: '<i class="ph ph-arrows-left-right"></i>',
                    onClick: (dialog) => {
                        this.merging = false;
                        this.getView('modalRecord').trigger('switchToCompare', dialog)
                        $('#compare-button-container').find('[data-name="switchToCompare"]').addClass('btn-primary').siblings().removeClass('btn-primary');
                        this.$el.find('.modal-footer [data-name="merge"]').addClass('hidden')
                    }
                });

                this.buttonList.push({
                    name: 'switchToMerge',
                    style: this.options.merging ? 'primary' : '',
                    label: '<i class="ph ph-arrows-merge"></i>',
                    onClick: (dialog) => {
                        this.merging = true;
                        $('#compare-button-container').find('[data-name="switchToMerge"]').addClass('btn-primary').siblings().removeClass('btn-primary');
                        this.$el.find('.modal-footer [data-name="merge"]').removeClass('hidden').addClass('disabled').attr('disabled', true);
                        this.trigger('switchToMerge', dialog)
                    }
                });
            }

        },

        canMerge: function () {
            if (!!this.getMetadata().get(`scopes.${this.scope}.mergeDisabled`)) {
                return false
            }

            // the permissions on the records are checked when their data is loaded
            if (!this.modelsReady) {
                return this.getAcl().check(this.scope, 'create') || this.versionComparison || this.derivativeComparison;
            }

            if (this.versionComparison || this.derivativeComparison) {
                if (!this.getAcl().check(this.getModels()[0], 'edit')) {
                    return false
                }

                if (this.derivativeComparison) {
                    return this.getAcl().check(this.getModels()[1], 'delete')
                }

                return true
            }

            if (!this.getAcl().check(this.scope, 'create')) {
                return false
            }

            for (let model of this.getModels()) {
                if (!this.getAcl().check(model, 'delete')) {
                    return false
                }
            }

            return true
        },

        /**
         * Called by the record view when the records are loaded: returns whether the user can merge them.
         */
        onCompareModelsLoaded() {
            this.modelsReady = true;

            if (this.canMerge()) {
                return true;
            }

            this.merging = false;
            this.$el.find('.modal-footer [data-name="switchToCompare"], .modal-footer [data-name="switchToMerge"], .modal-footer [data-name="merge"]').addClass('hidden');

            return false;
        },

        getComparisonScope: function () {
            const scopeDefs = this.getMetadata().get(['scopes', this.scope]) || {};
            if (scopeDefs.primaryEntityId && scopeDefs.role === 'contributor') {
                return scopeDefs.primaryEntityId;
            }

            return this.scope;
        },

        setupRecord() {
            this.notify('Loading...');

            // the record view renders its own loader only when its data is loaded, until then the loader of the comparison is shown
            this.clearView('modalRecord');
            this.$el.find('.modal-record').html(
                '<div class="compare-records"><div class="overlay shimmer-container"><div class="overlay-logo"><img src="' + (this.getFavicon() || '') + '" alt=""></div></div></div>'
            );

            // they are enabled again when all panels of the new record view are rendered
            ['merge', 'createSelection'].forEach(action => {
                this.$el.find(`.modal-footer [data-name="${action}"]`).addClass('disabled').attr('disabled', true);
            });

            let options = {
                el: this.options.el + ' .modal-record',
                model: this.model,
                instanceComparison: this.instanceComparison,
                collection: this.options.collection,
                models: this.options.models,
                selectionModel: this.options.selectionModel,
                scope: this.getComparisonScope(),
                merging: this.merging,
                mergeCallback: this.options.mergeCallback,
                compareDataEnabled: !this.instanceComparison,
                modelsLoaded: this.options.modelsLoaded,
                onCompareModelsLoaded: () => this.onCompareModelsLoaded(),
                closeModal: () => this.close(),
                hideLoaderOnFieldsLoaded: true
            };

            if (this.instanceComparison) {
                this.getModelFactory().create(this.scope, scopeModel => {
                    this.ajaxGetRequest('remoteAtroCore', {
                        entityName: this.scope,
                        id: this.model.id
                    }).success(attrs => {
                        options.distantModels = [];
                        for (const index in attrs) {
                            let attr = attrs[index];
                            if (attr.error) {
                                let message;
                                if (attr.error.includes('404 Body')) {
                                    message = this.translate('recordDontExistInInstance', 'messages');
                                } else if (attr.error.includes('401 Body')) {
                                    message = this.translate('badTokenInstance', 'messages');
                                } else if (attr.error.includes('403 Body')) {
                                    message = this.translate('dontHaveAccessInInstance', 'messages');
                                } else {
                                    message = this.translate('En error occur with the instance: ') + attr.error;
                                }
                                this.instances[index]._error = message;
                                let distantModel = scopeModel.clone();
                                distantModel.set('_instance', this.instances[index]);
                                options.distantModels.push(distantModel);
                                continue;
                            }

                            for (let key in attr.data) {
                                let instanceUrl = this.instances[index].atrocoreUrl;
                                let value = attr.data[key];
                                if (key.includes('PathsData')) {
                                    if (value && ('thumbnails' in value)) {
                                        for (let size in value['thumbnails']) {
                                            attr.data[key]['thumbnails'][size] = instanceUrl + '/' + value['thumbnails'][size]
                                        }
                                    }
                                }
                            }

                            let distantModel = scopeModel.clone();
                            distantModel.set(attr.data);
                            distantModel.set('_instance', this.instances[index]);
                            options.distantModels.push(distantModel);
                        }
                        options.instances = this.instances;
                        this.createModalView(options);
                    });
                });
            } else if (this.versionComparison) {
                options.scope = this.scope;
                this.getModelFactory().create(this.scope, scopeModel => {
                    // the version is loaded with the data of the comparison
                    let versionModel = scopeModel.clone();
                    versionModel.set({ id: this.currentVersion });
                    options.versionModel = versionModel;
                    options.versions = this.versions;
                    options.modelsLoaded = false;
                    this.collection.reset();
                    this.collection.push(this.model);
                    this.collection.push(versionModel);
                    this.createModalView(options);
                });
            } else {
                if (this.getModels().length < 2) {
                    this.notify(this.translate('youShouldHaveAtLeastOneRecord'));
                    setTimeout(() => this.notify(false), 2000);
                } else if (this.getModels().length > 10) {
                    let message = this.translate('weCannotCompareMoreThan');
                    this.notify(message.replace('%s', 10));
                    setTimeout(() => this.notify(false), 2000);
                } else {
                    options.model = this.getModels()[0];
                    if (this.derivativeComparison) {
                        options.derivativeComparison = true;
                    }
                    this.createModalView(options);
                    this.wait(false);

                }
            }
        },

        createModalView(options) {
            this.createView('modalRecord', this.recordView, options, (view) => {
                this.listenTo(view, 'merge-success', () => this.trigger('merge-success'));

                this.listenTo(view, 'all-fields-panel-rendered', () => {
                    this.$el.find('.modal-body.body').css('overflow-y', 'auto');
                })

                this.listenTo(view, 'all-panels-rendered', () => {
                    this.$el.find('.modal-body.body').css('overflow-y', 'auto');
                    ['merge', 'createSelection'].forEach(action => {
                        $(`button[data-name="${action}"]`).removeClass('disabled');
                        $(`button[data-name="${action}"]`).attr('disabled', false);
                    });
                    $('.button-container a').removeClass('disabled');
                });

                this.listenTo(view, 'layout-refreshed', () => {
                    this.setupRecord();
                })

                view.render();
            });
        },

        getModels() {
            return this.models ?? this.collection?.models ?? [];
        }
    });
});

