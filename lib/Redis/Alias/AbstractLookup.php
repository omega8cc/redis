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
     * Get a path in lower case
     *
     * Letter case does not count for the database, and not only in English.
     * What else its collation takes for equal, as accents, is not known here.
     * The simple mapping, a letter for a letter, is what PHP versions share.
     *
     * @param string $path
     *
     * @return string
     */
    private function toLower($path)
    {
        if (preg_match('/[\x80-\xff]/', $path) && function_exists('mb_strtolower') && mb_check_encoding($path, 'UTF-8')) {
            return defined('MB_CASE_LOWER_SIMPLE') ? mb_convert_case($path, MB_CASE_LOWER_SIMPLE, 'UTF-8') : mb_strtolower($path, 'UTF-8');
        }

        return strtolower($path);
    }

    /**
     * Get HASH field name
     *
     * @param string $action
     * @param string $path
     * @param string $language
     *
     * @return string
     */
    private function getField($action, $path, $language)
    {
        return $action[0] . self::KEY_SEPARATOR . $language . self::KEY_SEPARATOR . $this->toLower($path);
    }

    /**
     * Does what is known about a path in lower case hold for this path
     *
     * It does for English capital letters. Of others only the database can
     * tell: the Kelvin sign is a k for PHP, and is not for MySQL. It alone also
     * knows whether a trailing space counts.
     *
     * @param string $path
     *
     * @return boolean
     */
    private function isComparable($path)
    {
        return ' ' !== substr($path, -1) && strtolower($path) === $this->toLower($path);
    }

    /**
     * {@inheritdoc}
     */
    public function normalize($path)
    {
        return $this->isComparable($path) ? $path : $this->toLower($path);
    }

    /**
     * {@inheritdoc}
     */
    public function lookup($action, $path, $language = LANGUAGE_NONE)
    {
        if (!$this->isComparable($path)) {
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
        if (!$this->isComparable($path)) {
            return;
        }
        // Where letter case does count, that there is nothing for a path with a
        // capital letter says nothing about the one without.
        if ($path !== strtolower($path) && array(false) === array_unique(array_values($values))) {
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

        // On a connection left in a transaction the reply is QUEUED, or the
        // client itself: nothing has been stored.
        if ('OK' != $client->hmset($key, $values)) {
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
        if (!is_int($client->del($this->getKey(self::KEY_HASH)))) {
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

    /**
     * {@inheritdoc}
     */
    public function reset()
    {
        try {
            $this->getClient()->discard();
        } catch (Exception $e) {
            // Predis says so when there is no transaction.
        }

        return $this->flush();
    }
}
