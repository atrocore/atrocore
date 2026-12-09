/*
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('views/modals/gallery', 'view', Dep => Dep.extend({

    _template: '',

    svelteComponent: null,

    setup() {
        Dep.prototype.setup.call(this);

        this.once('remove', () => {
            if (this.svelteComponent) {
                this.svelteComponent.$destroy();
                this.svelteComponent = null;
            }
        });

        this.listenTo(this, 'gallery:load-more:success', data => {
            this.options.mediaList = data.mediaList;
            this.options.canLoadMore = data.canLoadMore;

            if (this.svelteComponent) {
                this.svelteComponent.$set({
                    mediaList: data.mediaList,
                    canLoadMore: data.canLoadMore
                });
            }
        });

        this.listenToOnce(this.getRouter(), 'routed', () => this.close());
    },

    afterRender() {
        Dep.prototype.afterRender.call(this);

        if (this.svelteComponent) {
            return;
        }

        this.svelteComponent = new Svelte.GalleryModal({
            target: document.body,
            props: {
                mediaList: this.options.mediaList ?? [],
                currentMediaId: this.options.id ?? null,
                canLoadMore: this.options.canLoadMore ?? false,
                onLoadMore: () => this.trigger('gallery:load-more'),
                onClose: () => this.close()
            }
        });
    },

    close() {
        this.remove();
    },

}));
