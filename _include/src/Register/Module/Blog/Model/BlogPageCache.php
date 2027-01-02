<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Module\Blog\Model;

use Register\Content\ContentId;
use Register\Content\ContentType;
use Register\Core\Framework\StatefulServiceInterface;
use Register\Core\Http\Cache\PageCacheHeaders;
use Register\Core\Http\Cache\EarlyPageCache;
use Register\Core\Pdo\PDO;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/** Stores deterministic blog fragments and complete anonymous page representations. */
final class BlogPageCache implements StatefulServiceInterface
{
    private const string FIRST_PAGE_KEY = 'register_blog_first_page_v2';

    private const string ALL_POSTS_KEY = 'register_blog_all_posts_v2';

    private const string MULTIPLE_PUBLISHED_AUTHORS_KEY = 'register_blog_multiple_published_authors_v2';

    private const string NAVIGATION_KEY = 'register_blog_navigation_v3';

    private const string LAST_POST_KEY = 'register_blog_last_post_v2';

    private const string POST_PAGE_CONTEXT_KEY = 'register_blog_post_page_context_v2';

    private const string POST_PAGE_CONTEXT_ENTRY_PREFIX = 'register_blog_post_page_context_entry_v1_';

    private const string POST_PAGE_CONTEXT_BLOCK_PREFIX = 'register_blog_post_page_context_block_v1_';

    private const int CONTEXT_BLOCK_SIZE = 64;

    private const string POST_PAGE_CONTEXT_GENERATION_KEY = 'register_blog_post_page_context_generation_v1';

    private const string RECENT_COMMENTS_KEY = 'register_blog_recent_comments_v3';

    private const string RECENT_DISCUSSIONS_KEY = 'register_blog_recent_discussions_v2';

    // Refresh the header markup and its assets while retaining compatible content fragments.
    private const string FIRST_RESPONSE_PREFIX = 'register_blog_first_response_v14_';

    private const string ALL_RESPONSE_PREFIX = 'register_blog_all_response_v14_';

    private const string CONTENT_RESPONSE_GENERATION_KEY = 'register_content_response_generation_v1';

    private const string CONTENT_RESPONSE_TYPE_GENERATION_PREFIX = 'register_content_response_type_generation_v1_';

    private const string CONTENT_ID_GENERATION_PREFIX = 'register_content_id_generation_v1_';

    private const string CONTENT_RESPONSE_PATH_PREFIX = 'register_content_response_path_v1_';

    private const string CONTENT_RESPONSE_PREFIX = 'register_content_response_v14_';

    private const string PUBLIC_RESPONSE_PREFIX = 'register_blog_public_response_v1_';

    private const string PUBLIC_RESPONSE_GENERATION = 'register_blog_public_response_generation_v1';

    private const int PUBLIC_RESPONSE_LIFETIME = 86_400;

    private const string LARGE_REACTION_LIST = 'reactions:large-list';

    /** Only crawler/prefetch HTML changed; keep ordinary reader responses warm. */
    private const string NON_INTERACTIVE_RESPONSE_SUFFIX = '_noninteractive_v2';

    private const array RESPONSE_VARIANTS = [
        'full_bot',
        'full_new_visitor',
        'full_known_visitor',
        'partial_bot',
        'partial_new_visitor',
        'partial_known_visitor',
    ];

    private readonly CacheInterface $hotCache;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    private bool $buildingResponse = false;

    private ?int $currentResponseInvalidationAt = null;

    private ?int $responseDeadline = null;

    private ?int $refreshAt = null;

    /** @var array{token:string,expires:int}|null */
    private ?array $headerToken = null;

    /** @var array<string, string> Dependencies captured before reading counts, shared by both cache layers. */
    private array $dependencies = [];

