<?php

if (!function_exists('db') && class_exists('Leaf\App')) {
    /**
     * Return the database object
     *
     * @param string|null $connection The connection to return db with
     * @return \Leaf\Db
     */
    function db(?string $connection = null)
    {
        if (!(\Leaf\Config::getStatic('db'))) {
            \Leaf\Config::singleton('db', function () {
                return new \Leaf\Db();
            });

            // a worker reuses this object and its connections for every request:
            // never let a half-built query or an open transaction reach the next one
            if (\defined('LEAF_WORKER') && \LEAF_WORKER) {
                $hook = \method_exists('Leaf\App', 'afterWorkerRequest') ? 'afterWorkerRequest' : 'onWorkerRequest';

                if (\method_exists('Leaf\App', $hook)) {
                    \Leaf\App::$hook(function () {
                        \Leaf\Config::get('db')->resetRequestState();
                    });
                }
            }
        }

        return (\Leaf\Config::get('db'))->use($connection);
    }
}
