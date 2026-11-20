<?php

// SPDX-FileCopyrightText: 2018 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Icinga\Module\Director\CustomVariable;

use Icinga\Module\Director\IcingaConfig\IcingaConfigHelper as c;
use Icinga\Module\Director\IcingaConfig\IcingaLegacyConfigHelper as c1;
use Countable;

class CustomVariableDictionary extends CustomVariable implements Countable
{
    /** @var  CustomVariable[] */
    protected $value = [];

    public function equals(CustomVariable $var)
    {
        if (! $var instanceof CustomVariableDictionary) {
            return false;
        }

        $myKeys = $this->listKeys();
        $foreignKeys = $var->listKeys();
        if ($myKeys !== $foreignKeys) {
            return false;
        }

        foreach ($this->value as $key => $value) {
            if (! $value->equals($var->getInternalValue($key))) {
                return false;
            }
        }

        return true;
    }

    public function getDbFormat()
    {
        return 'json';
    }

    public function getDbValue()
    {
        return json_encode($this->getValue(), JSON_PRESERVE_ZERO_FRACTION);
    }

    public function setValue($value)
    {
        $new = array();

        foreach ($value as $key => $val) {
            $new[$key] = self::wantCustomVariable($key, $val);
        }

        $this->deleted = false;

        // WTF?
        if ($this->value === $new) {
            return $this;
        }

        $this->value = $new;
        $this->setModified();

        return $this;
    }

    public function getValue()
    {
        $ret = (object) array();

        $sortedValue = $this->value;
        ksort($sortedValue);

        foreach ($sortedValue as $key => $var) {
            $ret->$key = $var->getValue();
        }

        return $ret;
    }

    public function flatten(array &$flat, $prefix)
    {
        foreach ($this->value as $k => $v) {
            $v->flatten($flat, sprintf('%s["%s"]', $prefix, $k));
        }
    }

    public function listKeys()
    {
        $keys = array_keys($this->value);
        sort($keys);
        return $keys;
    }

    #[\ReturnTypeWillChange]
    public function count()
    {
        return count($this->value);
    }

    public function __clone()
    {
        foreach ($this->value as $key => $value) {
            $this->value[$key] = clone($value);
        }
    }

    public function __get($key)
    {
        return $this->value[$key];
    }

    public function __isset($key)
    {
        return array_key_exists($key, $this->value);
    }

    public function getInternalValue($key)
    {
        return $this->value[$key];
    }

    public function toConfigString($renderExpressions = false)
    {
        if ($this->whiteList !== null) {
            foreach ($this->value as $key => $value) {
                $this->value[$key] = $value->setWhiteList($this->whiteList);
            }
        }

        // Render each child through its own logic first, or an array or
        // dictionary child falls back to a plain string cast and quietly
        // loses the apply-for whitelist.
        $rendered = [];
        foreach ($this->value as $key => $value) {
            $rendered[$key] = $value->toConfigString($renderExpressions);
        }

        return c::renderDictionary($rendered);
    }

    public function toLegacyConfigString()
    {
        return c1::renderDictionary($this->value);
    }
}
