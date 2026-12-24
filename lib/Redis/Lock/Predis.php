<?php

/**
 * Predis lock backend implementation.
 *
 * This implementation works with a single key per lock so is viable when
 * doing client side sharding and/or using consistent hashing algorithm.
 */
class Redis_Lock_Predis extends Redis_Lock_DefaultBackend {

  public function lockAcquire($name, $timeout = 30.0) {
    $client = $this->getClient();
    $key    = $this->getKey($name);
    $id     = $this->getLockId();

    // Insure that the timeout is at least 1 second, we cannot do otherwise with
    // Redis, this is a minor change to the function signature, but in real life
    // nobody will notice with so short duration.
    $timeout = (int) ceil(max($timeout, 1));

    if (!isset($this->_locks[$name])) {
      // A single command: of all the clients asking for a free lock at the same
      // time, only one gets it. On a connection left in a transaction the reply
      // is QUEUED, and says nothing.
      if ('OK' == $client->set($key, $id, 'NX', 'EX', $timeout)) {
        // Register the lock.
        return ($this->_locks[$name] = TRUE);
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
      $client->unwatch();
      unset($this->_locks[$name]);
      return FALSE;
    }

    $replies = $client->pipeline(function($pipe) use ($key, $timeout, $id) {
      $pipe->multi();
      $pipe->setex($key, $timeout, $id);
      $pipe->exec();
    });

    // The last reply is the one of EXEC, which holds the one of SETEX. If
    // another client modified the $key value, transaction will be discarded and
    // Predis gives NULL instead. This means atomicity have been broken and the
    // other client took the lock instead of us, unless it shares our identifier
    // and has just renewed the lock too.
    $execReply = array_pop($replies);

    if (empty($execReply[0]) && $client->get($key) != $id) {
      unset($this->_locks[$name]);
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

    $client = $this->getClient();
    $id     = isset($lock_id) ? $lock_id : $this->getLockId();

    // We can afford to deal with a slow algorithm here, this should not happen
    // on normal run because we should have removed manually all our locks.
    foreach (array_keys($this->_locks) as $name) {
      $key = $this->getKey($name);

      // This runs at shutdown, maybe on a connection which something that died
      // has left in a transaction. WATCH is an error there, while GET only does
      // not give our identifier: the lock is left to its timeout.
      if ($client->get($key) == $id) {
        $this->doRelease($key, $id);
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
      $client->multi();
      $client->del(array($key));
      $client->exec();
    }
    else {
      $client->unwatch();
    }
  }
}

