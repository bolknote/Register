<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Module\Blog\Inplace;

use Register\Ai\AiClient;
use Register\Ai\AiException;
use Register\Ai\AiImageInput;
use Register\Ai\AiSettings;
use Register\Ai\ImageAltPolicy;
use Register\Ai\InvalidProofreadingResult;
use Register\Comment\CommentRepository;
use Register\Content\Admin\ContentRevisionService;
use Register\Content\ContentChangeDispatcher;
use Register\Content\ContentDeletionGuardInterface;
use Register\Content\ContentId;
use Register\Content\ContentIdAllocator;
use Register\Content\ContentSchema;
use Register\Content\ContentType;
use Register\Content\PublicationMetadataGenerator;
use Register\Content\TagRepository;
use Register\Live\LiveFragmentRenderer;
use Register\Module\Blog\BlogUrlBuilder;
use Register\Module\Blog\Model\PostFooterRenderer;
use Register\Module\Blog\Model\PostProvider;
use Register\Url\ContentSlugService;
use Register\Url\PostUrlNamespace;
use Register\Url\ContentUrlGenerator;
use Register\Core\Framework\ControllerInterface;
use Register\Core\Http\SandboxedHtmlResponse;
use Register\Core\Model\AuthenticatedPublicUser;
use Register\Core\Model\UrlBuilder;
use Register\Core\Pdo\DbLayer;
use Register\Core\Pdo\PDO;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Applies revision-safe edit and delete mutations initiated on a public post card. */
final readonly class PostInplaceController implements ControllerInterface
{
    private const int MAX_BODY_BYTES = 16 * 1024 * 1024;

    private const int MAX_AI_TEXT_LENGTH = 60000;

    private const int MAX_AI_IMAGE_BYTES = 10 * 1024 * 1024;

    private const int MAX_AI_IMAGE_EDGE = 2048;

    private const int MAX_AI_IMAGE_PIXELS = 4_000_000;

    private const int MAX_TAGS = 100;

    private const int STALE_UNUSED_MEDIA_AGE = 7 * 24 * 60 * 60;

    private const string SAVEPOINT = 'register_post_inplace';

    /** @var list<string> */
    private const array IMAGE_EXTENSIONS = ['gif', 'jpeg', 'jpg', 'png', 'svg', 'webp'];

    /** @var list<string> */
    private const array AUDIO_EXTENSIONS = ['flac', 'mkv', 'mp3', 'mp4', 'ogg', 'wav', 'webm'];

    /** @var list<ContentDeletionGuardInterface> */
    private array $deletionGuards;

    public function __construct(
        private DbLayer                   $dbLayer,
        private PDO                       $pdo,
        private PostInplaceControls        $controls,
        private PostInplaceTokenManager    $tokenManager,
        private ContentRevisionService     $revisionService,
        private TagRepository              $tagRepository,
        private CommentRepository          $commentRepository,
        private ContentChangeDispatcher    $changeDispatcher,
        private LiveFragmentRenderer       $fragmentRenderer,
        private BlogUrlBuilder             $blogUrlBuilder,
        private UrlBuilder                 $urlBuilder,
        private PostInplaceMediaStorage    $mediaStorage,
        private PostMediaRepository         $mediaRepository,
        private PostMediaCleaner            $mediaCleaner,
        private ContentSlugService          $contentSlugService,
        private ContentUrlGenerator         $contentUrlGenerator,
        private PostProvider                $postProvider,
        private PostFooterRenderer          $footerRenderer,
        private AiClient                   $aiClient,
        private AiSettings                 $aiSettings,
        private PublicationMetadataGenerator $publicationMetadataGenerator,
        private TranslatorInterface        $translator,
        private \Register\Url\UrlHistoryService $urlHistory,
        private PostCreateOperations       $createOperations,
        private string                     $publicRootDir,
        ContentDeletionGuardInterface ...$deletionGuards,
    ) {
        $this->deletionGuards = array_values($deletionGuards);
    }

    #[\Override]
    public function handle(Request $request): Response
    {
        if ($request->attributes->getBoolean('create')) {
            return $this->handleCreateRequest($request);
        }

        $postId = $request->attributes->getInt('id');
        if ($postId <= 0) {
            return $this->error($request, 'Invalid post mutation request', Response::HTTP_BAD_REQUEST);
        }

        $post = $this->dbLayer
            ->select('id, author_id, revision, title, excerpt, body, meta_description, slug, published, created_at, published_at, scheduled_at, date_label, comments_enabled')
            ->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $postId)
            ->andWhere('content_type = :content_type')->setParameter('content_type', ContentType::POST->value)
            ->execute()
            ->fetchAssoc()
        ;
        if ($post === false) {
            return $this->error($request, 'Post not found', Response::HTTP_NOT_FOUND);
        }

        $authorId = $post['author_id'] === null ? null : (int)$post['author_id'];
        $editor   = $this->controls->editorForPost($request, $authorId);
        if (!$editor instanceof AuthenticatedPublicUser) {
            return $this->error($request, 'Post editing forbidden', Response::HTTP_FORBIDDEN);
        }

        if (!$this->tokenManager->isValid($request->request->getString('inplace_token'), $editor, $postId)) {
            return $this->error($request, 'Post editing token expired', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $action = $request->request->getString('inplace_action');
        if ($action === 'html_preview') {
            return $this->htmlPreview($request);
        }

        $publicationAt = $this->storedPublicationAt($post);
        if ($action === 'media') {
            return $this->uploadMedia($request, $editor, $publicationAt);
        }

        if ($action === 'media_redate') {
            return $this->redateMedia($request, $editor, $publicationAt);
        }

        if ($action === 'media_release') {
            return $this->releaseMedia($request, $editor);
        }

        if ($action === 'ai') {
            return $this->generateWithAi($request, (string)$post['title']);
        }

        if ($action === 'ai_alt') {
            return $this->generateImageAlt($request, (string)$post['title']);
        }

        $revision = $this->revision($request);
        if ($revision === null || !\in_array($action, ['edit', 'delete'], true)) {
            return $this->error($request, 'Invalid post mutation request', Response::HTTP_BAD_REQUEST);
        }

        if ($action === 'delete') {
            return $this->delete($request, $postId, (int)$post['revision'], $revision);
        }

        return $this->edit($request, $post, $revision, $editor);
    }

    private function handleCreateRequest(Request $request): Response
    {
        $editor = $this->controls->editorForCreate($request);
        if (!$editor instanceof AuthenticatedPublicUser) {
            return $this->error($request, 'Post editing forbidden', Response::HTTP_FORBIDDEN);
        }

        if (!$this->tokenManager->isValidForCreate($request->request->getString('inplace_token'), $editor)) {
            return $this->error($request, 'Post editing token expired', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return match ($request->request->getString('inplace_action')) {
            'html_preview'  => $this->htmlPreview($request),
            'media'         => $this->uploadMedia($request, $editor, time()),
            'media_redate'  => $this->redateMedia($request, $editor, time()),
            'media_release' => $this->releaseMedia($request, $editor),
            'ai'            => $this->generateWithAi($request, ''),
            'ai_alt'        => $this->generateImageAlt($request, ''),
            'create'        => $this->create($request, $editor),
            default         => $this->error($request, 'Invalid post mutation request', Response::HTTP_BAD_REQUEST),
        };
    }

    /** Preview only: the authenticated author's code never shares the editor's origin. */
    private function htmlPreview(Request $request): SandboxedHtmlResponse
    {
        $source = $request->request->getString('html_source');
        $key = $request->request->getString('html_preview_key');
        if (strlen($source) > self::MAX_BODY_BYTES || preg_match('/^[a-zA-Z0-9_-]{16,80}$/D', $key) !== 1) {
            return new SandboxedHtmlResponse('Invalid HTML preview', Response::HTTP_BAD_REQUEST);
        }

        $base = $request->request->getString('html_base');
        if (filter_var($base, FILTER_VALIDATE_URL) === false || !in_array(parse_url($base, PHP_URL_SCHEME), ['http', 'https'], true)) {
            $base = $request->getSchemeAndHttpHost() . $request->getBaseUrl() . '/';
        }

        $theme = [];
        foreach (['font', 'color', 'backgroundColor', 'colorScheme'] as $property) {
            $theme[$property] = mb_substr($request->request->getString('html_' . $property), 0, 500);
        }

        $options = json_encode(['key' => $key, 'theme' => $theme], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
        $head = '<!doctype html><html><head><meta charset="utf-8"><base href="'
            . htmlspecialchars($base, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '"><link rel="stylesheet" href="data:text/css;base64,' . base64_encode((string)file_get_contents($this->publicRootDir . '/_assets/register/editor/html-preview.css'))
            . '"></head><body><script src="data:text/javascript;base64,' . base64_encode((string)file_get_contents($this->publicRootDir . '/_assets/register/editor/html-preview.js'))
            . '" data-preview-options="' . htmlspecialchars($options, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"></script>';

        return new SandboxedHtmlResponse($head . $source . '</body></html>', Response::HTTP_OK, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    private function uploadMedia(
        Request                 $request,
        AuthenticatedPublicUser $editor,
        int                     $fallbackPublishedAt,
    ): Response
    {
        $file = $request->files->get('media');
        if (!$file instanceof UploadedFile) {
            return $this->error($request, 'Post media file missing', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $kind = $this->mediaKind($file);
        } catch (\RuntimeException $runtimeException) {
            return $this->error(
                $request,
                $runtimeException->getMessage(),
                $this->uploadErrorStatus($runtimeException),
                false,
            );
        }

        if ($kind === null) {
            return $this->error($request, 'Unsupported post media', Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        $publishedAt = $this->publishedAt($request, $fallbackPublishedAt);
        if ($publishedAt === null) {
            return $this->error($request, 'Invalid post content', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->purgeMedia(
            $this->mediaRepository->staleUnusedMedia(time() - self::STALE_UNUSED_MEDIA_AGE),
            false,
        );

        $mimeType = $this->mediaStorage->detectMimeType($file);
        $retina   = $kind === 'image' && $request->request->getBoolean('media_retina');
        try {
            return $this->mediaTransaction(function () use ($request, $editor, $file, $publishedAt, $retina, $kind, $mimeType): Response {
                $storedFile = $this->mediaStorage->storeCanonical($file, $publishedAt, $retina);
                $this->pdo->afterRollback(fn() => $this->mediaStorage->delete($storedFile));

                $imageInfo = $kind === 'image' ? $this->mediaStorage->getImageInfo($storedFile) : [];
                if ($kind === 'image' && !$this->optimizedImageMatchesRequest($request, $mimeType, $imageInfo, $retina)) {
                    $this->mediaStorage->delete($storedFile);

                    return $this->error($request, 'Invalid optimized post image', Response::HTTP_UNPROCESSABLE_ENTITY, false);
                }

                $storedName = basename($storedFile);
                $mediaId = $this->mediaRepository->register([
                    'original_name'   => $storedName,
                    'normalized_name' => $storedName,
                    'storage_path'    => $storedFile,
                    'mime_type'       => $mimeType,
                    'kind'            => $kind,
                    'byte_size'       => $this->mediaStorage->fileSize($storedFile),
                    'width'           => isset($imageInfo[0]) ? (int)$imageInfo[0] : null,
                    'height'          => isset($imageInfo[1]) ? (int)$imageInfo[1] : null,
                    'uploaded_by'     => $editor->id,
                ]);

                $media = $this->mediaRepository->find($mediaId);
                if ($media === null) {
                    throw new \LogicException('The uploaded media registry row was not created.');
                }

                return $this->json($this->mediaPayload($media));
            });
        } catch (\RuntimeException $runtimeException) {
            return $this->error(
                $request,
                $runtimeException->getMessage(),
                $this->uploadErrorStatus($runtimeException),
                false,
            );
        }
    }

    private function redateMedia(
        Request                 $request,
        AuthenticatedPublicUser $editor,
        int                     $fallbackPublishedAt,
    ): Response
    {
        $publishedAt = $this->publishedAt($request, $fallbackPublishedAt);
        if ($publishedAt === null) {
            return $this->error($request, 'Invalid post content', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            return $this->mediaTransaction(function () use ($request, $editor, $publishedAt): Response {
                $mediaIds = $this->mediaIds($request->request->getString('media_ids'));
                $legacyMediaIds = $this->mediaIds($request->request->getString('legacy_media_ids'));
                $uploads = $this->mediaRepository->ownedUploads($mediaIds, $editor->id);
                if (\count($uploads) !== \count(array_unique($mediaIds))) {
                    throw new PostMediaConflictException(PostMediaConflictException::UNAVAILABLE);
                }

                foreach ($uploads as $media) {
                    if (\in_array((int)$media['id'], $legacyMediaIds, true)
                        && $this->mediaRepository->hasPersistentIdentity((int)$media['id'])
                    ) {
                        throw new PostMediaConflictException(PostMediaConflictException::UNAVAILABLE);
                    }
                }

                $payload = [];
                foreach ($uploads as $media) {
                    // Another tab may have renamed and published this upload.
                    // Stored page/HTML references also prevent moving a file,
                    // including uploads previously marked pending by cleanup.
                    if (!(bool)$media['pending'] || (int)$media['usage_count'] !== 0
                        || $this->mediaRepository->hasStoredReferences((string)$media['storage_path'])
                    ) {
                        $payload[] = $this->mediaPayload($media);
                        continue;
                    }

                    $move = $this->mediaStorage->redateCanonical((string)$media['storage_path'], $publishedAt);
                    if ($move['from'] !== $move['to']) {
                        $this->pdo->afterRollback(fn() => $this->mediaStorage->rollbackRedate($move));
                        $name = basename($move['to']);
                        $this->mediaRepository->relocate((int)$media['id'], $move['to'], $name);
                    }

                    $current = $this->mediaRepository->find((int)$media['id']);
                    if ($current === null) {
                        throw new \LogicException('The renamed media registry row disappeared.');
                    }

                    $payload[] = $this->mediaPayload($current);
                }

                return $this->json(['success' => true, 'action' => 'media_redate', 'media' => $payload]);
            });
        } catch (PostMediaConflictException $exception) {
            return $this->error($request, $exception->getMessage(), Response::HTTP_CONFLICT);
        } catch (\RuntimeException $exception) {
            return $this->error($request, $exception->getMessage(), $this->uploadErrorStatus($exception), false);
        }
    }

    private function releaseMedia(Request $request, AuthenticatedPublicUser $editor): JsonResponse
    {
        $media = $this->mediaRepository->releasableUploads(
            $this->mediaIds($request->request->getString('media_ids')),
            $editor->id,
        );
        $this->purgeMedia($media, true);

        return $this->json(['success' => true, 'action' => 'media_release']);
    }

    private function generateWithAi(Request $request, string $storedTitle): Response
    {
        $action = $request->request->getString('ai_action');
        $title  = trim($request->request->getString('title'));
        $text   = trim($request->request->getString('text'));
        if (!AiClient::supportsAction($action) || $text === '') {
            return $this->error($request, 'Invalid AI request', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (mb_strlen($text) > self::MAX_AI_TEXT_LENGTH) {
            return $this->error($request, 'AI text is too long', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!$this->aiSettings->isConfigured()) {
            return $this->error($request, 'AI is not configured', Response::HTTP_CONFLICT);
        }

        try {
            $result = $this->aiClient->generate(
                $action,
                mb_substr($title !== '' ? $title : $storedTitle, 0, 500),
                $text,
            );
        } catch (InvalidProofreadingResult) {
            return $this->error($request, 'Invalid AI proofreading result', Response::HTTP_BAD_GATEWAY);
        } catch (AiException) {
            return $this->error($request, 'AI request failed', Response::HTTP_BAD_GATEWAY);
        }

        return $this->json([
            'success'   => true,
            'action'    => 'ai',
            'ai_action' => $action,
            'result'    => $result,
        ]);
    }

    private function generateImageAlt(Request $request, string $storedTitle): Response
    {
        if (!$this->aiSettings->autoAltAvailable()) {
            return $this->error($request, 'AI image input unavailable', Response::HTTP_CONFLICT);
        }

        $title = trim($request->request->getString('title'));
        $text  = trim($request->request->getString('text'));
        $image = $request->files->get('image_alt_source');
        if (!$image instanceof UploadedFile || mb_strlen($text) > self::MAX_AI_TEXT_LENGTH) {
            return $this->error($request, 'Invalid AI request', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $size = $image->getSize();
        if (
            $image->getError() !== UPLOAD_ERR_OK
            || !$image->isValid()
            || !\is_int($size)
            || $size <= 0
            || $size > self::MAX_AI_IMAGE_BYTES
        ) {
            return $this->error($request, 'Invalid AI image', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $mimeType = $this->mediaStorage->detectMimeType($image);
        } catch (\RuntimeException) {
            return $this->error($request, 'Invalid AI image', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $imageInfo = \function_exists('getimagesize')
            ? register_call_without_warnings(static fn(): array|false => getimagesize($image->getPathname()))
            : false;
        if ($imageInfo === false) {
            return $this->error($request, 'Invalid AI image', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $width  = $imageInfo[0];
        $height = $imageInfo[1];
        if (
            !\in_array($mimeType, ['image/jpeg', 'image/png'], true)
            || mb_strtolower($imageInfo['mime']) !== $mimeType
            || $width <= 0
            || $height <= 0
            || $width > self::MAX_AI_IMAGE_EDGE
            || $height > self::MAX_AI_IMAGE_EDGE
            || $width * $height > self::MAX_AI_IMAGE_PIXELS
        ) {
            return $this->error($request, 'Invalid AI image', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $data = register_call_without_warnings(static fn(): string|false => file_get_contents($image->getPathname()));
        if (!\is_string($data) || $data === '') {
            return $this->error($request, 'Invalid AI image', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $result = $this->aiClient->generateImageAlt(
                mb_substr($title !== '' ? $title : $storedTitle, 0, 500),
                $text,
                new AiImageInput($mimeType, $data),
                ImageAltPolicy::outputLanguageForLocale($this->translator->getLocale()),
            );
        } catch (AiException) {
            return $this->error($request, 'AI request failed', Response::HTTP_BAD_GATEWAY);
        }

        return $this->json([
            'success' => true,
            'action'  => 'ai_alt',
            'result'  => $result,
        ]);
    }

    private function mediaKind(UploadedFile $file): ?string
    {
        $extension = mb_strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
        $mimeType  = $this->mediaStorage->detectMimeType($file);

        if (\in_array($extension, self::IMAGE_EXTENSIONS, true) && str_starts_with($mimeType, 'image/')) {
            return 'image';
        }

        if (
            \in_array($extension, self::AUDIO_EXTENSIONS, true)
            && (str_starts_with($mimeType, 'audio/') || $mimeType === 'application/ogg')
        ) {
            return 'audio';
        }

        return null;
    }

    private function uploadErrorStatus(\RuntimeException $runtimeException): int
    {
        $code = $runtimeException->getCode();
        return \is_int($code) && $code >= 400 && $code <= 599
            ? $code
            : Response::HTTP_UNPROCESSABLE_ENTITY;
    }

    /** @param array<mixed> $imageInfo */
    private function optimizedImageMatchesRequest(
        Request $request,
        string  $mimeType,
        array   $imageInfo,
        bool    $retina,
    ): bool
    {
        $width         = $request->request->getInt('media_width');
        $height        = $request->request->getInt('media_height');
        $displayWidth  = $request->request->getInt('media_display_width');
        $displayHeight = $request->request->getInt('media_display_height');
        $actualWidth   = isset($imageInfo[0]) ? (int)$imageInfo[0] : 0;
        $actualHeight  = isset($imageInfo[1]) ? (int)$imageInfo[1] : 0;
        $actualMime    = isset($imageInfo['mime']) ? mb_strtolower((string)$imageInfo['mime']) : '';
        if (
            !\in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/svg+xml'], true)
            || $actualMime !== $mimeType
            || $width !== $actualWidth
            || $height !== $actualHeight
            || $width <= 0
            || $height <= 0
            || $width > 32767
            || $height > 32767
            || ($mimeType !== 'image/svg+xml' && $width * $height > 20_000_000)
        ) {
            return false;
        }

        // GIF animation and authored SVG retain their original bytes and dimensions.
        // The editor's raster resize/@2x policy cannot be applied to them.
        if ($mimeType === 'image/gif' || $mimeType === 'image/svg+xml') {
            return !$retina && $displayWidth === $width && $displayHeight === $height;
        }

        if ($retina) {
            return $width === 2000
                && $displayWidth === 1000
                && $displayHeight === max(1, (int)floor($height / 2));
        }

        return $width < 2000 && $displayWidth === $width && $displayHeight === $height;
    }

    /** @param array<string, mixed> $post */
    private function edit(
        Request                 $request,
        array                   $post,
        int                     $submittedRevision,
        AuthenticatedPublicUser $editor,
    ): Response
    {
        $postId         = (int)$post['id'];
        $contentId      = ContentId::post($postId);
        $storedTags     = $this->tagRepository->findForContent([$contentId])[(string)$contentId] ?? [];
        $storedTagNames = array_map(static fn(\Register\Content\Tag $tag): string => $tag->name, $storedTags);
        $title          = trim($request->request->getString('title'));
        $body           = $request->request->getString('body');
        $slug = $request->request->has('slug')
            ? PostUrlNamespace::canonicalSlug(trim($request->request->getString('slug')))
            : (string)$post['slug'];
        if ($slug === (string)$post['slug'] && preg_match('/\s/u', $slug) === 1) {
            $slug = $this->contentSlugService->generatePost(PostUrlNamespace::localSlug($slug) ?? $slug);
        }

        $slugChanged = $slug !== (string)$post['slug'];
        $slugStatus = $slugChanged ? $this->contentSlugService->postStatus($postId, $slug) : ContentSlugService::STATUS_OK;
        if ($slugStatus !== ContentSlugService::STATUS_OK) {
            return $this->error($request, $slugStatus === ContentSlugService::STATUS_TOO_LONG ? \Register\Url\ContentUrlCollisionException::PATH_TOO_LONG : 'Invalid post URL', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $storedPublishedAt = $this->storedPublicationAt($post);
        $publication = $request->request->getString('publication');
        $dateMode = $request->request->getString('date_mode');
        $wasDraft = (int)$post['published'] === 0 && (int)$post['scheduled_at'] <= 0;
        if (!in_array($publication, ['', 'draft', 'publish'], true)
            || !in_array($dateMode, ['', 'now', 'fixed'], true)
            || ($publication === 'draft' && !$wasDraft)) {
            return $this->error($request, 'Invalid post content', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $publishedAt = $dateMode === 'now' ? time() : $this->publishedAt($request, $storedPublishedAt);
        $tagNames       = $storedTagNames;
        $originalTags = $request->request->get('original_tags');
        if ($request->request->has('tags')
            && ($request->request->get('tags') !== $originalTags || $submittedRevision !== (int)$post['revision'])
        ) {
            $submittedTags = $request->request->get('tags');
            $tagNames      = \is_string($submittedTags) ? $this->parseTags($submittedTags) : null;
            if ($tagNames === null) {
                return $this->error($request, 'Invalid post tags', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        if (
            $publishedAt === null
            || $title === ''
            || mb_strlen($title) > 255
            || \strlen($body) > self::MAX_BODY_BYTES
            || str_contains($body, "\0")
        ) {
            return $this->error($request, 'Invalid post content', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $body = $this->mediaRepository->completeImageDimensions($body);
        if (\strlen($body) > self::MAX_BODY_BYTES) {
            return $this->error($request, 'Invalid post content', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->bodyHasProseInsideMedia($body)) {
            return $this->error($request, 'Post text crossed image boundary', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $metadata = $this->publicationMetadataGenerator->complete(
            $title,
            $body,
            (string)$post['excerpt'],
            (string)$post['meta_description'],
        );

        $isDraft = $wasDraft && $publication !== 'publish';
        $autoDate = $dateMode === 'now' || ($dateMode === '' && $wasDraft
            && $post['published_at'] === null && $publishedAt === $storedPublishedAt);
        if ($autoDate) {
            // Resolve automatic publication time after metadata preparation.
            // A retry after a successful publish retains its committed time.
            $publishedAt = !$wasDraft && $submittedRevision < (int)$post['revision']
                ? $storedPublishedAt : time();
        }

        $scheduled = !$isDraft && $publishedAt > time();
        $storedScheduled = (int)$post['published'] === 0 && (int)$post['scheduled_at'] > 0;
        $publicationState = $isDraft ? 'draft' : ($scheduled ? 'scheduled' : 'published');
        $storedPublicationState = $wasDraft ? 'draft' : ($storedScheduled ? 'scheduled' : 'published');
        $revisionDate = $isDraft && $autoDate ? null : $publishedAt;
        $storedRevisionDate = $wasDraft && $post['published_at'] === null ? null : $storedPublishedAt;
        $normalizedTagNames = array_map(mb_strtolower(...), $tagNames);
        $normalizedStoredTagNames = array_map(mb_strtolower(...), $storedTagNames);
        $revision = $this->revisionService->resolve(
            [
                'title'    => $title,
                'slug'     => $slug,
                'excerpt'  => $metadata->excerpt,
                'body'     => $body,
                'meta_description' => $metadata->metaDescription,
                'tags'     => $normalizedTagNames,
                'published_at' => $revisionDate,
                'scheduled' => $scheduled,
                'publication_state' => $publicationState,
                'revision' => $submittedRevision,
            ],
            [
                'column_title'    => (string)$post['title'],
                'column_slug'     => (string)$post['slug'],
                'column_excerpt'  => (string)$post['excerpt'],
                'column_body'     => (string)$post['body'],
                'column_meta_description' => (string)$post['meta_description'],
                'column_tags'     => $normalizedStoredTagNames,
                'column_published_at' => $storedRevisionDate,
                'column_scheduled' => $storedScheduled,
                'column_publication_state' => $storedPublicationState,
                'column_revision' => (int)$post['revision'],
            ],
            ['title', 'slug', 'excerpt', 'body', 'meta_description', 'tags', 'published_at', 'scheduled', 'publication_state'],
        );
        if (!$revision instanceof \Register\Content\Admin\ContentRevision) {
            return $this->error($request, 'Post has changed in another window', Response::HTTP_CONFLICT);
        }

        $tagsChanged = $normalizedTagNames !== $normalizedStoredTagNames;
        if ($tagsChanged && $originalTags !== null && $originalTags !== implode(', ', $storedTagNames)) {
            return $this->error($request, 'Post has changed in another window', Response::HTTP_CONFLICT);
        }

        $dateChanged = $revisionDate !== $storedRevisionDate;
        $scheduleChanged = $scheduled !== $storedScheduled;
        $publicationChanged = $publicationState !== $storedPublicationState;
        $orphanMedia = [];
        $liveCursor = null;
        if ($revision->contentChanged) {
            try {
                $write = function () use ($request, $contentId, $postId, $title, $slug, $metadata, $body, $publishedAt, $scheduled, $isDraft, $autoDate, $dateChanged, $scheduleChanged, $publicationChanged, $tagNames, $tagsChanged, $storedTagNames, $revision, $submittedRevision, $editor, &$orphanMedia, &$liveCursor): bool {
                    // Tag renames do not change the post revision. Recheck under the editorial lock.
                    if ($tagsChanged && $storedTagNames !== $this->tagRepository->namesForContent($contentId)) {
                        return false;
                    }

                    $update = $this->dbLayer
                        ->update(ContentSchema::TABLE_NAME)
                        ->set('title', ':title')->setParameter('title', $title)
                        ->set('slug', ':slug')->setParameter('slug', $slug)
                        ->set('excerpt', ':excerpt')->setParameter('excerpt', $metadata->excerpt)
                        ->set('body', ':body')->setParameter('body', $body)
                        ->set('meta_description', ':meta_description')->setParameter('meta_description', $metadata->metaDescription)
                        ->set('updated_at', ':updated_at')->setParameter('updated_at', time())
                        ->set('revision', ':new_revision')->setParameter('new_revision', (int)$revision->value)
                        ->where('id = :id')->setParameter('id', $postId)
                        ->andWhere('content_type = :content_type')->setParameter('content_type', ContentType::POST->value)
                        ->andWhere('revision = :revision')->setParameter('revision', $submittedRevision)
                    ;
                    if ($dateChanged || $scheduleChanged || $publicationChanged) {
                        $update->set('date_label', "''");
                        if ($isDraft) {
                            $update
                                ->set('published', '0')->set('scheduled_at', '0')
                                ->set('published_at', ':published_at')->setParameter('published_at', $autoDate ? null : $publishedAt);
                        } elseif ($scheduled) {
                            $update
                                ->set('published', '0')
                                ->set('published_at', 'NULL')
                                ->set('scheduled_at', ':scheduled_at')->setParameter('scheduled_at', $publishedAt)
                            ;
                        } else {
                            $update
                                ->set('published', '1')
                                ->set('published_at', ':published_at')->setParameter('published_at', $publishedAt)
                                ->set('scheduled_at', '0')
                            ;
                        }
                    }

                    $affectedRows = $update->execute()
                        ->affectedRows()
                    ;
                    if ($affectedRows !== 1) {
                        return false;
                    }

                    if ($tagsChanged) {
                        $this->tagRepository->replace(
                            $contentId,
                            $this->tagRepository->findOrCreateIdsByNames($tagNames),
                        );
                    }

                    $orphanMedia = $this->mediaRepository->syncPost(
                        $postId,
                        $body,
                        $this->mediaIds($request->request->getString('uploaded_media_ids')),
                        $editor->id,
                        $this->mediaIds($request->request->getString('legacy_media_ids')),
                    );

                    $liveCursor = $this->changeDispatcher->dispatch($contentId)[(string)$contentId];

                    return true;
                };
                $updated = $this->urlHistory->changeContent($contentId, fn(): bool => $this->transactional($write));
            } catch (PostMediaConflictException $mediaConflict) {
                return $this->error($request, $mediaConflict->getMessage() !== '' ? $mediaConflict->getMessage() : 'Post media has changed', Response::HTTP_CONFLICT);
            } catch (\Register\Url\ContentUrlCollisionException $exception) {
                return $this->error($request, $exception->getMessage() === \Register\Url\ContentUrlCollisionException::PATH_TOO_LONG ? $exception->getMessage() : 'Invalid post URL', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            if (!$updated) {
                return $this->error($request, 'Post has changed in another window', Response::HTTP_CONFLICT);
            }

            $this->purgeMedia($orphanMedia, false);
        } else {
            $orphanMedia = $this->mediaRepository->releasableUploads(
                $this->mediaIds($request->request->getString('uploaded_media_ids')),
                $editor->id,
            );
            $this->purgeMedia($orphanMedia, false);
        }

        if (!$this->wantsJson($request)) {
            return new RedirectResponse(
                $slugChanged ? $this->contentUrlGenerator->post($slug) : $this->safeReturnPath($request->request->getString('return_to')),
                Response::HTTP_SEE_OTHER,
            );
        }

        $savedTags = $tagsChanged
            ? ($this->tagRepository->findForContent([$contentId])[(string)$contentId] ?? [])
            : $storedTags;

        return $this->json([
            'success'   => true,
            'action'    => 'edit',
            'live_cursor' => $liveCursor,
            'slug'      => $slug,
            'url'       => $this->contentUrlGenerator->post($slug),
            'url_changed' => $slugChanged,
            'title'     => $title,
            'revision'  => (int)$revision->value,
            'published_at' => $publishedAt,
            'datetime'  => gmdate(DATE_ATOM, $publishedAt),
            'time'      => $this->postProvider->displayDate($publishedAt, $dateChanged ? '' : (string)$post['date_label']),
            'scheduled' => $scheduled,
            'draft' => $isDraft,
            'date_mode' => $isDraft && $autoDate ? 'now' : 'fixed',
            'schedule_message' => $this->translator->trans('Scheduled post preview'),
            'body'      => $body,
            'body_html' => $this->fragmentRenderer->render(
                '<div class="post body" data-post-inplace-body>' . $body . '</div>',
            ),
            'foot_html' => $this->fragmentRenderer->render($this->footerRenderer->render(
                $postId, $this->contentUrlGenerator->post($slug), $savedTags, (bool)$post['comments_enabled'], $scheduled || $isDraft,
            )),
            'tags'      => array_map(
                fn(\Register\Content\Tag $tag): array => [
                    'name' => $tag->name,
                    'url'  => $this->blogUrlBuilder->tag($tag->slug),
                ],
                $savedTags,
            ),
            'message'   => $this->translator->trans('Post changes saved'),
        ]);
    }

    private function create(Request $request, AuthenticatedPublicUser $editor): Response
    {
        $requestId = $request->request->getString('request_id');
        if ($requestId !== '' && preg_match('/^[a-zA-Z0-9_-]{16,80}$/D', $requestId) !== 1) {
            return $this->error($request, 'Invalid post mutation request', Response::HTTP_BAD_REQUEST);
        }

        $fields = ['title', 'body', 'tags', 'published_at', 'uploaded_media_ids'];
        if ($request->request->has('publication') || $request->request->has('date_mode')) {
            $fields = [...$fields, 'publication', 'date_mode'];
        }

        $values = array_map(
            $request->request->getString(...),
            $fields,
        );
        if ($request->request->getString('date_mode') === 'now') {
            $values[3] = 'now';
        }

        $hash = hash('sha256', serialize($values));

        if ($requestId !== '') {
            // Read the receipt under the same mutex as its post. A deletion
            // can tombstone it and SQLite can reuse the old post id before we lock.
            $replayed = $this->urlHistory->run(function () use ($request, $editor, $requestId, $hash): ?Response {
                $operation = $this->createOperations->find($editor->id, $requestId);

                return $operation === null ? null : $this->replayCreation(
                    $request, $operation['post_id'], hash_equals($operation['request_hash'], $hash),
                );
            });
            if ($replayed instanceof Response) {
                return $replayed;
            }
        }

        return $this->createNew($request, $editor, $requestId, $hash);
    }

    private function createNew(Request $request, AuthenticatedPublicUser $editor, string $requestId, string $hash): Response
    {
        $title       = trim($request->request->getString('title'));
        $body        = $request->request->getString('body');
        $publication = $request->request->getString('publication');
        $dateMode = $request->request->getString('date_mode');
        $autoDate = $dateMode === 'now';
        $isDraft = $publication === 'draft';
        $publishedAt = $autoDate ? time() : $this->publishedAt($request, time());
        $tagNames    = $this->parseTags($request->request->getString('tags'));
        if (
            $publishedAt === null
            || !in_array($publication, ['', 'draft', 'publish'], true)
            || !in_array($dateMode, ['', 'now', 'fixed'], true)
            || $tagNames === null
            || $title === ''
            || mb_strlen($title) > 255
            || \strlen($body) > self::MAX_BODY_BYTES
            || str_contains($body, "\0")
        ) {
            return $this->error($request, 'Invalid post content', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $body = $this->mediaRepository->completeImageDimensions($body);
        if (\strlen($body) > self::MAX_BODY_BYTES) {
            return $this->error($request, 'Invalid post content', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->bodyHasProseInsideMedia($body)) {
            return $this->error($request, 'Post text crossed image boundary', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $metadata = $this->publicationMetadataGenerator->complete($title, $body);
        $scheduled = !$isDraft && $publishedAt > time();

        $postId      = 0;
        $slug        = '';
        $orphanMedia = [];
        $liveCursor  = null;
        $write = function () use ($request, $editor, $title, $metadata, $body, $autoDate, $isDraft, $tagNames, $requestId, $hash, &$publishedAt, &$scheduled, &$postId, &$slug, &$orphanMedia, &$liveCursor): bool {
            $now  = time();
            if ($autoDate) {
                $publishedAt = $now;
            }

            $scheduled = !$isDraft && $publishedAt > $now;
            $slug = $this->contentSlugService->generatePost($title);
            $values = [
                'id'           => ContentIdAllocator::allocate($this->dbLayer),
                'content_type' => ContentType::POST->value,
                'slug'         => $slug,
                'title'        => $title,
                'excerpt'      => $metadata->excerpt,
                'body'         => $body,
                'meta_description' => $metadata->metaDescription,
                'created_at'   => $now,
                'updated_at'   => $now,
                'author_id'    => $editor->id,
            ];
            $values[$scheduled ? 'scheduled_at' : 'published_at'] = $isDraft && $autoDate ? null : $publishedAt;
            $this->dbLayer
                ->insert(ContentSchema::TABLE_NAME)
                ->values([
                    'id'               => ':id',
                    'content_type'     => ':content_type',
                    'slug_scope'       => "'root'",
                    'slug'             => ':slug',
                    'title'            => ':title',
                    'excerpt'          => ':excerpt',
                    'body'             => ':body',
                    'meta_description' => ':meta_description',
                    'created_at'       => ':created_at',
                    'published_at'     => $scheduled ? 'NULL' : ':published_at',
                    'scheduled_at'     => $scheduled ? ':scheduled_at' : '0',
                    'updated_at'       => ':updated_at',
                    'revision'         => '1',
                    'published'        => $scheduled || $isDraft ? '0' : '1',
                    'comments_enabled' => '1',
                    'author_id'        => ':author_id',
                ])
                ->execute($values)
            ;
            $postId = $values['id'];
            if ($postId <= 0) {
                return false;
            }

            $contentId = ContentId::post($postId);
            if ($tagNames !== []) {
                $this->tagRepository->replace(
                    $contentId,
                    $this->tagRepository->findOrCreateIdsByNames($tagNames),
                );
            }

            $orphanMedia = $this->mediaRepository->syncPost(
                $postId,
                $body,
                $this->mediaIds($request->request->getString('uploaded_media_ids')),
                $editor->id,
                $this->mediaIds($request->request->getString('legacy_media_ids')),
            );
            $liveCursor = $this->changeDispatcher->dispatch($contentId)[(string)$contentId];
            if ($requestId !== '') {
                $this->createOperations->remember($editor->id, $requestId, $hash, $postId);
            }

            return true;
        };
        try {
            // Metadata can call AI: compute it before taking the editorial mutex.
            // Recheck the receipt inside the mutex before any content write.
            $created = $this->urlHistory->run(function () use ($request, $editor, $requestId, $hash, $write): bool|Response {
                $operation = $requestId === '' ? null : $this->createOperations->find($editor->id, $requestId);
                if ($operation !== null) {
                    return $this->replayCreation($request, $operation['post_id'], hash_equals($operation['request_hash'], $hash));
                }

                return $this->transactional($write);
            });
        } catch (PostMediaConflictException $mediaConflict) {
            return $this->error($request, $mediaConflict->getMessage() !== '' ? $mediaConflict->getMessage() : 'Post media has changed', Response::HTTP_CONFLICT);
        }

        if ($created instanceof Response) {
            return $created;
        }

        if (!$created) {
            return $this->error($request, 'Post editing failed', Response::HTTP_CONFLICT);
        }

        $this->purgeMedia($orphanMedia, false);

        $url = $this->contentUrlGenerator->post($slug);
        if (!$this->wantsJson($request)) {
            return new RedirectResponse($url, Response::HTTP_SEE_OTHER);
        }

        $controls = $this->controls->forPost($request, $postId, $editor->id, 1);
        if ($controls === null) {
            throw new \LogicException('The newly created post is not editable by its author.');
        }

        $savedTags = $this->tagRepository->findForContent([ContentId::post($postId)])[(string)ContentId::post($postId)] ?? [];

        return $this->json([
            'success'        => true,
            'action'         => 'create',
            'live_cursor'    => $liveCursor,
            'id'             => $postId,
            'slug'           => $slug,
            'url'            => $url,
            'action_url'     => $controls['action_url'],
            'token'          => $controls['token'],
            'title'          => $title,
            'revision'       => 1,
            'published_at'   => $publishedAt,
            'datetime'       => gmdate(DATE_ATOM, $publishedAt),
            'time'           => $this->postProvider->displayDate($publishedAt, ''),
            'scheduled'      => $scheduled,
            'draft'          => $isDraft,
            'date_mode'      => $isDraft && $autoDate ? 'now' : 'fixed',
            'schedule_message' => $this->translator->trans('Scheduled post preview'),
            'body'           => $body,
            'body_html'      => $this->fragmentRenderer->render(
                '<div class="post body" data-post-inplace-body>' . $body . '</div>',
            ),
            'foot_html'      => $this->fragmentRenderer->render($this->footerRenderer->render(
                $postId, $url, $savedTags, true, $scheduled || $isDraft,
            )),
            'tags'           => array_map(
                fn(\Register\Content\Tag $tag): array => [
                    'name' => $tag->name,
                    'url'  => $this->blogUrlBuilder->tag($tag->slug),
                ],
                $savedTags,
            ),
            'message'        => $this->translator->trans($scheduled ? 'Post scheduled' : 'Post created'),
        ]);
    }

    private function replayCreation(Request $request, int $postId, bool $matched): Response
    {
        $post = $this->dbLayer->select('author_id, revision, title, body, slug, published, published_at, scheduled_at, date_label, created_at, comments_enabled')
            ->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $postId)
            ->andWhere('content_type = :type')->setParameter('type', ContentType::POST->value)
            ->execute()->fetchAssoc();
        if ($post === false) {
            // Receipts survive deletion: retrying must never recreate a deleted post.
            return $this->error($request, 'Post not found', Response::HTTP_NOT_FOUND);
        }

        $authorId = $post['author_id'] === null ? null : (int)$post['author_id'];
        $controls = $this->controls->forPost($request, $postId, $authorId, (int)$post['revision']);
        if ($controls === null) {
            return $this->error($request, 'Post editing forbidden', Response::HTTP_FORBIDDEN);
        }

        $url = $this->contentUrlGenerator->post((string)$post['slug']);
        if (!$this->wantsJson($request)) {
            return new RedirectResponse($url, Response::HTTP_SEE_OTHER);
        }

        $publishedAt = $this->storedPublicationAt($post);
        $scheduled = (int)$post['scheduled_at'] > 0;
        $isDraft = (int)$post['published'] === 0 && !$scheduled;
        $contentId = ContentId::post($postId);
        $tags = $this->tagRepository->findForContent([$contentId])[(string)$contentId] ?? [];

        return $this->json([
            'success' => true, 'action' => 'create', 'replayed' => true, 'request_matched' => $matched,
            'id' => $postId, 'url' => $url, 'action_url' => $controls['action_url'], 'token' => $controls['token'],
            'slug' => (string)$post['slug'],
            'title' => (string)$post['title'], 'revision' => (int)$post['revision'], 'published_at' => $publishedAt,
            'datetime' => gmdate(DATE_ATOM, $publishedAt),
            'time' => $this->postProvider->displayDate($publishedAt, (string)$post['date_label']),
            'scheduled' => $scheduled, 'schedule_message' => $this->translator->trans('Scheduled post preview'),
            'draft' => $isDraft, 'date_mode' => $isDraft && $post['published_at'] === null ? 'now' : 'fixed',
            'body' => (string)$post['body'],
            'body_html' => $this->fragmentRenderer->render('<div class="post body" data-post-inplace-body>' . $post['body'] . '</div>'),
            'foot_html' => $this->fragmentRenderer->render($this->footerRenderer->render(
                $postId, $url, $tags, (bool)$post['comments_enabled'], (int)$post['published'] === 0,
            )),
            'tags' => array_map(fn(\Register\Content\Tag $tag): array => [
                'name' => $tag->name, 'url' => $this->blogUrlBuilder->tag($tag->slug),
            ], $tags),
            'message' => $this->translator->trans($scheduled ? 'Post scheduled' : 'Post created'),
        ]);
    }

    /** @return list<string>|null */
    private function parseTags(string $value): ?array
    {
        $tags = [];
        $used = [];
        $parts = preg_split('/[,;\n]+/u', $value);
        if ($parts === false) {
            return null;
        }

        foreach ($parts as $part) {
            $tag = preg_replace('/^\s*#+\s*/u', '', $part);
            $tag = preg_replace('/[^\S ]+/u', ' ', $tag ?? '');
            $tag = trim($tag ?? '');
            if ($tag === '') {
                continue;
            }

            if (mb_strlen($tag) > TagRepository::MAX_NAME_LENGTH) {
                return null;
            }

            $key = mb_strtolower($tag);
            if (!isset($used[$key])) {
                $used[$key] = true;
                $tags[]     = $tag;
            }

            if (\count($tags) > self::MAX_TAGS) {
                return null;
            }
        }

        return $this->tagRepository->canAssignNames($tags) ? $tags : null;
    }

    private function bodyHasProseInsideMedia(string $body): bool
    {
        if (!str_contains($body, 'post-media-picture')) {
            return false;
        }

        $document = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadHTML(
                '<?xml encoding="UTF-8"><div id="register-post-body">' . $body . '</div>',
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (!$loaded) {
            return true;
        }

        $xpath = new \DOMXPath($document);
        $pictures = $xpath->query(
            '//*[contains(concat(" ", normalize-space(@class), " "), " post-media-picture ")]',
        );
        if (!$pictures instanceof \DOMNodeList) {
            return true;
        }

        foreach ($pictures as $picture) {
            if (!$picture instanceof \DOMElement) {
                return true;
            }

            foreach ($picture->childNodes as $child) {
                if ($child instanceof \DOMText) {
                    if (trim($child->textContent) !== '') {
                        return true;
                    }

                    continue;
                }

                if (!$child instanceof \DOMElement || !$this->isMediaOwnedElement($child)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isMediaOwnedElement(\DOMElement $element): bool
    {
        $tag = mb_strtolower($element->tagName);
        if (\in_array($tag, ['img', 'picture', 'video', 'audio', 'source', 'track', 'figcaption'], true)) {
            return true;
        }

        $classes = preg_split('/\s+/u', trim($element->getAttribute('class')));
        if ($classes === false) {
            return false;
        }

        foreach ([
            'post-picture',
            'post-media-picture',
            'post-media-overlay',
            'post-media-processing-progress',
            'post-caption',
            'post-media-caption-toolbar',
        ] as $class) {
            if (\in_array($class, $classes, true)) {
                return true;
            }
        }

        if ($tag !== 'a') {
            return false;
        }

        foreach (['img', 'picture', 'video', 'audio'] as $mediaTag) {
            if ($element->getElementsByTagName($mediaTag)->length > 0) {
                return true;
            }
        }

        return false;
    }

    private function delete(Request $request, int $postId, int $storedRevision, int $submittedRevision): Response
    {
        if ($storedRevision !== $submittedRevision) {
            return $this->error($request, 'Post has changed in another window', Response::HTTP_CONFLICT);
        }

        $contentId = ContentId::post($postId);
        $violations = [];
        foreach ($this->deletionGuards as $deletionGuard) {
            array_push($violations, ...$deletionGuard->violations($contentId));
        }

        if ($violations !== []) {
            return $this->error($request, implode(' ', $violations), Response::HTTP_CONFLICT, false);
        }

        $orphanMedia = [];
        $liveCursor = null;
        $deleted = $this->transactional(function () use ($contentId, $postId, $submittedRevision, &$orphanMedia, &$liveCursor): bool {
            $this->tagRepository->remove($contentId);
            $this->commentRepository->removeForContent($contentId);
            $orphanMedia = $this->mediaRepository->releasePost($postId);
            $affectedRows = $this->dbLayer
                ->delete(ContentSchema::TABLE_NAME)
                ->where('id = :id')->setParameter('id', $postId)
                ->andWhere('content_type = :content_type')->setParameter('content_type', ContentType::POST->value)
                ->andWhere('revision = :revision')->setParameter('revision', $submittedRevision)
                ->execute()
                ->affectedRows()
            ;
            if ($affectedRows !== 1) {
                return false;
            }

            $liveCursor = $this->changeDispatcher->dispatch($contentId)[(string)$contentId];

            return true;
        });
        if (!$deleted) {
            return $this->error($request, 'Post has changed in another window', Response::HTTP_CONFLICT);
        }

        $this->purgeMedia($orphanMedia, false);

        if (!$this->wantsJson($request)) {
            return new RedirectResponse($this->blogUrlBuilder->main(), Response::HTTP_SEE_OTHER);
        }

        return $this->json([
            'success'  => true,
            'action'   => 'delete',
            'live_cursor' => $liveCursor,
            'redirect' => $this->blogUrlBuilder->main(),
            'message'  => $this->translator->trans('Post deleted'),
        ]);
    }

    private function revision(Request $request): ?int
    {
        $revision = $request->request->get('revision');
        if (!\is_string($revision) || preg_match('/^(?:0|[1-9][0-9]*)$/D', $revision) !== 1) {
            return null;
        }

        $value = filter_var($revision, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return $value === false ? null : $value;
    }

    /** @param array<string, mixed> $post */
    private function storedPublicationAt(array $post): int
    {
        $scheduledAt = (int)($post['scheduled_at'] ?? 0);
        if ($scheduledAt > 0) {
            return $scheduledAt;
        }

        return max(1, (int)($post['published_at'] ?? $post['created_at'] ?? 0));
    }

    private function publishedAt(Request $request, int $fallback): ?int
    {
        if (!$request->request->has('published_at')) {
            return $fallback;
        }

        $value = $request->request->get('published_at');
        if (!\is_string($value) || preg_match('/^[1-9][0-9]*$/D', $value) !== 1) {
            return null;
        }

        $timestamp = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 4_102_444_799],
        ]);

        return $timestamp === false ? null : $timestamp;
    }

    /** @return list<int> */
    private function mediaIds(string $value): array
    {
        if ($value === '') {
            return [];
        }

        $ids = [];
        foreach (explode(',', $value) as $part) {
            if (preg_match('/^[1-9][0-9]*$/D', $part) !== 1) {
                continue;
            }

            $ids[(int)$part] = true;
            if (\count($ids) >= 1000) {
                break;
            }
        }

        return array_keys($ids);
    }

    /**
     * @param array<string, mixed> $media
     *
     * @return array<string, mixed>
     */
    private function mediaPayload(array $media): array
    {
        $url = $this->mediaRepository->url((string)$media['storage_path'], (int)$media['id']);
        $pixelWidth  = $media['width'] === null ? null : (int)$media['width'];
        $pixelHeight = $media['height'] === null ? null : (int)$media['height'];
        $retina = (string)$media['kind'] === 'image'
            && preg_match('/@2x\.[a-z0-9]+$/D', (string)$media['storage_path']) === 1;

        return [
            'success'     => true,
            'action'      => 'media',
            'media_id'    => (int)$media['id'],
            'persistent_identity' => $this->mediaRepository->hasPersistentIdentity((int)$media['id']),
            'kind'        => (string)$media['kind'],
            'url'         => $url,
            'preview_url' => $url,
            'name'        => (string)$media['original_name'],
            'width'       => $retina && $pixelWidth !== null ? max(1, (int)floor($pixelWidth / 2)) : $pixelWidth,
            'height'      => $retina && $pixelHeight !== null ? max(1, (int)floor($pixelHeight / 2)) : $pixelHeight,
            'pixel_width' => $pixelWidth,
            'pixel_height' => $pixelHeight,
            'retina'      => $retina,
        ];
    }

    /** @param array<int, array<string, mixed>> $media */
    private function purgeMedia(array $media, bool $strict): void
    {
        foreach ($media as $item) {
            try {
                $this->mediaCleaner->deleteUnused((int)$item['id']);
            } catch (\RuntimeException $runtimeException) {
                if ($strict) {
                    throw $runtimeException;
                }
            }
        }
    }

    private function safeReturnPath(string $path): string
    {
        if ($path === '' || !str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, "\n") || str_contains($path, "\r")) {
            return $this->blogUrlBuilder->main();
        }

        return $this->urlBuilder->rawLink($path);
    }

    /**
     * @template T
     * @param \Closure(): T $operation
     * @return T
     */
    private function mediaTransaction(\Closure $operation): mixed
    {
        // All uploads and renames take the database mutex before the name lock.
        // Retain the name lock through COMMIT or the final filesystem undo: a
        // concurrent upload must not occupy a name needed by a pending rollback.
        return $this->urlHistory->run(function () use ($operation): mixed {
            $releaseNames = $this->mediaStorage->lockNames();
            $this->pdo->afterCommit($releaseNames);
            $this->pdo->afterRollback($releaseNames);

            return $operation();
        });
    }

    /** @param \Closure(): bool $operation */
    private function transactional(\Closure $operation): bool
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT ' . self::SAVEPOINT);
        }

        try {
            $success = $operation();
            if ($success) {
                if ($ownsTransaction) {
                    $this->pdo->commit();
                } else {
                    $this->pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
                }

                return true;
            }

            if ($ownsTransaction) {
                $this->pdo->rollBack();
            } else {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
                $this->pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
            }

            return false;
        } catch (\Throwable $throwable) {
            if ($ownsTransaction) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } elseif ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
                $this->pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
            }

            throw $throwable;
        }
    }

    private function error(Request $request, string $message, int $status, bool $translate = true): Response
    {
        $message = $translate ? $this->translator->trans($message) : $message;
        if ($this->wantsJson($request)) {
            return $this->json(['success' => false, 'message' => $message], $status);
        }

        return new Response($message, $status, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse($payload, $status);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function wantsJson(Request $request): bool
    {
        return $request->isXmlHttpRequest()
            || str_contains($request->headers->get('Accept') ?? '', 'application/json');
    }
}
