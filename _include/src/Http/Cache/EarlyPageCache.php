<?php
/**
 * @copyright 2026 Register contributors
 * @license https://opensource.org/license/mit MIT
 */

declare(strict_types = 1);

namespace Register\Core\Http\Cache;

/** Plain-data public responses readable before Composer, the container or a database exists. */
final class EarlyPageCache
{
    public const string VIEW_ATTRIBUTE = '_register_early_views';

    public const string CONTENT_ATTRIBUTE = '_register_early_content';

    public const string DEPENDENCIES_ATTRIBUTE = '_register_early_dependencies';

    public const string MISSING_ASSET_ATTRIBUTE = '_register_early_missing_asset';

    public const string FEED_ATTRIBUTE = '_register_early_feed';

    public const string DEADLINE_HEADER = 'X-Register-Cache-Deadline';

    public const int PUBLIC_HTML_LIFETIME = 7 * 86_400;

    public const int MAX_DEPENDENCIES = 16;

    private const int FORMAT = 2;

    private const int MAX_BYTES = 4_194_304;

    private const int MAX_AGE = 86_400;

    private const int MISSING_ASSET_TTL = 3600;

    private const int STALE_IF_ERROR_SECONDS = 300;

    private const string NONCE_MARKER = 'register-csp-template-37f69d18d4a2';

    // 256 hash buckets cap public snapshots at 256 MiB and 8192 files.
    private const int MAX_BUCKET_BYTES = 1_048_576;

    private const int MAX_BUCKET_ENTRIES = 32;

    private const int MAX_BUCKET_SCAN = 128;

    private const int SNAPSHOT_METADATA_BYTES = 512;

    private const array FORWARDED_HEADERS = ['HTTP_FORWARDED', 'HTTP_X_FORWARDED_HOST', 'HTTP_X_FORWARDED_PROTO',
        'HTTP_X_FORWARDED_PORT', 'HTTP_X_FORWARDED_PREFIX', 'HTTP_X_FORWARDED_FOR'];

    private readonly string $directory;

    private ?string $generation;

    private string $decision = 'miss';

    private bool $unavailable = false;

    private readonly string $sourceStamp;

    /** @var resource|null */
    private mixed $maintenanceLock = null;

    public function decision(): string
    {
        return $this->decision;
    }

    /** Share the deployed build/configuration identity with caches that supply HTML snapshots. */
    public function representationVersion(): string
    {
        return $this->sourceStamp;
    }

    /** @phpstan-impure Reads the currently deployed configuration and code. */
    public static function sourceStamp(string $root): string
    {
        $env = getenv('APP_ENV');
        $config = '/config' . (is_string($env) && $env !== '' ? '.' . $env : '') . '.php';
        $values = [];
        foreach ([$config, '/register-build.json', '/index.php', '/_include/early-page-cache.php', '/_include/src/Http/Cache/EarlyPageCache.php'] as $file) {
            $values[] = is_file($root . $file) ? self::withoutWarnings(static fn(): string|false => hash_file('sha256', $root . $file)) : '';
        }

        return hash('sha256', implode(':', $values));
    }

    /**
     * @return array{directory:string,stamp:string,forwarding_ignored:bool,public_cookies:list<string>,base_path:string}|null
     * @phpstan-impure The location can change between requests and configuration writes.
     */
    public static function locate(string $root, ?string $sourceStamp = null): ?array
    {
        $path = self::locationPath($root);
        if (!is_file($path) || is_link($path) || self::withoutWarnings(static fn(): int|false => filesize($path)) > 2048) {
            return null;
        }

        $json = self::withoutWarnings(static fn(): string|false => file_get_contents($path));
        $location = is_string($json) ? json_decode($json, true, 4) : null;
        if (!is_array($location) || ($location['enabled'] ?? false) !== true
            || !is_string($location['directory'] ?? null) || !is_string($location['stamp'] ?? null)
            || !is_bool($location['forwarding_ignored'] ?? null)
            || !is_array($location['public_cookies'] ?? null) || !array_is_list($location['public_cookies'])
            || !is_string($location['base_path'] ?? null)
            || $location['stamp'] !== ($sourceStamp ?? self::sourceStamp($root))) {
            return null;
        }

        foreach ($location['public_cookies'] as $cookie) {
            if (!is_string($cookie) || preg_match('/^[a-zA-Z0-9_-]+$/D', $cookie) !== 1) {
                return null;
            }
        }

        return ['directory' => $location['directory'], 'stamp' => $location['stamp'], 'forwarding_ignored' => $location['forwarding_ignored'],
            'public_cookies' => $location['public_cookies'], 'base_path' => $location['base_path']];
    }

    /** Publish only normalized configuration after the normal bootstrap has evaluated it. */
    public function publishLocation(string $expectedSourceStamp): void
    {
        $directory = realpath($this->cacheDirectory);
        if ($directory === false) {
            return;
        }

        $location = ['directory' => $directory, 'enabled' => $this->isEnabled(),
            'stamp' => $expectedSourceStamp, 'forwarding_ignored' => $this->ignoreForwardingHeaders, 'public_cookies' => $this->publicCookies,
            'base_path' => $this->basePath];
        $path = self::locationPath($this->applicationRoot);
        if ($this->read($path) !== $location && $expectedSourceStamp === self::sourceStamp($this->applicationRoot)) {
            $this->write($path, $location);
        }
    }

    private static function locationPath(string $root): string
    {
        return $root . '/_cache/.early-cache-' . substr(hash('sha256', (string)getenv('APP_ENV')), 0, 16) . '.json';
    }

    /** @param list<string> $publicCookies Cookies that cannot personalize the public page shell. */
    public function __construct(
        private readonly string $cacheDirectory,
        private readonly string $applicationRoot,
        private readonly bool $disabled = false,
        ?string $sourceStamp = null,
        private readonly bool $ignoreForwardingHeaders = false,
        private readonly array $publicCookies = [],
        private readonly string $basePath = '',
    ) {
        $this->sourceStamp = $sourceStamp ?? self::sourceStamp($applicationRoot);
        $this->directory = rtrim($cacheDirectory, '/\\') . '/early-pages-v1';
        $this->generation = $this->epoch();
        if (!$disabled && $this->generation === null) {
            try {
                $this->invalidate();
                $this->generation = $this->epoch();
            } catch (\Throwable) {
                $this->unavailable = true;
            }
        }
    }

