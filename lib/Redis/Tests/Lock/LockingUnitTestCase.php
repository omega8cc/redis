<?php

abstract class Redis_Tests_Lock_LockingUnitTestCase extends Redis_Tests_AbstractUnitTestCase
{
    /**
     * Ensure lock flush at tear down
     *
     * @var array
     */
    protected $backends = array();

    /**
     * Get the lock client class name
     *
     * @return string
     *   Lock backend class name or null if cannot spawn it
     */
    abstract protected function getLockBackendClass();

    public function tearDown()
    {
        if (!empty($this->backends)) {
            foreach ($this->backends as $backend) {
                $backend->lockReleaseAll();
            }

            $this->backends = array();
        }

        parent::tearDown();
    }

    /**
     * Create a new lock backend with a generated lock id
     *
     * @return Redis_Lock_BackendInterface
     */
    public function createLockBackend()
    {
        if (!$this->getLockBackendClass()) {
            throw new \Exception("Lock backend class does not exist");
        }

        $className = Redis_Client::getClass(Redis_Client::REDIS_IMPL_LOCK);

        return $this->backends[] = new $className(
            Redis_Client::getClient(),
            Redis_Client::getDefaultPrefix('lock')
        );
    }

    public function testLock()
    {
        $b1 = $this->createLockBackend();
        $b2 = $this->createLockBackend();

        $s = $b1->lockAcquire('test1', 20000);
        $this->assertTrue($s, "Lock test1 acquired");

        $s = $b1->lockAcquire('test1', 20000);
        $this->assertTrue($s, "Lock test1 acquired a second time by the same thread");

        $s = $b2->lockAcquire('test1', 20000);
        $this->assertFalse($s, "Lock test1 could not be acquired by another thread");

        $b2->lockRelease('test1');
        $s = $b2->lockAcquire('test1');
        $this->assertFalse($s, "Lock test1 could not be released by another thread");

        $b1->lockRelease('test1');
        $s = $b2->lockAcquire('test1');
        $this->assertTrue($s, "Lock test1 has been released by the first thread");
    }

    public function testReleaseAll()
    {
        $b1 = $this->createLockBackend();
        $b2 = $this->createLockBackend();

        $b1->lockAcquire('test1', 200);
        $b1->lockAcquire('test2', 2000);
        $b1->lockAcquire('test3', 20000);

        $s = $b2->lockAcquire('test2');
        $this->assertFalse($s, "Lock test2 could not be released by another thread");
        $s = $b2->lockAcquire('test3');
        $this->assertFalse($s, "Lock test4 could not be released by another thread");

        $b1->lockReleaseAll();

        $s = $b2->lockAcquire('test1');
        $this->assertTrue($s, "Lock test1 has been released");
        $s = $b2->lockAcquire('test2');
        $this->assertTrue($s, "Lock test2 has been released");
        $s = $b2->lockAcquire('test3');
        $this->assertTrue($s, "Lock test3 has been released");

        $b2->lockReleaseAll();
    }

    /**
     * Tests how long a lock lasts
     */
    public function testTimeout()
    {
        $b1 = $this->createLockBackend();

        foreach (array(array(0.2, 1), array(1, 1), array(20.3, 21), array(30.0, 30), array('40', 40)) as $item) {
            list($timeout, $expected) = $item;

            foreach (array('taken', 'renewed') as $how) {
                if ('renewed' === $how) {
                    $b1->lockAcquire('test1', 500);
                }

                $s = $b1->lockAcquire('test1', $timeout);
                $this->assertTrue($s, sprintf("Lock test1 %s for %s seconds", $how, $timeout));

                // -1 would be a lock which never expires; a short one may be
                // gone already.
                $ttl = $b1->getClient()->ttl($b1->getKey('test1'));
                $this->assertTrue(-1 != $ttl && $ttl <= $expected && ($expected < 10 || $expected - 10 < $ttl), sprintf("Lock test1 expires in %d seconds", $expected));

                $b1->lockRelease('test1');
            }
        }
    }

    /**
     * Tests a lock taken by another thread sharing our identifier
     */
    public function testSharedIdentifier()
    {
        $b1 = $this->createLockBackend();
        Redis_Client::reset();
        $b2 = $this->createLockBackend();

        $client = $b1->getClient();
        $key    = $b1->getKey('test1');
        $step   = 0;
        do {
            ++$step;

            $b2->getClient()->setex($key, 100, $b1->getLockId());

            // The other thread renews the lock while we ask for it.
            $interrupted = new Redis_Tests_Lock_InterruptedClient($client, $step, function () use ($b1, $b2, $key) {
                $b2->getClient()->setex($key, 100, $b1->getLockId());
            });

            $b1->setClient($interrupted);
            $s = $b1->lockAcquire('test1');
            $b1->setClient($client);

            $this->assertTrue($s, sprintf("Lock test1 is ours too, interrupted at command %d", $step));
            $this->assertIdentical($b1->getLockId(), $client->get($key), "Lock test1 kept its owner");

            $s = $b2->lockAcquire('test1');
            $this->assertFalse($s, "Lock test1 could not be acquired by another thread");

            $b1->lockRelease('test1');
        } while ($interrupted->isDone());

        $this->assertTrue(1 < $step, "Each command has been interrupted");
    }

