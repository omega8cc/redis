<?php

/**
 * Predis lock backend implementation.
 *
 * This implementation works with a single key per lock so is viable when
 * doing client side sharding and/or using consistent hashing algorithm.
 */
class Redis_Lock_PhpRedis extends Redis_Lock_DefaultBackend {

  public function lockAcquire($name, $timeout = 30.0) {
    $client = $this->getClient();
    $key    = $this->getKey($name);
    $id     = $this->getLockId();

    // Insure that the timeout is at least 1 second, we cannot do otherwise with
    // Redis, this is a minor change to the function signature, but in real life
    // nobody will notice with so short duration. Some versions of PhpRedis
    // refuse to SET with a float.
    $timeout = (int) ceil(max($timeout, 1));

    if (!isset($this->_locks[$name])) {
      // A single command: of all the clients asking for a free lock at the same
      // time, only one gets it.
      try {
        $result = $client->set($key, $id, array('nx', 'ex' => $timeout));
      }
      catch (Exception $e) {
        // Without any memory left SET is refused before the server looks whether
        // the lock is free: when it is not, the answer is known.
        $owner = $client->get($key);
        if ($owner && $owner != $id) {
          return FALSE;
        }
        throw $e;
      }
      if (TRUE === $result) {
        // Register the lock.
        return ($this->_locks[$name] = TRUE);
      }

      // The reply is the client itself when something that died has left the
      // connection in a transaction. It says nothing, and the lock must not be
      // taken later on, when nobody knows about it.
      if (is_object($result)) {
        $client->discard();
        return FALSE;
      }

      // The lock is not available, unless it was taken with our own identifier.
      if ($client->get($key) != $id) {
        return FALSE;
      }
    }

    // We already have the lock, check for his owner and attempt a new EXPIRE
    // command on it. Create a new transaction, for atomicity.
    $client->watch($key);

    // Global tells us we are the owner, but in real life it could have expired
    // and another process could have taken it, check that.
    if ($client->get($key) != $id) {
      // Explicit UNWATCH we are not going to run the MULTI/EXEC block.
      $client->unwatch();
      unset($this->_locks[$name]);
      return FALSE;
    }

    // See https://github.com/phpredis/phpredis#watch-unwatch
    // MULTI and other commands can fail, so we can't chain calls.
    if (FALSE !== ($result = $client->multi())) {
      $client->setex($key, $timeout, $id);
      $result = $client->exec();

      // If another client modified the $key value, transaction will be discarded
      // $result will be set to FALSE. This means atomicity have been broken and
      // the other client took the lock instead of us, unless it shares our
      // identifier and has just renewed the lock too.
      if (FALSE === $result && $client->get($key) == $id) {
        $result = TRUE;
      }
    }

    if (FALSE === $result) {
      unset($this->_locks[$name]);
      // EXEC has freed the WATCH'ed key, a failed MULTI has not.
      $client->unwatch();
      return FALSE;
    }

    return ($this->_locks[$name] = TRUE);
  }

  public function lockMayBeAvailable($name) {
    $client = $this->getClient();
    $key    = $this->getKey($name);
    $value  = $client->get($key);

    // Support for HTTPRL parallel processing.
    $parallel_processing = FALSE;
    if (substr($name, 0, 7) == 'httprl_') {
      $id = $this->getLockId();
      if ($id == $value) {
        $parallel_processing = TRUE;
      }
    }

    return FALSE === $value || NULL === $value || $parallel_processing;
  }

  public function lockRelease($name) {
    unset($this->_locks[$name]);

    $this->doRelease($this->getKey($name), $this->getLockId());
  }

  public function lockReleaseAll($lock_id = NULL) {
    if (!isset($lock_id) && empty($this->_locks)) {
      return;
    }

    $id = isset($lock_id) ? $lock_id : $this->getLockId();

    // We can afford to deal with a slow algorithm here, this should not happen
    // on normal run because we should have removed manually all our locks.
    foreach (array_keys($this->_locks) as $name) {
      try {
        $this->doRelease($this->getKey($name), $id);
      }
      catch (Exception $e) {
        // Redis is gone, or something that died has left the connection in a
        // transaction. What else has to be done at shutdown must not be skipped
        // because of it: the locks are left to their timeout.
        break;
      }
    }
  }

  /**
   * Delete a lock if it belongs to the given identifier.
   *
   * @param string $key
   *   Redis key of the lock.
   * @param string $id
   *   Lock token identifier.
   */
  protected function doRelease($key, $id) {
    $client = $this->getClient();

    // Ensure the lock deletion is an atomic transaction. If another thread
    // manages to removes all lock, we can not alter it anymore else we will
    // release the lock for the other thread and cause race conditions.
    $client->watch($key);

    if ($client->get($key) == $id) {
      try {
        $client->multi();
        $this->doDelete($client, $key);
        $client->exec();
      }
      catch (Exception $e) {
        // Without any memory left, some servers refuse everything in a
        // transaction, but not the same command outside of it.
        $client->discard();
        if ($client->get($key) == $id) {
          $this->doDelete($client, $key);
        }
      }
    }
    else {
      $client->unwatch();
    }
  }

  /**
   * Wrapper for deleting items.
   *
   * This is necessary because of API changes in Redis.
   *
   * @param object $client
   *   The client object to work with.
   * @param string $key
   *   The item that needs to be deleted.
   */
  protected function doDelete($client, $key) {
    if (method_exists($client, 'del')) {
      $client->del($key);
    }
    else {
      $client->delete($key);
    }
  }

}
