/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('views/admin/page', ['view'], function (Dep) {

    return Dep.extend({

        template: 'admin/page',

        setup() {
            this.once('after:render', () => {
                window.SveltePageContext.set(this.getPageContext());
                this.renderSvelteComponent();

                const page = this.options.page;
                if (page) {
                    this.logToNavigationHistory(page);
                }
            });
        },

        getPageContext() {
            return {
                pageId: this.cid,
                scope: 'Settings',
                mode: 'detail',
                model: this.model,
                isAdminPage: true,
                leftSidebar: { enabled: true }
            };
        },

        renderSvelteComponent() {
            const page = this.options.page;
            if (!page) return;

            // a page without a component of its own is a settings page, built from the layout "Settings/<page>"
            const componentName = page.charAt(0).toUpperCase() + page.slice(1) + 'Component';
            const component = Svelte[componentName] || Svelte.SettingsPageComponent;

            if (!component) {
                console.error(`Svelte component not found: ${componentName}`);
                return;
            }

            new component({
                target: this.$el.find('#admin-page-content').get(0),
                props: {page: page},
            });
        },

        updatePageTitle() {
            const page = this.options.page;
            if (page) {
                this.setPageTitle(this.getLanguage().translate(page, 'labels', 'Admin'));
            }
        }
    });
});
