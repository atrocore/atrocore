<?php
/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

declare(strict_types=1);

namespace Atro\MetadataPasses;

use Atro\Core\Metadata\CompilationContext;
use Atro\Core\Metadata\Interfaces\MetadataPassInterface;
use Atro\Core\Utils\Util;

final class AddLanguageFields implements MetadataPassInterface
{
    private CompilationContext $context;

    public static function getLoadOrder(): int
    {
        return 1600;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->context = $context;

        $this->prepareMultiLang($metadata);
        $this->setTranslationRequiredLanguage($metadata);
        $this->setLanguageOptions($metadata);
        $this->addActiveLanguages($metadata);
        $this->addEntityFieldScriptLocales($metadata);
    }

    private function prepareMultiLang(array &$data): void
    {
        if (empty($this->context->getConfig('isMultilangActive'))) {
            return;
        }

        if (empty($locales = $this->context->getConfig('inputLanguageList', []))) {
            return;
        }

        $languageLinks = [];
        foreach ($data['entityDefs'] as $scope => $rows) {
            if (!isset($rows['fields']) || !is_array($rows['fields'])) {
                continue 1;
            }
            $toSkip    = [];
            $newFields = [];
            foreach ($rows['fields'] as $field => $params) {
                if (in_array($field, $toSkip)) {
                    continue 1;
                }

                $newFields[$field] = $params;

                if (empty($params['type'])) {
                    continue;
                }

                $multilingual = !empty($data['fields'][$params['type']]['multilingual']);

                if ($multilingual && !empty($params['isMultilang']) && ($rows['links'][$field]['type'] ?? null) !== 'hasOne') {
                    $newFields[$field]['lingualFields'] = [];
                    foreach ($locales as $locale) {
                        $preparedLocale = ucfirst(Util::toCamelCase(strtolower($locale)));

                        $mField = $field . $preparedLocale;

                        $newFields[$field]['lingualFields'][$mField] = $mField;

                        $mParams                    = $params;
                        $mParams['isMultilang']     = false;
                        $mParams['hideParams']      = ['isMultilang'];
                        $mParams['multilangField']  = $field;
                        $mParams['multilangLocale'] = $locale;
                        $mParams['isCustom']        = false;
                        $mParams['required']        = false;
                        $mParams['unique']          = false;

                        if (!empty($mParams['conditionalProperties']['required'])) {
                            unset($mParams['conditionalProperties']['required']);
                        }

                        if (in_array($mParams['type'], ['enum', 'multiEnum'])) {
                            $mParams['notStorable']     = true;
                            $mParams['optionsOriginal'] = $params['options'];
                            if (!empty($mParams['options' . $preparedLocale])) {
                                $mParams['options'] = $mParams['options' . $preparedLocale];
                            }
                            $mParams['emHidden'] = true;
                        }
                        if ($mParams['type'] == 'script' && isset($mParams['script' . $preparedLocale])) {
                            $mParams['script'] = $mParams['script' . $preparedLocale];
                        }

                        if (isset($data['entityDefs'][$scope]['fields'][$mField])) {
                            $mParams  = array_merge($mParams, $data['entityDefs'][$scope]['fields'][$mField]);
                            $toSkip[] = $mField;
                        }

                        foreach (['default', 'defaultValueType', 'defaultAttributes'] as $key) {
                            if (array_key_exists($key, $mParams)) {
                                unset($mParams[$key]);
                            }
                        }

                        $newFields[$mField] = $mParams;

                        if ($params['type'] === 'link' && !empty($rows['links'][$field])) {
                            $data['entityDefs'][$scope]['links'][$mField] = $rows['links'][$field];
                            $languageLinks[] = [$scope, $field, $mField, $locale];
                            $this->copyInheritanceRestriction($data, $scope, $field, $mField);
                        }
                    }
                    $newFields[$field]['lingualFields'] = array_values($newFields[$field]['lingualFields']);
                }
            }
            $data['entityDefs'][$scope]['fields'] = $newFields;
        }

        foreach ($languageLinks as [$scope, $field, $mField, $locale]) {
            $this->addReverseLanguageLink($data, $scope, $field, $mField, $locale);
        }

        foreach ($languageLinks as [$scope, $field, $mField]) {
            $this->markMirrorFieldAsMultilingual($data, $data['entityDefs'][$scope]['links'][$field], $data['entityDefs'][$scope]['links'][$mField]);
        }
    }