    /**
     * @param array<string, mixed> $server
     * @param list<string> $publicCookies
     */
    public static function accepts(array $server, bool $ignoreForwardingHeaders = false, array $publicCookies = []): bool
    {
        return self::requestBypassReason($server, $ignoreForwardingHeaders, $publicCookies) === null;
    }

    public function isEnabled(): bool
    {
        return !$this->disabled && !$this->unavailable;
    }

    /** @param array<string,mixed> $server */
    public function canStore(array $server): bool
    {
        return $this->isEnabled() && ($server['REQUEST_METHOD'] ?? '') === 'GET'
            && self::accepts($server, $this->ignoreForwardingHeaders, $this->publicCookies)
            && !is_file($this->applicationRoot . '/.register-maintenance.json');
    }

    /** A suffix is only a hint. Pages, redirects and virtual assets may have the same suffix. */
    public static function isAssetUri(string $uri): bool
    {
        return strlen($uri) <= 2048 && str_contains($uri, '.') && preg_match(
            '~^/(?:[a-z0-9_-][a-z0-9._-]*/)*[a-z0-9_-][a-z0-9._-]*\.(?:m?js|css|map|woff2?|ttf|svg|ico|png|jpe?g|gif|webp|avif)(?:\?(?:[0-9]{1,16}|v=[0-9a-f]{1,64}))?$~iD',
            $uri,
        ) === 1;
    }

    /**
     * Only the ordinary, anonymous content resolver can establish an absence.
     * Keep 4096 small, direct-mapped slots separate from real pages. The full
     * key prevents a collision, a new release or a publication from hiding a URL.
     *
     * @param array<string,mixed> $server
     */
    public function rememberMissingAsset(array $server, ?int $now = null): void
    {
        if (($server['REQUEST_METHOD'] ?? '') !== 'GET') {
            return;
        }

        try {
            $key = $this->missingAssetKey($server);
            if ($key !== null) {
                $this->write($this->missingAssetPath($key), ['key' => $key, 'expires' => ($now ?? time()) + self::MISSING_ASSET_TTL]);
            }
        } catch (\Throwable) {
            // A failed cache write cannot change the original response.
        }
    }

    private function missingAssetPath(string $key): string
    {
        return $this->directory . '/missing/' . substr($key, 0, 3) . '.json';
    }

    /** @param array<string,mixed> $server */
    private function missingAssetKey(array $server): ?string
    {
        $uri = $server['REQUEST_URI'] ?? '';
        if (!is_string($uri) || !self::isAssetUri($uri) || !$this->isEnabled() || $this->generation === null) {
            return null;
        }

        $path = explode('?', $uri, 2)[0];
        if (!self::accepts(['REQUEST_URI' => $path] + $server, $this->ignoreForwardingHeaders)
            || !str_starts_with($path, $this->basePath . '/')
            || file_exists($this->applicationRoot . substr($path, strlen($this->basePath)))
            || is_file($this->applicationRoot . '/.register-maintenance.json')
            || $this->generation !== $this->epoch()) {
            return null;
        }

        return hash('sha256', $this->generation . $this->fingerprint() . $this->requestKey($server));
    }

    /**
     * @param array<string,mixed> $server
     * @param list<string> $publicCookies
     */
    private static function requestBypassReason(array $server, bool $ignoreForwardingHeaders, array $publicCookies): ?string
    {
        if (!in_array($server['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
            return 'method';
        }

        $cookies = $server['HTTP_COOKIE'] ?? '';
        if ($cookies !== '') {
            if (!is_string($cookies) || strlen($cookies) > 16_384) {
                return 'http-cookie';
            }

            foreach (explode(';', $cookies) as $cookie) {
                $parts = explode('=', trim($cookie), 2);
                if (count($parts) !== 2 || !in_array($parts[0], $publicCookies, true)) {
                    return 'http-cookie';
                }
            }
        }

        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'HTTP_RANGE',
            'HTTP_X_REGISTER_NAVIGATION', 'HTTP_X_REGISTER_COMMENT_FORM', 'HTTP_IF_MATCH', 'HTTP_IF_UNMODIFIED_SINCE', 'PHP_AUTH_USER', 'PHP_AUTH_PW'] as $header) {
            if (isset($server[$header]) && $server[$header] !== '') {
                return strtolower(str_replace('_', '-', $header));
            }
        }

        if (!$ignoreForwardingHeaders) {
            foreach (self::FORWARDED_HEADERS as $header) {
                if (isset($server[$header]) && $server[$header] !== '') {
                    return 'forwarded';
                }
            }
        }

        if (preg_match('/(?:no-cache|no-store|max-age\s*=\s*0)/i', (string)($server['HTTP_CACHE_CONTROL'] ?? '')) === 1
            || str_contains(strtolower((string)($server['HTTP_PRAGMA'] ?? '')), 'no-cache')) {
            return 'cache-control';
        }

        $uri = $server['REQUEST_URI'] ?? '';
        $host = $server['HTTP_HOST'] ?? '';
        if (!is_string($uri) || strlen($uri) > 2048 || !str_starts_with($uri, '/')
            || str_starts_with($uri, '//') || str_contains($uri, '?')
            || preg_match('/[\x00-\x20\x7f\\\\#]|%(?:00|0a|0d)/i', $uri) === 1) {
            return 'uri';
        }

        return is_string($host) && preg_match('/^(?:[a-z0-9.-]+|\[[a-f0-9:]+\])(?::[0-9]{1,5})?$/iD', $host) === 1 ? null : 'host';
    }

