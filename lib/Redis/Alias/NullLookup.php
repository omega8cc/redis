<?php

/**
 * Null implementation.
 */
class Redis_Alias_NullLookup implements Redis_Alias_LookupInterface
{
    public function lookup($action, $path, $language = LANGUAGE_NONE)
    {
    }

    public function fill($action, $path, array $values)
    {
    }

    public function normalize($path)
    {
        return $path;
    }

    public function save(array $entries)
    {
        return false;
    }

    public function flush()
    {
        return false;
    }

    public function reset()
    {
        return false;
    }
}
