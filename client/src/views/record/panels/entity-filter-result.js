/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('views/record/panels/entity-filter-result', ['views/record/panels/relationship', 'views/search/search-filter-opener'],
    (Dep, SearchFilterOpener) => Dep.extend({

        readOnly: true,

        entityField: 'searchEntity',

        setup() {
            this.wait(true);

            this.onModelReady(() => {
                this.entityField = this?.options?.defs?.entityField || 'searchEntity';

                this.scope = this.resolveScope();
                this.defs.label = this.resolvePanelName();
                this.url = this.scope;
                this.model.defs.links.entityFilterResult = {
                    entity: this.scope,
                    type: "hasMany"
                }

                this.defs.create = false;
                this.defs.select = false;
                this.defs.unlinkAll = false;
                this.defs.hasLayoutEditor = false;

                if (!this.getAcl().check(this.scope, 'read')) {
                    this.wait(false)
                    return;
                }

                this.buttonList = [{
                    title: this.translate('openSearchFilter'),
                    action: 'openSearchFilter',
                    html: this.getFilterButtonHtml()
                }];

                Dep.prototype.setup.call(this);

                if (!this.defs.hideShowFullList && !this.getPreferences().get('hideShowFullList')) {
                    this.actionList.push({
                        label: 'showFullList',
                        action: 'showFullList'
                    });
                    if (this.getMetadata().get(['clientDefs', this.scope, 'kanbanViewMode'])) {
                        this.actionList.push({
                            label: 'showKanban',
                            action: 'showKanban'
                        });
                    }
                }

                this.listenTo(this.model, `change:${this.entityField}`, () => {
                    let scope = this.model.get(this.entityField);

                    let data = {};
                    if (this.model.get('data')) {
                        data = this.model.get('data');
                    }
                    if (typeof data.whereScope === 'undefined' || data.whereScope !== scope) {
                        data = _.extend(data, {
                            where: null,
                            whereData: null,
                            whereScope: scope,
                        });

                        if (data.field) {
                            for (const key in data.field) {
                                data.field[key] = this.model.get(key);
                            }
                        }

                        this.model.set('data', data);
                    }

                    this.trigger('panel:rebuild', this.options.defs)
                });

                if (this.defs.hiddenWhenField) {
                    this.listenTo(this.model, `change:${this.defs.hiddenWhenField}`, () => this.toggleVisibility());
                }

                this.listenTo(this.model, 'change:prefixEnabled', () => {
                    const newScope = this.resolveScope();
                    this.scope = newScope;
                    this.defs.label  = this.resolvePanelName();
                    this.url = newScope;
                    this.model.defs.links.entityFilterResult = { entity: newScope, type: 'hasMany' };
                    this.trigger('panel:rebuild', this.options.defs);
                });

                if (this.isRendered()) {
                    this.trigger('panel:rebuild', this.options.defs);
                }

                this.wait(false)
            })
        },

        resolveScope() {
            if (this.model.get('prefixEnabled')) {
                return 'Prefix';
            }
            return this.model.get(this.entityField);
        },

        resolvePanelName(){
            if (this.model.get('prefixEnabled')) {
                return 'availablePrefixes';
            }
            return 'entityFilterResult';
        },

        setFilter(filter) {
            let data = this.model.get('data') || {};
            const whereAdditional = this.getWhereAdditional();

            this.collection.where = data.where || [];
            if (whereAdditional) {
                this.collection.whereAdditional = whereAdditional;
            }
        },

        getWhereAdditional() {
            return null
        },

        getFilterButtonHtml() {
            return SearchFilterOpener.prototype.getFilterButtonHtml.call(this, 'data');
        },

        actionOpenSearchFilter() {
            const scope = this.resolveScope();
            if (!scope || !this.getMetadata().get(['scopes', scope])) {
                this.notify(this.translate('The search entity is not valid'), 'error');
                return;
            }

            let whereData = this.model.get('data')?.where;

            if (this.model.get('data')?.whereData
                && (this.model.get('data')?.whereData['queryBuilder']
                    || this.model.get('data')?.whereData['bool']
                    || this.model.get('data')?.whereData['textFilter']
                    || this.model.get('data')?.whereData['savedSearch']
                )
            ) {
                whereData = this.model.get('data')?.whereData;
            }

            SearchFilterOpener.prototype.open.call(this, scope, whereData,
                ({ where, whereData }) => {
                    this.model.set('data', _.extend({}, this.model.get('data'), {
                        where,
                        whereData,
                        whereScope: scope
                    }));
                    this.notify(this.translate('saving', 'messages'));
                    this.ajaxPatchRequest(this.model.name + '/' + this.model.id, { data: this.model.get('data'), _prev: null }).then(() => {
                        this.notify(this.translate('Done'), 'success');
                        this.setFilter(null);
                        this.actionRefresh();
                    });
                }, [], {}, this.getWhereAdditional());
        },

        actionShowFullList(data) {
            let whereData = this.model.get('data').whereData || {}
            const scope   = this.resolveScope();
            this.getStorage().set('listQueryBuilder', scope, whereData);
            this.getStorage().set('treeSelectedNodes', scope, []);
            window.open(`#${scope}`, '_blank');
        },

        actionShowKanban(data) {
            this.getStorage().set('listQueryBuilder', this.scope, this.model.get('data').whereData || {});
            this.getStorage().set('treeSelectedNodes', this.scope, []);
            window.open(`#${this.scope}/kanban`, '_blank');
        },

        afterRender() {
            Dep.prototype.afterRender.call(this);

            if (this.getAcl().check(this.scope, 'read')) {
                $('.panel-entityFilterResult button[data-action="openSearchFilter"]').html(this.getFilterButtonHtml());
            }

            this.toggleVisibility();
        },

        toggleVisibility() {
            if (this.panelVisible()) {
                this.$el.parent().show();
            } else {
                this.$el.parent().hide();
            }
        },

        getNoAccessHtml() {
            const message = this.translate('noAccessToScope', 'exceptions', 'Global')
                .replace('%s', this.translate(this.scope, 'scopeNames'));

            return `
                <div class="list-container">
                    <div class="no-data-container">
                        <span class="ph ph-lock"></span>
                        <span>${message}</span>
                    </div>
                </div>
            `;
        },

        _getHtml(callback) {
            if (!this.getAcl().check(this.scope, 'read')) {
                callback(this.getNoAccessHtml());
                return;
            }

            Dep.prototype._getHtml.call(this, callback);
        },

        panelVisible() {
            if (this.defs.hiddenWhenField && this.model.get(this.defs.hiddenWhenField)) {
                return false;
            }

            return !!(this.model.get('prefixEnabled') || this.model.get(this.entityField));
        },

    })
);