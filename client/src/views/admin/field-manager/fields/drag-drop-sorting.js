/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('views/admin/field-manager/fields/drag-drop-sorting', 'views/fields/bool', Dep => {

    return Dep.extend({

        savedValue: false,

        setup() {
            Dep.prototype.setup.call(this);

            this.savedValue = !!this.model.get(this.name);

            this.listenTo(this.model, 'sync', this.onModelSync);
            this.listenTo(this.model, 'change:' + this.name, this.onValueChange);
        },

        onModelSync() {
            this.savedValue = !!this.model.get(this.name);
        },

        onValueChange(model, value, options) {
            if (value || !this.savedValue || options.dragDropSortingReverted) {
                return;
            }

            Espo.Ui.confirm(this.translate('dragDropSortingDisableConfirmation', 'messages', 'EntityField'), {
                confirmText: this.translate('Yes'),
                cancelText: this.translate('Cancel'),
                cancelCallback: this.revertValue
            }, this.keepValue, this);
        },

        revertValue() {
            this.model.set(this.name, true, {dragDropSortingReverted: true});
            this.reRender();
        },

        keepValue() {
        }
    });
});
