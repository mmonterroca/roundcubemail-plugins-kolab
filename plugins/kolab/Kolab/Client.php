<?php

namespace Kolab;

/**
 * Kolab Cockpit API (HTTP) client
 */
class Client
{
    protected static $lastError;

    protected static $cached_requests = [
        'get:api/v4/config/webmail',
        'get:api/v4/users/%d/delegators',
    ];


    private static function sessionTokenKey(string $scope): string
    {
        if ($scope == 'api') {
            return "kolab_access_token";
        }
        return "kolab_access_token_$scope";
    }

    /**
     * Makes a HTTP request to the Cockpit API
     */
    private static function request(string $method, string $path, array $query = [], array $post = [], string $scope = 'api')
    {
        // Get the response from cache
        if ($cache_key = self::cacheKey($method, $path)) {
            if ($response = self::cacheGet($cache_key)) {
                return $response;
            }
        }

        $rcube = \rcube::get_instance();

        $base_uri = $rcube->config->get('kolab_api_url', 'https://' . $_SERVER['HTTP_HOST']);
        $debug = $rcube->config->get('kolab_api_debug');

        $path = ltrim($path, '/');

        $stack = new \GuzzleHttp\HandlerStack();
        $stack->setHandler(\GuzzleHttp\choose_handler());

        $delay = 0;
        $stack->push(\GuzzleHttp\Middleware::retry(
            function (
                int $retries,
                \GuzzleHttp\Psr7\Request $request,
                \GuzzleHttp\Psr7\Response $response = null,
                $exception = null
            ) use (&$delay, $path, $scope) {
                $code = $response?->getStatusCode();
                $delay = 0;

                // This will retry forever otherwise
                if ($retries >= 5) {
                    return false;
                }

                if ($code === 429) {
                    $delay = ((int) array_first($response->getHeader('X-RateLimit-Remaining'))) ?: 5;
                    return true;
                }

                // Refresh token and try again
                if ($code === 401 && $path != 'api/auth/login') {
                    return self::refreshAccessToken($scope);
                }

                return false;
            },
            function (int $retries) use ($delay) {
                return $delay;
            }
        ));

        $stack->push(\GuzzleHttp\Middleware::mapRequest(
            function (\GuzzleHttp\Psr7\Request $request) use ($rcube, $debug, $scope) {
                if (!str_starts_with($request->getUri()->getPath(), '/api/auth/login')) {
                    $sessionTokenKey = self::sessionTokenKey($scope);
                    if (!isset($_SESSION[$sessionTokenKey])) {
                        if (!self::refreshAccessToken($scope)) {
                            // Prevent from sending the request if we don't have a valid token
                            throw new \Exception('Login failed');
                        }
                    }
                    if (isset($_SESSION[$sessionTokenKey])) {
                        $token = $rcube->decrypt($_SESSION[$sessionTokenKey]);
                        $request = $request->withHeader('Authorization', 'Bearer ' . $token);
                    }
                }

                if ($debug) {
                    self::requestDebug($request);
                }

                return $request;
            }
        ));

        // Add response debug middleware
        if ($debug) {
            $stack->push(\GuzzleHttp\Middleware::mapResponse(
                function (\Psr\Http\Message\ResponseInterface $response) use ($rcube) {
                    $code = $response->getStatusCode();
                    if ($code > 200) {
                        $rcube->write_log('kolab', '[' . $code . '] ' . $response->getReasonPhrase());
                    } else {
                        $rcube->write_log('kolab', '[' . $code . '] ' . (string) $response->getBody());
                    }

                    return $response;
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
            $request = [
                'json' => $post,
                'query' => $query,
                'headers' => [
                    'X-Client-IP', \rcube_utils::remote_addr(),
                ],
            ];

            $response = $client->request($method, $path, $request);
            $code = $response->getStatusCode();
            if ($code == 200) {
                $json = json_decode((string) $response->getBody());

                if ($cache_key) {
                    self::cacheSet($cache_key, $json);
                }

                return $json;
            } else {
                self::$lastError = "Request to $base_uri/$path failed [$code]";

                // log only body if it is a JSON response
                $body = (string) $response->getBody();
                if (str_starts_with($body, '<')) {
                    $body = '';
                }

                //FIXME this turns a 401 into a 500 error for activesync, but some access denied error would be more appropriate
                $rcube->raise_error(self::$lastError . ": {$body}", true, true);
            }
        } catch (\Exception $e) {
            if ($e->getMessage() != 'Login failed') {
                self::$lastError = $e->getMessage();
                $rcube->raise_error($e, true, false);
            }
        }
    }

    /**
     * Get a new access token
     */
    private static function refreshAccessToken(string $scope): bool
    {
        $rcube = \rcube::get_instance();
        $username = $rcube->get_user_name();
        $password = $rcube->get_user_password();

        $post = [
            'email' => $username,
            'password' => $password,
            'mode' => 'fast',
        ];
        if ($scope) {
            $post['scope'] = $scope;
        }

        $response = self::request('POST', 'api/auth/login', [], $post);

        if ($response && isset($response->access_token)) {
            $sessionTokenKey = self::sessionTokenKey($scope);
            $_SESSION[$sessionTokenKey] = $rcube->encrypt($response->access_token);
            $_SESSION['kolab_user_id'] = $response->id ?? null;

            // This is the best moment to clear the client cache
            self::cacheClear();

            return true;
        }

        return false;
    }

    /**
     * Request debug logger
     */
    private static function requestDebug($request): void
    {
        $log_request = $request->getMethod() . ': ' . $request->getUri()->getPath();
        $query = $request->getUri()->getQuery();

        if (!empty($query)) {
            $log_request .= '?' . $query;
        }

        \rcube::get_instance()->write_log('kolab', $log_request);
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

        if (in_array('delegation', (array) \rcube::get_instance()->config->get('kolab-disabled-apis'))) {
            return $result;
        }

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
        $rcube = \rcube::get_instance();

        if ($rcube->get_user_name() && $rcube->get_user_password()) {
            $response = self::request('GET', 'api/v4/config/webmail', [], [], 'config');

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
            self::refreshAccessToken('api');
            /*
            $response = self::request('GET', 'api/auth/info');

            if ($response && isset($response->id)) {
                $_SESSION['kolab_user_id'] = $response->id;
            }
            */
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

    /**
     * Configuration/Health check
     */
    public static function healthcheck(string $user, string $pass): array
    {
        $post = [
            'email' => $user,
            'password' => $pass,
            'mode' => 'fast',
        ];

        if (strlen($pass) > 0) {
            $response = self::request('POST', 'api/auth/login', [], $post);
        } else {
            $response = self::request('GET', 'api/health/liveness');
        }

        if (empty($response)) {
            return [false, self::$lastError ?? "Unknown error"];
        }

        return [true, null];
    }

    /**
     * Exhange username/password & 2fa token for otp token
     */
    public static function retrieveOtpToken(string $user, string $pass, $factor, $code): string|null
    {
        $post = [
            'email' => $user,
            'password' => $pass,
            'secondfactor' => $code,
            'mode' => 'fast,otp',
        ];

        $response = self::request('POST', 'api/auth/login', [], $post);

        if ($response && isset($response->otp)) {
            return $response->otp;
        }

        return null;
    }

    /**
     * Clear all cache entries
     */
    public static function cacheClear()
    {
        if ($cache = self::cacheInstance()) {
            $cache->remove(null, true);
        }
    }

    /**
     * Get a value from the cache
     */
    protected static function cacheGet($key)
    {
        $cache = self::cacheInstance();
        return $cache ? $cache->get($key) : null;
    }

    /**
     * Store a value in the cache
     */
    protected static function cacheSet($key, $value)
    {
        if ($cache = self::cacheInstance()) {
            $cache->set($key, $value);
        }
    }

    /**
     * Build a cache key for a request, if it's eligible for caching
     */
    protected static function cacheKey($method, $path): ?string
    {
        // TODO: Support caching for requests with POST/GET arguments

        $key = strtolower($method) . ':' . $path;
        foreach (self::$cached_requests as $req) {
            if ($key == $req) {
                return $key;
            }

            $scan = sscanf($key, $req);
            if (count($scan) >= 1 && !empty($scan[0])) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Get a cache object, if client cache is enabled
     */
    protected static function cacheInstance(): ?\rcube_cache
    {
        $rcube = \rcube::get_instance();

        if (empty($rcube->user?->ID)) {
            return null;
        }

        if ($type = $rcube->config->get('kolab_client_cache')) {
            $ttl = $rcube->config->get('kolab_client_cache_ttl', '10m');
            return $rcube->get_cache('kolab_client', $type, $ttl);
        }

        return null;
    }
}
