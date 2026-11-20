<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Icinga\Module\Director\Forms\DictionaryElements;

use Icinga\Application\Config;
use Icinga\Module\Director\Db;
use Icinga\Module\Director\Db\DbUtil;
use Icinga\Module\Director\Forms\CustomVariablesForm;
use Icinga\Module\Director\Forms\Validator\DatalistEntryValidator;
use Icinga\Module\Director\Objects\DirectorDatalistEntry;
use Icinga\Module\Director\Web\Form\Element\ArrayElement;
use Icinga\Module\Director\Web\Form\Element\IplBoolean;
use Icinga\Module\Director\Web\Form\Element\SensitiveElement;
use ipl\Html\Attributes;
use ipl\Html\Contract\FormElement;
use ipl\Html\FormElement\FieldsetElement;
use ipl\Html\HtmlElement;
use ipl\Html\Text;
use ipl\Validator\CallbackValidator;
use ipl\Web\FormElement\TermInput;
use ipl\Web\Url;
use PDO;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Zend_Db_Adapter_Abstract;

/**
 * @phpstan-type DictionaryItemDataType array{
 *      name: string,
 *      value?: mixed
 *  }
 */
class DictionaryItem extends FieldsetElement
{
    protected $defaultAttributes = ['class' => ['no-border', 'dictionary-item']];

    /** @var array Dictionary Item Fields */
    protected $fields;

    /** @var ?FormElement Remove button */
    private ?FormElement $removeButton = null;

    /** @var bool Whether a removable item offers the Required toggle */
    private bool $allowRequiredToggle = true;

    /** @var bool Whether the item offers an input for its value */
    private bool $showValue = true;

    public function __construct(string $name, array $items, $attributes = null)
    {
        $this->fields = $items;

        parent::__construct($name, $attributes);
    }

    private static function getDb(): Zend_Db_Adapter_Abstract
    {
        return Db::fromResourceName(Config::module('director')->get('db', 'resource'))->getDbAdapter();
    }

    /**
     * Fetch the item type of a dynamic-array/datalist for a given property uuid.
     *
     * @param UuidInterface $uuid
     *
     * @return ?string
     */
    private static function fetchItemType(UuidInterface $uuid): ?string
    {
        $db = static::getDb();
        $query = $db->select()
            ->from(
                ['dp' => 'director_property'],
                ['value_type' => 'dp.value_type']
            )
            ->where('dp.parent_uuid = ?', Db\DbUtil::quoteBinaryCompat($uuid->getBytes(), $db));

        $itemType = $db->fetchOne($query);

        return $itemType === false ? null : $itemType;
    }

    /**
     * Fetch datalist entries for a given property uuid.
     *
     * Only returns entries the current user is allowed to see, unrestricted
     * entries plus entries allowed for one of the user's roles.
     *
     * @param UuidInterface $uuid
     *
     * @return array
     */
    private static function fetchDataListEntries(UuidInterface $uuid): array
    {
        $db = static::getDb();
        $query = $db->select()
            ->from(
                ['dle' => 'director_datalist_entry'],
                [
                    'entry_name'    => 'dle.entry_name',
                    'entry_value'   => 'dle.entry_value',
                    'allowed_roles' => 'dle.allowed_roles'
                ]
            )
            ->join(['dl' => 'director_datalist'], 'dl.id = dle.list_id', [])
            ->join(['dpl' => 'director_property_datalist'], 'dl.uuid = dpl.list_uuid', [])
            ->where('dpl.property_uuid = ?', Db\DbUtil::quoteBinaryCompat($uuid->getBytes(), $db));

        $entries = [];
        foreach ($db->fetchAll($query, [], PDO::FETCH_ASSOC) as $row) {
            if (DirectorDatalistEntry::isAllowedForCurrentUser($row['allowed_roles'])) {
                $entries[$row['entry_name']] = $row['entry_value'];
            }
        }

        return $entries;
    }

