<?php

/**
 * Very fast hash based lookup interface.
 *
 * This will work for any key-value store whether it's APC, Redis, memcache...
 * Rationale behind this is that Drupal calls hundreds of time per request the
 * drupal_lookup_path() function and we need it to be very fast. The key of
 * success to keep it stupid simple and coherent as the same time is that we
 * consider this backend as a cache (more or less permanent) that might be
 * cleared at any time, and synchronized as when necessary or incrementally.
 * This should be very fast.
 *
 * Redis implementation is a single HASH, its key is:
 *   [SITEPREFIX:]cache_path:path:v2
 * A field of it is one lookup in one language:
 *   a:LANGUAGE:SOURCE   the alias of a system path
 *   s:LANGUAGE:ALIAS    the system path of an alias
 * and its value is what the newest {url_alias} row in exactly that language
 * says, or VALUE_NULL when there is no such row. A field that is not there
 * says nothing: the database must be asked. So it must for VALUE_OPEN, which
 * stands for a change in a transaction, and keeps other requests from storing
 * what they read before its end.
 *
 * The field name is in lower case, as the database compares paths without
 * regard to it; the value is kept as it was written. A path which ends in a
 * space, or has capital letters other than the English ones, is never known:
 * what it is equal to depends on the collation.
 *
 * The Redis_Path_* classes, which did this up to 7.x-3.19.4, have to stay as
 * they were: while this module is being replaced on a server, PHP may go on
 * with their redis.path.inc from its opcode cache for a minute.
 */
interface Redis_Alias_LookupInterface
{
    /**
     * HASH key
     */
    const KEY_HASH = 'path:v2';

    /**
     * HASH key prefixes of versions up to 7.x-3.19.4, which kept a list of
     * values per field and a HASH per language; never read, only removed.
     */
    const KEY_ALIAS = 'path:a';
    const KEY_SOURCE = 'path:s';

    /**
     * No row in this language
     */
    const VALUE_NULL = '';

    /**
     * Changed in a transaction, the UNIX time follows
     */
    const VALUE_OPEN = "\0";

    /**
     * Age of VALUE_OPEN, 1 day, past which the process which was to replace it
     * is taken for dead, and the field for not there.
     */
    const LIFETIME_OPEN = 86400;

    /**
     * Lifetime of the HASH since anything was last added to it, 1 year: as
     * for permanent cache items, this is what allows Redis to evict it.
     */
    const LIFETIME = 31536000;

    /**
     * Lookup the alias of a system path or the system path of an alias
     *
     * The given language wins over LANGUAGE_NONE.
     *
     * @param string $action
     *   'alias' or 'source': what is being looked up
     * @param string $path
     * @param string $language
     *
     * @return string|null|false
     *   - The string value if found
     *   - null if unknown
     *   - false if set as non existing
     */
    public function lookup($action, $path, $language = LANGUAGE_NONE);

    /**
     * Add what a lookup has read from the database
     *
     * Never overwrites: what is there already may come from a save made after
     * the database was read.
     *
     * @param string $action
     * @param string $path
     * @param string[] $values
     *   Keys are languages, values are the string value or false if there is
     *   no row in this language
     */
    public function fill($action, $path, array $values);

    /**
     * Get the path to ask the database for before a change is saved
     *
     * What is saved for a path is the answer for it in lower case.
     *
     * @param string $path
     *   Without trailing spaces
     *
     * @return string
     */
    public function normalize($path);

    /**
     * Set what the database says after a change
     *
     * @param array $entries
     *   Each one is an action, a path, a language, and the string value, false
     *   if there is no row in this language, or null while the change is in a
     *   transaction
     *
     * @return boolean
     *   false if nothing could be stored
     */
    public function save(array $entries);

    /**
     * Forget everything
     *
     * @return boolean
     *   false if nothing could be removed
     */
    public function flush();

    /**
     * Forget everything, also when nothing can be saved
     *
     * Ends a transaction which something that died has left on the connection.
     * Removing works without any memory left, too.
     *
     * @return boolean
     *   false if nothing could be removed
     */
    public function reset();
}
