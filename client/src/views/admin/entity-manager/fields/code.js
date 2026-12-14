/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('views/admin/entity-manager/fields/code', 'views/fields/varchar', Dep => {

    return Dep.extend({

        // the prefix the code of a subtype must start with, e.g. "ExportFeedType"
        subtypePrefix: '',

        setup() {
            Dep.prototype.setup.call(this);

            this.subtypePrefix = this.getSubtypePrefix();

            this.listenTo(this.model, 'change:code', () => {
                const name = this.getNameFromCode();
                if (!name) {
                    return;
                }
                if (!this.model.get('name')) {
                    this.model.set('name', this.getLabelPrefix() + name);
                }
                if (!this.model.get('namePlural')) {
                    this.model.set('namePlural', this.getLabelPrefix() + name + 's');
                }
            });

            this.listenTo(this.model, 'change:name', () => {
                const previousName = this.model.previous('name');
                const name = this.model.get('name') || '';
                const labelPrefix = this.getLabelPrefix();
                const shortName = labelPrefix && name.startsWith(labelPrefix) ? name.slice(labelPrefix.length) : name;

                if (!this.getNameFromCode()) {
                    this.model.set('code', this.subtypePrefix + this.sanitize(shortName));
                }

                // the name of a subtype is suggested with the name of the supertype once, the user can change it
                if (labelPrefix && shortName && !previousName && !name.startsWith(labelPrefix)) {
                    this.model.set('name', labelPrefix + name);
                }
            });

            this.listenTo(this.model, 'change:type change:supertypeEntityId', () => {
                if (this.model.id) {
                    return;
                }

                const suffix = this.getNameFromCode();
                this.subtypePrefix = this.getSubtypePrefix();
                this.model.set('code', this.subtypePrefix + suffix);
            });
        },

        validatePattern() {
            if (this.model.id) {
                return false;
            }

            const pattern = '^' + this.subtypePrefix.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '[A-Z][A-Za-z0-9]*$';

            this.validationPattern = new RegExp(pattern);
            this.validationPatternString = pattern;

            return Dep.prototype.validatePattern.call(this);
        },

        getSubtypePrefix() {
            if (this.model.get('type') === 'Subtype' && this.model.get('supertypeEntityId')) {
                return this.model.get('supertypeEntityId') + 'Type';
            }

            return '';
        },

        // the suggested start of the name of a subtype, e.g. "Foo: "
        getLabelPrefix() {
            if (this.model.id || !this.subtypePrefix) {
                return '';
            }

            return this.translate(this.model.get('supertypeEntityId'), 'scopeNames') + ': ';
        },

        getNameFromCode() {
            const code = this.model.get('code') || '';

            return this.subtypePrefix && code.startsWith(this.subtypePrefix) ? code.slice(this.subtypePrefix.length) : code;
        },

        sanitize(input) {
            const code = this.proceedWords(input || '').replace(/^[0-9]+/, '');

            return code.charAt(0).toUpperCase() + code.slice(1);
        },

        proceedWords(input) {
            return input
                .split(/[^a-zA-Z0-9]+/)
                .map(word => word.charAt(0).toUpperCase() + word.slice(1).toLowerCase())
                .join('');
        },

    });
});
