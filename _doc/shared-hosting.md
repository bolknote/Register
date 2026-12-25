# Shared-hosting package

This package puts the complete engine, production dependencies, and runtime directories in one
document root. It is intended for ordinary hosting accounts where PHP cannot reliably include files
above `public_html`, `www`, or `htdocs`. Neither Composer nor shell access is required on the hosting
account.

## Required layout

Upload the contents of the packaged `public_html/` into the provider's document root:

```text
/home/account/public_html/    application and web-server document root
├── .htaccess                routing and mandatory access-control policy
├── index.php                public front controller
├── _admin/                  admin front controllers, implementation, templates and assets
├── _assets/
├── _extensions/
├── _include/                application implementation
├── _vendor/                 locked production dependencies
├── _cache/                  protected private state plus allow-listed generated CSS/JavaScript
├── _pictures/               public uploads, protected from script execution
├── _styles/
└── files/                   historical static pages and demos, when present
```

The root directory may be named `public_html`, `www`, or `htdocs`; Register does not depend on that
name. Do not create a `register-app` sibling or modify the packaged front controllers. Because source,
configuration, and private runtime files are physically below the document root, the packaged root
`.htaccess` is a required security boundary rather than an optional optimization.

If the control panel supports a separate HTTPS media hostname, uploads can also be moved to a third
sibling directory. Set `files.image_dir` to its absolute filesystem path and `files.image_url` to the
media origin in `public_html/config.php`. Copy the packaged `_pictures/.htaccess` and `index.html`
into that directory, and point only the media hostname at it. This keeps untrusted files outside the
main document root and prevents Register's host-only cookies from accompanying media requests.

Set `files.content_image_directory` when post images must retain an existing subdirectory below
`files.image_dir`, for example `/bolknote/images`. Automatic editor optimization uses that
server-controlled destination and the note-date naming policy described in
[`image-optimization.md`](image-optimization.md).

## Fresh installation

1. Build the archive on a trusted development machine:

   ```bash
   composer build:shared-hosting
   ```

   The command installs the exact locked production dependencies without development packages,
   writes `dist/register-shared-hosting.zip`, and prints its SHA-256 checksum.
2. Copy the *contents* of the packaged `public_html/` into the provider-created document root. The
   documentation files beside the packaged directory are for the operator and need not be public.
3. Keep ordinary code and directories at `0644`/`0755`. `_cache` must be writable by PHP and should
   be no broader than the hosting account requires; `_pictures` normally needs `0755` so Apache can
   serve uploads. The root must be writable by the PHP account if browser-based software updates are
   wanted. Never use `0777`.
4. Before entering any credentials, confirm that Apache honors the supplied `.htaccess`
   (`AllowOverride` and `mod_rewrite`) using the checks below. Then open
   `https://example.com/_admin/install.php`. The installer writes `config.php`, SQLite when selected,
   caches, uploads, and generated assets within this one tree. AI/Akismet API keys and internal
   antispam/visitor HMAC secrets are stored in a mode-`0600` PHP file; if a private sibling file is
   unavailable, the installer uses the protected in-root `config.secrets.php` only after an HTTP
   boundary probe. The database and generated configuration cache contain only an opaque marker.
5. Configure the canonical HTTPS URL. Enable forced administration HTTPS only after the certificate
   works for the final hostname.

## Boundary verification

The package contains implementation PHP below the document root, but Apache may route these five
front controllers only:

```text
index.php
_admin/ajax.php
_admin/index.php
_admin/install.php
_admin/pictman.php
```

Direct requests for implementation or operator data must return `403` or `404`, never `200`:

```bash
curl --head https://example.com/_include/common.php
curl --head https://example.com/composer.lock
curl --head https://example.com/config.php
curl --head https://example.com/_cache/cache_config.php
curl --head https://example.com/_pictures/.htaccess
```

These are real or potentially real files in a single-root installation, so a `404` may be a deliberate
rewrite result rather than filesystem absence. Keep the root and `_pictures/.htaccess` files in
place: together they deny source and secrets, disable executable handlers for uploads, and reject
active document formats independently of the application's upload validation. If any protected path
returns `200`, remove the site from service and fix the hosting policy before continuing.

