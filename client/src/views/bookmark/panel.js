/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('views/bookmark/panel', 'view', function (Dep) {
    return Dep.extend({
        template: 'bookmark/panel',

        loadingGroups: false,

        groups: [],

        rowActionsViewEntity: 'views/bookmark/record/row-actions/bookmarked-entity',

        events: {
            'click [data-action="showMore"]': function (e) {
                $(e.currentTarget).addClass('disabled');
                $(e.currentTarget).parent().find('img').css('display', 'block');

                this.fetchCollectionGroups(() => {
                    this.reRender()
                }, this.collection.length)

            },
            'click [data-action="compare"]': function (e) {
                this.compareEntities($(e.currentTarget).data('key'))
            },
            'click [data-action="merge"]': function (e) {
                this.compareEntities($(e.currentTarget).data('key'), true)
            },
        },

        setup() {
            this.groups = [];
            this.collection = null;
            this.getCollectionFactory().create('Bookmark', collection => {
                this.collection = collection;
                this.loadingGroups = true
                this.once('after:render', () => {
                    this.fetchCollectionGroups(() => {
                        this.loadingGroups = false
                        this.reRender()
                    })
                })
            });
        },

        data() {
            return {
                groups: this.groups,
                loadingGroups: this.loadingGroups,
                showMoreActive: this.canLoadMore()
            };
        },

        canLoadMore() {
            return this.collection.length && (this.collection.length < this.collection.total);
        },

        fetchCollectionGroups(callback, offset = 0) {
            this.ajaxGetRequest('Bookmark', {
                maxSize: 10,
                offset: offset,
            }).then(data => {
                if (this.groups.length) {
                    let keys = this.groups.map(group => group.key);
                    data.list.forEach((el) => {
                        if (!keys.includes(el.key)) {
                            this.groups.push(el)
                        } else {
                            this.groups.forEach((group, key) => {
                                if (el.key === group.key) {
                                    this.groups[key].collection = [...group.collection, ...el.collection];
                                    this.groups[key].rowList = [...group.rowList, ...el.rowList];
                                }
                            })
                        }
                    })
                } else {
                    this.groups = data.list;
                }

                if (!this.getConfig().get('tabIconsDisabled')) {
                    this.groups.forEach((group, key) => {
                        let icon = this.getTabIcon(this.groups[key].key);

                        if (!icon) {
                            icon = this.getDefaultTabIcon(this.groups[key].key);
                        }

                        this.groups[key].icon = icon;
                    });
                }

                this.collection.total = data.total;
                let length = 0;
                this.groups.forEach(group => {
                    length += group.collection.length;
                })
                this.collection.length = length;

                callback();

                this.groups.forEach((group, key) => {
                    let rowActionViewKey = 'rowActionView' + group.key;
                    this.getModelFactory().create(null, model => {
                        model.set(group);
                        this.createView(rowActionViewKey, this.rowActionsViewEntity, {
                            el: `${this.options.el} .group[data-name="${group.key}"] .action`,
                            key: group.key,
                            model: model,
                            acl: this.options.acl
                        }, view => view.render())
                    })
                })
            });
        },

        afterRender() {
            Dep.prototype.afterRender.call(this);
            this.buildGroups();
        },

        buildGroups() {
            if (!this.groups || this.groups.length < 1) {
                return;
            }
            if (this.groups.length === 1) {
                this.$el.find('.group .list-container').css('min-height', '300px')
            }
            this.groups.forEach((group, key) => {
                this.getCollectionFactory().create(group.key, groupCollection => {
                    this.initGroupCollection(group, groupCollection, () => {
                        let viewName = 'views/bookmark/record/list';
                        let options = {
                            collection: groupCollection,
                            listLayout: {
                                rows: [
                                    [
                                        {
                                            name: "name",
                                            link: true,
                                            notSortable: true
                                        }
                                    ]
                                ]
                            },
                            el: `${this.options.el} .group[data-name="${group.key}"] .list-container`,
                        };

                        this.clearView('bookmark' + group.key)
                        this.createView('bookmark' + group.key, viewName, options, view => {
                            view.render();
                            this.listenTo(view, 'unbookmarked-' + group.key, (bookmarkId) => {
                                let bookmark = this.collection.get(bookmarkId)
                                groupCollection.remove(bookmark.get('entityId'));
                                this.groups[key].collection = this.groups[key].collection.filter(item => item.id !== bookmarkId)
                                this.groups[key].rowList = this.groups[key].rowList.filter(id => id !== bookmarkId)
                                view.$el.find('[data-id="' + bookmark.get('entityId') + '"]').remove()
                                if (!this.groups[key].collection.length) {
                                    $(`${this.options.el} .group[data-name="${group.key}"]`).remove()
                                }
                            })
                        });
                    });
                });
            });
        },

        initGroupCollection(group, groupCollection, callback) {
            groupCollection.url = group.key;
            groupCollection.maxSize = group.collection.length;
            groupCollection.total = group.collection.length;
            groupCollection.sortBy = 'name';
            groupCollection.data.select = 'id,name'
            groupCollection.where = [
                {
                    "type": "bool",
                    "value": ['onlyBookmarked']
                }
            ]

            group.collection.forEach(item => {
                this.getModelFactory().create(group.key, model => {
                    model.set({
                        id: item.entityId,
                        name: item.entityName,
                        bookmarkId: item.id
                    });
                    groupCollection.add(model);
                });

                this.getModelFactory().create('Bookmark', model => {
                    if (this.collection.get(item.id)) {
                        this.collection.remove(item.id);
                    }
                    model.set(item);
                    this.collection.add(model);
                })
            });
            callback();
        },

        compareEntities(groupKey, merging = false) {
            let group = this.groups.find(group => group.key === groupKey);
            let entityType = group.key;
            let entityIds = this.getView('bookmark' + entityType).collection.models.map(v => v.id);

            // the records are loaded by the comparison with all their relations in a single request
            const scopeDefs = this.getMetadata().get(['scopes', entityType]) || {};
            const compareDataSupported = ['Base', 'Hierarchy'].includes(scopeDefs.type)
                && !scopeDefs.primaryEntityId
                && !this.getMetadata().get(['clientDefs', entityType, 'modalViews', 'compare']);

            if (compareDataSupported) {
                Promise.all(entityIds.map(id => new Promise(resolve => {
                    this.getModelFactory().create(entityType, model => {
                        model.id = id;
                        resolve(model);
                    });
                }))).then(models => {
                    this.createView('dialog', 'views/modals/compare', {
                        models: models,
                        scope: entityType,
                        merging: merging,
                        modelsLoaded: false
                    }, function (dialog) {
                        dialog.render();
                    });
                });
                return;
            }

            this.getCollectionFactory().create(entityType, collection => {
                collection.where = [{
                    attribute: 'id',
                    type: 'in',
                    value: entityIds
                }];

                collection.maxSize = 10;

                if(this.getMetadata().get(['scopes', entityType, 'hasAttribute'])) {
                    collection.data.allAttributes = true;
                    collection.data.completeAttrDefs = true;
                }

                collection.fetch().then(() => {
                    let view = this.getMetadata().get(['clientDefs', entityType, 'modalViews', 'compare']) || 'views/modals/compare'
                    this.createView('dialog', view, {
                        models: collection.models,
                        scope: entityType,
                        merging: merging
                    }, function (dialog) {
                        dialog.render();
                    });
                })
            });
        }
    });
});