    private function addReverseLanguageLink(array &$data, string $scope, string $field, string $languageField, string $locale): void
    {
        $linkDefs      = $data['entityDefs'][$scope]['links'][$field];
        $foreignScope  = $linkDefs['entity'] ?? '';
        $foreign       = $linkDefs['foreign'] ?? '';
        $foreignParams = $data['entityDefs'][$foreignScope]['fields'][$foreign] ?? null;
        $foreignLink   = $data['entityDefs'][$foreignScope]['links'][$foreign] ?? null;
        $languageCode  = $foreign . ucfirst(Util::toCamelCase(strtolower($locale)));

        if (empty($foreignParams) || empty($foreignLink) || isset($data['entityDefs'][$foreignScope]['fields'][$languageCode]['type'])) {
            unset($data['entityDefs'][$scope]['links'][$languageField]['foreign']);
            return;
        }

        $data['entityDefs'][$scope]['links'][$languageField]['foreign'] = $languageCode;

        $data['entityDefs'][$foreignScope]['links'][$languageCode]  = array_merge($foreignLink, ['foreign' => $languageField]);
        $data['entityDefs'][$foreignScope]['fields'][$languageCode] = array_merge(
            $foreignParams,
            $data['entityDefs'][$foreignScope]['fields'][$languageCode] ?? [],
            ['isCustom' => false, 'required' => false, 'multilangField' => $foreign, 'multilangLocale' => $locale]
        );

        $this->copyInheritanceRestriction($data, $foreignScope, $foreign, $languageCode);
    }

    private function markMirrorFieldAsMultilingual(array &$data, array $linkDefs, array $languageLinkDefs): void
    {
        if (($linkDefs['relationType'] ?? null) !== 'oneToOne' || empty($languageLinkDefs['foreign'])) {
            return;
        }

        $mirrorField = &$data['entityDefs'][$linkDefs['entity']]['fields'][$linkDefs['foreign']];

        $mirrorField['isMultilang']     = true;
        $mirrorField['lingualFields'][] = $languageLinkDefs['foreign'];
    }

    private function copyInheritanceRestriction(array &$data, string $scope, string $field, string $languageField): void
    {
        if (in_array($field, $data['scopes'][$scope]['mandatoryUnInheritedFields'] ?? [], true)) {
            $data['scopes'][$scope]['mandatoryUnInheritedFields'][] = $languageField;
        }
    }

    private function setTranslationRequiredLanguage(array &$data): void
    {
        $language = Util::toCamelCase(strtolower($this->context->getConfig('mainLanguage', 'en_Us')));
        if (is_array($data['entityDefs']['Translation']['fields'][$language])) {
            $data['entityDefs']['Translation']['fields'][$language]['required'] = true;
        }
    }

    private function setLanguageOptions(array &$data): void
    {
        $data['multilang']['languageList'] = $data['entityDefs']['Language']['fields']['code']['options'];
        $data['entityDefs']['Translation']['fields']['customizedLanguages']['options'] = $this->getLocaleLanguageCodes();
    }

    private function addActiveLanguages(array &$data): void
    {
        foreach ($data['scopes'] ?? [] as $scope => $scopeDefs) {
            if (empty($scopeDefs['hasActiveLanguages'])) {
                continue;
            }

            $data['entityDefs'][$scope]['fields']['activeLanguages'] = [
                'type'                      => 'array',
                'notStorable'               => true,
                'readOnly'                  => true,
                'layoutDetailDisabled'      => true,
                'layoutListDisabled'        => true,
                'layoutListSmallDisabled'   => true,
                'layoutDetailSmallDisabled' => true,
                'massUpdateDisabled'        => true,
                'importDisabled'            => true,
                'exportDisabled'            => true,
            ];
        }
    }

    private function addEntityFieldScriptLocales(array &$data): void
    {
        if (empty($locales = $this->context->getConfig('inputLanguageList', []))) {
            return;
        }

        $fieldsDefs = &$data['entityDefs']['EntityFieldTypeScript']['fields'];
        if (empty($scriptFieldDefs = $fieldsDefs['script'] ?? null) || empty($previewFieldDefs = $fieldsDefs['preview'] ?? null)) {
            return;
        }

        foreach ($locales as $locale) {
            $field = 'script' . ucfirst(Util::toCamelCase(strtolower($locale)));
            $fieldsDefs[$field] = array_merge($scriptFieldDefs, [
                'isMultilang' => false,
                'required'    => false,
            ]);
            $fieldsDefs[$field]['conditionalProperties']['visible']['conditionGroup'][] = [
                'type'      => 'isTrue',
                'attribute' => 'isMultilang',
            ];

            $previewField = 'preview' . ucfirst(Util::toCamelCase(strtolower($locale)));
            $fieldsDefs[$previewField] = array_merge($previewFieldDefs, [
                'readOnly'    => true,
                'notStorable' => true,
                'isMultilang' => false,
                'required'    => false,
            ]);
            $fieldsDefs[$previewField]['conditionalProperties']['visible']['conditionGroup'][] = [
                'type'      => 'isTrue',
                'attribute' => 'isMultilang',
            ];
        }
    }

    private function getLocaleLanguageCodes(): array
    {
        $codes = [];

        foreach ($this->context->getReferenceData('Locale') as $locale) {
            if (!empty($locale['languageCode'])) {
                $codes[$locale['languageCode']] = true;
            }
        }

        foreach ($this->context->getReferenceData('Language') as $language) {
            if (!empty($language['code'])) {
                $codes[$language['code']] = true;
            }
        }

        return array_keys($codes);
    }
}
