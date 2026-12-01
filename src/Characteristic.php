<?php
/**
 * Characteristic plugin for Craft CMS 3.x
 *
 * Drill-drown on element characteristics
 *
 * @link      https://www.venveo.com
 * @copyright Copyright (c) 2019 Venveo
 */

namespace venveo\characteristic;

use Craft;
use craft\base\Element;
use craft\base\Plugin;
use craft\events\DefineFieldLayoutFieldsEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterCpSettingsEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\fieldlayoutelements\LightswitchField;
use craft\fieldlayoutelements\TextField;
use craft\fieldlayoutelements\TitleField;
use craft\helpers\UrlHelper;
use craft\services\Elements;
use craft\services\Fields;
use craft\services\UserPermissions;
use craft\models\FieldLayout;
use craft\web\Response;
use craft\web\twig\variables\Cp;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use venveo\characteristic\elements\Characteristic as CharacteristicElement;
use venveo\characteristic\elements\CharacteristicLinkBlock as CharacteristicLinkBlockElement;
use venveo\characteristic\elements\CharacteristicValue as CharacteristicValueElement;
use venveo\characteristic\fields\Characteristics as CharacteristicsField;
use venveo\characteristic\services\CharacteristicGroups;
use venveo\characteristic\services\CharacteristicLinkBlocks;
use venveo\characteristic\services\Characteristics;
use venveo\characteristic\services\CharacteristicValues;
use venveo\characteristic\variables\CharacteristicVariable;
use yii\base\Event;

/**
 * Class Characteristic
 *
 * @author    Venveo
 * @package   Characteristic
 * @since     1.0.0
 *
 * @property  CharacteristicGroups $characteristicGroups
 * @property  Characteristics $characteristics
 * @property  CharacteristicValues $characteristicValues
 * @property  CharacteristicLinkBlocks $characteristicLinkBlocks
 */
class Characteristic extends Plugin
{
    // Static Properties
    // =========================================================================
    public const PERMISSION_EDIT_GROUP = 'editCharacteristicGroup';

    public static ?self $plugin = null;

    // Public Properties
    // =========================================================================

    public bool $hasCpSettings = true;
    public bool $hasCpSection = true;

    // 1.0.0.2 = 1.0.0-beta.11
    public string $schemaVersion = '1.0.0.2';

    // Public Methods
    // =========================================================================

    public static function config(): array
    {
        return [
            'components' => [
                'characteristicGroups' => ['class' => CharacteristicGroups::class],
                'characteristics' => ['class' => Characteristics::class],
                'characteristicValues' => ['class' => CharacteristicValues::class],
                'characteristicLinkBlocks' => ['class' => CharacteristicLinkBlocks::class],
            ],
        ];
    }

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();
        self::$plugin = $this;

        $this->_registerCpRoutes();
        $this->_registerProjectConfig();
        $this->_registerElementTypes();
        $this->_registerFieldTypes();
        $this->_registerVariables();
        $this->_registerPermissions();
        $this->_registerFieldLayoutElements();

        // Craft 4.8+ calls Relations::deleteLeftoverRelations() at the end of
        // Element::afterPropagate(). It removes every relation whose field is not a
        // BaseRelationField, which wipes the owner -> value rows this plugin writes
        // and the drilldown filters on. EVENT_AFTER_PROPAGATE fires right after that
        // cleanup, so rebuild the owner rows from the link blocks there.
        Event::on(
            Element::class,
            Element::EVENT_AFTER_PROPAGATE,
            function(Event $event) {
                $this->characteristicLinkBlocks->syncOwnerRelations($event->sender);
            }
        );

