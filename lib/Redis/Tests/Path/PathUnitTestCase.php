<?php

/**
 * Bugfixes made over time test class.
 */
abstract class Redis_Tests_Path_PathUnitTestCase extends Redis_Tests_AbstractUnitTestCase
{
    /**
     * Get an empty path lookup backend
     *
     * @return Redis_Alias_LookupInterface
     */
    final protected function getBackend()
    {
        $className = Redis_Client::getClass('Redis_Alias_');
        $hashLookup = new $className(Redis_Client::getClient(), 'cache_path', Redis_Client::getDefaultPrefix('cache_path'));
        $hashLookup->flush();

        return $hashLookup;
    }

    /**
     * {@inheritdoc}
     */
    public function setUp()
    {
        parent::setUp();

        // Emptying the backend asks for the languages, and Drupal for English
        // among them if the site running the tests has more than one.
        db_insert('languages')
            ->fields(array('language' => 'en', 'name' => 'English', 'native' => 'English', 'enabled' => 1))
            ->execute();
        drupal_static_reset('language_list');
    }

    /**
     * {@inheritdoc}
     */
    public function tearDown()
    {
        $this->getBackend();

        parent::tearDown();

        drupal_static_reset('language_list');
    }

    /**
     * Tests basic functionnality
     */
    public function testPathLookup()
    {
        $backend = $this->getBackend();

        // Nothing is known.
        $this->assertIdentical(null, $backend->lookup('source', 'node-1-fr', 'fr'));
        $this->assertIdentical(null, $backend->lookup('alias', 'node/1', 'fr'));

        // One way says nothing about the other.
        $backend->fill('alias', 'node/1', array('fr' => 'node-1-fr'));
        $this->assertIdentical('node-1-fr', $backend->lookup('alias', 'node/1', 'fr'));
        $this->assertIdentical(null, $backend->lookup('source', 'node-1-fr', 'fr'));

        // What a lookup has read never overwrites, a change does.
        $backend->fill('alias', 'node/1', array('fr' => 'node-1-fr-old'));
        $this->assertIdentical('node-1-fr', $backend->lookup('alias', 'node/1', 'fr'));
        $this->assertIdentical(true, $backend->save(array(
            array('alias', 'node/1', 'fr', 'node-1-fr-2'),
            array('source', 'node-1-fr-2', 'fr', 'node/1'),
            array('source', 'node-1-fr', 'fr', false),
        )));
        $this->assertIdentical('node-1-fr-2', $backend->lookup('alias', 'node/1', 'fr'));
        $this->assertIdentical('node/1', $backend->lookup('source', 'node-1-fr-2', 'fr'));

        // It can be evicted.
        $key = $backend->getKey(Redis_Alias_LookupInterface::KEY_HASH);
        $this->assertTrue(0 < $backend->getClient()->ttl($key));

        $backend->flush();
        $this->assertIdentical(null, $backend->lookup('alias', 'node/1', 'fr'));
        $this->assertIdentical(null, $backend->lookup('source', 'node-1-fr-2', 'fr'));
    }

    /**
     * Tests that the language asked for wins over no language, and that it is
     * never answered by no language while it is unknown
     */
    public function testLanguageFallback()
    {
        $backend = $this->getBackend();

        // Only no language is known: it is an answer for itself only.
        $backend->fill('alias', 'node/4', array(LANGUAGE_NONE => 'node-4'));
        $this->assertIdentical('node-4', $backend->lookup('alias', 'node/4'));
        $this->assertIdentical('node-4', $backend->lookup('alias', 'node/4', LANGUAGE_NONE));
        $this->assertIdentical(null, $backend->lookup('alias', 'node/4', 'es'));

        // No row in this language: no language answers.
        $backend->fill('alias', 'node/4', array('es' => false));
        $this->assertIdentical('node-4', $backend->lookup('alias', 'node/4', 'es'));

        // A row in this language: it does.
        $backend->save(array(array('alias', 'node/4', 'es', 'node-4-es')));
        $this->assertIdentical('node-4-es', $backend->lookup('alias', 'node/4', 'es'));
        $this->assertIdentical('node-4', $backend->lookup('alias', 'node/4'));

        // No row in this language, no language is unknown.
        $backend->fill('source', 'node-5', array('fr' => false));
        $this->assertIdentical(null, $backend->lookup('source', 'node-5', 'fr'));

        // No row at all.
        $backend->fill('source', 'node-5', array(LANGUAGE_NONE => false));
        $this->assertIdentical(false, $backend->lookup('source', 'node-5', 'fr'));
        $this->assertIdentical(false, $backend->lookup('source', 'node-5'));
        $this->assertIdentical(null, $backend->lookup('source', 'node-5', 'es'));
    }

