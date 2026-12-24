<?php

/**
 * Redis client which lets something else happen before one of its commands.
 */
class Redis_Tests_Lock_InterruptedClient
{
    /**
     * @var mixed
     */
    private $client;

    /**
     * @var int
     */
    private $step;

    /**
     * @var callable
     */
    private $callback;

    /**
     * Default constructor
     *
     * @param mixed $client
     *   The real client
     * @param int $step
     *   Which command to interrupt, the first one is 1
     * @param callable $callback
     *   What happens right before this command
     */
    public function __construct($client, $step, $callback)
    {
        $this->client   = $client;
        $this->step     = $step;
        $this->callback = $callback;
    }

    /**
     * Has the command to interrupt been reached
     *
     * @return boolean
     */
    public function isDone()
    {
        return $this->step < 1;
    }

    public function __call($name, $arguments)
    {
        if (0 === --$this->step) {
            call_user_func($this->callback);
        }

        $ret = call_user_func_array(array($this->client, $name), $arguments);

        return $ret === $this->client ? $this : $ret;
    }

    /**
     * The PhpRedis lock backend looks for this method before it uses it
     */
    public function del($key)
    {
        return $this->__call('del', array($key));
    }
}
