<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Lib\Web;

use DOMDocument;
use DOMElement;
use DOMXPath;
use GuzzleHttp\Psr7\ServerRequest;
use Icinga\Module\Director\Forms\CustomVariablesForm;
use Icinga\Module\Director\Objects\IcingaHost;
use Icinga\Module\Director\Objects\IcingaService;
use ReflectionProperty;

/**
 * Render the Custom Variables tab of the host h1 or an override form on it and submit it like a browser
 *
 * A browser submits what the fields of the rendered form hold. The forms get exactly that.
 */
trait CustomVariablesFormSubmit
{
    /** @var int Id of the service apply rule whose override form {@see overrideForm()} builds */
    protected int $serviceId = 0;

    abstract protected static function getDb();

    abstract protected function fx(string $name): string;

    /**
     * Provide each case once for a browser with JavaScript and once for a browser without
     *
     * @param array<string, array<mixed>> $cases The arguments of each case by its label
     *
     * @return array<string, array<mixed>> The cases with whether the browser runs JavaScript as their last argument
     */
    protected static function forEachClient(array $cases): array
    {
        $provided = [];
        foreach ($cases as $label => $arguments) {
            $provided[$label . ', with JavaScript'] = [...$arguments, true];
            $provided[$label . ', without JavaScript'] = [...$arguments, false];
        }

        return $provided;
    }

    /**
     * Render the form, then submit what a browser sends for the untouched fields together with the save button
     *
     * @param callable(?array<string, mixed>): CustomVariablesForm $buildForm  The form for a POST body or a GET request
     * @param string                                               $button     The value of the save button
     * @param bool                                                 $withScript Whether the browser runs JavaScript
     *
     * @return array{string, CustomVariablesForm} The rendered form and the submitted form
     */
    protected function saveWithoutEdits(callable $buildForm, string $button, bool $withScript = true): array
    {
        $rendered = $buildForm(null)->render();

        return [$rendered, $buildForm($this->collectFieldValues($rendered, $withScript) + ['save' => $button])];
    }

    /**
     * Get the fields a browser submits for the untouched form
     *
     * A number input empties a value that is no valid number, and a text input drops line breaks. The script of a term
     * input submits its terms, URI encoded and joined by the separator, under the name of the input. A browser parses
     * the fields in noscript only without JavaScript, and it never submits a disabled field.
     *
     * @param string $html
     * @param bool $withScript Whether the browser runs JavaScript
     *
     * @return array<string, mixed>
     */
    protected function collectFieldValues(string $html, bool $withScript = true): array
    {
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($document);
        $terms = [];
        /** @var DOMElement $input */
        foreach ($withScript ? $xpath->query('//input[@data-term-container]') : [] as $input) {
            $container = substr($input->getAttribute('data-term-container'), 1);
            $searches = [];
            /** @var DOMElement $term */
            foreach ($xpath->query(sprintf('//*[@id="%s"]/*[@data-search]', $container)) as $term) {
                $searches[] = rawurlencode($term->getAttribute('data-search'));
            }

            $terms[$input->getAttribute('name')] = implode($input->getAttribute('data-term-separator'), $searches);
        }

        $pairs = [];
        /** @var DOMElement $field */
        foreach ($xpath->query('//input[@name]|//select[@name]|//textarea[@name]') as $field) {
            $name = $field->getAttribute('name');
            if (isset($terms[$name])) {
                continue;
            }

            if (
                $field->hasAttribute('disabled')
                || ($withScript && $xpath->query('ancestor::noscript', $field)->length)
            ) {
                continue;
            }

            $value = match ($field->tagName) {
                'input'  => $this->readInput($field),
                'select' => $this->readSelect($xpath, $field),
                default  => $field->textContent,
            };
            if ($value !== null) {
                $pairs[] = rawurlencode($name) . '=' . rawurlencode($value);
            }
        }

        foreach ($terms as $name => $value) {
            $pairs[] = rawurlencode($name) . '=' . rawurlencode($value);
        }

        parse_str(implode('&', $pairs), $values);

        return $values;
    }

    protected function readInput(DOMElement $input): ?string
    {
        $type = strtolower($input->getAttribute('type') ?: 'text');
        $value = $input->getAttribute('value');
        if ($type === 'submit') {
            return null;
        }

        if ($type === 'checkbox' || $type === 'radio') {
            return $input->hasAttribute('checked') ? ($input->hasAttribute('value') ? $value : 'on') : null;
        }

        if ($type === 'number' && preg_match('/^-?(\d+(\.\d+)?|\.\d+)([eE][-+]?\d+)?$/D', $value) !== 1) {
            return '';
        }

        return $type === 'text' ? str_replace(["\r", "\n"], '', $value) : $value;
    }

    protected function readSelect(DOMXPath $xpath, DOMElement $select): ?string
    {
        $value = null;
        /** @var DOMElement $option */
        foreach ($xpath->query('.//option', $select) as $option) {
            $value ??= $option->getAttribute('value');
            if ($option->hasAttribute('selected')) {
                $value = $option->getAttribute('value');
            }
        }

        return $value;
    }

    /**
     * Build the Custom Variables form of the host h1 and handle the request
     *
     * @param ?array<string, mixed> $body The POST body, or null for a GET request
     *
     * @return CustomVariablesForm
     */
    protected function tabForm(?array $body): CustomVariablesForm
    {
        $form = TestableHostController::create($this->getDb())
            ->prepareCustomPropertiesForm(IcingaHost::load($this->fx('h1'), $this->getDb()));

        return $this->handle($form, 'host/variables', $body);
    }

    /**
     * Build the override form of the service apply rule {@see $serviceId} on the host h1 like HostController does
     *
     * @param ?array<string, mixed> $body The POST body, or null for a GET request
     *
     * @return CustomVariablesForm
     */
    protected function overrideForm(?array $body): CustomVariablesForm
    {
        $host = IcingaHost::load($this->fx('h1'), $this->getDb());
        $service = IcingaService::loadWithAutoIncId($this->serviceId, $this->getDb());
        $controller = TestableHostController::create($this->getDb());
        (new ReflectionProperty($controller, 'object'))->setValue($controller, $host);

        $form = $controller->prepareCustomPropertiesForm($service, $host)
            ->setApplyGenerated($service)
            ->setHostForService($host);

        return $this->handle($form, 'host/appliedservice', $body);
    }

    /**
     * @param ?array<string, mixed> $body The POST body, or null for a GET request
     */
    protected function handle(CustomVariablesForm $form, string $path, ?array $body): CustomVariablesForm
    {
        $form->disableCsrfCounterMeasure();
        $request = new ServerRequest($body === null ? 'GET' : 'POST', 'http://localhost/director/' . $path);
        $form->handleRequest($body === null ? $request : $request->withParsedBody($body));

        return $form;
    }
}
