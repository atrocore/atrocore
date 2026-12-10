/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('views/admin/field-manager/fields/text-filter-fields', 'views/fields/multi-enum', Dep => {

    return Dep.extend({

        setup() {
            Dep.prototype.setup.call(this);

            this.prepareOptionsList();
            this.listenTo(this.model, 'change:foreignEntityId', () => {
                this.prepareOptionsList();
                this.reRender();
            });
        },

        prepareOptionsList() {
            this.params.options = [];
            this.translatedOptions = {};

            const scope = this.model.get('foreignEntityId');
            if (!scope) {
                return;
            }

            const fieldDefs = this.getMetadata().get(['entityDefs', scope, 'fields']) || {};

            Object.keys(fieldDefs).forEach(field => {
                const defs = fieldDefs[field] || {};

                if (
                    !this.getMetadata().get(['fields', defs.type, 'textFilter'])
                    || defs.type === 'link'
                    || defs.disabled
                    || defs.notStorable
                    || defs.emHidden
                    || defs.filterDisabled
                    || defs.textFilterDisabled
                    || defs.attributeId
                ) {
                    return;
                }

                this.params.options.push(field);
                this.translatedOptions[field] = this.translate(field, 'fields', scope);
            });
        },

    });
});
