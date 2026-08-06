<?php

namespace Kolab;

/**
 * Provides health checkers for various Kolab connections
 */
class HealthCheck extends Feature
{
    /**
     * Feature initialization
     */
    public function init()
    {
        $this->plugin->add_hook('health_check', [$this, 'healthCheck']);
    }

    /**
     * Handler for 'health_check' hook
     */
    public function healthCheck($args): array
    {
        $args['checks']['Kolab-API'] = function ($opts) {
            return $this->checkAPI($opts);
        };

        $args['checks']['Kolab-Collabora'] = function ($opts) {
            return $this->checkCollabora($opts);
        };

        // TODO: Check for Chwala connecting to Cockpit API?

        return $args;
    }

    /**
     * Check connection to the Kolab API
     */
    public function checkAPI($args): array
    {
        return Client::healthcheck($args['user'] ?? '', $args['pass'] ?? '');
    }

    /**
     * Check connection from Chwala to the Collabora server
     */
    public function checkCollabora($args): array
    {
        try {
            if (!file_exists($file = '/etc/roundcubemail/chwala.inc.php')) {
                throw new \Exception("Config file ({$file}) not found");
            }

            $config = [];
            include $file; // @phpstan-ignore-line

            $url = $config['fileapi_wopi_office'] ?? ''; // @phpstan-ignore-line

            if (!strlen($url)) {
                throw new \Exception("Collabora URL not configured");
            }

            $client = $this->rc->get_http_client([]);
            $response = $client->get(rtrim($url, '/') . '/hosting/discovery');
            $body = $response->getBody()->getContents();

            if (!str_contains($body, '<wopi-discovery>')) {
                throw new \Exception("Invalid XML content from {$url}");
            }

            return [true, null];
        } catch (\Exception $e) {
            return [false, $e->getMessage()];
        }
    }
}