    /** @param (\Closure(): array{token:string,expires:int})|null $issueHeaderToken */
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly bool           $disabled = false,
        ?CacheInterface                  $hotCache = null,
        private readonly ?PDO            $pdo = null,
        ?\Closure                        $clock = null,
        private readonly ?EarlyPageCache  $earlyPageCache = null,
        private readonly ?\Closure        $issueHeaderToken = null,
    ) {
        $this->hotCache = $hotCache ?? $cache;
        $this->clock = $clock ?? time(...);
    }

    /** @param callable(): PostFeed $factory */
    public function firstPage(callable $factory): PostFeed
    {
        return $this->fragment(self::FIRST_PAGE_KEY, $factory);
    }

    /** @param callable(): AllPostsPage $factory */
    public function allPosts(callable $factory): AllPostsPage
    {
        return $this->fragment(self::ALL_POSTS_KEY, $factory);
    }

    /** @param callable(): bool $factory */
    public function multiplePublishedAuthors(callable $factory): bool
    {
        return $this->fragment(self::MULTIPLE_PUBLISHED_AUTHORS_KEY, $factory);
    }

    /** @return array<mixed> */
    public function navigation(callable $factory): array
    {
        return $this->fragment(self::NAVIGATION_KEY, $factory);
    }

    /** @param callable(): string $factory */
    public function lastPost(callable $factory): string
    {
        return $this->fragment(self::LAST_POST_KEY, $factory);
    }

    /** @param callable(): PostPageContextIndex $factory */
    public function postPageContextIndex(callable $factory): PostPageContextIndex
    {
        return $this->fragment(self::POST_PAGE_CONTEXT_KEY, $factory);
    }

    /**
     * @template T
     * @param callable(): T $factory
     * @return T
     */
    private function fragment(
        string $key,
        callable $factory,
        ?CacheInterface $pool = null,
        ?string $generationKey = null,
    ): mixed {
        if ($this->disabled) {
            return $factory();
        }

        $pool ??= $this->hotCache;
        $generationKey ??= $key . '_generation';
        // Keep the version in the slot. A delete can occur even after the
        // callback returns, while the cache backend is serializing the value.
        $build = function (ItemInterface $item) use ($generationKey, $factory): array {
            $item->expiresAfter(null);
            $generation = $this->generation($generationKey);

            return [$generation, $factory()];
        };

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            [$version, $value] = $pool->get($key, $build, 0.0);
            if ($version === $this->generation($generationKey)) {
                return $value;
            }

            if ($attempt === 0) {
                $pool->delete($key);
            }
        }

        return $factory();
    }

    private function invalidateFragment(string $key): void
    {
        $this->hotCache->delete($key);
        $this->cache->delete($key . '_generation');
    }

    /** @param callable(): (PostPageContext|null) $factory */
    public function postPageContext(int $postId, callable $factory): ?PostPageContext
    {
        if ($postId < 1) {
            throw new \InvalidArgumentException('A post context requires a positive post ID.');
        }

        return $this->fragment(
            self::POST_PAGE_CONTEXT_ENTRY_PREFIX . $postId,
            $factory,
            $this->cache,
            self::POST_PAGE_CONTEXT_GENERATION_KEY,
        );
    }

    /** @param callable(): PostPageContextIndex $buildIndex */
    public function indexedPostContext(int $postId, callable $buildIndex): ?PostPageContext
    {
        if ($postId < 1) {
            throw new \InvalidArgumentException('A post context requires a positive post ID.');
        }

        if ($this->disabled) {
            return $buildIndex()->forPost($postId);
        }

        // A crawl of distinct URLs must not deserialize the entire post graph for every URL.
        // Populate only the requested block, sharing calendars and series across its posts.
        $start = $postId - $postId % self::CONTEXT_BLOCK_SIZE;
        $block = $this->fragment(
            self::POST_PAGE_CONTEXT_BLOCK_PREFIX . $start,
            fn(): PostPageContextIndex => $this->postPageContextIndex($buildIndex)->slice($start, self::CONTEXT_BLOCK_SIZE),
            $this->cache,
            self::POST_PAGE_CONTEXT_GENERATION_KEY,
        );

        return $block->forPost($postId);
    }

    /**
     * @param callable(): BlogSidebarFeed $factory
     * @return list<array<mixed>>
     */
    public function recentComments(callable $factory): array
    {
        return $this->sidebarFeed(self::RECENT_COMMENTS_KEY, $factory)->items;
    }

    /**
     * @param callable(): BlogSidebarFeed $factory
     * @return list<array<mixed>>
     */
    public function recentDiscussions(callable $factory): array
    {
        return $this->sidebarFeed(self::RECENT_DISCUSSIONS_KEY, $factory)->items;
    }

    /** @param callable(): Response $factory */
    public function firstResponse(string $variant, callable $factory): Response
    {
        return $this->response(
            $this->hotCache,
            self::FIRST_RESPONSE_PREFIX . $this->validatedVariant($variant),
            $factory,
            fragmentKey: self::FIRST_PAGE_KEY,
        );
    }

    /** @param callable(): Response $factory */
    public function allResponse(string $variant, callable $factory): Response
    {
        return $this->response(
            $this->hotCache,
            self::ALL_RESPONSE_PREFIX . $this->validatedVariant($variant),
            $factory,
            fragmentKey: self::ALL_POSTS_KEY,
        );
    }

    /** @param callable(): Response $factory */
    public function contentResponse(string $variant, string $path, callable $factory): Response
    {
        $path = $this->normalizedContentPath($path);

        return $this->response(
            $this->cache,
            $this->contentResponsePrefix($path) . $this->validatedVariant($variant),
            $factory,
            contentScoped: true,
        );
    }

    /** @param callable(): Response $factory */
    public function publicResponse(string $variant, string $uri, callable $factory): Response
    {
        $identity = hash('sha256', $uri);
        // Query pagination can have arbitrarily many requested values. Keep a
        // bounded number of slots and validate the full URI inside each slot.
        return $this->response(
            $this->cache,
            self::PUBLIC_RESPONSE_PREFIX . substr($identity, 0, 3) . '_' . $this->validatedVariant($variant),
            $factory,
            publicIdentity: $identity,
        );
    }

    public function rememberContentPath(ContentId $contentId, string $path): void
    {
        if ($this->disabled) {
            return;
        }

        $path = $this->normalizedContentPath($path);
        $mappingKey = $this->contentPathKey($contentId);
        $paths = $this->cache->get(
            $mappingKey,
            $this->missingContentPaths(...),
            0.0,
        );
        if (\in_array($path, $paths, true)) {
            return;
        }

        $paths[] = $path;
        $paths = array_slice($paths, -4);
        $this->cache->delete($mappingKey);
        $this->cache->get(
            $mappingKey,
            static function (ItemInterface $item) use ($paths): array {
                $item->expiresAfter(null);

                return $paths;
            },
            0.0,
        );
    }

    /** @param list<ContentId> $ids */
    public function dependOnReactions(array $ids): void
    {
        $cache = $this->earlyPageCache;
        if (!$this->buildingResponse || $cache === null || !$cache->isEnabled()) {
            return;
        }

        // Leave one slot for recommendations. Long lists share one version, never truncate a list of IDs.
        if (count($ids) >= EarlyPageCache::MAX_DEPENDENCIES) {
            $this->dependencies[self::LARGE_REACTION_LIST] ??= $cache->dependencyVersion(self::LARGE_REACTION_LIST);
            return;
        }

        foreach ($ids as $id) {
            $key = 'reactions:' . (string)$id;
            $this->dependencies[$key] ??= $cache->dependencyVersion($key);
        }
    }

    /** @return array<string, string> */
    public function responseDependencies(): array
    {
        return $this->dependencies;
    }

    public function invalidateReactions(ContentId $id, bool $deferUntilCommit = false): void
    {
        if ($this->disabled) {
            return;
        }

        $cache = $this->earlyPageCache;
        if ($cache === null || !$cache->isEnabled()) {
            $this->invalidateFirstPage($deferUntilCommit);
            $this->invalidateContent($id, $deferUntilCommit);
            return;
        }

        foreach (['reactions:' . (string)$id, self::LARGE_REACTION_LIST] as $key) {
            $invalidate = static function () use ($cache, $key): void {
                $cache->invalidateDependency($key);
            };
            if ($deferUntilCommit) {
                $this->afterCommitOnlyOnce($key, $invalidate);
            } else {
                $this->afterCommitOnce($key, $invalidate);
            }
        }
    }

    public function invalidateContent(ContentId $contentId, bool $deferUntilCommit = false): void
    {
        if ($this->disabled) {
            return;
        }

        $this->invalidateOnce('content:' . (string)$contentId, function () use ($contentId): void {
            $mappingKey = $this->contentPathKey($contentId);
            $paths = $this->cache->get(
                $mappingKey,
                $this->missingContentPaths(...),
                0.0,
            );
            foreach ($paths as $path) {
                $this->deleteResponses(
                    $this->cache,
                    $this->contentResponsePrefix($this->normalizedContentPath($path)),
                );
            }

            $this->cache->delete($mappingKey);
            $this->cache->delete($this->contentGenerationKey($contentId));
        }, $deferUntilCommit);
    }

    public function invalidateContentResponses(bool $deferUntilCommit = false): void
    {
        if ($this->disabled) {
            return;
        }

        $this->invalidateOnce(
            'content-responses',
            function (): void {
                $this->cache->delete(self::CONTENT_RESPONSE_GENERATION_KEY);
            },
            $deferUntilCommit,
        );
    }

    public function invalidateContentTypeResponses(ContentType $contentType, bool $deferUntilCommit = false): void
    {
        if ($this->disabled) {
            return;
        }

        $this->invalidateOnce(
            'content-responses:' . $contentType->value,
            function () use ($contentType): void {
                $this->cache->delete(self::CONTENT_RESPONSE_TYPE_GENERATION_PREFIX . $contentType->value);
            },
            $deferUntilCommit,
        );
    }

    public function invalidateFirstPage(bool $deferUntilCommit = false): void
    {
        if ($this->disabled) {
            return;
        }

        $this->invalidateOnce('first-page', function (): void {
            $this->invalidateFragment(self::FIRST_PAGE_KEY);
            $this->deleteResponses($this->hotCache, self::FIRST_RESPONSE_PREFIX);
        }, $deferUntilCommit);
    }

    public function invalidateCommentFragments(bool $deferUntilCommit = false): void
    {
        if ($this->disabled) {
            return;
        }

        $this->invalidateOnce('comment-fragments', function (): void {
            $this->invalidateFragment(self::RECENT_COMMENTS_KEY);
            $this->invalidateFragment(self::RECENT_DISCUSSIONS_KEY);
        }, $deferUntilCommit);
    }

    public function invalidateCommentChange(ContentId $contentId, bool $deferUntilCommit = false): void
    {
        $this->invalidateContent($contentId, $deferUntilCommit);
        if ($contentId->type === ContentType::PAGE) {
            // Permanent page templates embed recent page comments and discussions in their HTML.
            $this->invalidateContentTypeResponses(ContentType::PAGE, $deferUntilCommit);
            return;
        }

        // The first feed contains comment counters. Site-wide comment menus are
        // hydrated independently after a complete page-cache hit.
        $this->invalidateFirstPage($deferUntilCommit);
        $this->invalidateLastPost($deferUntilCommit);
        $this->invalidateCommentFragments($deferUntilCommit);
    }

    /**
     * Invalidates the changed document and independently cached projections of it.
     *
     * Complete responses for unrelated posts stay warm: site-wide projections are
     * hydrated after the response cache and have their own event-driven entries.
     */
    public function invalidateContentChange(
        ContentId $contentId,
        bool $deferUntilCommit = false,
        bool $isRootPage = false,
    ): void {
        $this->invalidateContent($contentId, $deferUntilCommit);
        if ($contentId->type !== ContentType::POST) {
            $this->invalidateContentTypeResponses(ContentType::PAGE, $deferUntilCommit);
            if ($isRootPage) {
                // Only the root title is also embedded in the blog breadcrumbs.
                $this->invalidateFirstPage($deferUntilCommit);
                $this->invalidatePostListings($deferUntilCommit);
                $this->invalidateContentTypeResponses(ContentType::POST, $deferUntilCommit);
            }

            return;
        }

        // Article pages can contain projections derived from the blog post set
        // (for example, related blog tags). Rotate only those page shells; post
        // shells use independently hydrated projections and stay warm.
        $this->invalidateContentTypeResponses(ContentType::PAGE, $deferUntilCommit);
        $this->invalidateFirstPage($deferUntilCommit);
        $this->invalidatePostListings($deferUntilCommit);
        $this->invalidatePublishedAuthors($deferUntilCommit);
        $this->invalidateNavigation($deferUntilCommit);
        $this->invalidateLastPost($deferUntilCommit);
        $this->invalidatePostPageContext($deferUntilCommit);
        $this->invalidateCommentFragments($deferUntilCommit);
    }

    public function invalidateLastPost(bool $deferUntilCommit = false): void
    {
        if ($this->disabled) {
            return;
        }

        $this->invalidateOnce('last-post', function (): void {
            $this->invalidateFragment(self::LAST_POST_KEY);
        }, $deferUntilCommit);
    }

    public function invalidatePostPageContext(bool $deferUntilCommit = false): void
    {
        if ($this->disabled) {
            return;
        }

        $this->invalidateOnce('post-page-context', function (): void {
            $this->invalidateFragment(self::POST_PAGE_CONTEXT_KEY);
            $this->cache->delete(self::POST_PAGE_CONTEXT_GENERATION_KEY);
        }, $deferUntilCommit);
    }

    public function invalidateAll(bool $deferUntilCommit = false): void
    {
        if ($this->disabled) {
            return;
        }

        $this->invalidateFirstPage($deferUntilCommit);
        $this->invalidatePostListings($deferUntilCommit);
        $this->invalidatePublishedAuthors($deferUntilCommit);
        $this->invalidateNavigation($deferUntilCommit);
        $this->invalidateLastPost($deferUntilCommit);
        $this->invalidatePostPageContext($deferUntilCommit);
        $this->invalidateCommentFragments($deferUntilCommit);
        $this->invalidateContentResponses($deferUntilCommit);
    }

    /**
     * Marks the exact instant when a clock-dependent fragment changes meaning.
     * This is a semantic dependency boundary, not a cache lifetime.
     */
    public function invalidateCurrentResponseAt(int $timestamp): void
    {
        if ($timestamp < 1) {
            return;
        }

        $this->responseDeadline = min($this->responseDeadline ?? PHP_INT_MAX, $timestamp);
        if (!$this->buildingResponse) {
            return;
        }

        $this->currentResponseInvalidationAt = $this->currentResponseInvalidationAt === null
            ? $timestamp
            : min($this->currentResponseInvalidationAt, $timestamp);
    }

    /** Only the shared sign-in dialog can be renewed independently of the page. */
    public function registerHeaderToken(int $expires, string $token): void
    {
        if (!$this->buildingResponse || $this->issueHeaderToken === null) {
            $this->invalidateCurrentResponseAt($expires);
            return;
        }

        if ($this->headerToken !== null && $this->headerToken['token'] !== $token) {
            $this->invalidateCurrentResponseAt($this->headerToken['expires']);
        }

        $this->headerToken = ['token' => $token, 'expires' => $expires];
    }

    /** @return array{token:string,expires:int}|null */
    public function headerToken(): ?array
    {
        return $this->headerToken;
    }

    #[\Override]
    public function clearState(): void
    {
        $this->dependencies = [];
        // Transaction-level coalescing is owned by PDO and is reset on commit or rollback.
        $this->buildingResponse = false;
        $this->currentResponseInvalidationAt = null;
        $this->responseDeadline = null;
        $this->refreshAt = null;
        $this->headerToken = null;
    }

    public function responseDeadline(): ?int
    {
        return $this->responseDeadline;
    }

    /** Storage lifetime only. Publication and access deadlines remain absolute. */
    public function refreshAt(): ?int
    {
        return $this->refreshAt;
    }

    private function beginResponse(): void
    {
        $this->dependencies = [];
        $this->buildingResponse = true;
        $this->currentResponseInvalidationAt = null;
        $this->refreshAt = null;
        $this->headerToken = null;
    }

    /** @param callable(): Response $factory */
    private function response(
        CacheInterface $cache,
        string $key,
        callable $factory,
        bool $contentScoped = false,
        ?string $publicIdentity = null,
        ?string $fragmentKey = null,
    ): Response
    {
        if ($this->disabled) {
            return $factory();
        }

        $miss = false;
        $build = function (ItemInterface $item, bool &$save) use (
            $factory,
            $contentScoped,
            &$miss,
            $publicIdentity,
            $fragmentKey,
        ): CachedBlogResponse|Response {
            $miss = true;
            // A cold path has no content ID until rendering resolves it. Detect
            // changes during that lookup before assigning a per-document version.
            $before = $this->generation(self::PUBLIC_RESPONSE_GENERATION);
            $this->beginResponse();
            try {
                $response = $factory();
                if ($this->pdo?->isUnavailable() === true) {
                    $response->headers->addCacheControlDirective('no-store');
                    $save = false;
                    return $response;
                }

                if ($publicIdentity !== null && $response->headers->hasCacheControlDirective('no-store')) {
                    $save = false;
                    return $response;
                }

                $headerToken = $this->headerToken;
                if ($headerToken !== null) {
                    // The footer and archive navigation change at local New Year.
                    $now = (new \DateTimeImmutable())->setTimestamp(($this->clock)());
                    $newYear = $now->setDate((int)$now->format('Y') + 1, 1, 1)->setTime(0, 0);
                    $this->invalidateCurrentResponseAt($newYear->getTimestamp());
                }

                if ($headerToken !== null || $publicIdentity !== null) {
                    $lifetime = $headerToken !== null ? EarlyPageCache::PUBLIC_HTML_LIFETIME : self::PUBLIC_RESPONSE_LIFETIME;
                    $item->expiresAfter($lifetime);
                    $this->expirePublicResponse($lifetime);
                }

                $validUntil = $this->currentResponseInvalidationAt;
            } finally {
                $this->buildingResponse = false;
                $this->currentResponseInvalidationAt = null;
            }

            $scope = $contentScoped ? $response->headers->get(ContentViewResponseProcessor::CONTENT_ID_HEADER) : null;
            $version = $this->responseDependencyVersion($contentScoped, $scope, $publicIdentity, $fragmentKey);
            if ($before !== $this->generation(self::PUBLIC_RESPONSE_GENERATION)
                || $this->earlyPageCache?->dependenciesMatch($this->dependencies) === false) {
                $save = false;

                return $response;
            }

            $cached = CachedBlogResponse::fromResponse($response, $version, $validUntil, $scope, $this->refreshAt, $headerToken['token'] ?? null, $this->dependencies);
            if (!$cached instanceof CachedBlogResponse || !$cached->isFreshAt(($this->clock)())) {
                $save = false;

                return $response;
            }

            return $cached;
        };
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $value = $cache->get($key, $build, 0.0);
            if ($value instanceof Response) {
                return $this->markResponse($value, $key, $miss);
            }

            $version = $this->responseDependencyVersion($contentScoped, $value->dependencyScope(), $publicIdentity, $fragmentKey);
            if ($value->matchesDependencyVersion($version) && $value->isFreshAt(($this->clock)())
                && $this->earlyPageCache?->dependenciesMatch($value->dependencies()) !== false
                && ($value->headerToken() === null || $this->issueHeaderToken !== null)) {
                $this->dependencies = $value->dependencies();
                $this->refreshAt = $value->refreshAt();
                $this->headerToken = $value->headerToken() !== null ? $this->issueHeaderToken?->__invoke() : null;
                return $this->markResponse($value->toResponse($this->headerToken['token'] ?? null), $key, $miss);
            }

            if ($attempt === 0) {
                $cache->delete($key);
            }
        }

        // A concurrent request won the slot again. Leave its entry intact.
        if ($publicIdentity !== null) {
            $this->expirePublicResponse();
        }

        // This last-resort render has no dependency snapshot for the outer cache.
        $response = $factory();
        $response->headers->addCacheControlDirective('no-store');
        return $this->markResponse($response, $key, true);
    }

    private function markResponse(Response $response, string $key, bool $miss): Response
    {
        $response->headers->set(PageCacheHeaders::STATUS, $miss ? 'miss' : 'hit');
        $response->headers->set(PageCacheHeaders::IDENTITY, hash('sha256', $key));

        return $response;
    }

    private function expirePublicResponse(int $lifetime = self::PUBLIC_RESPONSE_LIFETIME): void
    {
        $deadline = ($this->clock)() + $lifetime;
        if (!is_int($deadline)) {
            throw new \OverflowException('The public response cache deadline exceeds the supported timestamp range.');
        }

        $this->refreshAt = $deadline;
    }

    private function responseDependencyVersion(
        bool $contentScoped,
        ?string $scope,
        ?string $publicIdentity,
        ?string $fragmentKey,
    ): string {
        $version = match (true) {
            $contentScoped => $this->contentResponseGeneration($scope),
            $publicIdentity !== null => $this->generation(self::PUBLIC_RESPONSE_GENERATION) . ':' . $publicIdentity,
            $fragmentKey !== null => $this->generation($fragmentKey . '_generation'),
            default => throw new \LogicException('A cached response requires a dependency.'),
        };
        $representation = $this->earlyPageCache?->representationVersion();

        return $representation === null ? $version : hash('sha256', $representation . ':' . $version);
    }

    private function validatedVariant(string $variant): string
    {
        if (!\in_array($variant, self::RESPONSE_VARIANTS, true)) {
            throw new \InvalidArgumentException('Unknown blog response cache variant.');
        }

        return str_ends_with($variant, '_bot')
            ? $variant . self::NON_INTERACTIVE_RESPONSE_SUFFIX
            : $variant;
    }

    /** @param callable(): BlogSidebarFeed $factory */
    private function sidebarFeed(string $key, callable $factory): BlogSidebarFeed
    {
        $feed = $this->fragment($key, $factory);
        if (!$this->disabled && !$feed->isFreshAt(($this->clock)())) {
            $this->hotCache->delete($key);
            $feed = $this->fragment($key, $factory);
        }

        if ($feed->validUntil !== null) {
            $this->responseDeadline = min($this->responseDeadline ?? PHP_INT_MAX, $feed->validUntil);
        }

        return $feed;
    }

    private function invalidatePostListings(bool $deferUntilCommit): void
    {
        $this->invalidateOnce('all-posts', function (): void {
            $this->invalidateFragment(self::ALL_POSTS_KEY);
            $this->deleteResponses($this->hotCache, self::ALL_RESPONSE_PREFIX);
        }, $deferUntilCommit);
    }

    private function invalidatePublishedAuthors(bool $deferUntilCommit): void
    {
        $this->invalidateOnce('published-authors', function (): void {
            $this->invalidateFragment(self::MULTIPLE_PUBLISHED_AUTHORS_KEY);
        }, $deferUntilCommit);
    }

    private function invalidateNavigation(bool $deferUntilCommit): void
    {
        $this->invalidateOnce('navigation', function (): void {
            $this->invalidateFragment(self::NAVIGATION_KEY);
        }, $deferUntilCommit);
    }

    private function contentPathKey(ContentId $contentId): string
    {
        return self::CONTENT_RESPONSE_PATH_PREFIX . hash('sha256', (string)$contentId);
    }

    private function contentResponsePrefix(string $path): string
    {
        return self::CONTENT_RESPONSE_PREFIX
            . hash('sha256', $path)
            . '_';
    }

    private function contentGenerationKey(ContentId $id): string
    {
        return self::CONTENT_ID_GENERATION_PREFIX . $id->type->value . '_' . $id->value;
    }

    private function contentResponseGeneration(?string $scope): string
    {
        $generation = $this->generation(self::CONTENT_RESPONSE_GENERATION_KEY);
        if ($scope === null) {
            return $generation;
        }

        // Old snapshots only carried a type. Refresh them on their next read.
        try {
            $id = ContentId::fromString($scope);
        } catch (\InvalidArgumentException) {
            return $generation;
        }

        return $generation . ':'
            . $this->generation(self::CONTENT_RESPONSE_TYPE_GENERATION_PREFIX . $id->type->value) . ':'
            . $this->generation($this->contentGenerationKey($id));
    }

    private function generation(string $key): string
    {
        // A CLI publisher and a web worker can have separate APCu pools.
        // Only the durable tier is shared by every reader and invalidator.
        $generation = $this->cache->get(
            $key,
            static function (ItemInterface $item): string {
                $item->expiresAfter(null);

                return bin2hex(random_bytes(8));
            },
            0.0,
        );
        if (preg_match('/^[a-f0-9]{16}$/D', $generation) !== 1) {
            throw new \UnexpectedValueException('The content response cache generation is invalid.');
        }

        return $generation;
    }

    private function normalizedContentPath(string $path): string
    {
        if ($path === '' || $path[0] !== '/' || str_contains($path, "\0") || str_contains($path, '?')) {
            throw new \InvalidArgumentException('A cached content path must be an absolute path without a query.');
        }

        return implode('/', array_map(
            static fn(string $segment): string => rawurlencode(rawurldecode($segment)),
            explode('/', $path),
        ));
    }

    /** @return list<string> */
    private function missingContentPaths(ItemInterface $item, bool &$save): array
    {
        if ($item->isHit()) {
            throw new \LogicException('A missing content-path callback unexpectedly received a cache hit.');
        }

        $save = false;

        return [];
    }

    private function deleteResponses(CacheInterface $cache, string $prefix): void
    {
        foreach (self::RESPONSE_VARIANTS as $variant) {
            $cache->delete($prefix . $variant);
            if (str_ends_with($variant, '_bot')) {
                $cache->delete($prefix . $this->validatedVariant($variant));
            }
        }
    }

    /** @param \Closure(): mixed $operation */
    private function invalidateOnce(string $key, \Closure $operation, bool $deferUntilCommit): void
    {
        $invalidate = $operation;
        $operation = function () use ($invalidate): void {
            $invalidate();
            $this->cache->delete(self::PUBLIC_RESPONSE_GENERATION);
            $this->earlyPageCache?->invalidate();
        };

        if ($deferUntilCommit) {
            $this->afterCommitOnlyOnce($key, $operation);

            return;
        }

        $this->afterCommitOnce($key, $operation);
    }

    /** @param \Closure(): mixed $operation */
    private function afterCommitOnlyOnce(string $key, \Closure $operation): void
    {
        if ($this->pdo instanceof PDO && $this->pdo->inTransaction()) {
            $this->pdo->afterCommitOnce('blog-page-cache:' . $key, $operation);

            return;
        }

        $operation();
    }

    /** @param \Closure(): mixed $operation */
    private function afterCommitOnce(string $key, \Closure $operation): void
    {
        if ($this->pdo instanceof PDO && $this->pdo->inTransaction()) {
            $callbackKey = 'blog-page-cache:' . $key;
            if ($this->pdo->afterCommitOnce($callbackKey, $operation)) {
                // Delete once now and once after completion. The second delete closes
                // the race where another connection repopulates old committed data
                // before this transaction finishes. Rollback also removes anything
                // the mutating connection could have rebuilt from uncommitted rows.
                $this->pdo->afterRollbackOnce($callbackKey, $operation);
            }

            // Coalesce the completion callback, but not the immediate invalidation:
            // the same transaction may mutate, render, and mutate the dependency
            // again before it commits.
            $operation();

            return;
        }

        $operation();
    }
}
