/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('views/entity/fields/delete-values-after-unlinking-classification', 'views/fields/bool', Dep => {

    return Dep.extend({

        setup() {
            Dep.prototype.setup.call(this);

            // the visibility is defined by the conditional properties of the field: without classifications the option is unchecked
            this.listenTo(this.model, 'change:hasClassification', () => {
                if (!this.model.get('hasClassification')) {
                    this.model.set(this.name, false);
                }
            });
        }
    });
});