    /**
     * Get the text that stands for a stored value of a non-strict datalist that takes strings
     *
     * @param mixed $value
     *
     * @return string The entry name or free text, empty for a value that the field cannot show
     */
    private static function getDatalistText(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    protected function assemble(): void
    {
        if (empty($this->fields)) {
            return;
        }

        $this->addElement('hidden', 'name', ['value' => $this->fields['key_name'] ?? '']);
        $this->addElement('hidden', 'type', ['value' => $this->fields['value_type'] ?? '']);
        $this->addElement('hidden', 'label', ['value' => $this->fields['label'] ?? '']);
        $this->addElement('hidden', 'parent_type', ['value' => $this->fields['parent_type'] ?? '']);

        $this->addElement('hidden', 'inherited');
        $this->addElement('hidden', 'inherited_from');

        $valElementName = 'var';
        // Read the type off the db-fetched fields, not the hidden field. A submitted
        // request repopulates that field before assemble() runs, so a tampered value
        // could downgrade a strict datalist to a plain string and skip its validator.
        $type = $this->fields['value_type'] ?? '';
        $label = $this->getElement('label')->getValue();
        $name = $this->getElement('name')->getValue() ?? '';
        $isTopLevel = empty($this->getElement('parent_type')->getValue());
        $isContainer = in_array($type, ['fixed-dictionary', 'dynamic-dictionary'], true);

        $uuid = Uuid::fromBytes($this->fields['uuid']);
        $itemType = str_starts_with($type, 'datalist-') ? self::fetchItemType($uuid) : null;

        if ($label === null) {
            $label = $name;
        }

        $typeLabel = $this->getTypeLabel($type, $itemType);

        if ($this->removeButton !== null) {
            $this->addAttributes(['class' => ['removable']]);
            if ($this->allowRequiredToggle) {
                $this->addElement('checkbox', 'item_required_' . $this->getName(), [
                    'label' => $this->translate('Required in inheriting objects'),
                    'class' => 'item-required-checkbox',
                    'value' => ($this->fields['required_current'] ?? false) ? 'y' : 'n'
                ]);
            }

            if (! $isTopLevel) {
                $this->addHtml(new HtmlElement('div', null, $this->removeButton));
            }
        }

        if ($isTopLevel) {
            // The remove button goes inside the legend itself, not next to it. A
            // collapsed item is clipped down to the legend's own height, so anything
            // outside the legend (like a separately positioned remove button) gets
            // cut off.
            $legendContent = [Text::create($label . ' (' . $typeLabel . ')')];
            if ($this->removeButton !== null) {
                $legendContent[] = $this->removeButton;
            }

            $this->prependHtml(new HtmlElement('legend', null, ...$legendContent));
            $this->addAttributes([
                'class' => 'collapsible',
                'data-toggle-element' => 'legend',
                'data-visible-height' => 0,
            ]);
        }

        if ($isTopLevel && ! $isContainer) {
            $this->addElement('text', 'key_name_display', [
                'label' => $this->translate('Key Name'),
                'value' => $name,
                'disabled' => true,
                'ignore' => true,
            ]);
        }

        if (! $this->showValue) {
            return;
        }

        // Pass down this item's own stored value, so each child gets its current value
        // too. Without this, a nested sensitive field has nothing to fall back on when
        // it comes back blank.
        $children = static::fetchChildrenItems(
            $uuid,
            $this->fields['value_type'] ?? '',
            ['value' => $this->fields['value'] ?? []]
        );
        $inherited = $this->getElement('inherited')->getValue();
        $inheritedFrom = $this->getElement('inherited_from')->getValue();

        $placeholder = '';
        if (! CustomVariablesForm::isValueUnset($inherited)) {
            $placeholder = $inherited . ' (' . sprintf($this->translate('Inherited from %s'), $inheritedFrom) . ')';
        }

        $valueLabel = $isTopLevel
            ? $this->translate('Value') . ' (' . $typeLabel . ')'
            : $label . ' (' . $typeLabel . ')';

        if ($type === 'number') {
            $this->addElement(
                'number',
                $valElementName,
                [
                    'label' => $valueLabel,
                    'placeholder' => $placeholder,
                    'step' => 'any'
                ]
            );
        } elseif ($type == 'bool') {
            $valueElement = new IplBoolean($valElementName, ['label' => $label]);
            if (! CustomVariablesForm::isValueUnset($inherited)) {
                $caption = $inherited === 'y' ? $this->translate('Yes') : $this->translate('No');
                $valueElement->setOptions(['' => $caption . ' ('
                    . sprintf($this->translate('Inherited from %s'), $inheritedFrom) . ')',
                    'y' => $this->translate('Yes'),
                    'n' => $this->translate('No')
                ]);
            }

            $this->addElement($valueElement);
        } elseif ($type === 'sensitive') {
            if (! CustomVariablesForm::isValueUnset($inherited)) {
                $placeholder = $this->translate('Inherited value') . ' ('
                    . sprintf($this->translate('Inherited from %s'), $inheritedFrom) . ')';
            }

            $this->addElement(
                new SensitiveElement(
                    $valElementName,
                    [
                        'label' => $valueLabel,
                        'placeholder' => $placeholder,
                        'autocomplete' => 'off'
                    ]
                )
            );
        } elseif ($type === 'dynamic-array') {
            $this->addElement((new ArrayElement($valElementName))
                ->shouldAutoSubmit()
                ->setVerticalTermDirection()
                ->setPlaceHolder($placeholder)
                ->setLabel($valueLabel));
        } elseif (str_starts_with($type, 'datalist-')) {
            $isStrict = substr($type, strlen('datalist-')) === 'strict';
            $datalistEntries = self::fetchDataListEntries($uuid);
            if ($itemType === 'string') {
                if (! CustomVariablesForm::isValueUnset($inherited)) {
                    $placeholder = ($datalistEntries[$inherited] ?? $inherited) . ' ('
                        . sprintf($this->translate('Inherited from %s'), $inheritedFrom) . ')';
                }

                if ($isStrict) {
                    $this->addElement(
                        'select',
                        $valElementName,
                        [
                            'label' => $valueLabel,
                            'value' => '',
                            // Keep the empty value so saving does not create a local override.
                            'options' => ['' => $placeholder !== ''
                                ? $placeholder
                                : $this->translate('- Please choose -')]
                                + $datalistEntries
                        ]
                    );
                } else {
                    $fieldsetName = $this->getName();
                    $listEntriesInput = $this->createElement('text', $valElementName, [
                        'autocomplete' => 'off',
                        'ignore' => true,
                        'label' => $valueLabel,
                        'placeholder' => $placeholder,
                        'data-enrichment-type' => 'completion',
                        'data-auto-submit' => true,
                        'data-term-suggestions' => "#{$valElementName}-suggestions-{$fieldsetName}",
                        'data-suggest-url' => Url::fromPath('director/suggestions/datalist-entry', [
                            'uuid' => Uuid::fromBytes($this->fields['uuid'])->toString(),
                            'showCompact' => true,
                            '_disableLayout' => true
                        ])
                    ]);

                    $fieldset = new HtmlElement('fieldset');
                    $this->registerElement($listEntriesInput);
                    $searchInput = $this->createElement('hidden', "{$valElementName}-search", ['ignore' => true]);
                    // The completion script looks this field up as "<name of the text input>-search", by name or
                    // ID. The nested name differs, so only the ID lets the script submit the chosen entry.
                    $searchInput->getAttributes()->registerAttributeCallback(
                        'id',
                        fn(): string => sprintf('%s[%s]-search', $this->getValueOfNameAttribute(), $valElementName),
                    );
                    $this->registerElement($searchInput);
                    $fieldset->addHtml($searchInput);
                    $labelInput = $this->createElement('hidden', "{$valElementName}-label", ['ignore' => true]);
                    $this->registerElement($labelInput);
                    $fieldset->addHtml($labelInput);

                    $this->decorate($listEntriesInput);

                    $fieldset->addHtml(
                        $listEntriesInput,
                        new HtmlElement('div', Attributes::create([
                            'id' => "{$valElementName}-suggestions-{$fieldsetName}",
                            'class' => 'search-suggestions'
                        ]))
                    );

                    $this->addHtml($fieldset);
                }
            } elseif ($itemType === 'dynamic-array') {
                $listEntriesInput = (new ArrayElement($valElementName))
                    ->shouldAutoSubmit()
                    ->setPlaceHolder($placeholder)
                    ->setSuggestedValues($datalistEntries)
                    ->setVerticalTermDirection()
                    ->setSuggestionUrl(Url::fromPath('director/suggestions/datalist-entry', [
                        'uuid' => Uuid::fromBytes($this->fields['uuid'])->toString(),
                        'showCompact' => true,
                        '_disableLayout' => true
                    ]));

                if ($isStrict) {
                    $termValidator = function (array $terms) use ($datalistEntries) {
                        (new DatalistEntryValidator())
                            ->setDatalistEntries($datalistEntries)
                            ->isValid($terms);
                    };

                    $listEntriesInput
                        ->setLabel($valueLabel)
                        ->on(TermInput::ON_ENRICH, $termValidator)
                        ->on(TermInput::ON_ADD, $termValidator)
                        ->on(TermInput::ON_PASTE, $termValidator)
                        ->on(TermInput::ON_SAVE, $termValidator);
                } else {
                    $listEntriesInput->setLabel($valueLabel);
                }

                $this->addElement($listEntriesInput);
            }
        } elseif ($type === 'fixed-dictionary' || $type === 'fixed-array') {
            $this->addElement(
                (new Dictionary($valElementName, $children, ['class' => 'no-border']))->setIsChild()
            );
        } elseif ($type === 'dynamic-dictionary') {
            $this->addElement((new NestedDictionary(
                $valElementName,
                $children,
                ['inherited_from' => $inheritedFrom, 'value' => $inherited],
                $this->fields['value'] ?? []
            ))->setUuid(Uuid::fromBytes($this->fields['uuid'])));
        } else {
            $this->addElement(
                'text',
                $valElementName,
                [
                    'label' => $valueLabel,
                    'placeholder' => $placeholder
                ]
            );
        }

        if ($this->fields['required'] ?? false) {
            $valueElement = $this->getElement($valElementName);

            // fixed-array/fixed-dictionary push 'inherited' onto their children
            // instead of carrying it themselves, so check there.
            $isInherited = ($type === 'fixed-array' || $type === 'fixed-dictionary')
                ? ($valueElement instanceof Dictionary && $valueElement->hasInheritedValue())
                : ! CustomVariablesForm::isValueUnset($inherited);

            if (! $isInherited) {
                $this->markValueRequired($valueElement);
            }
        }
    }

    /**
     * Get the "(Type)" suffix used in this item's heading and value label
     *
     * @param string $type
     * @param ?string $itemType Item type of a dynamic-array/datalist, null otherwise
     *
     * @return string
     */
    private function getTypeLabel(string $type, ?string $itemType): string
    {
        if ($type === 'dynamic-array') {
            return 'Array';
        }

        if (str_starts_with($type, 'datalist-')) {
            $isStrict = substr($type, strlen('datalist-')) === 'strict';
            $kind = $itemType === 'dynamic-array' ? 'Array' : 'String';

            return 'Datalist ' . $kind . ' [' . ($isStrict ? 'strict' : 'non-strict') . ']';
        }

        if ($type === 'fixed-dictionary' || $type === 'fixed-array') {
            return ucfirst(substr($type, strlen('fixed-')));
        }

        if ($type === 'dynamic-dictionary') {
            return 'Dictionary';
        }

        return ucfirst($type);
    }

    /**
     * Mark the given value element required
     *
     * A Dictionary/NestedDictionary always has a value thanks to its own hidden
     * bookkeeping fields, so a plain setRequired() would never trigger for one.
     * Its real content is checked separately, through a validator.
     *
     * @param FormElement $element
     *
     * @return void
     */
    private function markValueRequired(FormElement $element): void
    {
        $element->setRequired(true);

        if (! ($element instanceof Dictionary || $element instanceof NestedDictionary)) {
            return;
        }

        $element->addValidators([
            new CallbackValidator(function ($value, CallbackValidator $validator) use ($element) {
                // Ignore the untouched-child type defaults (0, 'n', ...), or a
                // blank fixed-array would read as filled in.
                $realValue = CustomVariablesForm::filterEmpty($element->getDictionary(false));
                if (! CustomVariablesForm::isValueUnset($realValue)) {
                    return true;
                }

                $validator->addMessage($this->translate('This field is required.'));

                return false;
            })
        ]);
    }

    /**
     * Whether this item's own value is inherited from an ancestor
     *
     * @return bool
     */
    public function hasInheritedValue(): bool
    {
        $value = $this->ensureAssembled()->getElement('inherited')->getValue();

        return ! CustomVariablesForm::isValueUnset($value);
    }

    public function populate($values)
    {
        if (empty($values)) {
            return parent::populate($values);
        }

        if (
            ($this->fields['value_type'] ?? null) === 'datalist-non-strict'
            && self::fetchItemType(Uuid::fromBytes($this->fields['uuid'])) === 'string'
        ) {
            $labels = self::fetchDataListEntries(Uuid::fromBytes($this->fields['uuid']));
            $datalistEntries = array_flip($labels);
            $varValue = is_string($values['var'] ?? null) ? $values['var'] : '';
            $values['var'] = $varValue;
            $searchValue = is_string($values['var-search'] ?? null) ? $values['var-search'] : '';

            if (isset($labels[$searchValue]) && $labels[$searchValue] === $varValue) {
                // The field shows the stored entry, or the user chose this one.
                $values['var-label'] = $varValue;
            } elseif (
                $varValue !== ''
                && $searchValue === $varValue
                && $varValue === self::getDatalistText($this->fields['value'] ?? null)
            ) {
                // The field still shows the stored text, see prepare(). Keep it, also when it is the label of
                // an entry. Otherwise an untouched save would store the name of that entry instead.
                $values['var-search'] = $varValue;
            } elseif (isset($datalistEntries[$varValue])) {
                // PHP turns a numeric entry name into an integer key.
                $values['var-search'] = (string) $datalistEntries[$varValue];
                $values['var-label'] = $varValue;
            } else {
                $values['var-search'] = $varValue;
            }
        }

        return parent::populate($values);
    }

    /**
     * Prepare the dictionary item for display
     *
     * @param array $property
     *
     * @return array
     */
    public static function prepare(array $property): array
    {
        $values = [
            'name' => $property['key_name'] ?? '',
            'label' => $property['label'] ?? '',
            'type' => $property['value_type'] ?? '',
            'parent_type' => $property['parent_type'] ?? ''
        ];

        $property['uuid'] = DbUtil::binaryResult($property['uuid'] ?? '');

        $isDatalist = in_array($property['value_type'], ['datalist-strict', 'datalist-non-strict'], true);
        if (
            $property['value_type'] === 'dynamic-array'
            || ($isDatalist && self::fetchItemType(Uuid::fromBytes($property['uuid'])) === 'dynamic-array')
        ) {
            $inherited = $property['inherited'] ?? [];
            if ($isDatalist) {
                // The terms show the labels of the entries, so the inherited hint has to as well
                $datalistEntries = self::fetchDataListEntries(Uuid::fromBytes($property['uuid']));
                $inherited = array_map(fn ($value) => $datalistEntries[$value] ?? $value, $inherited);
            }

            $values['var'] = $property['value'] ?? [];
            $values['inherited'] = implode(', ', $inherited);
            $values['inherited_from'] = $property['inherited_from'] ?? '';
        } elseif ($property['value_type'] === 'fixed-dictionary' || $property['value_type'] === 'fixed-array') {
            $childrenValues = ['value' => $property['value'] ?? []];

            if (! isset($property['value'])) {
                $childrenValues['inherited'] = $property['inherited'] ?? [];
                $childrenValues['inherited_from'] = $property['inherited_from'] ?? '';
            }

            $dictionaryItems = static::fetchChildrenItems(
                Uuid::fromBytes($property['uuid']),
                $property['value_type'],
                $childrenValues
            );
            $values['var'] = Dictionary::prepare($dictionaryItems);
        } elseif ($property['value_type'] === 'dynamic-dictionary') {
            $childrenValues = [
                'value' => $property['value'] ?? [],
                'inherited' => $property['inherited'] ?? [],
                'inherited_from' => $property['inherited_from'] ?? ''
            ];

            $dictionaryItems = static::fetchChildrenItems(
                Uuid::fromBytes($property['uuid']),
                $property['value_type'],
                $childrenValues
            );
            $values['var'] = NestedDictionary::prepare(
                $dictionaryItems,
                $property['value'] ?? []
            );

            $inherited = self::maskSensitiveEntries($property['inherited'] ?? [], $dictionaryItems);
            $values['inherited'] = ! empty($inherited) ? json_encode($inherited, JSON_PRETTY_PRINT) : '';
            $values['inherited_from'] = $property['inherited_from'] ?? '';
        } elseif (
            $property['value_type'] === 'datalist-non-strict'
            && self::fetchItemType(Uuid::fromBytes($property['uuid'])) === 'string'
        ) {
            $dataListEntries = self::fetchDataListEntries(Uuid::fromBytes($property['uuid']));
            $values['inherited'] = $property['inherited'] ?? '';
            $values['inherited_from'] = $property['inherited_from'] ?? '';
            $value = self::getDatalistText($property['value'] ?? null);
            if (isset($dataListEntries[$value])) {
                $values['var'] = $dataListEntries[$value];
                $values['var-search'] = $value;
                $values['var-label'] = $dataListEntries[$value];
            } else {
                $values['var'] = $value;
                $values['var-search'] = $value;
            }
        } elseif ($property['value_type'] === 'bool') {
            $values['var'] = $property['value'] ?? '';
            $inherited = $property['inherited'] ?? null;
            // Hidden inputs must survive an HTML round trip, including inherited false.
            $values['inherited'] = is_bool($inherited) ? ($inherited ? 'y' : 'n') : ($inherited ?? '');
            $values['inherited_from'] = $property['inherited_from'] ?? '';
        } elseif ($property['value_type'] === 'sensitive') {
            // Send the DUMMYPASSWORD placeholder, not the real secret. The field itself
            // can't tell a stored secret apart from a value the user just typed, so we
            // mask it here, before it reaches the field.
            $values['var'] = ($property['value'] ?? '') !== '' ? SensitiveElement::DUMMYPASSWORD : '';
            // Never write the inherited secret itself into the 'inherited' hidden field's
            // DOM value; only its presence is needed downstream (fixed-array default-value
            // logic in getItem()), not its content.
            $values['inherited'] = ($property['inherited'] ?? '') !== '' ? '1' : '';
            $values['inherited_from'] = $property['inherited_from'] ?? '';
        } else {
            $values['var'] = $property['value'] ?? '';
            $values['inherited'] = $property['inherited'] ?? '';
            $values['inherited_from'] = $property['inherited_from'] ?? '';
        }

        return $values;
    }

    /**
     * Fetch children items of the given parent item
     *
     * @param UuidInterface $parentUuid
     * @param string $parentType
     * @param array $values
     *
     * @return array
     */
    private static function fetchChildrenItems(
        UuidInterface $parentUuid,
        string $parentType,
        array $values = []
    ): array {
        $db = static::getDb();

        $query = $db->select()
            ->from(
                ['dp' => 'director_property'],
                [
                    'key_name' => 'dp.key_name',
                    'uuid' => 'dp.uuid',
                    'value_type' => 'dp.value_type',
                    'label' => 'dp.label',
                    'parent_uuid' => 'dp.parent_uuid',
                    'children' => 'COUNT(cdp.uuid)'
                ]
            )
            ->where('dp.parent_uuid = ?', Db\DbUtil::quoteBinaryCompat($parentUuid->getBytes(), $db))
            ->joinLeft(
                ['cdp' => 'director_property'],
                'cdp.parent_uuid = dp.uuid',
                []
            )
            ->group(['dp.uuid', 'dp.key_name', 'dp.value_type', 'dp.label'])
            ->order('children')
            ->order('key_name');

        $propertyItems = $db->fetchAll($query, fetchMode: PDO::FETCH_ASSOC);

        if ($parentType === 'fixed-array') {
            // For a fixed array, key_name is the item's position, not a label, so order by
            // it numerically instead of the lexicographic "children"/key_name order above
            usort($propertyItems, fn($a, $b) => (int) $a['key_name'] <=> (int) $b['key_name']);
        }

        foreach ($propertyItems as $key => $propertyItem) {
            $propertyItem['uuid'] = DbUtil::binaryResult($propertyItem['uuid']);
            $propertyItem['parent_uuid'] = DbUtil::binaryResult($propertyItem['parent_uuid']);
            $propertyItems[$key] = $propertyItem;
        }

        if (empty($values)) {
            return $propertyItems;
        }

        return self::mergeChildValues($propertyItems, $parentType, $values);
    }

    /**
     * Add values to a set of child item definitions that were already fetched
     *
     * Used by fetchChildrenItems() for a single parent, and by NestedDictionary, which
     * reuses the same child definitions for every entry of a dynamic-dictionary and
     * merges in each entry's own value.
     *
     * @param array $propertyItems Children item definitions, keyed by their position
     * @param string $parentType
     * @param array $values
     *
     * @return array Children item definitions keyed by key_name, each carrying its own value
     */
    public static function mergeChildValues(array $propertyItems, string $parentType, array $values): array
    {
        $result = [];
        foreach ($propertyItems as $propertyItem) {
            $propertyItem['parent_type'] = $parentType;
            if (isset($values['value'][$propertyItem['key_name']])) {
                $propertyItem['value'] = $values['value'][$propertyItem['key_name']];
            }

            if (isset($values['inherited'][$propertyItem['key_name']])) {
                $propertyItem['inherited'] = $values['inherited'][$propertyItem['key_name']];
                $propertyItem['inherited_from'] = $values['inherited_from'];
            }

            $result[$propertyItem['key_name']] = $propertyItem;
        }

        return $result;
    }

    /**
     * Mask any sensitive child's value inside an inherited dynamic-dictionary
     *
     * $inherited is keyed by entry (one per dictionary row), each entry an assoc array
     * of the dictionary's own child key_names. A sensitive child in there is otherwise
     * shown in the clear once json-encoded into the "Inherited from ..." field.
     *
     * @param array $inherited
     * @param array $children Children item definitions, keyed by key_name, carrying value_type
     *
     * @return array
     */
    private static function maskSensitiveEntries(array $inherited, array $children): array
    {
        $sensitiveKeys = [];
        foreach ($children as $keyName => $child) {
            if (($child['value_type'] ?? null) === 'sensitive') {
                $sensitiveKeys[] = $keyName;
            }
        }

        if (empty($sensitiveKeys)) {
            return $inherited;
        }

        foreach ($inherited as $entryKey => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            foreach ($sensitiveKeys as $keyName) {
                if (($entry[$keyName] ?? '') !== '') {
                    $entry[$keyName] = '***';
                }
            }

            $inherited[$entryKey] = $entry;
        }

        return $inherited;
    }

    /**
     * Set the remove button.
     *
     * @param ?FormElement $removeButton
     *
     * @return $this
     */
    public function setRemoveButton(?FormElement $removeButton): static
    {
        $this->removeButton = $removeButton;

        return $this;
    }

    /**
     * Set whether a removable item offers the Required toggle
     *
     * @param bool $allow
     *
     * @return $this
     */
    public function setAllowRequiredToggle(bool $allow = true): static
    {
        $this->allowRequiredToggle = $allow;

        return $this;
    }

    /**
     * Set whether the item offers an input for its value
     *
     * @param bool $show
     *
     * @return $this
     */
    public function setShowValue(bool $show = true): static
    {
        $this->showValue = $show;

        return $this;
    }

    /**
     * Whether this item's own value is unchanged from what it started with
     *
     * Lets a parent fixed-array/fixed-dictionary tell an untouched child from an
     * edited one. Resubmitting an already stored value must never count as a touch,
     * also when the field submits it as text, such as a number or the terms of an array.
     *
     * @return bool
     */
    public function isUnchanged(): bool
    {
        $itemValue = $this->getElement('var');

        if ($itemValue instanceof Dictionary) {
            return $itemValue->allChildrenUnchanged();
        }

        if ($itemValue instanceof SensitiveElement && $itemValue->wasSubmittedUnchanged()) {
            return true;
        }

        // The text input of a non-strict datalist shows the label of the entry. The search field holds its name.
        $submitted = $this->hasElement('var-search')
            ? $this->getElement('var-search')->getValue()
            : $itemValue->getValue();
        if ($submitted === '') {
            $submitted = null;
        }

        $stored = $this->fields['value'] ?? null;
        if ($stored === '') {
            $stored = null;
        }

        // An empty array input also represents an absent local value.
        if ($itemValue instanceof ArrayElement && $submitted === [] && $stored === null) {
            return true;
        }

        if ($submitted === $stored) {
            return true;
        }

        // A submitted field holds the text it shows.
        if (is_int($stored) || is_float($stored)) {
            // A number renders as this text.
            return $submitted === (string) $stored;
        }

        if (is_array($stored) && $itemValue instanceof ArrayElement) {
            // The terms show their items as this text, see ArrayElement::setValue().
            return $submitted === array_map(strval(...), $stored);
        }

        return false;
    }

    /**
     * Get the dictionary item value
     *
     * @param bool $applyUnchangedDefaults Apply the untouched-child type default (0, 'n', ...).
     *                                     Storage needs it, a required check does not.
     *
     * @return DictionaryItemDataType
     */
    public function getItem(bool $applyUnchangedDefaults = true): array
    {
        $values = ['name' => $this->getElement('name')->getValue()];
        if (! $this->showValue) {
            // No input was rendered, so there is nothing to read back
            return $values;
        }

        $itemValue = $this->getElement('var');
        if ($itemValue instanceof NestedDictionary or $itemValue instanceof Dictionary) {
            // Fixed-array/fixed-dictionary is all or nothing, one edited child rewrites
            // the whole thing. A top level property with nothing touched has nothing
            // to save, so leave it alone. A nested one must still report its value
            // since its own parent needs it to build its value.
            $isTopLevelProperty = empty($this->getElement('parent_type')->getValue());
            $isUntouched = $isTopLevelProperty
                && $itemValue instanceof Dictionary
                && $itemValue->allChildrenUnchanged();

            if (! $isUntouched) {
                $values['value'] = $itemValue->getDictionary($applyUnchangedDefaults);

                if (($this->fields['value_type'] ?? '') === 'fixed-array') {
                    $value = $values['value'];
                    ksort($value);
                    $values['value'] = array_values($value);
                }
            }
        } elseif (
            ($this->fields['value_type'] ?? '') === 'datalist-non-strict'
            && self::fetchItemType(Uuid::fromBytes($this->fields['uuid'])) === 'string'
        ) {
            $values['value'] = $this->getElement('var-search')->getValue();
            $stored = $this->fields['value'] ?? null;
            if ((is_int($stored) || is_float($stored)) && $values['value'] === self::getDatalistText($stored)) {
                // An untouched field keeps a stored number as a number.
                $values['value'] = $stored;
            }
        } else {
            $type = $this->fields['value_type'] ?? '';
            $parentType = $this->getElement('parent_type')->getValue();
            $inheritedValue = $this->getElement('inherited')->getValue();

            if (empty($parentType) && ! CustomVariablesForm::isValueUnset($inheritedValue)) {
                $values['value'] = $itemValue->getValue();
            } else {
                $defaultValue = null;

                // Only fall back to the type default if this item was never touched.
                // A field cleared on purpose must stay cleared, not bounce back to it.
                if (
                    $applyUnchangedDefaults
                    && ($parentType === 'fixed-array' || $parentType === 'fixed-dictionary')
                    && $this->isUnchanged()
                ) {
                    match ($type) {
                        'string', 'sensitive' => $defaultValue = '',
                        'number' => $defaultValue = 0,
                        'bool' => $defaultValue = 'n',
                        'fixed-array', 'dynamic-array' => $defaultValue = [],
                        'datalist-strict', 'datalist-non-strict' => $defaultValue =
                            self::fetchItemType(Uuid::fromBytes($this->fields['uuid'])) === 'string' ? '' : [],
                        default => $defaultValue = null
                    };
                }

                $values['value'] = $itemValue->getValue() ?? $defaultValue;
            }

            // An untouched field keeps the stored value with its type, so a number stays a number. A
            // sensitive field still has the DUMMYPASSWORD placeholder then, which keeps the old secret.
            // A stored value of "0" is still a real, previously-set secret, not an absent one.
            if (
                ! CustomVariablesForm::isValueUnset($this->fields['value'] ?? null)
                && $this->isUnchanged()
            ) {
                $values['value'] = $this->fields['value'];
            }
        }

        $itemName = $this->getName();
        $markForRemovalElement = 'delete-' . $itemName;
        if ($this->hasElement($markForRemovalElement)) {
            $values['delete'] = $this->getElement($markForRemovalElement)->getValue();
        }

        if ($this->hasElement('item_required_' . $itemName)) {
            $values['required'] = $this->getElement('item_required_' . $itemName)->getValue() === 'y';
        }

        return $values;
    }
}
