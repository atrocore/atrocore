/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('views/admin/field-manager/fields/code', 'views/fields/varchar', Dep => {

    return Dep.extend({

        validationRegex: /^[a-z]([a-zA-Z0-9_]*[a-zA-Z0-9])?$/,

        setup() {
            Dep.prototype.setup.call(this);

            this.listenTo(this.model, `change:${this.name}`, () => {
                if (!this.model.get('name')) {
                    this.model.set('name', this.model.get(this.name));
                }
            });

            this.listenTo(this.model, 'change:name', () => {
                if (!this.model.get(this.name)) {
                    this.model.set(this.name, this.sanitize(this.model.get('name')));
                }
            });
        },

        validatePattern() {
            this.validationPattern = this.validationRegex;
            this.validationPatternString = this.validationRegex.source;

            return Dep.prototype.validatePattern.call(this);
        },

        sanitize(input) {
            const code = this.proceedWords(input || '').replace(/^[0-9]+/, '');

            return code.charAt(0).toLowerCase() + code.slice(1);
        },

        proceedWords(input) {
            return input
                .split(/[^a-zA-Z0-9]+/)
                .map(word => word.charAt(0).toUpperCase() + word.slice(1).toLowerCase())
                .join('');
        },

        lcfirst(str) {
            if (!str) {
                return str;
            }
            return str.charAt(0).toLowerCase() + str.slice(1);
        }

    });
});