Also inspect a static response with `curl --head https://example.com/_pictures/<existing-image>`.
When Apache provides `mod_headers`, it must include `X-Content-Type-Options: nosniff`,
`Referrer-Policy: strict-origin-when-cross-origin`, and
`Permissions-Policy: camera=(), microphone=(), geolocation=()`. The application emits the same
headers for dynamic pages, but only the web-server rule can cover static files and denied requests.
An explicit application `Referrer-Policy`, such as `no-referrer` on email confirmation pages,
takes precedence. Apache adds the default only when neither of its response-header tables already
contains a policy; see the [mod_headers documentation](https://httpd.apache.org/docs/2.4/mod/mod_headers.html#header).

## Response compression

Register always works without optional compression modules. With PHP zlib it negotiates gzip for
dynamic HTML and can store ready gzip representations of deterministic cached pages whose final
body retains a stable ETag. PHP Brotli and Zstd extensions are detected automatically when
available. Release archives already contain minified JS/CSS and ready Brotli 11, Zstandard 22 and
Zopfli/gzip 9 sidecars for all product assets. No Node.js, npm, shell commands or PHP compression
extensions are needed to serve those prepared files. Prepared CSS explicitly preserves UTF-8
encoding, including icon-font escapes. The post editor is downloaded only by authenticated content
editors; ordinary visitors receive the public resources.

Content-hashed release resources and generated CSS/JavaScript bundles use virtual `.asset` URLs; the packaged Apache rules
select `.br`, `.zst`, or `.gz` only for clients that advertise the matching content encoding and
otherwise serve the original file. Because `.asset` is not a physical static file, an nginx
frontend on typical shared hosting passes the request to Apache instead of bypassing negotiation.

To build an archive from a source checkout, use Node.js 24 or newer and install the locked build
dependencies with `npm ci --ignore-scripts` before the Composer build command. The build tools and
their packages stay on the build machine.

Shell access is not required. For custom themes/extensions added after deployment, if shell access
is available, warm the public site once and prepare any runtime bundle variants
supported by installed command-line tools:

```bash
php tools/precompress-assets.php --force
```

This is a deployment or maintenance command, not a per-request worker. It may use the optional
`brotli`, `zstd`, and `gzip` executables at quality-oriented levels, with native PHP codecs as a
fallback. Omit `--force` to update only missing or stale variants. The **System status → Response
compression** block shows the encoders visible to web PHP, available offline precompression, ready
sidecar counts, and whether the encoded page cache is enabled.

## Outgoing mail

Register needs no mail daemon of its own. It can use authenticated SMTP with STARTTLS or implicit
TLS, or fall back to the hosting provider's PHP `mail()` facility. SMTP credentials and optional
application DKIM keys use the protected dynamic secret file. Comment notifications run through the
durable request-driven queue, while sign-in links report transport acceptance immediately.

Configure and test the transport under **Settings → Outgoing mail** and **System status → Outgoing
mail** before enabling sign-in by email. Use a sender in the site's domain and verify the received
message's SPF, DKIM, and DMARC results. A successful `mail()` or SMTP call is not proof that the
message reached Inbox. See the complete [outgoing-mail runbook](email.md), including the optional
bounded cron command for sites with little traffic.

## Page-cache consistency

Public page representations do not have an arbitrary lifetime. They remain cached until an
application write changes one of their dependencies. Content, comments, tags, users, navigation
configuration, and reactions invalidate the affected stable cache slots; broad dependencies such
as sidebars rotate a shared dependency version. The few clock-dependent fragments carry their exact
semantic boundary (for example, the instant a calendar changes month), rather than a periodic TTL.
Cache keys stay stable, so invalidation replaces an old value instead of leaving expired generations
on disk.

Invalidation is coordinated with database transactions. An affected slot is removed when the write
starts and again after `COMMIT`; `ROLLBACK` also removes any representation that the writing request
could have built from uncommitted rows. This closes the race in which another PHP worker could
otherwise repopulate an indefinitely cached value from the old committed snapshot.

Request-dependent reply forms and exact view totals are hydrated after the shared page shell is
selected. Consequently query parameters that do not affect a route do not create extra cache
copies, while a cached material still records a real human view and displays the current counter.

### Early PHP responses

On canonical query-free URLs, an eligible warm public HTML response can be sent from
`index.php` before Composer, the application container, routing or a database connection starts.
`X-Register-Early-Cache: hit` identifies this path. The normal engine creates these snapshots;
the early reader never evaluates configuration PHP or serialized application objects.

The first implementation bypasses all cookies, authorization, query strings, partial navigation,
range requests, debug/disabled-cache installations, and nonempty
`url_prefix` layouts. Responses with a private form cookie, a fresh CSP nonce or an unsupported
`Vary` header also stay on the normal path. PHP-managed output compression uses the normal
handler to avoid double compression. Ordinary early responses support gzip, HEAD and conditional
GET while preserving security and offline-reading headers.
When `trusted_proxies` is empty, forwarding headers are ignored exactly as they are by the
normal engine; arbitrary headers or client IPs do not create additional snapshots. If proxy
trust is configured, forwarded requests conservatively use the normal request parser instead.

Snapshots live privately in `cache_dir/early-pages-v1`; a small private `_cache/.early-cache-*.json`
locator records the evaluated cache location. Missing, corrupt, incompatible or expired state
falls through to the engine. Configuration/release fingerprints, existing content invalidations,
recommendation refreshes and maintenance mode prevent reuse of stale responses. Early invalidation
is deliberately global for now; the underlying fragment caches keep their targeted invalidation.
Blog HTML with the standard guest sign-in dialog can be reused for up to seven days. The dialog's
public form token still lasts one day. The normal renderer reissues it on a cache hit and publishes
the public value in a single private cache file. After the embedded token expires, the early cache
substitutes a current value from the same configuration and generation, recomputes validators and
compression, or returns control to the engine. The signing key stays out of the page cache.
Other early snapshots, including feeds and the separate sign-in page, retain the one-day ceiling.
Calendar changes, sidebar deadlines, scheduled publication and comment closure still take priority.
Updates preserve pending view and analytics spools.
Stable hashed filenames replace old snapshots instead of creating directories per invalidation.
The transport key follows the normal request parser and ignores `X-HTTPS`. Each of the 256 snapshot
buckets holds at most 32 files and 1 MiB of JSON (8192 snapshots and 256 MiB overall, excluding counter
mirrors and small maintenance files). Publication prunes under a bucket lock; oversized entries and
contended locks fall through to normal rendering. Each engine pulse also sweeps one bucket for
expired, invalidated or excess snapshots, inspecting at most 128 files so older unbounded caches
drain gradually. This cleanup needs traffic, but the publication limits apply immediately.

Human article views append to the existing durable view spool without SQL. Committed totals refresh
small independent counter files, so serving a snapshot does not freeze its view count. One request
periodically falls through to the engine (at most one selected maintenance worker at a time, roughly
every ten seconds) to keep scheduled publication, spool flushing and other shutdown jobs advancing.

To compare both paths safely, run `php tools/benchmark-early-cache.php --requests=500`. It creates
and removes its own temporary SQLite installation and loopback server, reports server-process
user+system CPU for warm reader/crawler requests with and without gzip, and checks private-response
bypasses, view accounting, counter refresh, editing and unpublishing. It does not read or change the
working site's database. Local CPU savings are not a prediction of a hosting provider's daily quota.

### Volatile cache tiers

The persistent filesystem remains the authoritative cache tier on every host. When available,
Register places the bounded hot set in `APCu → tmpfs → filesystem` order. If APCu is missing, the
same code automatically uses `tmpfs → filesystem`; if neither volatile backend is safe and usable,
it uses the filesystem alone. `/dev/shm` and `/run/shm` are accepted only after the runtime verifies
the memory-backed mount and creates an account- and installation-specific directory owned by the
PHP user with mode `0700`.

Values written to APCu or tmpfs are authenticated and encrypted with XChaCha20-Poly1305. The
installation-specific 256-bit key lives in the protected dynamic secret file, never in the database
or shared-memory directory. Tampering, a missing mount, permission changes, or key rotation becomes
an ordinary cache miss: Register reads the durable copy and repopulates the usable fast tiers. Old
tmpfs namespaces are removed during a key or cache-format rotation. **System status → Page cache**
shows which tiers are active, their usage, and whether volatile encryption is enabled.

## Updating an existing site

After the first updater-capable release has been installed, use **System → Software update** in the
control panel. Download one supported archive from the intended GitHub release; the page identifies
which of `.tar.gz`, `.zip`, and `.tar.bz2` this server can unpack. Register stages and verifies the
whole release, creates an encrypted backup, switches files in maintenance mode, runs database
migrations, and reopens the site only after a final verification. See
[release builds and control-panel updates](self-update.md) for the complete process and recovery
behavior.

Manifest format 2 is the first single-root updater format. A site installed from an older split-root
release must receive one manual single-root deployment before the browser updater can be used. The
same manual procedure applies whenever the updater is unavailable.

Create and verify a backup before replacing code. Preserve all installation-specific state:

- `public_html/config.php` and the configured database;
- `public_html/config.secrets.php` or the configured external secret file when it exists; it is deliberately excluded from database
  backups and must be transferred through a separate protected channel;
- `public_html/_pictures/` and any configured external media directory;
- private backup archives and any custom paths configured for cache or logs;
- locally installed extensions and styles that are not part of the release.

New backup files end in `.zip.enc`. In the default mode, preserve `config.php` separately because
its generated `backups.encryption_key` is required to decrypt them. For stronger isolation, use the
optional public-recipient mode and keep its private recovery configuration entirely off the hosting
account. Possession of an encrypted archive or the public key alone is not sufficient. See
[`backups.md`](backups.md) for setup and offline decryption, and
[`secret-rotation.md`](secret-rotation.md) for the complete shared-hosting credential runbook.

Stage the new packaged `public_html/` beside the live copy, restore the preserved installation state
into the matching paths, and only then switch the document root or rename directories. Do not unpack
a release over the live site without a rollback copy. After switching, clear generated application
cache while retaining logs, backups, update recovery data, and packaged boundary files. Load the
public site and administration panel, verify one image and one generated `_cache` asset, and repeat
the boundary checks above.
