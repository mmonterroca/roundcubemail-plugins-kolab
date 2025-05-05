<?php

namespace Kolab;

/**
 * Kolab Cockpit API (HTTP) client
 */
class Client
{
    /**
     * Makes a HTTP request to the Cockpit API
     */
    private static function request($method, $path, $query = [], $post = [])
    {
        $rcube = \rcube::get_instance();

        $base_uri = $rcube->config->get('kolab_api_url', 'https://' . $_SERVER['HTTP_HOST']);
        $debug = $rcube->config->get('kolab_api_debug');

        $path = ltrim($path, '/');

        $stack = new \GuzzleHttp\HandlerStack();
        $stack->setHandler(\GuzzleHttp\choose_handler());

        if (!str_starts_with($path, 'api/auth/login')) {
            $stack->push(\GuzzleHttp\Middleware::retry(
                function (
                    int $retries,
                    \GuzzleHttp\Psr7\Request $request,
                    \GuzzleHttp\Psr7\Response $response = null,
                    $exception = null
                ) {
                    $maxRetries = 2;

                    if ($retries >= $maxRetries) {
                        return false;
                    }

                    if ($response && $response->getStatusCode() === 401) {
                        self::refreshAccessToken();
                        return true;
                    }

                    return false;
                }
            ));

            $stack->push(\GuzzleHttp\Middleware::mapRequest(
                function (\GuzzleHttp\Psr7\Request $request) use ($rcube) {
                    $token = isset($_SESSION['kolab_access_token']) ? $rcube->decrypt($_SESSION['kolab_access_token']) : '';
                    if ($token) {
                        return $request->withHeader('Authorization', 'Bearer ' . $token);
                    }

                    return $request;
                }
            ));
        }

        $client = $rcube->get_http_client([
                'http_errors' => false, // No exceptions from Guzzle on error responses
                'base_uri' => rtrim($base_uri, '/') . '/',
                'handler' => $stack,
                'verify' => false,
                'connect_timeout' => 5,
                'timeout' => 10,
        ]);

        try {
            if ($debug) {
                $log_request = $method . ': ' . $path;
                if (!empty($query)) {
                    $log_request .= '?' . http_build_query($query);
                }
                $rcube->write_log('kolab', $log_request);
            }

            $request = [
                'json' => $post,
                'query' => $query,
            ];

            $response = $client->request($method, $path, $request);

            if ($response->getStatusCode() == 200) {
                $json = json_decode((string) $response->getBody());

                if ($debug) {
                    $rcube->write_log('kolab', '[200] ' . json_encode($json));
                }

                return $json;
            } else {
                if ($debug) {
                    $rcube->write_log('kolab', '[' . $response->getStatusCode() . '] ' . $response->getReasonPhrase());
                }
            }
        } catch (\Exception $e) {
            $rcube->raise_error($e, true, false);
        }
    }

    /**
     * Get a new access token
     */
    private static function refreshAccessToken()
    {
        $rcube = \rcube::get_instance();
        $username = $_SESSION['username'];
        $password = $rcube->decrypt($_SESSION['password']);

        $response = self::request('POST', 'api/auth/login', [], ['email' => $username, 'password' => $password]);

        if ($response && isset($response->access_token)) {
            $_SESSION['kolab_access_token'] = $rcube->encrypt($response->access_token);
            $_SESSION['kolab_user_id'] = $response->id ?? null;
        }
    }

    /**
     * Returns current user contacts (global addressbook)
     */
    public static function getContacts(string $search, int $limit): array
    {
        $response = self::request('GET', 'api/v4/search/contacts', ['search' => $search, 'limit' => $limit]);

        if ($response && isset($response->list)) {
            return $response->list;
        }

        return [];
    }

    /**
     * Get current user delegators
     */
    public static function getDelegators(): array
    {
        $result = [];

        if ($id = self::getUserId()) {
            $response = self::request('GET', "api/v4/users/{$id}/delegators");

            if ($response && isset($response->list)) {
                return $response->list;
            }
        }

        return $result;
    }

    /**
     * Returns current user email addresses
     */
    public static function getMyAddresses(): array
    {
        $response = self::request('GET', 'api/v4/search/self', ['alias' => 1, 'limit' => 999]);

        if ($response && isset($response->list)) {
            return array_column($response->list, 'email');
        }

        return [];
    }

    /**
     * Returns current user configuration
     */
    public static function getMyConfig(): array
    {
        if (!empty($_SESSION['username'])) {
            $response = self::request('GET', 'api/v4/config/webmail');

            if ($response) {
                return (array) $response;
            }
        }

        return [];
    }

    /**
     * Get current user identifier in Cockpit
     */
    private static function getUserId()
    {
        if (empty($_SESSION['kolab_user_id'])) {
            self::refreshAccessToken();
        }

        return $_SESSION['kolab_user_id'] ?? 0;
    }

    /**
     * User search
     */
    public static function getUsers(string $search, int $limit = 15): array
    {
        $response = self::request('GET', 'api/v4/search/user', ['alias' => 0, 'search' => $search, 'limit' => $limit]);

        if ($response && isset($response->list)) {
            return $response->list;
        }

        return [];
    }

    /**
     * Resolve user email into user name
     */
    /*
    public static function getUserName(string $email): ?string
    {
        $response = self::request('GET', 'api/v4/search/user', ['alias' => 0, 'search' => $email, 'limit' => 10]);

        if ($response && isset($response->list)) {
             foreach ($response->list as $user) {
                if ($user->email === $email) {
                    return $user->name;
                }
             }
        }

        return null;
    }
    */
}
