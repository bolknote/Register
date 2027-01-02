<?php

declare(strict_types = 1);

/**
 * Processing all public pages of the site.
 *
 * @copyright 2009-2025 Roman Parpalak
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

use Register\Core\Http\ContentSecurityPolicy;
use Register\Core\Http\ResponseCompressionCache;
use Register\Core\Http\ResponseCompressor;
use Register\Core\Http\TrustedScriptNonceInjector;
use Register\Core\Http\Cache\EarlyPageCache;
use Register\Offline\OfflineCachePolicy;
use Register\Core\Model\AuthProvider;
use Register\Core\Queue\ShutdownWorkCoordinator;
use Register\Core\Security\Monitoring\SecurityTelemetryRecorder;
use Symfony\Component\HttpFoundation\Request;
use Register\Core\Comment\ObsoleteReplyUrl;
use Register\Core\Comment\CommentFormCacheSnapshot;
use Register\Auth\PublicAuthCacheRequest;
use Register\Auth\PublicAuthPageSnapshot;

require_once __DIR__ . '/_include/src/Comment/ObsoleteReplyUrl.php';
if (ObsoleteReplyUrl::matches($_SERVER['REQUEST_METHOD'] ?? 'GET', $_GET)) {
    http_response_code(404);
    header_remove('X-Powered-By');
    foreach (ObsoleteReplyUrl::HEADERS as $name => $value) {
        header($name . ': ' . $value);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo ObsoleteReplyUrl::BODY;
    }

    exit;
}

$registerEarlyContext = require __DIR__ . '/_include/early-page-cache.php';
$registerEarlyServer = $_SERVER;
if ($registerEarlyContext !== null && $registerEarlyContext['cache']->serve(
    $registerEarlyContext['server'], $registerEarlyContext['record'], $registerEarlyContext['transform'],
)) {
    exit;
}

if ($registerEarlyContext !== null) {
    $registerEarlyContext['lock']->release();
}

$GLOBALS['registerDatabaseFallback'] = static function () use ($registerEarlyContext, $registerEarlyServer): bool {
    if ($registerEarlyContext === null || $registerEarlyContext['transform'] !== null
        || $registerEarlyContext['server'] !== $registerEarlyServer || session_status() === PHP_SESSION_ACTIVE) {
        return false;
    }

    foreach (headers_list() as $header) {
        if (str_starts_with(strtolower($header), 'set-cookie:')) {
            return false;
        }
    }

    $request = $GLOBALS['request'] ?? null;
    $record = $request instanceof Request && $request->attributes->has(EarlyPageCache::CONTENT_ATTRIBUTE)
        ? null : $registerEarlyContext['record'];
    return $registerEarlyContext['cache']->serve($registerEarlyServer, $record, databaseUnavailable: true);
};

$app = require __DIR__ . '/_include/common.php';
$shutdownCoordinator = $app->container->get(ShutdownWorkCoordinator::class);
try {
    $registerEarlyPageCache = $app->container->get(EarlyPageCache::class);
    $registerEarlyPageCache->publishLocation($registerEarlyPageCache->representationVersion());
} catch (Throwable) {
    $registerEarlyPageCache = null;
}

header_remove('X-Powered-By');

$urlPrefix = $app->container->getStringParameter('url_prefix');
$basePath  = $app->container->getParameter('base_path');
$basePath  = $basePath === null ? '' : (string)$basePath;

// We create our own request URI with the path removed and only the parts to rewrite included
if (isset($_SERVER['PATH_INFO']) && $urlPrefix !== '') {
    $request_uri = $_SERVER['PATH_INFO'];
} else {
    $request_uri = substr($_SERVER['REQUEST_URI'], strlen($urlPrefix));
    if (!str_starts_with($request_uri, '/')) {
        // Fix for usual URLS (e.g. '/?search=1&q=text' in case of prefix === '/?')
        $request_uri = '/';
    } elseif (($delimiter = strpos($request_uri, $urlPrefix !== '' ? '&' : '?')) !== false) {
        $request_uri = substr($request_uri, 0, $delimiter);
    }

    // Hack for symfony router in case of /? and /index.php? prefix.
    $_SERVER['REQUEST_URI'] = $request_uri;
}

//
// Redirect to the admin page
//
if (str_ends_with($request_uri, '---')) {
    header('Location: ' . $basePath . '/_admin/index.php?path=' . urlencode(substr($request_uri, 0, -3)));
    $shutdownCoordinator->finishResponse();
    exit;
}

$request  = Request::createFromGlobals();
$response  = $app->handle($request);
$app->container->get(SecurityTelemetryRecorder::class)->recordResponse($request, $response);
$reportUri        = $basePath . $urlPrefix . ContentSecurityPolicy::REPORT_PATH;
$scriptNonce      = ContentSecurityPolicy::generateScriptNonce();
$trustedInlineElementNum = (new TrustedScriptNonceInjector())->injectIntoResponse($response, $scriptNonce);
ContentSecurityPolicy::apply($response, $reportUri, $trustedInlineElementNum > 0 ? $scriptNonce : null);

if ($trustedInlineElementNum > 0) {
    // A fresh nonce changes the body on every request. Reusing a cached body with a new
    // CSP header after a 304 response would block its scripts, so these rare pages must be 200s.
    $response->headers->remove('ETag');
    $response->headers->remove('Last-Modified');
}

// Dynamic pages use conditional GET only. Controllers for genuinely public resources
// (for example RSS) can opt into an explicit cache lifetime.
if (!$response->headers->hasCacheControlDirective('public')) {
    $response->headers->set('Pragma', 'no-cache');
    $response->setExpires(new DateTimeImmutable('-1 day'));
}

$response->prepare($request);
OfflineCachePolicy::apply(
    $request,
    $response,
    $app->container->get(AuthProvider::class)->hasAuthenticatedPublicSession($request),
);

if ($registerEarlyPageCache instanceof EarlyPageCache && $response->isNotFound()
    && $request->attributes->getBoolean(EarlyPageCache::MISSING_ASSET_ATTRIBUTE)
    && !$response->headers->hasCacheControlDirective('no-store')
    && $response->headers->getCookies() === [] && !$app->container->get(PDO::class)->inTransaction()
) {
    $registerEarlyPageCache->rememberMissingAsset($registerEarlyServer);
}

if ($registerEarlyPageCache instanceof EarlyPageCache && in_array($response->getStatusCode(), [200, 405], true)
    && !$app->container->get(PDO::class)->inTransaction()
) {
    $deadline = $response->headers->get(EarlyPageCache::DEADLINE_HEADER);
    $pageCache = $app->container->get(\Register\Module\Blog\Model\BlogPageCache::class);
    $publicDeadline = $pageCache->responseDeadline();
    $formSnapshot = $request->attributes->get(CommentFormCacheSnapshot::ATTRIBUTE);
    $publicResponse = $formSnapshot instanceof CommentFormCacheSnapshot ? $formSnapshot->publicResponse($response) : $response;
    $authSnapshot = $request->attributes->get(PublicAuthPageSnapshot::ATTRIBUTE);
    if ($authSnapshot instanceof PublicAuthPageSnapshot) {
        $publicResponse = $authSnapshot->publicResponse($response);
        $registerEarlyServer = $authSnapshot->parameters->cacheServer($registerEarlyServer);
    } elseif ($response->getStatusCode() === 405 && $response->headers->get('X-Register-Page-Cache') === 'method-not-allowed') {
        $authParameters = PublicAuthCacheRequest::fromUri($registerEarlyServer['REQUEST_URI'] ?? '',
            $app->container->get(\Register\Core\Model\UrlBuilder::class)->rawLink('/auth'));
        if ($authParameters?->mode === null) {
            $registerEarlyServer = $authParameters?->cacheServer($registerEarlyServer) ?? $registerEarlyServer;
        }
    }

    if ($request->attributes->get(\Register\Core\Http\Cache\PublicPageCacheRequest::ATTRIBUTE) === true) {
        $pagination = \Register\Core\Http\Cache\PublicPageCacheRequest::fromUri((string)($registerEarlyServer['REQUEST_URI'] ?? ''));
        $registerEarlyServer = $pagination?->cacheServer($registerEarlyServer) ?? $registerEarlyServer;
    }

    $registerEarlyPageCache->store(
        $registerEarlyServer,
        $publicResponse->headers->all(),
        (string)$publicResponse->getContent(),
        $request->attributes->get(EarlyPageCache::VIEW_ATTRIBUTE, []),
        $request->attributes->get(EarlyPageCache::CONTENT_ATTRIBUTE),
        min(is_string($deadline) && ctype_digit($deadline) ? (int)$deadline : PHP_INT_MAX, $publicDeadline ?? PHP_INT_MAX),
        statusCode: $response->getStatusCode(),
        dependencies: $pageCache->responseDependencies() + $request->attributes->all(EarlyPageCache::DEPENDENCIES_ATTRIBUTE),
        feedChannel: $request->attributes->get(EarlyPageCache::FEED_ATTRIBUTE),
        nonce: $trustedInlineElementNum > 0 ? $scriptNonce : null,
        refreshAt: $pageCache->refreshAt(),
        headerToken: $pageCache->headerToken(),
    );
    $response->headers->set('X-Register-Early-Cache', $registerEarlyPageCache->decision());
}

$registerFeedChannel = $request->attributes->get(EarlyPageCache::FEED_ATTRIBUTE);
if ($registerEarlyPageCache instanceof EarlyPageCache && is_string($registerFeedChannel)
    && !$request->attributes->getBoolean('_register_feed_read_failed')
    && in_array($response->getStatusCode(), [200, 304], true) && !$app->container->get(PDO::class)->inTransaction()) {
    $registerEarlyPageCache->recordFeedRead($registerEarlyServer, $registerFeedChannel);
}

$response->headers->remove(EarlyPageCache::DEADLINE_HEADER);
$response->isNotModified($request);

$response->prepare($request);
OfflineCachePolicy::apply(
    $request,
    $response,
    $app->container->get(AuthProvider::class)->hasAuthenticatedPublicSession($request),
);
$shutdownCoordinator->closeSession();

// Authentication actions are directly user-facing and do not enqueue work. On SAPIs without
// response detachment (notably PHP's development server), attached queue processing otherwise
// makes a simple sign-in or sign-out appear to hang after it has already succeeded.
if (
    $request->attributes->has('auth_action')
    || (
        $request->headers->get('X-Register-Foreground-Only') === '1'
        && $request->headers->get('X-Register-Navigation') === 'partial'
    )
) {
    $shutdownCoordinator->suppressBackgroundWork();
}

if ($response->isInformational() || $response->isEmpty() || $response->getContent() === false || $response->getContent() === '') {
    $response->send(false);
} else {
    $compressor = ResponseCompressor::fromEnvironment(
        $app->container->get(ResponseCompressionCache::class),
    );
    $compressor->compress($request, $response);

    if ($compressor->canSetContentLength()) {
        $response->headers->set('Content-Length', (string)\strlen((string)$response->getContent()));
    } else {
        $response->headers->remove('Content-Length');
    }

    $response->send(false);
}

$shutdownCoordinator->finishResponse($request, $response);
try {
    ($registerEarlyPageCache instanceof EarlyPageCache ? $registerEarlyPageCache : $app->container->get(EarlyPageCache::class))->engineFinished();
} catch (Throwable) {
    // Cache storage must not make an otherwise successful response fail.
}