        Event::on(
            Cp::class,
            Cp::EVENT_REGISTER_CP_SETTINGS,
            function (RegisterCpSettingsEvent $event) {
                $event->settings['Content']['characteristics'] = [
                    'icon' => $this->cpNavIconPath(),
                    'url' => 'settings/characteristics',
                    'label' => Craft::t('characteristic', 'Characteristics'),
                ];
            }
        );
    }

    public function getSettingsResponse(): ?Response
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('settings/characteristics'));
    }

    public function getCpNavItem(): ?array
    {
        if (count(static::$plugin->characteristicGroups->getAllGroups())) {
            $navItem = parent::getCpNavItem();
            $navItem['label'] = Craft::t('characteristic', 'Characteristics');
            $navItem['url'] = UrlHelper::cpUrl('characteristics');
            return $navItem;
        }
        return null;
    }

    private function _registerCpRoutes(): void
    {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function (RegisterUrlRulesEvent $event) {
                $event->rules['settings/characteristics'] = 'characteristic/settings/index';
                $event->rules['settings/characteristics/new'] = 'characteristic/settings/edit-group';
                $event->rules['settings/characteristics/<groupId:\d+>'] = 'characteristic/settings/edit-group';

                $event->rules['characteristics'] = 'characteristic/characteristics/index';
                $event->rules['characteristics/<groupHandle:{handle}>'] = 'characteristic/characteristics/index';
                $event->rules['characteristics/<groupHandle:{handle}>/new'] = [
                    'route' => 'elements/edit',
                    'defaults' => ['elementType' => CharacteristicElement::class],
                ];

                $event->rules['characteristics/<groupHandle:{handle}>/<elementId:\d+>'] = [
                    'route' => 'elements/edit',
                    'defaults' => ['elementType' => CharacteristicElement::class],
                ];
                $event->rules['characteristics/<groupHandle:{handle}>/<characteristicId:\d+>/<valueId:\d+>'] = 'characteristic/characteristic-values/edit-value';
                $event->rules['characteristics/<groupHandle:{handle}>/<characteristicId:\d+>/new'] = 'characteristic/characteristic-values/edit-value';
            }
        );
    }

    private function _registerFieldLayoutElements(): void
    {
        Event::on(
            FieldLayout::class,
            FieldLayout::EVENT_DEFINE_NATIVE_FIELDS,
            function(DefineFieldLayoutFieldsEvent $event) {
                $fieldLayout = $event->sender;

                if ($fieldLayout->type !== CharacteristicElement::class) {
                    return;
                }

                $event->fields[] = new TitleField([
                    'mandatory' => true,
                    'label' => Craft::t('app', 'Title'),
                    'instructions' => Craft::t('characteristic', 'Enter a descriptive name for the characteristic.'),
                ]);

                $event->fields[] = new TextField([
                    'attribute' => 'handle',
                    'label' => Craft::t('app', 'Handle'),
                    'mandatory' => true,
                    'instructions' => Craft::t('characteristic', 'How you’ll reference this characteristic in your templates.'),
                ]);

                $event->fields[] = new LightswitchField([
                    'attribute' => 'allowCustomOptions',
                    'label' => Craft::t('characteristic', 'Allow custom options'),
                    'instructions' => Craft::t('characteristic', 'Whether editors can provide custom values for this characteristic.'),
                ]);

                $event->fields[] = new LightswitchField([
                    'attribute' => 'required',
                    'label' => Craft::t('characteristic', 'Required'),
                    'instructions' => Craft::t('characteristic', 'Whether elements must include a value for this characteristic.'),
                ]);

                $event->fields[] = new TextField([
                    'attribute' => 'maxValues',
                    'label' => Craft::t('characteristic', 'Maximum values'),
                    'instructions' => Craft::t('characteristic', 'Limit the number of values that can be selected, or leave blank for unlimited.'),
                    'type' => 'number',
                ]);
            }
        );
    }

    private function _registerProjectConfig(): void
    {
        Craft::$app->projectConfig
            ->onAdd('characteristicGroups.{uid}', [$this->characteristicGroups, 'handleChangedGroup'])
            ->onUpdate('characteristicGroups.{uid}', [$this->characteristicGroups, 'handleChangedGroup'])
            ->onRemove('characteristicGroups.{uid}', [$this->characteristicGroups, 'handleDeletedGroup']);
    }

    private function _registerElementTypes(): void
    {
        Event::on(
            Elements::class,
            Elements::EVENT_REGISTER_ELEMENT_TYPES,
            function (RegisterComponentTypesEvent $event) {
                $event->types[] = CharacteristicElement::class;
                $event->types[] = CharacteristicLinkBlockElement::class;
                $event->types[] = CharacteristicValueElement::class;
            }
        );
    }

    private function _registerFieldTypes(): void
    {
        Event::on(
            Fields::class,
            Fields::EVENT_REGISTER_FIELD_TYPES,
            function (RegisterComponentTypesEvent $event) {
                $event->types[] = CharacteristicsField::class;
            }
        );
    }

    private function _registerVariables(): void
    {
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT,
            function (Event $event) {
                /** @var CraftVariable $variable */
                $variable = $event->sender;
                $variable->set('characteristic', CharacteristicVariable::class);
            }
        );
    }

    private function _registerPermissions(): void
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function (RegisterUserPermissionsEvent $event) {
                $plugin = self::$plugin;
                if ($plugin === null) {
                    return;
                }

                $groups = $plugin->characteristicGroups->getAllGroups();

                foreach ($groups as $group) {
                    $event->permissions[] = [
                        'heading' => Craft::t('characteristic', 'Characteristic Group - {groupName}', [
                            'groupName' => $group->name,
                        ]),
                        'permissions' => [
                            self::PERMISSION_EDIT_GROUP . ':' . $group->uid => [
                                'label' => Craft::t('characteristic', 'Edit {groupName}', [
                                    'groupName' => $group->name,
                                ]),
                            ],
                        ],
                    ];
                }
            }
        );
    }
}