    /**
     * @param array<string, mixed> $server
     * @param (\Closure(string):string)|null $transformBody
     * @return array{status:int,headers:array<string,list<string>>,body:string,content_id:?string,feed_channel:?string}|null
     */
    public function lookup(array $server, ?int $now = null, ?\Closure $transformBody = null, bool $databaseUnavailable = false): ?array
    {
        try {
            $now ??= time();
            $missingKey = $databaseUnavailable ? null : $this->missingAssetKey($server);
            if ($missingKey !== null) {
                $missing = $this->read($this->missingAssetPath($missingKey));
                $expires = $missing['expires'] ?? null;
                if (($missing['key'] ?? null) === $missingKey && is_int($expires) && $expires > $now) {
                    return [
                        'status' => 404,
                        'headers' => [
                            'content-type' => ['text/plain; charset=UTF-8'],
                            'cache-control' => ['no-store'],
                            'x-content-type-options' => ['nosniff'],
                            'x-register-early-cache' => ['hit'],
                        ],
                        'body' => '404 Not Found',
                        'content_id' => null,
                        'feed_channel' => null,
                    ];
                }
            }

            if (!$this->isEnabled() || !self::accepts($server, $this->ignoreForwardingHeaders, $this->publicCookies) || is_file($this->applicationRoot . '/.register-maintenance.json')) {
                return null;
            }

            $entry = $this->read($this->path($server));
            if ($entry === null || ($entry['format'] ?? null) !== self::FORMAT
                || ($entry['generation'] ?? null) !== $this->epoch()
                || ($entry['fingerprint'] ?? null) !== $this->fingerprint()
                || !is_int($entry['expires'] ?? null)
                || ($databaseUnavailable ? !$this->canRescue($server, $entry, $now) : $entry['expires'] <= $now)
                || !is_string($entry['body'] ?? null) || !is_array($entry['headers'] ?? null)
                || !$this->validHeaders($entry['headers'])
                || !is_array($entry['views'] ?? null)
                || !$this->dependenciesMatch($entry['dependencies'] ?? [])) {
                return null;
            }

            $body = base64_decode($entry['body'], true);
            if (!is_string($body)) {
                return null;
            }

            if (($entry['body_compression'] ?? '') === 'gzip') {
                $body = function_exists('gzdecode') ? self::withoutWarnings(static fn(): string|false => gzdecode($body, self::MAX_BYTES)) : false;
                if (!is_string($body)) {
                    return null;
                }
            }

            $changed = false;
            if (isset($entry['header_token'])) {
                $original = $entry['header_token'];
                if (!$this->validHeaderToken($original, $now)) {
                    return null;
                }

                if ($original['expires'] <= $now) {
                    // The engine publishes just the shared public value, never a signing key.
                    $current = $this->read($this->directory . '/header-token.json');
                    $credential = $current['credential'] ?? null;
                    if (($current['fingerprint'] ?? null) !== $entry['fingerprint']
                        || ($current['generation'] ?? null) !== $entry['generation']
                        || !$this->validHeaderToken($credential, $now) || $credential['expires'] <= $now) {
                        return null;
                    }

                    $body = str_replace($original['token'], $credential['token'], $body, $replaced);
                    if ($replaced === 0) {
                        return null;
                    }

                    $changed = true;
                }
            }

            $counters = [];
            foreach ($entry['views'] as $id => $hash) {
                $view = $this->read($this->viewPath((string)$id));
                if ($view === null || !is_string($view['html'] ?? null)
                    || ($view['generation'] ?? null) !== $entry['generation']
                    || ($view['fingerprint'] ?? null) !== $entry['fingerprint']) {
                    if (!$databaseUnavailable) {
                        return null;
                    }

                    // The stored gzip includes the original counter. Recompress without it.
                    $changed = true;
                    $counters[$this->viewMarker((string)$id)] = '';
                    continue;
                }

                $changed = $changed || hash('sha256', $view['html']) !== $hash;
                $counters[$this->viewMarker((string)$id)] = $view['html'];
            }

            if ($counters !== []) {
                $body = strtr($body, $counters);
            }

            if ($transformBody !== null) {
                $expanded = $transformBody($body);
                $changed = $changed || $expanded !== $body;
                $body = $expanded;
            }

            $headers = $entry['headers'];
            $nonceTemplate = ($entry['nonce_template'] ?? false) === true;
            if ($nonceTemplate) {
                if (!str_contains($body, self::NONCE_MARKER)
                    || !str_contains(implode(' ', $headers['content-security-policy'] ?? []), "'nonce-" . self::NONCE_MARKER . "'")) {
                    return null;
                }

                $nonce = base64_encode(random_bytes(18));
                $body = str_replace(self::NONCE_MARKER, $nonce, $body);
                foreach ($headers as $name => $values) {
                    $headers[$name] = array_map(static fn(string $value): string => str_replace(self::NONCE_MARKER, $nonce, $value), $values);
                }

                $changed = true;
                unset($headers['etag']);
            }

            $headers['x-register-page-cache'] = ['hit'];
            $headers['x-register-early-cache'] = [$databaseUnavailable ? 'fallback' : 'hit'];
            if ($databaseUnavailable) {
                $headers['cache-control'] = ['private, no-store'];
                unset($headers['x-register-offline-cache']);
            }

            $headers['vary'] = array_values(array_unique([...($headers['vary'] ?? []), 'Accept-Encoding']));
            // HTML may contain counters or expanded form fields. Feeds retain
            // their original validator, including on the first cached request.
            if (!$nonceTemplate && ($changed || str_starts_with($headers['content-type'][0] ?? '', 'text/html') || !isset($headers['etag'][0]))) {
                $headers['etag'] = ['W/"' . md5($body) . '"'];
            }

            if (isset($entry['stored_at']) && is_int($entry['stored_at'])) {
                // Feed content is revalidated against the origin generation on
                // every hit. Do not advertise an already exhausted HTTP max-age
                // merely because unchanged content was rendered yesterday.
                $feed = $this->supportedContentType($headers['content-type'][0] ?? '', 200)
                    && !str_starts_with(strtolower($headers['content-type'][0] ?? ''), 'text/html');
                $headers['age'] = [$feed ? '0' : (string)max(0, $now - $entry['stored_at'])];
            }

            unset($headers['content-length'], $headers['content-encoding'], $headers['last-modified']);
            $status = $entry['status'] ?? 200;
            if (!in_array($status, [200, 405], true)) {
                return null;
            }

            $validator = (string)($server['HTTP_IF_NONE_MATCH'] ?? '');
            $etag = $headers['etag'][0] ?? '';
            if (!$databaseUnavailable && !$nonceTemplate && $status === 200 && $validator !== '' && ($validator === '*' || in_array(
                preg_replace('/^W\//', '', $etag),
                array_map(static fn(string $tag): string => preg_replace('/^W\//', '', trim($tag)) ?? '', explode(',', $validator)),
                true,
            ))) {
                $status = 304;
                $body = '';
            } else {
                $encoding = $this->encoding((string)($server['HTTP_ACCEPT_ENCODING'] ?? ''));
                if ($encoding === null) {
                    return null;
                }

                if ($encoding === 'gzip' && function_exists('gzencode')) {
                    $compressed = !$changed && is_string($entry['gzip'] ?? null) ? base64_decode($entry['gzip'], true) : gzencode($body, 3);
                    if (!is_string($compressed)) {
                        return null;
                    }

                    $body = $compressed;
                    $headers['content-encoding'] = ['gzip'];
                }

                $headers['content-length'] = [(string)strlen($body)];
            }

            if (($entry['generation'] ?? null) !== $this->epoch() || !$this->dependenciesMatch($entry['dependencies'] ?? [])) {
                return null;
            }

            $contentId = $entry['content_id'] ?? null;
            $feedChannel = $entry['feed_channel'] ?? null;
            return ['status' => $status, 'headers' => $headers, 'body' => $body,
                'content_id' => is_string($contentId) ? $contentId : null,
                'feed_channel' => is_string($feedChannel) ? $feedChannel : null];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Only the storage TTL may be exceeded. A semantic deadline (publication, a
     * closing form, etc.) is absolute, even when MySQL cannot be reached.
     * @param array<string, mixed> $server
     * @param array<string, mixed> $entry
     */
    private function canRescue(array $server, array $entry, int $now): bool
    {
        return ($server['HTTP_COOKIE'] ?? '') === ''
            && in_array($server['REGISTER_EARLY_VARIANT'] ?? 'reader', ['reader', 'crawler', 'prefetch'], true)
            && ($entry['status'] ?? null) === 200
            && is_int($entry['fallback_until'] ?? null) && $entry['fallback_until'] > $now
            && $entry['fallback_until'] <= $entry['expires'] + self::STALE_IF_ERROR_SECONDS
            && str_starts_with(strtolower($entry['headers']['content-type'][0] ?? ''), 'text/html');
    }

    /** @param array<string, mixed> $server */
    public function serve(array $server, ?\Closure $beforeSend = null, ?\Closure $transformBody = null, bool $databaseUnavailable = false): bool
    {
        if (!$databaseUnavailable && $this->requiresEngine()) {
            return false;
        }

        $hit = $this->lookup($server, transformBody: $transformBody, databaseUnavailable: $databaseUnavailable);
        if ($hit === null || headers_sent()) {
            return false;
        }

        if ($beforeSend !== null && !$beforeSend($hit) && !$databaseUnavailable) {
            return false;
        }

        header_remove('X-Powered-By');
        http_response_code($hit['status']);
        foreach ($hit['headers'] as $name => $values) {
            foreach ($values as $i => $value) {
                header($name . ': ' . $value, $i === 0);
            }
        }

        if (($server['REQUEST_METHOD'] ?? '') !== 'HEAD') {
            echo $hit['body'];
        }

        return true;
    }

    /** One request periodically visits the normal scheduler, even on an all-cache-hit site. */
    public function requiresEngine(?int $now = null): bool
    {
        if ($this->disabled || $this->unavailable) {
            return true;
        }

        $now ??= time();
        $next = $this->read($this->directory . '/engine-pulse.json')['next'] ?? 0;
        if (is_int($next) && $next > $now) {
            return false;
        }

        $lock = self::withoutWarnings(fn() => fopen($this->directory . '/engine-pulse.lock', 'c+b'));
        if ($lock === false) {
            return true;
        }

        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return false;
        }

        self::withoutWarnings(fn(): bool => chmod($this->directory . '/engine-pulse.lock', 0600));
        $this->maintenanceLock = $lock;
        return true;
    }

    public function engineFinished(?int $now = null): void
    {
        if ($this->disabled || $this->unavailable) {
            return;
        }

        $now ??= time();
        try {
            $next = $this->read($this->directory . '/engine-pulse.json')['next'] ?? 0;
            if (!is_int($next) || $next <= $now + 5) {
                $this->write($this->directory . '/engine-pulse.json', ['next' => $now + 10]);
                $this->collect($now);
            }
        } finally {
            if (is_resource($this->maintenanceLock)) {
                $lock = $this->maintenanceLock;
                $this->maintenanceLock = null;
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * @param array<string, mixed> $server
     * @param array<string, list<string|null>> $headers
     * @param array<string, array{html:string,count:int}> $views
     * @param array<string,string> $dependencies Versions captured before rendering their dependent content.
     * @param array{token:string,expires:int}|null $headerToken Shared credential from the public header only.
     */
    public function store(array $server, array $headers, string $body, array $views = [], ?string $contentId = null, ?int $validUntil = null, ?int $now = null, int $statusCode = 200, array $dependencies = [], ?string $feedChannel = null, ?string $nonce = null, ?int $refreshAt = null, ?array $headerToken = null): bool
    {
        $headers = $this->normalizeHeaders($headers);
        $requestBypass = self::requestBypassReason($server, $this->ignoreForwardingHeaders, $this->publicCookies);
        if ($requestBypass !== null) {
            $this->decision = 'bypass-request-' . $requestBypass;
            return false;
        }

        $html = str_starts_with(strtolower($headers['content-type'][0] ?? ''), 'text/html');
        $nonceTemplate = $nonce !== null && $statusCode === 200 && $html
            && $this->prepareNonceTemplate($headers, $body, $nonce);

        $responseBypass = match (true) {
            $this->disabled => 'disabled',
            $this->unavailable => 'storage',
            ($server['REQUEST_METHOD'] ?? '') !== 'GET' => 'method',
            strlen($body) > self::MAX_BYTES / 2 => 'size',
            isset($headers['set-cookie']) => 'set-cookie',
            !isset($headers['x-register-page-cache']) => 'unshared',
            !in_array($statusCode, [200, 405], true) || ($statusCode === 405 && ($headers['allow'] ?? []) !== ['POST']) => 'status',
            !$this->supportedContentType($headers['content-type'][0] ?? '', $statusCode) => 'content-type',
            str_contains(strtolower(implode(',', $headers['cache-control'] ?? [])), 'no-store') => 'private',
            !$nonceTemplate && (str_contains(implode(' ', [...($headers['content-security-policy'] ?? []), ...($headers['content-security-policy-report-only'] ?? [])]), "'nonce-")
                || ($html && preg_match('/\bnonce\s*=/i', $body) === 1)) => 'nonce',
            default => null,
        };
        if ($responseBypass !== null) {
            $this->decision = 'bypass-response-' . $responseBypass;
            return false;
        }

        foreach (explode(',', implode(',', $headers['vary'] ?? [])) as $vary) {
            if (!in_array(strtolower(trim($vary)), ['', 'accept-encoding', 'x-register-navigation', 'cookie'], true)) {
                $this->decision = 'bypass-vary';
                return false;
            }
        }

        try {
            $now ??= time();
            $lifetime = self::MAX_AGE;
            if ($headerToken !== null) {
                if (!$html || $statusCode !== 200 || !$this->validHeaderToken($headerToken, $now)
                    || $headerToken['expires'] <= $now || !str_contains($body, $headerToken['token'])) {
                    $this->decision = 'bypass-header-token';
                    return false;
                }

                $lifetime = self::PUBLIC_HTML_LIFETIME;
            }

            $expires = min($now + $lifetime, $validUntil ?? PHP_INT_MAX, $refreshAt ?? PHP_INT_MAX);
            if ($expires <= $now) {
                $this->decision = 'bypass-expired';
                return false;
            }

            $epoch = $this->generation;
            if ($epoch === null || $epoch !== $this->epoch() || !$this->dependenciesMatch($dependencies)) {
                $this->decision = 'bypass-generation';
                return false;
            }

            $fingerprint = $this->fingerprint();
            if ($headerToken !== null) {
                $path = $this->directory . '/header-token.json';
                $current = ['fingerprint' => $fingerprint, 'generation' => $epoch, 'credential' => $headerToken];
                if ($this->read($path) !== $current) {
                    $this->write($path, $current);
                }
            }

            $gzip = !$nonceTemplate && function_exists('gzencode') ? gzencode($body, 3) : false;
            $viewHashes = [];
            $markers = [];
            foreach ($views as $id => $view) {
                if ($view['html'] === '' || !str_contains($body, $view['html'])) {
                    unset($views[$id]);
                    continue;
                }

                $markers[$view['html']] = $this->viewMarker($id);
                $viewHashes[$id] = hash('sha256', $view['html']);
            }

            if ($markers !== []) {
                $this->publishViews($views);
                $body = strtr($body, $markers);
            }

            $date = strtotime($headers['date'][0] ?? '');
            $date = $date === false ? $now : $date;
            $age = max(0, $now - $date, (int)($headers['age'][0] ?? '0'));
            foreach (['date', 'expires', 'content-length', 'content-encoding', 'x-register-page-cache-key',
                'x-register-rendered-content', 'x-register-cache-deadline', 'server-timing'] as $header) {
                unset($headers[$header]);
            }

            $packed = $markers === [] && is_string($gzip) ? $gzip : (function_exists('gzencode') ? gzencode($body, 3) : false);
            $fallbackUntil = $html && $statusCode === 200
                ? min($expires + self::STALE_IF_ERROR_SECONDS, $validUntil ?? PHP_INT_MAX)
                : $expires;
            $entry = ['format' => self::FORMAT, 'status' => $statusCode, 'generation' => $epoch, 'fingerprint' => $fingerprint,
                'header_token' => $headerToken,
                'fallback_until' => $fallbackUntil,
                'dependencies' => $dependencies, 'stored_at' => $now - $age, 'feed_channel' => $feedChannel, 'nonce_template' => $nonceTemplate,
                'expires' => $expires, 'headers' => $headers, 'body' => base64_encode(is_string($packed) ? $packed : $body),
                'body_compression' => is_string($packed) ? 'gzip' : '',
                'gzip' => is_string($gzip) ? base64_encode($gzip) : null, 'views' => $viewHashes, 'content_id' => $contentId];
            if (!$this->storeSnapshot($this->path($server), $entry, $now)) {
                $this->decision = 'bypass-capacity';
                return false;
            }

            $this->decision = 'stored';
            return $epoch === $this->epoch() && $this->dependenciesMatch($dependencies);
        } catch (\Throwable) {
            $this->decision = 'bypass-unavailable';
            return false;
        }
    }

    /**
     * Validate the public representation only. The sign-in handler still verifies the signature.
     * @phpstan-assert-if-true array{token:non-empty-string,expires:positive-int} $credential
     * @psalm-assert-if-true array{token:non-empty-string,expires:positive-int} $credential
     */
    private function validHeaderToken(mixed $credential, int $now): bool
    {
        if (!is_array($credential) || !is_string($credential['token'] ?? null) || !is_int($credential['expires'] ?? null)
            || $credential['expires'] > $now + self::MAX_AGE) {
            return false;
        }

        if (preg_match('/^([1-9][0-9]{8,11})\.[0-9a-f]{64}$/D', $credential['token'], $matches) !== 1) {
            return false;
        }

        return (int)$matches[1] + self::MAX_AGE === $credential['expires'];
    }

    public function invalidate(): void
    {
        if ($this->disabled || $this->unavailable) {
            return;
        }

        $this->write($this->directory . '/generation.json', ['value' => bin2hex(random_bytes(16))]);
        // Do not let an in-flight renderer adopt a newer generation after invalidation.
    }

    /**
     * Only the nonce freshly granted by the front controller may become a template.
     * Unrecognised nonces, marker collisions and private responses still fail closed.
     * @param array<string,list<string>> $headers
     */
    private function prepareNonceTemplate(array &$headers, string &$body, string $nonce): bool
    {
        if (preg_match('~^[A-Za-z0-9+/]{24}$~D', $nonce) !== 1 || str_contains($body, self::NONCE_MARKER)
            || !str_contains($body, 'nonce="' . $nonce . '"')
            || preg_match('/\bnonce\s*=/i', str_replace('nonce="' . $nonce . '"', '', $body)) === 1
            || !str_contains(implode(' ', $headers['content-security-policy'] ?? []), "'nonce-" . $nonce . "'")) {
            return false;
        }

        foreach ($headers as $name => $values) {
            foreach ($values as $value) {
                if (str_contains($value, self::NONCE_MARKER)
                    || (in_array($name, ['content-security-policy', 'content-security-policy-report-only'], true)
                        && str_contains(str_replace("'nonce-" . $nonce . "'", '', $value), "'nonce-"))) {
                    return false;
                }
            }
        }

        $body = str_replace($nonce, self::NONCE_MARKER, $body);
        foreach ($headers as $name => $values) {
            $headers[$name] = array_map(static fn(string $value): string => str_replace($nonce, self::NONCE_MARKER, $value), $values);
        }

        unset($headers['etag'], $headers['last-modified']);
        return true;
    }

    /** Capture before reading a separately refreshed fragment; failure disables snapshot publication. */
    public function dependencyVersion(string $key): string
    {
        if ($this->disabled || $this->unavailable) {
            return '';
        }

        try {
            $path = $this->dependencyPath($key);
            $version = $this->read($path)['value'] ?? null;
            if (is_string($version)) {
                return $version;
            }

            $this->withDirectoryLock(dirname($path), function () use ($path): bool {
                if (!is_string($this->read($path)['value'] ?? null)) {
                    $this->write($path, ['value' => bin2hex(random_bytes(16))]);
                }

                return true;
            });
            $version = $this->read($path)['value'] ?? null;
            return is_string($version) ? $version : '';
        } catch (\Throwable) {
            return '';
        }
    }

    public function invalidateDependency(string $key): void
    {
        if (!$this->disabled && !$this->unavailable) {
            $this->write($this->dependencyPath($key), ['value' => bin2hex(random_bytes(16))]);
        }
    }

    private function dependencyPath(string $key): string
    {
        return $this->directory . '/dependencies/' . hash('sha256', $key) . '.json';
    }

    public function dependenciesMatch(mixed $dependencies): bool
    {
        if (!is_array($dependencies) || count($dependencies) > self::MAX_DEPENDENCIES) {
            return false;
        }

        foreach ($dependencies as $key => $version) {
            if (!is_string($key) || !is_string($version) || preg_match('/^[a-f0-9]{32}$/D', $version) !== 1
                || ($this->read($this->dependencyPath($key))['value'] ?? null) !== $version) {
                return false;
            }
        }

        return true;
    }

    private function supportedContentType(string $contentType, int $status): bool
    {
        $type = strtolower(trim(explode(';', $contentType, 2)[0]));
        return $status === 405 ? $type === 'text/plain'
            : in_array($type, ['text/html', 'application/rss+xml', 'application/feed+json'], true);
    }

    /**
     * The first feed request per reader/channel/day still visits the analytics listener.
     * @param array<string,mixed> $server
     */
    public function feedReadRecorded(array $server, string $channel, ?int $now = null): bool
    {
        [$path, $key] = $this->feedReaderLocation($server, $channel, $now ?? time());
        $keys = $this->read($path)['keys'] ?? [];
        return is_array($keys) && in_array($key, $keys, true);
    }

    /**
     * Records only a private digest after the normal feed listener ran.
     * @param array<string,mixed> $server
     */
    public function recordFeedRead(array $server, string $channel, ?int $now = null): void
    {
        if (!$this->canStore($server)) {
            return;
        }

        [$path, $key] = $this->feedReaderLocation($server, $channel, $now ?? time());
        try {
            $this->withDirectoryLock(dirname($path), function () use ($path, $key): bool {
                $keys = $this->read($path)['keys'] ?? [];
                if (!is_array($keys) || in_array($key, $keys, true) || count($keys) >= self::MAX_BUCKET_ENTRIES) {
                    return false;
                }

                $keys[] = $key;
                $this->write($path, ['keys' => $keys]);
                return true;
            });
        } catch (\Throwable) {
            // Missing receipts fall back to normal analytics, never silently lose a reader.
        }
    }

    /**
     * @param array<string,mixed> $server
     * @return array{string,string}
     */
    private function feedReaderLocation(array $server, string $channel, int $now): array
    {
        $key = hash_hmac('sha256', implode("\0", [$this->applicationRoot, $channel, (string)($server['REMOTE_ADDR'] ?? 'unknown'),
            (string)($server['HTTP_USER_AGENT'] ?? '')]), $this->epoch() ?? '');
        return [$this->directory . '/feed-readers/' . date('Y-m-d', $now) . '/' . substr($key, 0, 2) . '.json', $key];
    }

    public function publishView(string $contentId, int $count, string $html): void
    {
        $this->publishViews([$contentId => ['count' => $count, 'html' => $html]]);
    }

    /** @param array<string, array{count:int,html:string}> $views */
    public function publishViews(array $views): void
    {
        if ($this->disabled || $this->unavailable || $views === []) {
            return;
        }

        $fingerprint = $this->fingerprint();
        $epoch = $this->epoch();
        foreach ($views as $contentId => $view) {
            if ($view['count'] >= 0 && preg_match('/^(?:post|page):[1-9][0-9]*$/D', $contentId) === 1) {
                $this->writeView($contentId, $view['count'], $view['html'], $fingerprint, $epoch);
            }
        }
    }

    private function writeView(string $contentId, int $count, string $html, string $fingerprint, ?string $epoch): void
    {
        $path = $this->viewPath($contentId);
        // A database miss may already have published this counter in the same request.
        // Skip lock creation on a match, but always check again under the lock before writing.
        $current = $this->read($path);
        if (($current['fingerprint'] ?? null) === $fingerprint && ($current['generation'] ?? null) === $epoch
            && ($current['count'] ?? null) === $count && ($current['html'] ?? null) === $html) {
            return;
        }

        $parent = dirname($path);
        if (!is_dir($parent) && !self::withoutWarnings(static fn(): bool => mkdir($parent, 0700, true)) && !is_dir($parent)) {
            throw new \RuntimeException('Unable to create the public-counter directory.');
        }

        $lock = self::withoutWarnings(static fn() => fopen($path . '.lock', 'c+b'));
        if ($lock === false) {
            throw new \RuntimeException('Unable to lock a public counter.');
        }

        try {
            self::withoutWarnings(static fn(): bool => chmod($path . '.lock', 0600));
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Unable to lock a public counter.');
            }

            if ($this->epoch() !== $epoch) {
                return;
            }

            $old = $this->read($path);
            $oldCount = $old['count'] ?? null;
            if (($old['fingerprint'] ?? null) === $fingerprint && ($old['generation'] ?? null) === $epoch
                && is_int($oldCount) && ($oldCount > $count || ($oldCount === $count && ($old['html'] ?? null) === $html))) {
                return;
            }

            $this->write($path, ['fingerprint' => $fingerprint, 'generation' => $epoch, 'count' => $count, 'html' => $html]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function lastViewCount(string $contentId): ?int
    {
        if ($this->disabled || $this->unavailable) {
            return null;
        }

        try {
            $view = $this->read($this->viewPath($contentId));
            return $view !== null && ($view['fingerprint'] ?? null) === $this->fingerprint()
                && $this->generation !== null && ($view['generation'] ?? null) === $this->generation
                && $this->generation === $this->epoch()
                && is_int($view['count'] ?? null) && $view['count'] >= 0 ? $view['count'] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $server */
    private function path(array $server): string
    {
        $key = $this->requestKey($server);
        return $this->directory . '/' . substr($key, 0, 2) . '/' . $key . '.json';
    }

    /** @param array<string, mixed> $server */
    private function requestKey(array $server): string
    {
        // Match the normal request parser: X-HTTPS is not a trusted transport signal.
        $https = (string)($server['HTTPS'] ?? '');
        $secure = $https !== '' && $https !== '0' && strtolower($https) !== 'off';
        return hash('sha256', implode("\0", [strtolower((string)$server['HTTP_HOST']), $secure ? 'https' : 'http',
            (string)$server['REQUEST_URI'], (string)($server['REGISTER_EARLY_VARIANT'] ?? 'reader')]));
    }

    /** @param array<string, mixed> $entry */
    private function storeSnapshot(string $path, array $entry, int $now): bool
    {
        // Keep the small maintenance header first so trimming never has to read HTML.
        $entry = ['metadata' => array_intersect_key($entry, array_flip([
            'format', 'generation', 'fingerprint', 'expires', 'fallback_until',
        ]))] + $entry;
        $json = json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $bytes = strlen($json);
        if ($bytes > self::MAX_BUCKET_BYTES) {
            return false;
        }

        return $this->withDirectoryLock(dirname($path), function () use ($path, $json, $bytes, $now): bool {
            $removed = 0;
            if (!$this->trimBucket(dirname($path), $now, $removed, $path, $bytes)) {
                return false;
            }

            $this->writeJson($path, $json);
            return true;
        });
    }

    /** Retire one bucket per engine pulse, including snapshots that are never requested again. */
    public function collect(?int $now = null): int
    {
        if ($this->disabled || $this->unavailable) {
            return 0;
        }

        $now ??= time();
        $removed = 0;
        try {
            $this->collectFeedReaders($now);
            $this->withDirectoryLock($this->directory, function () use ($now, &$removed): bool {
                $cursorPath = $this->directory . '/cleanup.json';
                $cursor = $this->read($cursorPath)['bucket'] ?? 0;
                $cursor = is_int($cursor) && $cursor >= 0 && $cursor < 256 ? $cursor : 0;

                $bucket = $this->directory . '/' . sprintf('%02x', $cursor);
                $complete = !is_dir($bucket) || $this->withDirectoryLock($bucket, function () use ($bucket, $now, &$removed): bool {
                    return $this->trimBucket($bucket, $now, $removed);
                });
                $this->write($cursorPath, ['bucket' => $complete ? ($cursor + 1) % 256 : $cursor]);
                return true;
            });
        } catch (\Throwable) {
            // Disk maintenance is optional; normal rendering must remain available.
        }

        return $removed;
    }

    /** Bound daily analytics receipts to two days; retire at most 128 files per pulse. */
    private function collectFeedReaders(int $now): void
    {
        $directory = $this->directory . '/feed-readers';
        if (!is_dir($directory)) {
            return;
        }

        $remaining = 128;
        $cutoff = date('Y-m-d', $now - 86_400);
        foreach (new \DirectoryIterator($directory) as $day) {
            if (!$day->isDir() || $day->isLink() || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day->getFilename()) !== 1 || $day->getFilename() >= $cutoff) {
                continue;
            }

            foreach (new \DirectoryIterator($day->getPathname()) as $file) {
                if ($file->isDot()) {
                    continue;
                }

                self::withoutWarnings(static fn(): bool => unlink($file->getPathname()));
                if (--$remaining <= 0) {
                    return;
                }
            }

            self::withoutWarnings(static fn(): bool => rmdir($day->getPathname()));
        }
    }

    /**
     * Inspect at most 128 old files per call; legacy unbounded buckets drain over several pulses.
     * The caller holds the bucket lock through pruning and publication, so concurrent writers
     * cannot each claim the same free space or race cleanup against a replacement.
     */
    private function trimBucket(string $directory, int $now, int &$removed, ?string $replacement = null, int $reservedBytes = 0): bool
    {
        $count = $replacement === null ? 0 : 1;
        $bytes = $reservedBytes;
        $inspected = 0;
        $epoch = $this->epoch();
        $fingerprint = $this->fingerprint();
        foreach (new \DirectoryIterator($directory) as $file) {
            if (preg_match('/^[a-f0-9]{64}\.json$/D', $file->getFilename()) !== 1) {
                continue;
            }

            if (++$inspected > self::MAX_BUCKET_SCAN) {
                return false;
            }

            $path = $file->getPathname();
            if ($path === $replacement) {
                continue;
            }

            $size = $file->isLink() ? 0 : $file->getSize();
            if ($size === false) {
                return false;
            }

            $entry = $count >= self::MAX_BUCKET_ENTRIES || $bytes + $size > self::MAX_BUCKET_BYTES ? null : $this->snapshotMetadata($path);
            if ($entry === null || ($entry['format'] ?? null) !== self::FORMAT
                || ($entry['generation'] ?? null) !== $epoch || ($entry['fingerprint'] ?? null) !== $fingerprint
                || !is_int($entry['expires'] ?? null) || ($entry['fallback_until'] ?? $entry['expires']) <= $now) {
                if (!self::withoutWarnings(static fn(): bool => unlink($path))) {
                    return false;
                }

                ++$removed;
                continue;
            }

            ++$count;
            $bytes += $size;
        }

        return true;
    }

    /** @param \Closure(): bool $operation */
    private function withDirectoryLock(string $directory, \Closure $operation): bool
    {
        if (is_link($directory)
            || (!is_dir($directory) && !self::withoutWarnings(static fn(): bool => mkdir($directory, 0700, true)) && !is_dir($directory))) {
            return false;
        }

        $path = $directory . '/bucket.lock';
        if (is_link($path)) {
            return false;
        }

        $lock = self::withoutWarnings(static fn() => fopen($path, 'c+b'));
        if ($lock === false) {
            return false;
        }

        try {
            self::withoutWarnings(static fn(): bool => chmod($path, 0600));
            return flock($lock, LOCK_EX | LOCK_NB) && $operation();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function fingerprint(): string
    {
        $env = getenv('APP_ENV');
        $config = $this->applicationRoot . '/config' . (is_string($env) && $env !== '' ? '.' . $env : '') . '.php';
        $hashes = [self::FORMAT, $this->applicationRoot, $this->sourceStamp, $this->ignoreForwardingHeaders ? 'ignore-forwarded' : 'respect-forwarded'];
        foreach ([$config, $this->applicationRoot . '/register-build.json', $this->cacheDirectory . '/register_config.php'] as $path) {
            $hashes[] = is_file($path) ? self::withoutWarnings(static fn(): string|false => hash_file('sha256', $path)) : '';
        }

        return hash('sha256', implode(':', $hashes));
    }

    private function epoch(): ?string
    {
        $value = $this->read($this->directory . '/generation.json')['value'] ?? null;
        return is_string($value) && preg_match('/^[a-f0-9]{32}$/D', $value) === 1 ? $value : null;
    }

    private function viewMarker(string $id): string
    {
        return '<!--register-early-view:' . $id . '-->';
    }

    private function viewPath(string $id): string
    {
        return $this->directory . '/views/' . hash('sha256', $id) . '.json';
    }

    /** @return array<string, mixed>|null */
    private function snapshotMetadata(string $path): ?array
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }

        $prefix = self::withoutWarnings(static fn(): string|false => file_get_contents($path, length: self::SNAPSHOT_METADATA_BYTES));
        if (!is_string($prefix)) {
            return null;
        }

        if (!str_starts_with($prefix, '{"metadata":{')) {
            // Old snapshots remain readable until their normal expiry or invalidation.
            return $this->read($path);
        }

        $end = strpos($prefix, '}');
        $data = $end === false ? null : json_decode(substr($prefix, 0, $end + 1) . '}', true, 4);
        return is_array($data) && is_array($data['metadata'] ?? null) ? $data['metadata'] : null;
    }

    /** @return array<string, mixed>|null */
    private function read(string $path): ?array
    {
        if (is_link($path) || !is_file($path) || self::withoutWarnings(static fn(): int|false => filesize($path)) > self::MAX_BYTES) {
            return null;
        }

        $json = self::withoutWarnings(static fn(): string|false => file_get_contents($path));
        $data = is_string($json) ? json_decode($json, true, 16) : null;
        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $data */
    private function write(string $path, array $data): void
    {
        $this->writeJson($path, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function writeJson(string $path, string $json): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !self::withoutWarnings(static fn(): bool => mkdir($directory, 0700, true)) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to create the early-cache directory.');
        }

        $temporary = self::withoutWarnings(static fn(): string|false => tempnam($directory, '.write-'));
        if (!is_string($temporary)) {
            throw new \RuntimeException('Unable to stage an early-cache entry.');
        }

        try {
            self::withoutWarnings(static fn(): bool => chmod($temporary, 0600));
            if (strlen($json) > self::MAX_BYTES
                || self::withoutWarnings(static fn(): int|false => file_put_contents($temporary, $json)) !== strlen($json)
                || !self::withoutWarnings(static fn(): bool => rename($temporary, $path))) {
                throw new \RuntimeException('Unable to publish an early-cache entry.');
            }
        } finally {
            if (is_file($temporary)) {
                self::withoutWarnings(static fn(): bool => unlink($temporary));
            }
        }
    }

    /**
     * @template T
     * @param \Closure(): T $operation
     * @return T
     */
    private static function withoutWarnings(\Closure $operation): mixed
    {
        // Cache I/O must fail back to the engine, never leak warnings into public HTML.
        set_error_handler(static fn(): bool => true, E_WARNING | E_NOTICE);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param array<string,list<string|null>> $headers
     * @return array<string,list<string>>
     */
    private function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $values) {
            $normalized[$name] = [];
            foreach ($values as $value) {
                if ($value !== null) {
                    $normalized[$name][] = $value;
                }
            }
        }

        return $normalized;
    }

    /**
     * @param array<mixed> $headers
     * @phpstan-assert-if-true array<string,list<string>> $headers
     * @psalm-assert-if-true array<string,list<string>> $headers
     */
    private function validHeaders(array $headers): bool
    {
        foreach ($headers as $name => $values) {
            if (!is_string($name) || preg_match('/^[a-z][a-z0-9-]*$/D', $name) !== 1
                || $name === 'set-cookie' || !is_array($values) || !array_is_list($values)) {
                return false;
            }

            foreach ($values as $value) {
                if (!is_string($value) || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                    return false;
                }
            }
        }

        return true;
    }

    private function encoding(string $header): ?string
    {
        $weights = [];
        foreach (explode(',', strtolower($header)) as $part) {
            $bits = array_map(trim(...), explode(';', $part));
            $weight = 1.0;
            foreach (array_slice($bits, 1) as $parameter) {
                if (str_starts_with($parameter, 'q=')) {
                    $weight = is_numeric(substr($parameter, 2)) ? max(0.0, min(1.0, (float)substr($parameter, 2))) : 0.0;
                }
            }

            $weights[$bits[0]] = $weight;
        }

        $gzip = $weights['gzip'] ?? $weights['*'] ?? 0.0;
        $identity = $weights['identity'] ?? (($weights['*'] ?? 1.0) === 0.0 ? 0.0 : 1.0);
        return $gzip > 0.0 && $gzip >= $identity && function_exists('gzencode') ? 'gzip' : ($identity > 0.0 ? 'identity' : null);
    }
}
