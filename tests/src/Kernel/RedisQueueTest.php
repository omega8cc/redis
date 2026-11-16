<?php

namespace Drupal\Tests\redis\Kernel;

use Drupal\KernelTests\Core\Queue\QueueTest as CoreQueueTest;
use Drupal\redis\Queue\RedisQueue;
use Drupal\redis\Queue\ReliableRedisQueue;
use Drupal\Tests\redis\Traits\RedisTestInterfaceTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Redis queue functions.
 *
 * @group redis
 */
#[Group('redis')]
#[RunTestsInSeparateProcesses]
class RedisQueueTest extends CoreQueueTest {

  use RedisTestInterfaceTrait;

  /**
   * Modules to enable.
   *
   * @var array
   */
  protected static $modules = ['redis'];

  /**
   * Tests Redis non-blocking queue.
   */
  public function testRedisNonBlockingQueue(): void {
    self::setUpSettings();
    $client_factory = \Drupal::service('redis.factory');
    $settings = ['reserve_timeout' => NULL];

    $queue1 = new RedisQueue($this->randomMachineName(), $settings, $client_factory->getClient());
    $queue1->createQueue();

    $queue2 = new RedisQueue($this->randomMachineName(), $settings, $client_factory->getClient());
    $queue2->createQueue();

    $this->runQueueTest($queue1, $queue2);
    $queue1->deleteQueue();
    $queue2->deleteQueue();

    /** @var \Drupal\Core\Queue\QueueInterface $queue1 */
    $queue1 = new ReliableRedisQueue($this->randomMachineName(), $settings, $client_factory->getClient());
    $queue1->createQueue();

    /** @var \Drupal\Core\Queue\QueueInterface $queue2 */
    $queue2 = new ReliableRedisQueue($this->randomMachineName(), $settings, $client_factory->getClient());
    $queue2->createQueue();

    $this->runQueueTest($queue1, $queue2);
  }

  /**
   * Tests Redis blocking queue.
   */
  public function testRedisBlockingQueue(): void {
    self::setUpSettings();
    // Create two queues.
    $client_factory = \Drupal::service('redis.factory');
    $settings = ['reserve_timeout' => 30];

    /** @var \Drupal\Core\Queue\QueueInterface $queue1 */
    $queue1 = new RedisQueue($this->randomMachineName(), $settings, $client_factory->getClient());
    $queue1->createQueue();

    /** @var \Drupal\Core\Queue\QueueInterface $queue2 */
    $queue2 = new RedisQueue($this->randomMachineName(), $settings, $client_factory->getClient());
    $queue2->createQueue();

    $this->runQueueTest($queue1, $queue2);
  }

  /**
   * Data that cannot be serialized leaves no transaction open.
   *
   * The client is shared by the cache, lock and queue services: the request's
   * next cache read and write must still work after the failed item.
   */
  public function testReliableQueueUnserializableItem(): void {
    self::setUpSettings();
    $client_factory = \Drupal::service('redis.factory');
    $cache = \Drupal::service('cache.backend.redis')->get('default');
    $cache->set('before', 'cached');

    $queue = new ReliableRedisQueue($this->randomMachineName(), ['reserve_timeout' => NULL], $client_factory->getClient());
    $queue->createQueue();
    try {
      $queue->createItem(static function () {});
      $this->fail('A closure was serialized.');
    }
    catch (\Exception $e) {
      $this->assertStringContainsString('Closure', $e->getMessage());
    }

    $item = $cache->get('before');
    $this->assertNotFalse($item);
    $this->assertSame('cached', $item->data);
    $cache->set('after', 'written');
    $this->assertSame('written', $cache->get('after')->data);
    $this->assertSame(0, $queue->numberOfItems());
    $queue->deleteQueue();
  }

  /**
   * Overrides \Drupal\system\Tests\Queue\QueueTestQueueTest::testSystemQueue().
   *
   * We override tests from core class we extend to prevent them from running.
   */
  public function testSystemQueue(): void {
    $this->markTestSkipped();
  }

  /**
   * Overrides \Drupal\system\Tests\Queue\QueueTestQueueTest::testMemoryQueue().
   *
   * We override tests from core class we extend to prevent them from running.
   */
  public function testMemoryQueue(): void {
    $this->markTestSkipped();
  }

}
