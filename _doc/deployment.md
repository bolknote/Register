# Production deployment

Register's supported shared-hosting layout is deliberately self-contained: the application,
dependencies, entrypoints, and runtime directories all live in the hosting provider's document root.
It does not require PHP to include files above `public_html`, `www`, or `htdocs`. Apache is the
primary shared-hosting target; Nginx is supported when the operator can edit the virtual-host
configuration. The web server must expose only the reviewed PHP entrypoints and public static data.

## Single-root package

Build a ready-to-upload archive on a trusted development machine:

```bash
composer build:shared-hosting
```

The resulting `dist/register-shared-hosting.zip` contains one complete `public_html/` tree plus
operator documentation. The build installs the locked production dependencies without development
packages, verifies the exact front controllers and Apache policy, rejects active files in data
directories, and prints a SHA-256 checksum. Composer is not needed on the hosting account.

Copy the contents of the packaged `public_html/` into the host's `public_html`, `www`, or `htdocs`
directory. Do not create a `register-app` sibling and do not rewrite the front controllers. See
[`shared-hosting.md`](shared-hosting.md) for installation, permission, boundary-verification, and
safe-update instructions.

Dynamic AI and Akismet API keys, SMTP credentials, optional DKIM private keys, and the
antispam/anonymous-visitor HMAC secrets are not stored in the database. Register stores them in a
mode-`0600` PHP file; on ordinary shared hosting the verified
in-root fallback is `config.secrets.php`, which the supplied Apache policy denies. Generated caches
and database backups contain only a marker. Preserve this file separately when moving or restoring
a site. It can be moved to another private path with `security.secret_file` in `config.php` when the
hosting account permits that path. Relative paths are resolved from the application root. See the
[secret-rotation runbook](secret-rotation.md) before replacing any value.

Configure and verify outgoing mail only after this secret boundary passes. Register supports
provider-neutral authenticated SMTP and the local PHP `mail()` fallback; see the
[outgoing-mail runbook](email.md) for identity alignment, queueing, metrics, and end-to-end checks.

## Apache shared hosting

The checked-in [root `.htaccess`](../.htaccess) is the security boundary for the single-root package.
It requires Apache 2.4 with `mod_rewrite`, `AllowOverride All`, and permission to use `Options`. It
provides these rules:

- only `index.php` and the four `_admin/*.php` front controllers can execute directly;
- source, tests, tools, configuration, database, logs, private cache entries, and dependency
  metadata are denied;
- the only public Composer files are AdminYard's exact `demo/style.css` and `demo/script.js` assets;
- only generated top-level `_cache/<name>.<hex>.css|js[.asset|.br|.gz|.zst]` bundles are public;
- upload directories disable CGI/PHP handlers and deny active document formats.
- when `mod_headers` is available, `nosniff`, the referrer policy, and the camera/microphone/location
  restrictions apply to dynamic responses, static assets, uploads, and access-denied responses.

Register first tries a stable `register-secrets-<installation-id>.php` file
beside the document root. If PHP cannot write there, the installer falls back to
`config.secrets.php` inside the application root only after a same-host, IP-pinned HTTP probe proves
that the file's PHP source cannot be downloaded. The fallback file is mode `0600` and the supplied
Apache policy denies it through the general active-file boundary. Installation stops if the probe
cannot establish that boundary; do not bypass it by making the file world-readable.

The full quality gate starts an isolated real Apache process and makes allow/deny requests against
these rules. It can also be run alone:

```bash
REGISTER_REQUIRE_APACHE_SECURITY_TEST=1 composer test:apache-security
```

After deploying, repeat the boundary check against the real hostname. A protected path may return
`403` or `404`, but never `200`:

```bash
curl --fail-with-body --head https://example.com/composer.lock
curl --fail-with-body --head https://example.com/_cache/cache_config.php
curl --fail-with-body --head https://example.com/_include/common.php
```