    /**
     * Tests that a change in a transaction leaves the answer to the database
     */
    public function testOpenTransaction()
    {
        $backend = $this->getBackend();

        $backend->fill('alias', 'node/6', array('fr' => 'node-6', LANGUAGE_NONE => false));
        $this->assertIdentical(true, $backend->save(array(array('alias', 'node/6', 'fr', null))));
        $this->assertIdentical(null, $backend->lookup('alias', 'node/6', 'fr'));

        // What others read before its end is not stored.
        $backend->fill('alias', 'node/6', array('fr' => 'node-6'));
        $this->assertIdentical(null, $backend->lookup('alias', 'node/6', 'fr'));

        $backend->save(array(array('alias', 'node/6', 'fr', 'node-6-new')));
        $this->assertIdentical('node-6-new', $backend->lookup('alias', 'node/6', 'fr'));

        // Nobody came back to it for more than a day.
        $key  = $backend->getKey(Redis_Alias_LookupInterface::KEY_HASH);
        $time = time() - Redis_Alias_LookupInterface::LIFETIME_OPEN - 10;
        $backend->getClient()->hset($key, 'a:fr:node/6', Redis_Alias_LookupInterface::VALUE_OPEN . $time);
        $this->assertIdentical(null, $backend->lookup('alias', 'node/6', 'fr'));
        $backend->fill('alias', 'node/6', array('fr' => 'node-6'));
        $this->assertIdentical('node-6', $backend->lookup('alias', 'node/6', 'fr'));
    }

    /**
     * Tests that lookup is case insensitive and that values keep their case
     */
    public function testCaseInsensitivePathLookup()
    {
        $backend = $this->getBackend();

        $backend->save(array(
            array('alias', 'node/1/Edit', 'fr', 'Node-1-FR'),
            array('source', 'Node-1-FR', 'fr', 'node/1/Edit'),
        ));
        $this->assertIdentical('node/1/Edit', $backend->lookup('source', 'NODE-1-fr', 'fr'));
        $this->assertIdentical('Node-1-FR', $backend->lookup('alias', 'node/1/edit', 'fr'));

        $backend->save(array(array('source', 'NODE-1-FR', 'fr', false)));
        $backend->fill('source', 'node-1-fr', array(LANGUAGE_NONE => false));
        $this->assertIdentical(false, $backend->lookup('source', 'Node-1-FR', 'fr'));

        // Not only for English letters.
        $backend->save(array(array('source', "\xC3\x89t\xC3\xA9", 'fr', 'node/2')));
        $this->assertIdentical('node/2', $backend->lookup('source', "\xC3\xA9T\xC3\x89", 'fr'));

        // Only the database can tell whether a trailing space counts.
        $backend->fill('source', 'node-1-fr ', array('fr' => 'node/1'));
        $this->assertIdentical(null, $backend->lookup('source', 'node-1-fr ', 'fr'));
        $this->assertIdentical(false, $backend->lookup('source', 'node-1-fr', 'fr'));
    }

    /**
     * Tests that emptying the bin removes the paths, whatever the flush mode,
     * and what older versions of this module have left
     */
    public function testBinFlush()
    {
        foreach (array(Redis_Cache::FLUSH_NORMAL, Redis_Cache::FLUSH_SHARD, Redis_Cache::FLUSH_SHARD_WITH_PIPELINING) as $mode) {
            $backend = $this->getBackend();
            $client  = $backend->getClient();
            $old     = $backend->getKey(array(Redis_Alias_LookupInterface::KEY_ALIAS, LANGUAGE_NONE));

            $client->hset($old, 'node/1', 'node-1');
            $backend->fill('alias', 'node/1', array(LANGUAGE_NONE => 'node-1'));

            $GLOBALS['conf']['redis_flush_mode'] = $mode;
            $cache = new Redis_Cache('cache_path');
            $cache->clear('*', true);

            $this->assertIdentical(null, $backend->lookup('alias', 'node/1'));
            $this->assertFalse($client->exists($old));
            $this->assertFalse($client->exists($backend->getKey(Redis_Alias_LookupInterface::KEY_HASH)));
        }
    }
}
