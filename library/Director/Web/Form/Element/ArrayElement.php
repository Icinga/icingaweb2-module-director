<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Icinga\Module\Director\Web\Form\Element;

use ipl\Html\HtmlElement;
use ipl\Web\FormElement\TermInput;
use ipl\Web\FormElement\TermInput\RegisteredTerm;

class ArrayElement extends TermInput
{
    /** @var string Placeholder text */
    private $placeholder = '';

    /** @var bool Should the form be auto-submitted when a term is added or removed */
    private bool $shouldAutoSubmit = false;

    protected $defaultAttributes = ['class' => 'array-input'];

    /** @var array<string, string> Predefined values used for validation and term labels ['value' => 'label'] */
    private array $suggestedValues = [];

    /**
     * Sets the placeholder text for the current instance.
     *
     * The element shows the text only while it has no terms. Once terms exist,
     * only the default hint remains.
     *
     * @param string $placeholder The placeholder text to set.
     *
     * @return $this
     */
    public function setPlaceHolder(string $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    protected function assemble(): void
    {
        parent::assemble();

        $this->getElement('value')
            ->getAttributes()
            ->set('data-no-auto-submit-on-remove', false)
            ->registerAttributeCallback('placeholder', function () {
                $valuePlaceHolder = $this->translate('Separate multiple values by comma.');

                // Once there are own values, the inherited one is overridden, so don't hint at it
                if ($this->placeholder && empty($this->getTerms())) {
                    $valuePlaceHolder = $this->placeholder . '. ' . $valuePlaceHolder;
                }

                return $valuePlaceHolder;
            })
            ->registerAttributeCallback('data-auto-submit', function () {
                return $this->shouldAutoSubmit;
            });

        // Without JavaScript, the shown terms are unnamed and the hidden value input stays disabled.
        // A plain submission would then post no terms and clear the list. A browser parses the
        // content of noscript as fields only while scripting is off, so this input posts the shown
        // terms only then. The script posts them itself.
        $shownTerms = $this->createElement('hidden', 'terms');
        $shownTerms->getAttributes()->registerAttributeCallback(
            'value',
            fn(): string => implode(',', array_map(rawurlencode(...), $this->getValue())),
        );
        $this->registerElement($shownTerms);
        $this->addHtml(new HtmlElement('noscript', null, $shownTerms));
    }

    /**
     * Sets whether the form should auto-submit
     *
     * @param bool $shouldAutoSubmit Indicates if auto-submit should be enabled
     *
     * @return $this
     */
    public function shouldAutoSubmit(bool $shouldAutoSubmit = true): static
    {
        $this->shouldAutoSubmit = $shouldAutoSubmit;

        return $this;
    }

    public function getValue($name = null, $default = null)
    {
        if ($name !== null) {
            return parent::getValue($name, $default);
        }

        $terms = [];
        foreach ($this->getTerms() as $term) {
            $terms[] = $term->getSearchValue();
        }

        return $terms;
    }

    public function parseValue(string $value): array
    {
        // IPL drops a final literal "0" as empty. A suffix keeps the last term until decoding
        // finishes.
        $terms = parent::parseValue($value . ' ');
        $lastTerm = substr(array_pop($terms) ?? '', 0, -1);
        if ($lastTerm !== '') {
            $terms[] = $lastTerm;
        }

        return $terms;
    }

    /**
     * Set the terms from a list of values or from the submitted fields of the input
     *
     * A submission without JavaScript keeps the shown terms of the `terms` field and adds those typed into the
     * `value` field, as the user cannot remove a shown term there.
     *
     * @param mixed $value A list of values, or the submitted fields
     *
     * @return $this
     */
    public function setValue($value)
    {
        if (is_array($value) && isset($value['terms'])) {
            parent::setValue($value);

            $terms = [];
            foreach ([$value['terms'], $value['value'] ?? ''] as $separatedTerms) {
                foreach ($this->parseValue((string) $separatedTerms) as $term) {
                    $terms[] = $this->newTermWithSuggestedLabel($term);
                }
            }

            return $this->setTerms(...$terms);
        }

        // already a plain list, don't glue it back into one string and
        // re-split it, that breaks any value with a comma in it
        if (is_array($value) && ! isset($value['value'])) {
            return $this->setTerms(...array_map(
                fn ($term) => $this->newTermWithSuggestedLabel((string) $term),
                $value
            ));
        }

        if (isset($value['value'])) {
            $separatedTerms = $value['value'];
            parent::setValue($value);
        } else {
            $separatedTerms = $value;
        }

        $terms = [];
        foreach ($this->parseValue((string) $separatedTerms) as $term) {
            $terms[] = $this->newTermWithSuggestedLabel($term);
        }

        return $this->setTerms(...$terms);
    }

    private function newTermWithSuggestedLabel(string $value): RegisteredTerm
    {
        $term = new RegisteredTerm($value);
        if (isset($this->suggestedValues[$term->getSearchValue()])) {
            $term->setLabel($this->suggestedValues[$term->getSearchValue()]);
        }

        return $term;
    }

    /**
     * Sets the suggested values for the instance.
     *
     * @param array $suggestedValues An array of suggested values to set.
     *
     * @return $this
     */
    public function setSuggestedValues(array $suggestedValues): static
    {
        $this->suggestedValues = $suggestedValues;

        return $this;
    }
}
