<?php

namespace Kolab;

/**
 * Kolab Cockpit API (HTTP) client
 */
class Client
{
    public static $session = [];

    protected static $lastError;

    protected static $cached_requests = [
        'get:api/v4/config/webmail',
        'get:api/v4/users/%d/delegators',
    ];

    /**
     * Makes a HTTP request to the Cockpit API
     */
    private static function request(string $method, string $path, array $query = [], array $post = [])
    {
        $rcube = \rcube::get_instance();

        // Get the response from cache
        if ($cache_key = self::cacheKey($method, $path)) {
            if ($response = self::cacheGet($cache_key)) {
                $rcube->write_log('kolab', "{$method}: {$path} (from cache)");
                return $response;
            }
        }

        $base_uri = $rcube->config->get('kolab_api_url', 'https://' . ($_SERVER['HTTP_HOST'] ?? null));
        $debug = $rcube->config->get('kolab_api_debug');

        $base_uri = rtrim($base_uri, '/') . '/';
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
            ) use (&$delay) {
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

                return false;
            },
            function (int $retries) use ($delay) {
                return $delay;
            }
        ));

        $stack->push(\GuzzleHttp\Middleware::mapRequest(
            function (\GuzzleHttp\Psr7\Request $request) use ($debug) {
                $path = ltrim($request->getUri()->getPath(), '/');
                if (!str_starts_with($path, 'api/auth/')) {
                    // In case no SSO is used (and if there's no API token yet) a request for configuration is made
                    // before we have the second factor. Therefore we have to use a lower access level.
                    // TODO: Using Basic HTTP auth with username+password on this specific end-point
                    // would be more performant. Why bother with a token that we'll use only once?
                    $post = [];
                    if (str_starts_with($path, 'api/v4/config/webmail')) {
                        $post['scope'] = 'config';
                    }

                    $accessToken = self::refreshAccessToken($post);

                    if ($accessToken === null) {
                        // Prevent from sending the request if we don't have a valid token
                        throw new \Exception('Login failed');
                    }

                    $request = $request->withHeader('Authorization', 'Bearer ' . $accessToken);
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
                'base_uri' => $base_uri,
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
                $json = json_decode((string) $response->getBody(), false, 8, \JSON_THROW_ON_ERROR);

                if ($cache_key) {
                    // TODO: When logging into Roundcube initially we do not have the user ID
                    // yet, so cacheSet() will do nothing, even though we already authenticated to the API
                    // We could consider getting the user ID and setting e.g. $_SESSION['user_id'] to
                    // workaround that. But would this cache antry anyway be reset on after_login?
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

                // Some error responses aren't critical
                // - 403 is normal
                // - 401 in pre-auth state should not throw
                if ($code == 403 || ($code == 401 && !$rcube->get_user_id())) {
                    return null;
                }

                // We can't refresh the token anymore, kill session, log the user out
                if ($code == 401 && $rcube instanceof \rcmail && $path == 'api/auth/refresh') {
                    $rcube->kill_session();

                    if ($rcube->output->ajax_call || $rcube->output->get_env('framed')) {
                        $rcube->output->command('session_error', $rcube->url(['_err' => 'session']));
                        $rcube->output->send('iframe'); // exit
                    }

                    http_response_code(401);
                    $rcube->output->reset();
                    $rcube->set_task('login');
                    $rcube->output->send('login'); // exit
                }

                // Do not throw an exception here because it will lead to webmail users getting permanently stranded on an error 500 page.
                // Instead allow the roundcube error handling to redirect the user to the login page.
                $rcube->raise_error(self::$lastError . ": {$body}", true, false);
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
    private static function refreshAccessToken(array $post = []): ?string
    {
        $rcube = \rcube::get_instance();

        $key = 'kolab_access_token';
        $sessionToken = $_SESSION[$key] ?? self::$session[$key] ?? null;
        $refreshToken = $_SESSION[$key . '_refresh'] ?? self::$session[$key . '_refresh'] ?? null;
        $expiresAt = $_SESSION[$key . '_expiresAt'] ?? time();
        $tokenIdent = $_SESSION[$key . '_ident'] ?? null;
        $ident = sha1($rcube->get_user_name() . '.' . (!empty($post['scope']) ? $post['scope'] : ''));
        $identNoScope = sha1($rcube->get_user_name() . '.');

        // Existing token eligibility check:
        // - This token must have the requested scope or have no scope
        // - This request has no other arguments than scope
        $is_valid = isset($sessionToken)
            && ($tokenIdent === $ident || $tokenIdent === $identNoScope)
            && count(array_filter($post, fn ($k) => $k !== 'scope', \ARRAY_FILTER_USE_KEY)) === 0;

        // The token exist and is still valid, do nothing
        if ($is_valid && $expiresAt > time()) {
            return $rcube->decrypt($sessionToken);
        }

        // We have a refresh token, so we can get a new token
        // Note: By default refresh token TTL is much longer than the main token TTL
        if ($is_valid && isset($refreshToken)) {
            $token = $rcube->decrypt($refreshToken);
            if ($token === false) {
                $rcube->raise_error("Failed to decrypt the Kolab API refresh token", true, false);
                return null;
            }

            $post = [
                'refresh_token' => $token,
                'mode' => !empty($_SESSION['kolab_otp']) ? 'fast,otp' : 'fast',
            ];

            // The query parameters are useful for tracing requests, but are not required for the refresh
            $query = ['email' => $rcube->get_user_name(), 'session' => $rcube->get_secure_url_token()];
            $response = self::request('POST', 'api/auth/refresh', $query, $post);
        }
        // No valid tokens yet, lets log in
        else {
            $post += [
                'email' => $rcube->get_user_name(),
                'password' => $rcube->get_user_password(),
                'mode' => 'fast',
            ];

            if (!isset($post['email']) || !isset($post['password'])) {
                return null;
            }

            $response = self::request('POST', 'api/auth/login', [], $post);
        }

        if ($response) {
            if (isset($response->access_token)) {
                self::$session[$key] = $_SESSION[$key] = $rcube->encrypt($response->access_token);
                self::$session[$key . '_ident'] = $_SESSION[$key . '_ident'] = $ident;
            }
            if (isset($response->refresh_token)) {
                self::$session[$key . '_refresh'] = $_SESSION[$key . '_refresh'] = $rcube->encrypt($response->refresh_token);
            }
            if (isset($response->expires_in)) {
                self::$session[$key . '_expiresAt'] = $_SESSION[$key . '_expiresAt'] = time() + $response->expires_in - 10;
            }
            if (isset($response->id)) {
                self::$session['kolab_user_id'] = $_SESSION['kolab_user_id'] = $response->id;
            }
            if (isset($response->otp)) {
                $_SESSION['password'] = $rcube->encrypt($response->otp);
                self::$session['kolab_otp'] = $_SESSION['kolab_otp'] = true;
            }

            return $response->access_token ?? null;
        }

        return null;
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

        $username = $rcube->get_user_name();
        $password = $rcube->get_user_password();

        if (empty($username) && empty($password)) {
            return [];
        }

        // To speed up the logon process that requires a few config requests
        // we cache the config in session for 1 minute
        $ckey = 'kolab_client_config';
        if (!empty($_SESSION[$ckey]) && $_SESSION[$ckey]['user'] === $username) {
            if ($_SESSION[$ckey]['ts'] < time() - 60) {
                $_SESSION[$ckey] = false;
            } else {
                return $_SESSION[$ckey]['config'];
            }
        }

        $response = self::request('GET', 'api/v4/config/webmail', [], []);

        if ($response) {
            if (!isset($_SESSION[$ckey]) || (!empty($_SESSION[$ckey]) && $_SESSION[$ckey]['user'] !== $username)) {
                $_SESSION[$ckey] = [
                    'user' => $username,
                    'config' => (array) $response,
                    'ts' => time(),
                ];
            }

            return (array) $response;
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
    private static function retrieveOtpToken(string $user, string $pass, $code): string|null
    {
        $post = [
            'email' => $user,
            'password' => $pass,
            'secondfactor' => $code,
            'mode' => 'fast,otp',
        ];

        if (self::refreshAccessToken($post)) {
            return \rcube::get_instance()->decrypt($_SESSION['password']);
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

        if (!$rcube->get_user_id()) {
            return null;
        }

        if ($type = $rcube->config->get('kolab_client_cache')) {
            $ttl = $rcube->config->get('kolab_client_cache_ttl', '10m');
            return $rcube->get_cache('kolab_client', $type, $ttl);
        }

        return null;
    }

    /**
     * Init the client, register hooks
     */
    public static function init($plugin): void
    {
        // Note: Most of this code exists because we want to support non-SSO login with 2FA
        // We should really make SSO obligatory and automatic (when we can make it fully functional)
        $callback = static function ($args) {
            static $refreshed;

            // The OTP token for 2FA users need to be refreshed.
            if (!empty($_SESSION['kolab_access_token_refresh']) && !empty($_SESSION['kolab_otp'])) {
                if ($refreshed === null) {
                    $refreshed = self::refreshAccessToken() !== null;
                }

                if ($refreshed) {
                    $rcube = \rcube::get_instance();
                    if (isset($args['smtp_pass'])) {
                        // smtp_connect
                        $args['smtp_pass'] = $rcube->decrypt($_SESSION['password']);
                    } elseif (isset($args['password'])) {
                        // managesieve_connect
                        $args['password'] = $rcube->decrypt($_SESSION['password']);
                    } elseif (isset($args['user'])) {
                        // storage_connect
                        $args['pass'] = $rcube->decrypt($_SESSION['password']);
                    } elseif (!empty($args['request'])) {
                        // chwala_authenticate and dav_connect
                        $args['request']->setAuth($args['request']->getAuth()['user'], $rcube->decrypt($_SESSION['password']));
                    }
                }
            }

            return $args;
        };

        // $plugin->add_hook('refresh', $callback);
        // $plugin->add_hook('keep-alive', $callback);
        $plugin->add_hook('smtp_connect', $callback);
        $plugin->add_hook('storage_connect', $callback);
        $plugin->add_hook('managesieve_connect', $callback);
        $plugin->add_hook('dav_connect', $callback);
        // TODO: For chwala we need to make sure Chwala's session lifetime is
        // not more than the token lifetime
        $plugin->add_hook('chwala_authenticate', $callback);

        $plugin->add_hook('startup', static function ($args) {
            // For the 2FA logon step we have to use user credentials from the session
            // to get the configuration and be able to enable the kolab_2fa plugin
            if ($args['task'] == 'login' && !empty($_SESSION['kolab_2fa_factors'])) {
                // note: password is already set in session
                \rcube::get_instance()->user->data = ['username' => $_SESSION['username']];
            }
        });

        $plugin->add_hook('kolab_2fa_password', static function ($args) {
            // Used to exchange the password for an otp token, which allows roundcube to work
            // with 2fa enabled when logging in with username & password (instead of SSO).
            if ($token = self::retrieveOtpToken($args['user'], $args['pass'], $args['code'])) {
                $args['pass'] = $token;
            }

            return $args;
        });

        $callback = static function ($args) {
            // This is the best moment to clear the client cache
            // FIXME: Is it? The hook does not exist in syncroton
            self::cacheClear();

            // Put any API tokens (back) into session - it got regenerated in meantime
            foreach (self::$session as $key => $val) {
                $_SESSION[$key] = $val;
            }

            return $args;
        };

        $plugin->add_hook('login_after', $callback);
        $plugin->add_hook('send_page', $callback);
    }
}
