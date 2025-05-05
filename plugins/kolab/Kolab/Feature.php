<?php

namespace Kolab;

/**
 * An abstract class for a Kolab integration feature
 */
abstract class Feature
{
    protected $plugin;
    protected $rc;

    /**
     * Object constructor
     *
     * @param \rcube_plugin $plugin Kolab plugin instance
     */
    public function __construct(\rcube_plugin $plugin)
    {
        $this->plugin = $plugin;
        $this->rc = \rcmail::get_instance();
    }

    /**
     * Feature initialization
     */
    abstract public function init();
}
