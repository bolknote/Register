<?php
/**
 * @copyright 2026 Roman Parpalak
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Url;

use Register\Content\ContentSchema;
use Register\Content\ContentType;
use Register\Core\Pdo\DbLayer;
use Register\Core\Pdo\DbLayerException;

/** Generates canonical slugs and checks the independent post and page URL namespaces. */
final readonly class ContentSlugService
{
    public const string STATUS_EMPTY = 'empty';

    public const string STATUS_MAIN_PAGE = 'mainpage';

    public const string STATUS_MISSING = 'missing';

    public const string STATUS_NOT_UNIQUE = 'not_unique';

    public const string STATUS_OK = 'ok';

    public const string STATUS_UNAVAILABLE = 'unavailable';

    public const string STATUS_TOO_LONG = 'too_long';

    private const string CANONICAL_SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';

    public function __construct(
        private DbLayer               $dbLayer,
        private UniqueSlugGenerator   $uniqueSlugGenerator,
        private ReservedRouteRegistry $reservedRouteRegistry,
        private ContentUrlAliasRepository $contentUrlAliases,
        private ContentUrlGenerator $contentUrls,
    ) {
    }

    /** @throws DbLayerException */
    public function generatePost(string $title): string
    {
        $slug = $this->uniqueSlugGenerator->generate(
            $title,
            fn(string $slug): bool => $this->postStatus(
                0,
                PostUrlNamespace::canonicalSlug($slug),
            ) === self::STATUS_OK,
            ContentType::POST->value,
            SlugGenerator::MAX_LENGTH - \strlen(PostUrlNamespace::PREFIX),
        );

        return PostUrlNamespace::canonicalSlug($slug);
    }

    /** @throws DbLayerException */
    public function generatePage(int $parentId, string $title): string
    {
        return $this->uniqueSlugGenerator->generate(
            $title,
            function (string $slug) use ($parentId): bool {
                $status = $this->pageStatusAtParent(0, $parentId, $slug);
                if ($status === self::STATUS_TOO_LONG) {
                    throw new ContentUrlCollisionException(ContentUrlCollisionException::PATH_TOO_LONG);
                }

                return $status === self::STATUS_OK;
            },
            ContentType::PAGE->value,
        );
    }

    /** @throws DbLayerException */
    public function postStatus(int $postId, string $slug): string
    {
        if ($slug === '') {
            return self::STATUS_EMPTY;
        }

        $slug = PostUrlNamespace::canonicalSlug($slug);
        $localSlug = PostUrlNamespace::localSlug($slug);
        $syntaxStatus = $localSlug === null || str_contains($localSlug, '/')
            ? self::STATUS_UNAVAILABLE
            : $this->syntaxStatus($localSlug);
        if ($syntaxStatus !== self::STATUS_OK) {
            return $syntaxStatus;
        }

        try {
            $this->contentUrlAliases->assertAvailable($slug, $postId);
        } catch (ContentUrlCollisionException $exception) {
            return $exception->getMessage() === ContentUrlCollisionException::PATH_TOO_LONG ? self::STATUS_TOO_LONG : self::STATUS_NOT_UNIQUE;
        }

        return $this->statusInScope($postId, 'root', $slug);
    }

    /** @throws DbLayerException */
    public function pageStatus(int $pageId, ?string $slug = null): string
    {
        $page = $this->dbLayer
            ->select('parent_id, slug_scope, slug')
            ->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $pageId)
            ->andWhere('content_type = :content_type')->setParameter('content_type', ContentType::PAGE->value)
            ->execute()
            ->fetchAssoc()
        ;

        if ($page === false) {
            return self::STATUS_MISSING;
        }

        $parentId = $page['parent_id'];
        if ($parentId === null) {
            return self::STATUS_MAIN_PAGE;
        }

        return $this->pageStatusAtParent($pageId, (int)$parentId, $slug ?? (string)$page['slug']);
    }

    /** @throws DbLayerException */
    public function pageStatusAtParent(int $pageId, int $parentId, string $slug): string
    {
        $syntaxStatus = $this->syntaxStatus($slug);
        if ($syntaxStatus !== self::STATUS_OK) {
            return $syntaxStatus;
        }

        $parentPath = $this->contentUrls->usesHierarchy() ? $this->contentUrls->pagePath($parentId) : '/';
        if ($parentPath !== null) {
            try {
                $this->contentUrlAliases->assertAvailable(rtrim($parentPath, '/') . '/' . $slug, $pageId);
            } catch (ContentUrlCollisionException $exception) {
                return $exception->getMessage() === ContentUrlCollisionException::PATH_TOO_LONG ? self::STATUS_TOO_LONG : self::STATUS_NOT_UNIQUE;
            }
        }

        return $this->pageStatusInScope($pageId, $this->pageScope($parentId), $slug);
    }

    /** @throws DbLayerException */
    public function pageScope(int $parentId): string
    {
        $parentIsRoot = $this->isRootPage($parentId);
        if ($parentIsRoot === null) {
            throw new \InvalidArgumentException(\sprintf('Page parent %d does not exist.', $parentId));
        }

        return $parentIsRoot ? 'root' : 'page:' . $parentId;
    }

    private function syntaxStatus(string $slug): string
    {
        if ($slug === '') {
            return self::STATUS_EMPTY;
        }

        return preg_match(self::CANONICAL_SLUG_PATTERN, $slug) === 1
            ? self::STATUS_OK
            : self::STATUS_UNAVAILABLE;
    }

    /** @throws DbLayerException */
    private function isRootPage(int $pageId): ?bool
    {
        $page = $this->dbLayer
            ->select('parent_id')
            ->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $pageId)
            ->andWhere('content_type = :content_type')->setParameter('content_type', ContentType::PAGE->value)
            ->execute()
            ->fetchAssoc()
        ;

        return $page === false ? null : $page['parent_id'] === null;
    }

    /** @throws DbLayerException */
    private function pageStatusInScope(int $pageId, string $scope, string $slug): string
    {
        $syntaxStatus = $this->syntaxStatus($slug);
        if ($syntaxStatus !== self::STATUS_OK) {
            return $syntaxStatus;
        }

        if (($scope === 'root' || !$this->contentUrls->usesHierarchy()) && $this->reservedRouteRegistry->contains($slug)) {
            return self::STATUS_UNAVAILABLE;
        }

        return $this->statusInScope($pageId, $scope, $slug);
    }

    /** @throws DbLayerException */
    private function statusInScope(int $contentId, string $scope, string $slug): string
    {
        if ($scope === 'root' && $this->contentUrlAliases->belongsToOtherContent($slug, $contentId)) {
            return self::STATUS_NOT_UNIQUE;
        }

        $collisionCount = $this->dbLayer
            ->select('COUNT(*)')
            ->from(ContentSchema::TABLE_NAME)
            ->where('slug_scope = :slug_scope')->setParameter('slug_scope', $scope)
            ->andWhere('slug = :slug')->setParameter('slug', $slug)
            ->andWhere('id <> :id')->setParameter('id', $contentId)
            ->execute()
            ->result()
        ;

        return (int)$collisionCount > 0 ? self::STATUS_NOT_UNIQUE : self::STATUS_OK;
    }
}
