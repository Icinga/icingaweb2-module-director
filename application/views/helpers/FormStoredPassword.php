<?php

// SPDX-FileCopyrightText: 2019 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

use ipl\Html\Html;
use ipl\Html\HtmlDocument;

/**
 * Please see StoredPassword (the Form Element) for related documentation
 *
 * We're rendering the following fields:
 *
 * - {$name}[_value]:
 * - {$name}[_sent]:
 *
 * Avoid complaints about class names:
 * @codingStandardsIgnoreStart
 */
class Zend_View_Helper_FormStoredPassword extends Zend_View_Helper_FormElement
{
    public function formStoredPassword($name, $value = null, $attribs = null)
    {
        // @codingStandardsIgnoreEnd
        $info = $this->_getInfo($name, $value, $attribs);
        \extract($info); // name, value, attribs, options, listsep, disable
        $sentValue = $this->stripAttribute($attribs, 'sentValue');

        $res = new HtmlDocument();
        $disabled = (bool) $info['disable'];
        $el = Html::tag('input', [
            'type'         => 'password',
            'name'         => "{$name}[_value]",
            'id'           => $id,
            'autocomplete' => 'new-password',
            'hidden'       => ! empty($attribs['hidden']),
            'disabled'     => $disabled,
        ]);
        $res->add($el);

        // A browser leaves a disabled input out of the submission. The marker has to be disabled
        // too. Otherwise the form takes the marker alone for a value.
        $res->add(Html::tag('input', [
            'type'     => 'hidden',
            'name'     => "{$name}[_sent]",
            'value'    => 'y',
            'disabled' => $disabled,
        ]));

        if ($sentValue !== null && \strlen($sentValue)) {
            $el->getAttributes()->set('value', $sentValue);
        } elseif ($value !== null && \strlen($value) > 0) {
            $el->getAttributes()->set('value', '__UNCHANGED_VALUE__');
        }

        return $res;
    }

    protected function stripAttribute(&$attribs, $name, $default = null)
    {
        if (\array_key_exists($name, $attribs)) {
            if (\strlen($attribs[$name])) {
                return $attribs[$name];
            }
            unset($attribs[$name]);
        }

        return $default;
    }
}