    /**
     * Tests another thread taking the lock between any two commands
     */
    public function testInterruptedLock()
    {
        $b1 = $this->createLockBackend();
        // Another thread has its own connection.
        Redis_Client::reset();
        $b2 = $this->createLockBackend();

        $client = $b1->getClient();
        $this->assertNotIdentical($client, $b2->getClient());

        foreach (array('acquire', 'renew', 'release', 'release all') as $what) {
            $step = 0;
            do {
                ++$step;

                if ('acquire' !== $what) {
                    $b1->lockAcquire('test1');
                }

                $s2 = null;
                $interrupted = new Redis_Tests_Lock_InterruptedClient($client, $step, function () use ($what, $b2, &$s2) {
                    if ('acquire' !== $what) {
                        // The lock of the first thread has expired.
                        $b2->getClient()->del($b2->getKey('test1'));
                    }
                    $s2 = $b2->lockAcquire('test1');
                });

                $b1->setClient($interrupted);
                if ('release' === $what) {
                    $s1 = $b1->lockRelease('test1');
                } else if ('release all' === $what) {
                    $s1 = $b1->lockReleaseAll();
                } else {
                    $s1 = $b1->lockAcquire('test1');
                }
                $b1->setClient($client);

                if ($interrupted->isDone()) {
                    $holders = ($s1 ? 1 : 0) + ($s2 ? 1 : 0);
                    $this->assertIdentical(1, $holders, sprintf("Lock test1 has one holder, %s interrupted at command %d", $what, $step));

                    $owner = $b2->getClient()->get($b2->getKey('test1'));
                    $this->assertIdentical($s2 ? $b2->getLockId() : $b1->getLockId(), $owner, "Lock test1 belongs to its holder");
                }

                $b1->lockRelease('test1');
                $b2->lockRelease('test1');
            } while ($interrupted->isDone());

            $this->assertTrue(1 < $step, sprintf("Each command of %s has been interrupted", $what));
        }
    }

    /**
     * Tests asking for a lock on a connection left in a transaction
     */
    public function testLeftTransaction()
    {
        $b1 = $this->createLockBackend();
        // Another thread has its own connection.
        Redis_Client::reset();
        $b2 = $this->createLockBackend();

        $client = $b1->getClient();

        $b2->lockAcquire('test1');
        $client->multi();
        $s = $b1->lockAcquire('test1');
        $this->assertFalse($s, "Lock test1 could not be acquired within a transaction");
        $b2->lockRelease('test1');

        // Whatever comes next must not take it.
        $client->multi();
        $client->exec();
        $this->assertTrue($b2->lockMayBeAvailable('test1'), "Lock test1 has not been taken later on");

        $s = $b1->lockAcquire('test1');
        $this->assertTrue($s, "Lock test1 acquired once the transaction is over");
    }

    /**
     * Tests the release of all locks in the states a shutdown may find
     */
    public function testReleaseAllAtShutdown()
    {
        $b1 = $this->createLockBackend();
        // Another thread has its own connection.
        Redis_Client::reset();
        $b2 = $this->createLockBackend();

        $client = $b1->getClient();
        $asked  = 0;

        // Without any lock there is nothing to ask for.
        $b1->setClient(new Redis_Tests_Lock_InterruptedClient($client, 1, function () use (&$asked) {
            ++$asked;
        }));
        $b1->lockReleaseAll();
        $b1->lockReleaseAll($b1->getLockId());
        $b1->setClient($client);
        $this->assertIdentical(0, $asked, "Nothing is sent when there is no lock");

        // The connection has been left in a transaction.
        $b1->lockAcquire('test1');
        $client->multi();
        $b1->lockReleaseAll($b1->getLockId());
        $client->discard();

        $owner = $b2->getClient()->get($b2->getKey('test1'));
        $this->assertIdentical($b1->getLockId(), $owner, "Lock test1 is left to its timeout");

        $b1->lockReleaseAll($b1->getLockId());
        $s = $b2->lockAcquire('test1');
        $this->assertTrue($s, "Lock test1 has been released once the transaction is over");
    }

    public function testConcurentLock()
    {
        /*
         * Code for web test case
         *
        $this->drupalGet('redis/acquire/test1/1000');
        $this->assertText("REDIS_ACQUIRED", "Lock test1 acquired");

        $this->drupalGet('redis/acquire/test1/1');
        $this->assertText("REDIS_FAILED", "Lock test1 could not be acquired by a second thread");

        $this->drupalGet('redis/acquire/test2/1000');
        $this->assertText("REDIS_ACQUIRED", "Lock test2 acquired");

        $this->drupalGet('redis/acquire/test2/1');
        $this->assertText("REDIS_FAILED", "Lock test2 could not be acquired by a second thread");
         */
    }
}