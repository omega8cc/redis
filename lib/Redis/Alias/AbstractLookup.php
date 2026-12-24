<?php

/**
 * Common implementation for Redis-based implementations
 *
 * Only uses single key commands both clients name the same way.
 */
abstract class Redis_Alias_AbstractLookup extends Redis_AbstractBackend implements
    Redis_Alias_LookupInterface
{
    /**
     * Get HASH field name
     *
     * Letter case does not count for the database, and not only in English.
     * What else its collation takes for equal, as accents, is not known here.
     * The simple mapping, a letter for a letter, is what PHP versions share.
     *
     * @param string $action
     * @param string $path
     * @param string $language
     *
     * @return string
     */
    private function getField($action, $path, $language)
    {
        if (preg_match('/[\x80-\xff]/', $path) && function_exists('mb_strtolower') && mb_check_encoding($path, 'UTF-8')) {
            $path = defined('MB_CASE_LOWER_SIMPLE') ? mb_convert_case($path, MB_CASE_LOWER_SIMPLE, 'UTF-8') : mb_strtolower($path, 'UTF-8');
        } else {
            $path = strtolower($path);
        }

        return $action[0] . self::KEY_SEPARATOR . $language . self::KEY_SEPARATOR . $path;
    }

    /**
     * {@inheritdoc}
     */
    public function lookup($action, $path, $language = LANGUAGE_NONE)
    {
        if (' ' === substr($path, -1)) {
            return null;
        }

        $fields = array($this->getField($action, $path, $language));
        if (LANGUAGE_NONE !== $language) {
            $fields[] = $this->getField($action, $path, LANGUAGE_NONE);
        }

        // PhpRedis gives values keyed by field, Predis a list; what is absent
        // is false for the first, null for the second.
        $values = $this->getClient()->hmget($this->getKey(self::KEY_HASH), $fields);
        if (!is_array($values) || count($values) !== count($fields)) {
            return null;
        }

        foreach (array_values($values) as $i => $value) {
            if (!is_string($value)) {
                return null;
            }
            if (0 === strncmp($value, self::VALUE_OPEN, 1)) {
                if (substr($value, 1) < time() - self::LIFETIME_OPEN) {
                    $this->getClient()->hdel($this->getKey(self::KEY_HASH), $fields[$i]);
                }
                return null;
            }
            if (self::VALUE_NULL !== $value) {
                return $value;
            }
        }

        return false;
    }

    /**
     * {@inheritdoc}
     */
    public function fill($action, $path, array $values)
    {
        if (' ' === substr($path, -1)) {
            return;
        }

        $client = $this->getClient();
        $key    = $this->getKey(self::KEY_HASH);

        foreach ($values as $language => $value) {
            $client->hsetnx($key, $this->getField($action, $path, $language), false === $value ? self::VALUE_NULL : $value);
        }
        $client->expire($key, self::LIFETIME);
    }

    /**
     * {@inheritdoc}
     */
    public function save(array $entries)
    {
        $client = $this->getClient();
        $key    = $this->getKey(self::KEY_HASH);

        $values = array();
        foreach ($entries as $entry) {
            list($action, $path, $language, $value) = $entry;
            if (null === $value) {
                $value = self::VALUE_OPEN . time();
            } else if (false === $value) {
                $value = self::VALUE_NULL;
            }
            $values[$this->getField($action, $path, $language)] = $value;
        }

        if (!$client->hmset($key, $values)) {
            return false;
        }
        $client->expire($key, self::LIFETIME);

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function flush()
    {
        $client = $this->getClient();
        if (false === $client->del($this->getKey(self::KEY_HASH))) {
            return false;
        }

        $languages = array_keys(language_list());
        $languages[] = LANGUAGE_NONE;
        foreach ($languages as $language) {
            $client->del($this->getKey(array(self::KEY_ALIAS, $language)));
            $client->del($this->getKey(array(self::KEY_SOURCE, $language)));
        }

        return true;
    }
}
