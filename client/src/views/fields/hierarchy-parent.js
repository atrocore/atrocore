/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('views/fields/hierarchy-parent', ['views/fields/link', 'views/fields/hierarchy-parents'], (Dep, Parents) =>
    Dep.extend({

        setup() {
            Dep.prototype.setup.call(this);

            if (this.model.isNew() && this.getMetadata().get(['scopes', this.model.name, 'fieldValueInheritance'])) {
                this.listenTo(this.model, 'change:parentId', () => {
                    if (this.model.get('parentId')) {
                        this.loadParentData(this.model.get('parentId'));
                    }
                });
            }
        },

        loadParentData: Parents.prototype.loadParentData,

        pushFieldViaType: Parents.prototype.pushFieldViaType,

    })
);
