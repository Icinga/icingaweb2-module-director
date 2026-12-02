<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Web\Form\Element;

use DOMDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zend_View;
use Zend_View_Helper_FormStoredPassword;

class StoredPasswordTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // Zend loads view helpers by path, so no autoloader finds this class.
        require_once dirname(__DIR__, 7) . '/application/views/helpers/FormStoredPassword.php';
    }

    /**
     * @return array<string, array{array<string, bool>, bool, bool}> The attributes, and whether the field is hidden
     *   and disabled
     */
    public static function provideAttributes(): array
    {
        return [
            'none'    => [[], false, false],
            'hidden'  => [['hidden' => true], true, false],
            'disable' => [['disable' => true], false, true],
        ];
    }

    /**
     * @param array<string, bool> $attributes
     */
    #[DataProvider('provideAttributes')]
    public function testTheFieldHonorsHiddenAndDisable(array $attributes, bool $hidden, bool $disabled): void
    {
        $helper = new Zend_View_Helper_FormStoredPassword();
        $helper->setView(new Zend_View());
        $document = new DOMDocument();
        $document->loadHTML((string) $helper->formStoredPassword('secret', 'stored', $attributes));
        $inputs = [];
        foreach ($document->getElementsByTagName('input') as $input) {
            $inputs[$input->getAttribute('name')] = $input;
        }

        $this->assertSame(['secret[_value]', 'secret[_sent]'], array_keys($inputs));
        $this->assertSame($hidden, $inputs['secret[_value]']->hasAttribute('hidden'));
        $this->assertSame($disabled, $inputs['secret[_value]']->hasAttribute('disabled'));
        $this->assertSame(
            $disabled,
            $inputs['secret[_sent]']->hasAttribute('disabled'),
            'the form takes the marker alone for a submitted value',
        );
    }
}