If any command succeeds, stop the deployment and fix `AllowOverride`/`mod_rewrite`; do not continue
installation with a publicly readable configuration boundary.

Production archives optimize every product JS/CSS file, including administration, modules, workers
and lazy-loaded libraries, before producing the release manifest. Install Node.js 24 or newer and
run `npm ci --ignore-scripts` on the build machine before `composer build:release` or
`composer build:shared-hosting`. Node and npm packages are not included in the uploaded archive.

The builder compares Oxc and Terser JavaScript output by Brotli transfer size, uses Lightning CSS for
styles, and produces Brotli quality 11, Zstandard level 22 (an HTTP-compatible 8 MiB maximum window),
and the smaller of Zopfli (30 iterations) and gzip level 9. Every encoded output is decoded and
compared with the optimized original before publication. Sidecars larger than identity are omitted.

The private `_include/asset-manifest.json` records content hashes and ordered product bundles.
Common public scripts/styles, engagement scripts, and the authenticated post editor are combined
at build time. A bundle replaces only an exact consecutive group of currently enabled assets;
optional modules, script execution modes, CSS cascade order, and editor permissions remain intact.
CSS-relative URLs are rebased to the bundle directory. ES modules and the small lazy library
loaders keep their separate files. The original optimized files remain available for custom themes
and extensions, and prepared assets bypass the PHP minifier. Their
`.asset?v=<sha256>` URLs negotiate encodings in Apache and use immutable browser caching. Lazy image
optimizer imports, workers, libraries and Wasm share a build-time graph hash; any member change also
invalidates the editor entry/bundle. This remains cache-safe when a hosting proxy gives raw JS a
long cache lifetime. The service worker revalidates across releases. CSS containing literal Unicode
retains an explicit UTF-8 charset, and Apache sends UTF-8 content types, covering Lightning CSS
[#310](https://github.com/parcel-bundler/lightningcss/issues/310#issuecomment-2677659914).
The post editor is included only for authenticated users with content-editing permissions.
Syntax-highlighting configuration supplies separately versioned URLs for its lazy JavaScript and
stylesheet, so both use prepared compression and invalidate their browser cache on content changes.
The complete HTML response-cache generation advances for this asset layout; already cached content
fragments and operational data remain reusable.

Restoring the established 1000 CSS-pixel reading column also advances only the complete HTML
response generation, so warm page shells reference the new stylesheet instead of an immutable
older version. Feed fragments, indexes and the page-cache storage ABI remain unchanged.

Source checkouts and newly installed themes/extensions retain the existing runtime fallback.
Generated CSS/JavaScript bundles receive ready gzip sidecars whenever PHP has zlib. Brotli and Zstd
sidecars are generated too when their PHP extensions are installed. On a host with shell access,
the operator can prepare every available variant after warming the public pages without doing that
work in an HTTP request:

```bash
php tools/precompress-assets.php --force
```

The command prefers quality-tuned `brotli`, `zstd`, or `gzip` executables and falls back to native
PHP encoders. `--force` refreshes existing sidecars after an encoder or compression setting changes.
Generated markup refers to an encoding-neutral `.asset` URL. Apache serves that URL through the
bundled `_cache/.htaccess` rules and falls back to the original asset when the browser or server
lacks a codec. The virtual suffix also prevents a shared-hosting nginx frontend from serving the
physical CSS/JavaScript before Apache can negotiate its sidecar. Dynamic responses independently
negotiate the same codecs in PHP; deterministic page-cache responses whose security processing
keeps a stable ETag reuse an encoded representation. Each page variant and encoding owns one stable
slot: unchanged output is reused indefinitely, while changed output replaces that slot immediately
instead of waiting for a timer or accumulating obsolete encoded copies.

## Nginx

Nginx does not read `.htaccess`. Start from
[`_doc/examples/nginx-register.conf`](examples/nginx-register.conf), replace the root, PHP socket,
and hostname, then validate the effective configuration with `nginx -t`. The example mirrors the
Apache allow-list rather than relying on a broad `location ~ \.php$` rule.

## Filesystem permissions

Use the hosting account's PHP owner/group; Register does not require a dedicated Unix user.
Recommended modes are:

| Path | Mode | Reason |
|---|---:|---|
| `config.php`, `config.secrets.php`, SQLite database and sidecars | `0600` | contain credentials, backup key, hashes, drafts, and private content |
| private cache metadata and encrypted backup archives | `0600` | contain private state even though backups are encrypted at rest |
| `_cache/` | `0750` | writable private application state |
| private backup directories | `0700` | encrypted archives and plaintext work files are accessible only to the PHP account |
| generated `_cache/*.css`, `_cache/*.js`, their `.br`/`.gz`/`.zst` variants, public uploads and thumbnails | `0644` | web server must serve them as data |
| `_pictures/` and its public subdirectories | `0755` | web server must traverse and read uploads |

Do not use `0777`. Register sets safe modes after writing sensitive files, but ownership and parent
directory traversal still depend on the hosting account.

## MySQL and MariaDB connections

Set `'p_connect' => true` in the existing `database` section of `config.php` to let each PHP worker
reuse its MySQL or MariaDB connection across requests. The default is `false`. Earlier releases
ignored this setting for MySQL, so check existing configurations when upgrading.

Connections still open on first use. Allow for idle workers holding connections against the database
account's limit. Extensions that change session settings or create temporary tables should restore
the settings or drop those tables before the request ends.

On MySQL, Register retries a busy listener once after a random delay of 50–150 ms. This applies
only to error 2002 with “Resource temporarily unavailable” while opening the connection. SQL
statements and transactions are never retried. The performance log and query profiler separate
connection time (including the delay) in `db_connect_ms` from `db_sql_ms`. Check `db_connect_attempts`
and `db_connect_error` to identify a recovered retry.

During a connection outage, an anonymous request can use an existing public HTML snapshot for up
to five minutes beyond its normal storage lifetime. Content invalidation, access checks and scheduled
changes still take precedence. If the requested page needs the database and has no eligible snapshot,
the server returns HTTP 503 with `Retry-After: 10`. Feed readership is queued with analytics events
and may appear in reports after a short delay.

## Upload storage quota

Register limits the total size of regular files stored under `_pictures/` to 1 GiB by default. The
check runs under an exclusive filesystem lock, so parallel uploads cannot independently consume the
same remaining capacity. Symbolic links are not followed while calculating usage.

Set `files.upload_quota_bytes` in `config.php` to a byte value of at least 200 MiB when the hosting
plan has a different storage budget. Leave enough free account space for the database, cache, logs,
temporary upload copies, and backups; this quota protects the upload directory, not the whole hosting
account.

```php
'files' => [
    'upload_quota_bytes' => 2 * 1024 * 1024 * 1024,
],
```

## Isolated upload storage

When the hosting control panel can map a separate HTTPS hostname to its own directory, keep uploads
outside the main document root and expose that directory only through the media hostname. Configure
the filesystem location and its public URL independently:

```php
'files' => [
    'image_dir' => '/home/account/register-media',
    'image_url' => 'https://media.example.com',
],
```

The external URL must use HTTPS and cannot contain credentials, a query string, or a fragment. Copy
the restrictive `_pictures/.htaccess` and `index.html` files into the media directory, disable script
execution for the media virtual host, and do not configure that hostname to receive application
cookies. Register's own cookies are host-only, so they are not sent to a sibling media hostname.
Existing installations that omit these options continue to use public `_pictures/`.

## HTTPS

Set the canonical base URL to `https://` and enable forced admin HTTPS after the certificate works.
Admin cookies then carry `Secure`, `HttpOnly`, and `SameSite=Strict`; public comment identity uses
`SameSite=Lax`. Enable HSTS only after every required hostname and subdomain is permanently HTTPS.
