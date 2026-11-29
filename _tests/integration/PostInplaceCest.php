<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace integration;

use Register\Content\ContentIdAllocator;
use Psr\Cache\CacheItemPoolInterface;
use Register\Ai\AiClient;
use Register\Ai\AiSettings;
use Register\Comment\CommentRepository;
use Register\Comment\CommentSchema;
use Register\Content\ContentId;
use Register\Content\ContentMediaSchema;
use Register\Content\ContentSchema;
use Register\Content\ContentTagSchema;
use Register\Content\ContentType;
use Register\Content\ContentViewSchema;
use Register\Content\TagRepository;
use Register\Core\HttpClient\HttpClient;
use Register\Core\HttpClient\HttpResponse;
use Register\Core\Http\SandboxedHtmlResponse;
use Register\Core\Model\UrlBuilder;
use Register\Core\Pdo\DbLayer;
use Register\Core\Template\PartialPageResponse;
use Register\Live\LiveUpdateRepository;
use Register\Module\Blog\Inplace\PostInplaceController;
use Register\Module\Blog\Inplace\PostMediaRepository;
use Register\Module\LinkHealth\Manifest;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

final class PostInplaceCest
{
    private const string ONE_PIXEL_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABAQAAAAA3bvkkAAAACklEQVR4AWNgAAAAAgABc3UBGAAAAABJRU5ErkJggg==';

    public function htmlBlockPreviewIsAuthorizedIsolatedAndDoesNotSaveThePost(\IntegrationTester $I): void
    {
        $dbLayer = $I->grabService(DbLayer::class);
        $id = $this->insertPost($dbLayer, 'html-preview', $this->userId($dbLayer, 'author'));
        $source = '<style>body{color:red}</style><!-- exact -->'
            . '<svg><circle r="5" /></svg><script>document.body.dataset.test="ok"</script>';
        $data = ['inplace_action' => 'html_preview', 'html_source' => $source,
            'html_preview_key' => '0123456789abcdef', 'html_base' => 'https://localhost/html-preview',
            'html_backgroundColor' => 'rgb(39, 36, 31)', 'html_colorScheme' => 'dark'];
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $id, $data);
        $I->seeResponseCodeIs(Response::HTTP_FORBIDDEN);
        $I->login('author', 'author');
        $I->amOnPage('https://localhost/html-preview');
        $data['inplace_token'] = $I->grabAttributeFrom('.post-card[data-post-id="' . $id . '"] .post-inplace-edit-form input[name="inplace_token"]', 'value');
        $original = $this->contentRow($dbLayer, $id);
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $id, $data);
        $I->seeResponseCodeIs(Response::HTTP_OK);
        $I->assertStringContainsString($source, $I->grabResponse());
        $I->assertStringContainsString('&quot;backgroundColor&quot;:&quot;rgb(39, 36, 31)&quot;', $I->grabResponse());
        $I->assertStringContainsString('&quot;colorScheme&quot;:&quot;dark&quot;', $I->grabResponse());
        $I->seeHttpHeader('Content-Security-Policy', SandboxedHtmlResponse::POLICY);
        $I->seeHttpHeader('Cache-Control', 'no-store, private');
        $I->assertSame($original, $this->contentRow($dbLayer, $id));
        $data['inplace_token'] = 'invalid';
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $id, $data);
        $I->seeResponseCodeIs(Response::HTTP_UNPROCESSABLE_ENTITY);
        $I->assertSame($original, $this->contentRow($dbLayer, $id));
    }

    public function htmlBlockSourceAndSurroundingParagraphsAreSavedExactly(\IntegrationTester $I): void
    {
        $source = '<style>span{color:red}</style><!-- " & -->' . "\n" . '<svg><circle r="5" /></svg><script>example()</script>';
        $body = '<p>Before</p><div class="post-html-block" data-post-html-source="'
            . htmlspecialchars($source, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . $source . '</div><p>After</p>';
        $this->assertCreatedPostMetadata($I, 'HTML block preserves author source', $body, 'Before After');
    }

    public function imageDisplaySizeAndAltSurviveSavingAndReopening(\IntegrationTester $I): void
    {
        $db = $I->grabService(DbLayer::class);
        $id = $this->insertPost($db, 'image-display-size', $this->userId($db, 'author'));
        $I->login('author', 'author');
        $I->amOnPage('https://localhost/image-display-size');

        $token = $I->grabAttributeFrom('.post-card[data-post-id="' . $id . '"] input[name="inplace_token"]', 'value');
        $revision = 1;
        foreach ([[400, 250], [801, 501]] as [$width, $height]) {
            $body = '<p>Before image.</p><img src="/example.svg" width="' . $width . '" height="' . $height
                . '" alt="A description that remains editable"><p>After image.</p>';
            $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $id, [
                'inplace_action' => 'edit', 'inplace_token' => $token, 'revision' => (string)$revision,
                'title' => 'Image display size', 'body' => $body, 'tags' => '',
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $I->assertSame($body, $this->contentRow($db, $id)['body']);
            $I->amOnPage('https://localhost/image-display-size');
            $I->seeElement('.post-card[data-post-id="' . $id . '"] img[width="' . $width . '"][height="' . $height . '"]');
            $I->seeElement('img[alt="A description that remains editable"]');
            ++$revision;
        }
    }

    public function imageDimensionCompletionPreservesAuthorHtmlAndJavascript(\IntegrationTester $I): void
    {
        $I->login('author', 'author');
        $I->amOnPage('https://localhost/');

        $token = (string)$I->grabAttributeFrom('.post-create-template input[name="inplace_token"]', 'value');
        $temporary = $this->temporaryFile((string)base64_decode(self::ONE_PIXEL_PNG, true));
        $storedFile = null;
        try {
            $I->sendPost('https://localhost/_inplace/post/new', [
                'inplace_action' => 'media', 'inplace_token' => $token,
                'media_width' => '1', 'media_height' => '1', 'media_display_width' => '1', 'media_display_height' => '1',
            ], ['media' => new UploadedFile($temporary, 'image.png', 'image/png', null, true)]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $upload = $I->grabJson();
            $I->assertIsArray($upload);
            $storedFile = $this->storedMediaPath($upload['url']);
            $image = "<img src='" . $upload['url'] . "' data-post-media-id='" . $upload['media_id']
                . "' data-post-media-identity='1' alt='Example'>";
            $source = '<script>const example = "' . $image . '";</script><div>' . $image . '</div>';
            $block = '<div class="post-html-block" data-post-html-source="'
                . htmlspecialchars($source, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . $source . '</div>';
            $body = '<p>Before.</p><!-- ' . $image . ' -->' . $block . $image . '<p>After.</p>';
            $I->sendAjaxPostRequest('https://localhost/_inplace/post/new', [
                'inplace_action' => 'create', 'inplace_token' => $token,
                'request_id' => 'html-dimension-source-regression', 'title' => 'Author image source',
                'body' => $body, 'tags' => '', 'uploaded_media_ids' => (string)$upload['media_id'],
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $post = $I->grabJson();
            $I->assertIsArray($post);
            $expected = '<p>Before.</p><!-- ' . $image . ' -->' . $block
                . substr($image, 0, -1) . ' width="1" height="1"><p>After.</p>';
            $db = $I->grabService(DbLayer::class);
            $I->assertSame($expected, $db->select('body')->from(ContentSchema::TABLE_NAME)
                ->where('id = :id')->setParameter('id', $post['id'])->execute()->result());
            $I->assertStringContainsString($source, $post['body_html']);
            $I->assertFileExists($storedFile);
        } finally {
            foreach ([$temporary, $storedFile] as $file) {
                if ($file !== null && is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function generatedMetadataPreservesLiteralTextAndJoiningCharacters(\IntegrationTester $I): void
    {
        $text = "Use <widget> &lt;example&gt; 👩🏽‍💻 می\u{200C}روم. 20\u{2060}°C.";
        $this->assertCreatedPostMetadata($I, 'Literal text in publication metadata',
            '<p>' . htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>', $text);
    }

    public function absoluteSameOriginImageCopiedFromPublishedPostCanBeSaved(\IntegrationTester $I): void
    {
        $origin = 'https://localhost';
        $I->login('author', 'author');
        $I->amOnPage($origin . '/');

        $token = (string)$I->grabAttributeFrom('.post-create-template input[name="inplace_token"]', 'value');
        $temporary = $this->temporaryFile((string)base64_decode(self::ONE_PIXEL_PNG, true));
        $storedFile = null;
        try {
            $I->sendPost($origin . '/_inplace/post/new', [
                'inplace_action' => 'media', 'inplace_token' => $token,
                'media_width' => '1', 'media_height' => '1', 'media_display_width' => '1', 'media_display_height' => '1',
            ], ['media' => new UploadedFile($temporary, 'copied-image.png', 'image/png', null, true)]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $upload = $I->grabJson();
            $I->assertIsArray($upload);
            $storedFile = $this->storedMediaPath((string)$upload['url']);
            $mediaId = (int)$upload['media_id'];
            $image = '<img src="' . $upload['url'] . '" data-post-media-id="' . $mediaId
                . '" data-post-media-identity="1" alt="Published image">';
            $I->sendAjaxPostRequest($origin . '/_inplace/post/new', [
                'inplace_action' => 'create', 'inplace_token' => $token,
                'request_id' => 'published-relative-media-regression', 'title' => 'Original image post',
                'body' => $image, 'uploaded_media_ids' => (string)$mediaId,
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);

            // Use the real container's canonical site origin, including its
            // configured base_url, rather than injecting a custom repository.
            $absoluteSource = $I->grabService(UrlBuilder::class)->rawAbsLink((string)$upload['url']);
            $copied = str_replace((string)$upload['url'], $absoluteSource, $image);
            $I->sendAjaxPostRequest($origin . '/_inplace/post/new', [
                'inplace_action' => 'create', 'inplace_token' => $token,
                'request_id' => 'copied-absolute-media-regression', 'title' => 'Copied image post',
                'body' => $copied,
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $post = $I->grabJson();
            $I->assertIsArray($post);
            $expected = substr($copied, 0, -1) . ' width="1" height="1">';
            $db = $I->grabService(DbLayer::class);
            $I->assertSame($expected, $db->select('body')->from(ContentSchema::TABLE_NAME)
                ->where('id = :id')->setParameter('id', $post['id'])->execute()->result());
            $registry = $I->grabService(PostMediaRepository::class);
            $I->assertSame(2, (int)$registry->find($mediaId)['usage_count']);
            $I->assertFileExists($storedFile);

            $I->sendAjaxPostRequest($origin . '/_inplace/post/' . $post['id'], [
                'inplace_action' => 'edit', 'inplace_token' => $post['token'], 'revision' => '1',
                'title' => 'Copied image post',
                'body' => str_replace($absoluteSource, 'https://foreign.test' . $upload['url'], $expected),
            ]);
            $I->seeResponseCodeIs(Response::HTTP_CONFLICT);
            $I->assertSame($expected, $db->select('body')->from(ContentSchema::TABLE_NAME)
                ->where('id = :id')->setParameter('id', $post['id'])->execute()->result());
            $I->assertSame(2, (int)$registry->find($mediaId)['usage_count']);
        } finally {
            foreach ([$temporary, $storedFile] as $file) {
                if ($file !== null && is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function generatedMetadataRespectsHtmlStructure(\IntegrationTester $I): void
    {
        $this->assertCreatedPostMetadata($I, 'HTML structure in publication metadata',
            '<p title="left > right">Intro.</p><template>outer<template>inner</template>hidden tail</template>'
            . '<!-- <cut /> --><p title="<cut>">Visible ending.</p><CUT /><p>After real cut.</p>',
            'Intro. Visible ending.');
    }

    private function assertCreatedPostMetadata(\IntegrationTester $I, string $title, string $body, string $text): void
    {
        $html = htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $I->login('author', 'author');
        $I->amOnPage('https://localhost/');

        $token = (string)$I->grabAttributeFrom(
            '.site-header-shell .post-create-template input[name="inplace_token"]',
            'value',
        );
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/new', [
            'inplace_action' => 'create',
            'inplace_token' => $token,
            'revision' => '0',
            'title' => $title,
            'body' => $body,
            'tags' => '',
            'published_at' => (string)(time() - 60),
        ]);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $payload = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $stored = $dbLayer->select('body, excerpt, meta_description')->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', (int)$payload['id'])->execute()->fetchAssoc();
        $I->assertIsArray($stored);
        $I->assertSame($body, $stored['body']);
        $I->assertSame($html, $stored['excerpt']);
        $I->assertSame($text, $stored['meta_description']);
        $I->amOnPage('https://localhost' . $payload['url']);
        $I->seeResponseCodeIs(Response::HTTP_OK);
        $I->assertSame($text, $I->grabAttributeFrom('meta[name="description"]', 'content'));
        $I->assertSame($text, $I->grabAttributeFrom('meta[property="og:description"]', 'content'));
        $I->assertSame($text, $I->grabAttributeFrom('meta[name="twitter:description"]', 'content'));
    }

    public function showsToolsOnlyForAnAuthorizedPostEditor(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer  = $I->grabService(DbLayer::class);
        $authorId = $this->userId($dbLayer, 'author');
        $adminId  = $this->userId($dbLayer, 'admin');
        $ownId    = $this->insertPost($dbLayer, 'author-post', $authorId);
        $otherId  = $this->insertPost($dbLayer, 'admin-post', $adminId);

        $I->amOnPage('https://localhost/author-post');
        $I->dontSeeElement('.post-card[data-post-id="' . $ownId . '"] .post-inplace-tools');
        $I->dontSeeElement('#post-editor-resources');
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $ownId, [
            'inplace_action' => 'edit',
            'inplace_token'  => str_repeat('0', 64),
            'revision'       => '1',
            'title'          => 'Forbidden edit',
            'body'           => '<p>Forbidden</p>',
        ]);
        $I->seeResponseCodeIs(Response::HTTP_FORBIDDEN);

        $I->login('author', 'author');
        $I->amOnPage('https://localhost/author-post');
        $I->seeElement('.site-header-tools .post-create-start[data-editor-shortcut="create"]');
        $I->dontSeeElement('.site-header-edit-start');
        $I->dontSeeElement('.site-header-inplace-form');
        $I->dontSeeElement('[data-site-header-title]');
        $I->seeElement('.post-card[data-post-id="' . $ownId . '"] > .post-inplace-tools');
        $I->seeElement('.post-inplace-tools .post-tools-menu-toggle[aria-expanded="false"]');
        $I->seeElement('.post-inplace-tools .post-tools-overflow .post-edit-start');
        $I->seeElement('.post-inplace-tools .post-tools-overflow .post-delete-start');
        $I->seeElement('.post-inplace-tools .post-edit-save[hidden]');
        $I->seeElement('.post-inplace-tools .post-edit-cancel[hidden]');
        $I->seeElement('.post-inplace-edit-form[hidden] input[type="hidden"][name="title"]');
        $I->seeElement('.post-inplace-edit-form[hidden] textarea[name="body"][hidden]');
        $I->seeElement('.post-inplace-edit-form[hidden] input[type="hidden"][name="tags"]');
        $I->seeElement('.post.head [data-post-inplace-title]');
        $I->seeElement('.post.body[data-post-inplace-body]');

        $config = json_decode((string)$I->grabAttributeFrom('#post-editor-resources', 'data-config'), true, flags: JSON_THROW_ON_ERROR);
        $I->assertSame('Add a caption…', $config['mediaCaptionPlaceholder']);
        $I->assertSame('/_inplace/tags', $config['tagSuggestionsUrl']);
        $I->dontSeeElement('.post-card[data-edit-error]');
        $I->dontSeeElement('.post-card template');
        $I->seeElement('.post.foot .post-foot-tags.is-empty [data-post-inplace-tags-values]');
        $I->dontSeeElement('.post-inplace-html-editor');
        $I->seeElement('dialog.post-delete-confirmation[hidden][aria-modal="true"]');
        $I->seeElement('template.post-editor-context-menu-template');
        $I->seeElement('.post-editor-context-menu-template [data-context-selection-only]');
        $I->seeElement('.post-editor-context-menu-template [data-context-caret-only]');
        $I->seeElement('.post-editor-context-menu-template [data-context-image-only]');
        $I->seeElement('.post-editor-context-menu-template [data-context-action="media"]');
        $I->seeElement('.post-editor-context-menu-template [data-context-action="open-link"]');
        $I->seeElement('.post-editor-context-menu-template [data-context-action="inline-code"]');
        $I->seeElement('.post-editor-context-menu-template .post-editor-image-panel[hidden]');
        $I->seeElement('.post-editor-context-menu-template [data-context-image-alt-input]');
        $I->seeElement('.post-editor-image-panel [data-context-action="open-link"]');
        $I->seeElement('.post-editor-image-panel [data-context-action="edit-image-caption"]');
        $I->seeElement('template.post-image-caption-toolbar-template');
        $I->seeElement('.post-image-caption-toolbar-template [data-caption-action="commit"]');
        $I->seeElement('.post-image-caption-toolbar-template [data-caption-action="cancel"]');
        $I->seeElement('.post-image-caption-toolbar-template [data-caption-font="serif"]');
        $I->seeElement('.post-image-caption-toolbar-template [data-caption-background="accent"]');
        $I->seeElement('template.post-discard-changes-template');
        $I->seeElement('.post-discard-changes-template [data-discard-changes-action="discard"]');
        $I->seeElement('.post-discard-changes-template [data-discard-changes-action="continue"]');
        $I->seeElement('template.post-recovery-discard-template');
        $I->seeElement('.post-recovery-discard-template [data-recovery-discard-action="confirm"]');
        $I->seeElement('.post-recovery-discard-template [data-recovery-discard-action="cancel"]');
        $I->dontSeeElement('.post-editor-context-menu-template [data-context-ai-action]');
        $I->seeElement('script[src^="/_assets/register/post-inplace.js?v="]');
        $I->dontSeeElement('script[src*="image-optimizer"]');
        $I->dontSeeElement('link[href*="image-optimizer"]');

        $selector = '.post-card[data-post-id="' . $ownId . '"] > .post-inplace-edit-form';
        $token    = (string)$I->grabAttributeFrom($selector . ' input[name="inplace_token"]', 'value');
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $ownId, [
            'inplace_action' => 'ai',
            'inplace_token'  => $token,
            'ai_action'      => 'proofread',
            'title'          => 'Author post',
            'text'           => '<p>Text to check.</p>',
        ]);
        $I->seeResponseCodeIs(Response::HTTP_CONFLICT);
        $I->assertStringContainsString('AI assistant is not configured', $I->grabResponse());

        $I->amOnPage('https://localhost/admin-post');
        $I->dontSeeElement('.post-card[data-post-id="' . $otherId . '"] .post-inplace-tools');
    }

    public function sharesEditorResourcesAcrossPostsAndPartialNavigation(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $authorId = $this->userId($dbLayer, 'author');
        $firstId = $this->insertPost($dbLayer, 'shared-editor-first', $authorId);
        $secondId = $this->insertPost($dbLayer, 'shared-editor-second', $authorId);
        $I->login('author', 'author');
        $I->amOnPage('https://localhost/');

        foreach (['#post-editor-resources', 'template.post-editor-context-menu-template',
            'template.post-image-caption-toolbar-template', 'template.post-discard-changes-template',
            'template.post-recovery-discard-template'] as $selector) {
            $I->assertCount(1, $I->grabMultiple($selector));
        }

        $I->dontSeeElement('.post-card[data-edit-error]');
        $I->dontSeeElement('.post-card template');
        $I->seeElement('.post-create-template .post-card[data-post-creating]');

        $tokens = [];
        foreach ([$firstId, $secondId] as $postId) {
            $form = '.post-card[data-post-id="' . $postId . '"] > .post-inplace-edit-form';
            $I->assertSame('/_inplace/post/' . $postId, $I->grabAttributeFrom($form, 'action'));
            $tokens[] = $I->grabAttributeFrom($form . ' input[name="inplace_token"]', 'value');
        }

        $I->assertNotEmpty($tokens[0]);
        $I->assertNotSame($tokens[0], $tokens[1]);

        $I->sendRequestWithHeaders('https://localhost/shared-editor-first', [
            'Accept' => PartialPageResponse::RESPONSE_CONTENT_TYPE,
            PartialPageResponse::REQUEST_HEADER => 'partial',
        ]);
        $I->seeResponseCodeIs(Response::HTTP_OK);
        $I->assertSame('partial', $I->grabHttpHeader(PartialPageResponse::REQUEST_HEADER));

        $payload = $I->grabJson();
        $fragment = $payload['fragment'] ?? '';
        $I->assertSame(1, substr_count($fragment, 'id="post-editor-resources"'));
        $I->assertStringNotContainsString('<script', $fragment);
        $I->assertStringNotContainsString('data-edit-error=', $fragment);

        /** @var LiveUpdateRepository $updates */
        $updates = $I->grabService(LiveUpdateRepository::class);
        $cursor = $updates->currentCursor();
        $updates->publishContent(ContentId::post($secondId));
        $I->amOnPage('https://localhost/_live?' . http_build_query([
            'cursor' => $cursor,
            'region' => ['posts:0'],
        ]));
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $live = $I->grabJson();
        $fragment = $live['patches']['posts:0'] ?? '';
        $I->assertStringContainsString('post-inplace-edit-form', $fragment);
        $I->assertStringNotContainsString('post-editor-resources', $fragment);
        $I->assertStringNotContainsString('post-editor-context-menu-template', $fragment);
        $I->assertStringNotContainsString('data-edit-error=', $fragment);
    }

    public function suggestsExistingTagsToAuthorizedEditors(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $this->insertTag($dbLayer);

        $I->amOnPage('https://localhost/_inplace/tags');
        $I->seeResponseCodeIs(Response::HTTP_FORBIDDEN);

        $I->login('author', 'author');
        $I->amOnPage('https://localhost/_inplace/tags');
        $I->seeResponseCodeIs(Response::HTTP_OK);
        $I->assertStringContainsString('no-store', (string)$I->grabHttpHeader('Cache-Control'));

        $payload = $I->grabJson();
        $I->assertIsArray($payload);
        $I->assertSame(true, $payload['success'] ?? null);

        $tags = $payload['tags'] ?? null;
        $I->assertIsArray($tags);
        $I->assertContains('Inplace tag', $tags);
    }

    public function proofreadsSelectedTextAndRejectsAnEchoOfThePrompt(\IntegrationTester $I): void
    {
        $db = $I->grabService(DbLayer::class);
        $id = $this->insertPost($db, 'walk-notes', $this->userId($db, 'author'));
        $I->setConfigValue(AiSettings::PROVIDER_CONFIG_KEY, AiSettings::PROVIDER_GEMINI);
        $I->setConfigValue(AiSettings::API_KEY_CONFIG_KEY, 'fixture-key');

        $title = 'Заметки о прогулке';
        $source = 'Я читтаю карту.';
        $responses = [
            "---\n\n**Title:**  \n$title\n\n**Source:**  \nТы читаешь карту.\n\n**End Source:**",
            '{"text":"Я читаю карту."}',
        ];
        $originalClient = $I->grabService(AiClient::class);
        $I->replaceService(AiClient::class, new AiClient(
            $I->grabService(HttpClient::class),
            $I->grabService(AiSettings::class),
            $I->grabService('ai_token_cache'),
            static function () use (&$responses): HttpResponse {
                return new HttpResponse(statusCode: 200, content: json_encode([
                    'candidates' => [['content' => ['parts' => [['text' => array_shift($responses)]]]]],
                ], JSON_THROW_ON_ERROR));
            },
        ), [PostInplaceController::class]);
        try {
            $I->login('author', 'author');
            $I->setConfigValue('REGISTER_LANGUAGE', 'Russian');
            $I->amOnPage('https://localhost/walk-notes');
            $data = [
                'inplace_action' => 'ai',
                'inplace_token' => $I->grabAttributeFrom('.post-card[data-post-id="' . $id . '"] input[name="inplace_token"]', 'value'),
                'ai_action' => 'proofread',
                'title' => $title,
                'text' => $source,
            ];
            $url = 'https://localhost/_inplace/post/' . $id;
            $I->sendAjaxPostRequest($url, $data);
            $I->seeResponseCodeIs(Response::HTTP_BAD_GATEWAY);
            $json = $I->grabJson();
            $I->assertIsArray($json);
            $I->assertFalse($json['success']);
            $I->assertArrayNotHasKey('result', $json);
            $I->assertSame('ИИ вернул некорректную правку. Повторите проверку орфографии.', $json['message']);

            $I->sendAjaxPostRequest($url, $data);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $retry = $I->grabJson();
            $I->assertIsArray($retry);
            $I->assertSame('Я читаю карту.', $retry['result']);
        } finally {
            $I->replaceService(AiClient::class, $originalClient, [PostInplaceController::class]);
        }
    }

    public function exposesAutomaticImageAltOnlyWhenACompatibleAiIsConfigured(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $postId = $this->insertPost($dbLayer, 'automatic-image-alt', $this->userId($dbLayer, 'author'));
        $I->setConfigValue(AiSettings::PROVIDER_CONFIG_KEY, AiSettings::PROVIDER_GEMINI);
        $I->setConfigValue(AiSettings::API_KEY_CONFIG_KEY, 'test-gemini-key');
        $I->setConfigValue(AiSettings::MODEL_CONFIG_KEY, 'gemini-3.5-flash-lite');
        $I->setConfigValue(AiSettings::AUTO_ALT_CONFIG_KEY, '1');

        $httpClient = $I->grabService(HttpClient::class);
        $settings = $I->grabService(AiSettings::class);
        $tokenCache = $I->grabService('ai_token_cache');
        $I->assertInstanceOf(HttpClient::class, $httpClient);
        $I->assertInstanceOf(AiSettings::class, $settings);
        $I->assertInstanceOf(CacheItemPoolInterface::class, $tokenCache);

        $aiRequests = [];
        $originalAiClient = $I->grabService(AiClient::class);
        $I->assertInstanceOf(AiClient::class, $originalAiClient);
        $I->replaceService(AiClient::class, new AiClient(
            $httpClient,
            $settings,
            $tokenCache,
            static function (
                string $method,
                string $url,
                array $headers,
                ?string $body,
                array $options,
            ) use (&$aiRequests): HttpResponse {
                $aiRequests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body, 'options' => $options];

                return new HttpResponse(
                    statusCode: Response::HTTP_OK,
                    content: '{"candidates":[{"content":{"parts":[{"text":"Скриншот заголовков HTTP-запроса"}]}}]}',
                );
            },
        ), [PostInplaceController::class]);
        try {
            $I->login('author', 'author');
            $I->amOnPage('https://localhost/automatic-image-alt');
            $card = '.post-card[data-post-id="' . $postId . '"]';
            $config = json_decode((string)$I->grabAttributeFrom('#post-editor-resources', 'data-config'), true, flags: JSON_THROW_ON_ERROR);
            $I->assertTrue($config['aiAltEnabled']);
            $I->seeElement('#post-editor-resources [data-context-action="generate-image-alt"]');
            $I->assertStringNotContainsString('test-gemini-key', $I->grabResponse());

            $form = $card . ' > .post-inplace-edit-form';
            $token = (string)$I->grabAttributeFrom($form . ' input[name="inplace_token"]', 'value');
            $imageData = base64_decode(self::ONE_PIXEL_PNG, true);
            $I->assertIsString($imageData);
            $validImage = $this->temporaryFile($imageData);
            try {
                $I->sendPost(
                    'https://localhost/_inplace/post/' . $postId,
                    [
                        'inplace_action' => 'ai_alt',
                        'inplace_token'  => $token,
                        'title'          => 'Automatic image alt',
                        'text'           => 'Post context.',
                    ],
                    ['image_alt_source' => new UploadedFile($validImage, 'image-alt.png', 'image/png', null, true)],
                );
                $I->seeResponseCodeIs(Response::HTTP_OK);
                $I->assertSame([
                    'success' => true,
                    'action' => 'ai_alt',
                    'result' => 'Скриншот заголовков HTTP-запроса',
                ], $I->grabJson());
                $I->assertCount(1, $aiRequests);
                $I->assertStringContainsString(base64_encode($imageData), (string)$aiRequests[0]['body']);
                $I->assertStringContainsString(
                    'Write the answer in English.',
                    (string)$aiRequests[0]['body'],
                );
            } finally {
                if (is_file($validImage)) {
                    unlink($validImage);
                }
            }

            $invalidImage = $this->temporaryFile('Not an image.');
            try {
                $I->sendPost(
                    'https://localhost/_inplace/post/' . $postId,
                    [
                        'inplace_action' => 'ai_alt',
                        'inplace_token'  => $token,
                        'title'          => 'Automatic image alt',
                        'text'           => 'Post context.',
                    ],
                    ['image_alt_source' => new UploadedFile($invalidImage, 'image-alt.png', 'image/png', null, true)],
                );
                $I->seeResponseCodeIs(Response::HTTP_UNPROCESSABLE_ENTITY);
                $I->assertStringContainsString('image preview for AI is invalid', $I->grabResponse());
            } finally {
                if (is_file($invalidImage)) {
                    unlink($invalidImage);
                }
            }

            $I->setConfigValue(AiSettings::AUTO_ALT_CONFIG_KEY, '0');
            $I->amOnPage('https://localhost/automatic-image-alt');
            $config = json_decode((string)$I->grabAttributeFrom('#post-editor-resources', 'data-config'), true, flags: JSON_THROW_ON_ERROR);
            $I->assertFalse($config['aiAltEnabled']);
            $I->dontSeeElement('#post-editor-resources [data-context-action="generate-image-alt"]');
        } finally {
            $I->replaceService(AiClient::class, $originalAiClient, [PostInplaceController::class]);
        }
    }

    public function editsAPostAndRejectsAStaleRevision(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        /** @var LiveUpdateRepository $updates */
        $updates = $I->grabService(LiveUpdateRepository::class);
        /** @var TagRepository $tags */
        $tags      = $I->grabService(TagRepository::class);
        $postId    = $this->insertPost($dbLayer, 'editable-post', $this->userId($dbLayer, 'admin'));
        $contentId = ContentId::post($postId);
        $tags->replace($contentId, [$this->insertTag($dbLayer)]);

        $I->login('admin', 'admin');
        $I->amOnPage('https://localhost/editable-post');

        $selector = '.post-card[data-post-id="' . $postId . '"] > .post-inplace-edit-form';
        $token    = (string)$I->grabAttributeFrom($selector . ' input[name="inplace_token"]', 'value');
        $I->assertSame('Inplace tag', $I->grabAttributeFrom($selector . ' input[name="tags"]', 'value'));
        $cursor   = $updates->currentCursor();
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
            'inplace_action' => 'edit',
            'inplace_token'  => $token,
            'revision'       => '1',
            'title'          => 'Must not be truncated',
            'body'           => '<div class="post-picture post-media-picture">'
                . '<img src="/photo.jpg" alt="Fixture">'
                . '<span style="color: inherit; font-size: 1em">Text accidentally nested in image</span>'
                . '<div class="post-caption"></div></div>',
            'tags'           => 'Inplace tag',
        ]);
        $I->seeResponseCodeIs(Response::HTTP_UNPROCESSABLE_ENTITY);
        $I->assertStringContainsString('Nothing was saved', $I->grabResponse());

        $unchanged = $dbLayer
            ->select('title, body, revision')
            ->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $postId)
            ->execute()
            ->fetchAssoc()
        ;
        $I->assertIsArray($unchanged);
        $I->assertSame('Editable post', $unchanged['title']);
        $I->assertSame('<p>Original body</p>', $unchanged['body']);
        $I->assertSame(1, (int)$unchanged['revision']);

        $editedBody = '<p>Updated <strong>without a reload</strong> and <tt>a - b...</tt>.</p>'
            . '<div class="post-picture post-media-picture">'
            . '<span class="post-media-overlay" data-post-media-overlay="" role="figure">'
            . '<a class="post-media-image-link" href="/full-size"><img src="/photo.jpg" alt="A useful alt"></a>'
            . '<span class="post-media-overlay-caption" data-caption-font="serif" '
            . 'data-caption-background="accent">Caption over the image</span>'
            . '</span>'
            . '<div class="post-caption">Small caption</div></div>';

        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
            'inplace_action' => 'edit',
            'inplace_token'  => $token,
            'revision'       => '1',
            'return_to'      => '/editable-post',
            'title'          => 'Edited in place',
            'body'           => $editedBody,
            'tags'           => 'Inplace tag, Fresh tag, fresh TAG',
        ]);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $payload = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertIsArray($payload);
        $I->assertTrue($payload['success']);
        $I->assertSame('edit', $payload['action']);
        $I->assertSame(2, $payload['revision']);
        $I->assertSame($updates->currentCursor(), $payload['live_cursor']);
        $I->assertGreaterThan($cursor, $payload['live_cursor']);
        $I->assertStringContainsString('data-post-inplace-body', $payload['body_html']);
        $I->assertStringContainsString('<strong>without a reload</strong>', $payload['body_html']);
        $I->assertStringContainsString('<tt>a - b...</tt>', $payload['body_html']);
        $I->assertStringContainsString('post-media-overlay-caption', $payload['body_html']);
        $I->assertStringContainsString('alt="A useful alt"', $payload['body_html']);
        $I->assertStringContainsString('data-caption-font="serif"', $payload['body_html']);
        $I->assertStringContainsString('data-caption-background="accent"', $payload['body_html']);
        $I->assertStringContainsString('post-media-picture', $payload['body_html']);
        $I->assertStringContainsString('<div class="post-caption">Small caption</div>', $payload['body_html']);
        $I->assertStringNotContainsString('post-caption post-media-overlay-caption', $payload['body_html']);
        $I->assertSame(['Inplace tag', 'Fresh tag'], array_column($payload['tags'], 'name'));
        $I->assertStringContainsString('Fresh%20tag', $payload['tags'][1]['url']);

        $stored = $dbLayer
            ->select('title, body, revision')
            ->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $postId)
            ->execute()
            ->fetchAssoc()
        ;
        $I->assertIsArray($stored);
        $I->assertSame('Edited in place', $stored['title']);
        $I->assertSame($editedBody, $stored['body']);
        $I->assertSame(2, (int)$stored['revision']);
        $I->assertSame(
            ['Inplace tag', 'Fresh tag'],
            array_column($tags->findForContent([$contentId])[(string)$contentId], 'name'),
        );
        $I->assertGreaterThan($cursor, $updates->currentCursor());

        $tagCursor = $updates->currentCursor();
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
            'inplace_action' => 'edit',
            'inplace_token'  => $token,
            'revision'       => '2',
            'title'          => 'Edited in place',
            'body'           => $editedBody,
            'tags'           => '',
        ]);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $tagPayload = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertSame(3, $tagPayload['revision']);
        $I->assertSame($updates->currentCursor(), $tagPayload['live_cursor']);
        $I->assertGreaterThan($tagCursor, $tagPayload['live_cursor']);
        $I->assertSame([], $tagPayload['tags']);
        $I->assertSame([], $tags->findForContent([$contentId])[(string)$contentId]);
        $I->assertGreaterThan($tagCursor, $updates->currentCursor());

        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
            'inplace_action' => 'edit',
            'inplace_token'  => $token,
            'revision'       => '2',
            'title'          => 'Overwrite from stale tab',
            'body'           => '<p>Stale text</p>',
            'tags'           => 'Orphan stale tag',
        ]);
        $I->seeResponseCodeIs(Response::HTTP_CONFLICT);
        $I->assertSame('Edited in place', $dbLayer
            ->select('title')
            ->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $postId)
            ->execute()
            ->result());
        $I->assertSame(0, (int)$dbLayer
            ->select('COUNT(*)')
            ->from('tags')
            ->where('name = :name')->setParameter('name', 'Orphan stale tag')
            ->execute()
            ->result());
    }

    public function uploadsDroppedImagesAndAudioForAnAuthorizedAuthor(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $publishedAt = (new \DateTimeImmutable('1991-01-30 12:00:00'))->getTimestamp();
        $postId  = $this->insertPost(
            $dbLayer,
            'media-post',
            $this->userId($dbLayer, 'author'),
            $publishedAt,
        );

        $I->login('author', 'author');
        $I->amOnPage('https://localhost/media-post');

        $selector = '.post-card[data-post-id="' . $postId . '"] > .post-inplace-edit-form';
        $token    = (string)$I->grabAttributeFrom($selector . ' input[name="inplace_token"]', 'value');

        $png = $this->temporaryFile((string)base64_decode(self::ONE_PIXEL_PNG, true));
        $wav = $this->temporaryFile($this->wavContents());
        $txt = $this->temporaryFile('Not media.');
        $avif = $this->temporaryFile((string)hex2bin(
            '0000001c667479706176696600000000617669666d6966316d696132',
        ));
        $storedFiles = [];

        try {
            $I->sendPost(
                'https://localhost/_inplace/post/' . $postId,
                [
                    'inplace_action'      => 'media',
                    'inplace_token'       => $token,
                    'published_at'        => (string)$publishedAt,
                    'media_retina'        => '0',
                    'media_width'         => '1',
                    'media_height'        => '1',
                    'media_display_width' => '1',
                    'media_display_height' => '1',
                ],
                ['media' => new UploadedFile($png, 'optimized.png', 'image/png', null, true)],
            );
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $imagePayload = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
            $I->assertTrue($imagePayload['success']);
            $I->assertSame('media', $imagePayload['action']);
            $I->assertSame('image', $imagePayload['kind']);
            $I->assertSame('1991.01.30.png', $imagePayload['name']);
            $I->assertSame(1, $imagePayload['width']);
            $I->assertSame(1, $imagePayload['height']);
            $I->assertFalse($imagePayload['retina']);
            $I->assertSame('/_tests/_output/images/1991.01.30.png?media=' . $imagePayload['media_id'], $imagePayload['url']);
            $storedFiles[] = $this->storedMediaPath($imagePayload['url']);
            $I->assertFileExists($storedFiles[array_key_last($storedFiles)]);

            $I->sendPost(
                'https://localhost/_inplace/post/' . $postId,
                [
                    'inplace_action' => 'media',
                    'inplace_token'  => $token,
                    'published_at'   => (string)$publishedAt,
                ],
                ['media' => new UploadedFile($wav, 'dropped.wav', 'audio/wav', null, true)],
            );
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $audioPayload = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
            $I->assertTrue($audioPayload['success']);
            $I->assertSame('media', $audioPayload['action']);
            $I->assertSame('audio', $audioPayload['kind']);
            $I->assertSame('1991.01.30.1.wav', $audioPayload['name']);
            $I->assertSame('/_tests/_output/images/1991.01.30.1.wav?media=' . $audioPayload['media_id'], $audioPayload['url']);
            $storedFiles[] = $this->storedMediaPath($audioPayload['url']);
            $I->assertFileExists($storedFiles[array_key_last($storedFiles)]);

            $I->sendPost(
                'https://localhost/_inplace/post/' . $postId,
                [
                    'inplace_action' => 'media',
                    'inplace_token'  => $token,
                    'published_at'   => (string)$publishedAt,
                ],
                ['media' => new UploadedFile($avif, 'browser-source.avif', 'image/avif', null, true)],
            );
            $I->seeResponseCodeIs(Response::HTTP_UNSUPPORTED_MEDIA_TYPE);

            $I->sendPost(
                'https://localhost/_inplace/post/' . $postId,
                [
                    'inplace_action' => 'media',
                    'inplace_token'  => $token,
                    'published_at'   => (string)$publishedAt,
                ],
                ['media' => new UploadedFile($txt, 'dropped.txt', 'text/plain', null, true)],
            );
            $I->seeResponseCodeIs(Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
            $I->assertStringContainsString('Only image and audio files', $I->grabResponse());
        } finally {
            foreach ([$png, $wav, $txt, $avif, ...$storedFiles] as $filename) {
                if (is_file($filename)) {
                    unlink($filename);
                }
            }
        }
    }

    public function createsAPostInlineAndEditsItsPublicationDate(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        /** @var LiveUpdateRepository $updates */
        $updates = $I->grabService(LiveUpdateRepository::class);
        $authorId = $this->userId($dbLayer, 'author');

        $I->login('author', 'author');
        $I->amOnPage('https://localhost/');
        $I->seeElement('.site-header-tools .post-create-start[data-editor-shortcut="create"]');
        $I->seeElement('.site-header-shell .post-create-slot[data-post-create-slot][hidden]');
        $I->seeElement('.site-header-shell template.post-create-template');
        $I->seeElement('.post-create-template .post-card[data-post-creating]');
        $I->seeElement('.post-create-template .post-inplace-datetime[hidden]');
        $I->seeElement('.post-create-template .post-inplace-date-button[hidden]');

        $formSelector = '.site-header-shell .post-create-template .post-inplace-edit-form';
        $I->assertSame(
            '0',
            $I->grabAttributeFrom($formSelector . ' input[name="published_at"]', 'value'),
            'The dormant creation template must stay deterministic so it does not invalidate the page ETag.',
        );
        $token = (string)$I->grabAttributeFrom($formSelector . ' input[name="inplace_token"]', 'value');
        $publishedAt = time() - 3600;
        $cursor = $updates->currentCursor();
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/new', [
            'inplace_action' => 'create',
            'inplace_token'  => $token,
            'revision'       => '0',
            'title'          => 'Created on the public page',
            'body'           => '<p>Created directly in the feed.</p>',
            'tags'           => 'Public editor',
            'published_at'   => (string)$publishedAt,
        ]);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $payload = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertSame('create', $payload['action']);
        $I->assertGreaterThan(0, $payload['id']);
        $I->assertSame($updates->currentCursor(), $payload['live_cursor']);
        $I->assertGreaterThan($cursor, $payload['live_cursor']);
        $I->assertSame($publishedAt, $payload['published_at']);
        $I->assertStringStartsWith('/', $payload['url']);
        $I->assertArrayHasKey('foot_html', $payload);
        $I->assertStringContainsString('data-endpoint="/_reactions/post/' . $payload['id'] . '"', $payload['foot_html']);
        $I->assertStringContainsString('data-reaction="like"', $payload['foot_html']);
        $I->assertStringContainsString('href="' . $payload['url'] . '#add-comment"', $payload['foot_html']);
        $I->assertStringContainsString('data-post-inplace-tags-values', $payload['foot_html']);
        $I->assertStringContainsString('post-foot-views-count', $payload['foot_html']);
        $I->assertStringNotContainsString('register-deferred-', $payload['foot_html']);

        $postId = (int)$payload['id'];
        $stored = $dbLayer
            ->select('author_id, title, excerpt, body, meta_description, published, published_at, scheduled_at, revision')
            ->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $postId)
            ->execute()
            ->fetchAssoc()
        ;
        $I->assertIsArray($stored);
        $I->assertSame($authorId, (int)$stored['author_id']);
        $I->assertSame('Created on the public page', $stored['title']);
        $I->assertSame('Created directly in the feed.', $stored['excerpt']);
        $I->assertSame('<p>Created directly in the feed.</p>', $stored['body']);
        $I->assertSame('Created directly in the feed.', $stored['meta_description']);
        $I->assertSame($publishedAt, (int)$stored['published_at']);
        $I->assertSame(1, (int)$stored['published']);
        $I->assertSame(0, (int)$stored['scheduled_at']);
        $I->assertSame(1, (int)$stored['revision']);

        $dbLayer
            ->update(ContentSchema::TABLE_NAME)
            ->set('date_label', "'A custom date label'")
            ->where('id = :id')->setParameter('id', $postId)
            ->execute()
        ;
        $updatedAt = $publishedAt - 86400;
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
            'inplace_action' => 'edit',
            'inplace_token'  => $payload['token'],
            'revision'       => '1',
            'title'          => 'Created on the public page',
            'body'           => '<p>Created directly in the feed.</p>',
            'tags'           => 'Public editor',
            'published_at'   => (string)$updatedAt,
        ]);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $edited = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertSame('edit', $edited['action']);
        $I->assertSame(2, $edited['revision']);
        $I->assertSame($updatedAt, $edited['published_at']);
        $I->assertSame('', $dbLayer
            ->select('date_label')
            ->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $postId)
            ->execute()
            ->result());
    }

    public function recreatingADeletedPostAllocatesANewIdentity(\IntegrationTester $I): void
    {
        $I->login('admin', 'admin');
        $I->amOnPage('https://localhost/');

        $createToken = (string)$I->grabAttributeFrom(
            '.site-header-shell .post-create-template input[name="inplace_token"]', 'value',
        );
        $create = function () use ($I, $createToken): array {
            $I->sendAjaxPostRequest('https://localhost/_inplace/post/new', [
                'inplace_action' => 'create', 'inplace_token' => $createToken, 'revision' => '0',
                'title' => 'Content identity regression', 'body' => '<p>New content</p>',
                'tags' => '', 'published_at' => (string)(time() - 60),
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);

            return json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        };
        $first = $create();
        $oldId = (int)$first['id'];
        $I->amOnPage('https://localhost' . $first['url']);
        $selector = '.post-card[data-post-id="' . $oldId . '"] > .post-delete-confirmation';
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $oldId, [
            'inplace_action' => 'delete',
            'inplace_token' => $I->grabAttributeFrom($selector . ' input[name="inplace_token"]', 'value'),
            'revision' => '1',
        ]);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $second = $create();
        $newId = (int)$second['id'];
        $I->assertGreaterThan($oldId, $newId);
    }

    public function savesAnInlineDraftInExistingStorageAndPublishesItAtServerTime(\IntegrationTester $I): void
    {
        $dbLayer = $I->grabService(DbLayer::class);
        $I->login('author', 'author');
        $I->amOnPage('https://localhost/');

        $createToken = (string)$I->grabAttributeFrom(
            '.site-header-shell .post-create-template input[name="inplace_token"]', 'value',
        );
        $create = [
            'inplace_action' => 'create', 'inplace_token' => $createToken, 'revision' => '0',
            'request_id' => bin2hex(random_bytes(16)), 'publication' => 'draft', 'date_mode' => 'now',
            'title' => 'An inline server draft', 'body' => '<p>First draft text.</p>', 'tags' => 'draft-test',
            'published_at' => '1000000000',
        ];
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/new', $create);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $draft = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertTrue($draft['draft']);
        $I->assertFalse($draft['scheduled']);
        $I->assertSame('now', $draft['date_mode']);
        $I->assertStringNotContainsString('post-foot-views', $draft['foot_html']);

        $id = (int)$draft['id'];
        $stored = $this->contentRow($dbLayer, $id);
        $I->assertSame(0, (int)$stored['published']);
        $I->assertNull($stored['published_at']);
        $I->assertSame(0, (int)$stored['scheduled_at']);
        $create['published_at'] = '2000000000';
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/new', $create);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $replay = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertSame($id, $replay['id']);
        $I->assertTrue($replay['request_matched']);
        $I->assertTrue($replay['draft']);

        $edit = [
            'inplace_action' => 'edit', 'inplace_token' => $draft['token'], 'revision' => '1',
            'publication' => 'draft', 'date_mode' => 'now', 'published_at' => '1000000000',
            'title' => $draft['title'], 'body' => '<p>Second draft text.</p>', 'tags' => 'draft-test',
        ];
        $I->sendAjaxPostRequest('https://localhost' . $draft['action_url'], $edit);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $saved = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertSame(2, $saved['revision']);
        $I->assertTrue($saved['draft']);
        $I->assertNull($this->contentRow($dbLayer, $id)['published_at']);
        $I->amOnPage('https://localhost' . $draft['url']);
        $I->seeElement('.post-card.is-draft-preview[data-post-date-mode="now"]');
        $I->logout();
        $I->amOnPage('https://localhost' . $draft['url']);
        $I->seeResponseCodeIs(Response::HTTP_NOT_FOUND);
        $I->dontSee('Second draft text.');

        $I->login('author', 'author');
        $edit['revision'] = '2';
        $I->amOnPage('https://localhost' . $draft['url']);
        $edit['inplace_token'] = (string)$I->grabAttributeFrom('.post-card[data-post-id="' . $id . '"] > .post-inplace-edit-form input[name="inplace_token"]', 'value');
        $edit['publication'] = 'publish';
        $before = time();
        $I->sendAjaxPostRequest('https://localhost' . $draft['action_url'], $edit);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $published = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertFalse($published['draft']);
        $I->assertGreaterOrEquals($before, $published['published_at']);
        $I->assertLessOrEquals(time(), $published['published_at']);
        $I->assertSame(1, (int)$this->contentRow($dbLayer, $id)['published']);
        // Retry after the committed time is in the past: retain that time and revision.
        $committedAt = $published['published_at'] - 5;
        $dbLayer->update(ContentSchema::TABLE_NAME)->set('published_at', ':time')->setParameter('time', $committedAt)
            ->where('id = :id')->setParameter('id', $id)->execute();
        $I->sendAjaxPostRequest('https://localhost' . $draft['action_url'], $edit);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $retried = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertSame($committedAt, $retried['published_at']);
        $I->assertSame($published['revision'], $retried['revision']);
        $I->logout();
        $I->amOnPage('https://localhost' . $draft['url']);
        $I->seeResponseCodeIs(Response::HTTP_OK);
        $I->see('Second draft text.');
    }

    public function keepsAManualDraftDateUntilAnExplicitPublish(\IntegrationTester $I): void
    {
        $dbLayer = $I->grabService(DbLayer::class);
        $I->login('author', 'author');
        $I->amOnPage('https://localhost/');

        $chosen = time() + 3600;
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/new', [
            'inplace_action' => 'create', 'revision' => '0',
            'inplace_token' => $I->grabAttributeFrom('.site-header-shell .post-create-template input[name="inplace_token"]', 'value'),
            'publication' => 'draft', 'date_mode' => 'fixed', 'published_at' => (string)$chosen,
            'title' => 'A manually dated draft', 'body' => '<p>Keep this private.</p>', 'tags' => '',
        ]);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $draft = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertTrue($draft['draft']);
        $I->assertFalse($draft['scheduled']);
        $I->assertSame($chosen, (int)$this->contentRow($dbLayer, $draft['id'])['published_at']);
        $I->amOnPage('https://localhost' . $draft['url']);
        $I->seeElement('.post-card.is-draft-preview[data-post-date-mode="fixed"]');
        $I->sendAjaxPostRequest('https://localhost' . $draft['action_url'], [
            'inplace_action' => 'edit', 'inplace_token' => $draft['token'], 'revision' => '1',
            'publication' => 'publish', 'date_mode' => 'fixed', 'published_at' => (string)$chosen,
            'title' => $draft['title'], 'body' => '<p>Keep this private.</p>', 'tags' => '',
        ]);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $scheduled = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertFalse($scheduled['draft']);
        $I->assertTrue($scheduled['scheduled']);

        $row = $this->contentRow($dbLayer, $draft['id']);
        $I->assertSame(0, (int)$row['published']);
        $I->assertSame($chosen, (int)$row['scheduled_at']);
        $I->assertNull($row['published_at']);
    }

    public function schedulesAFuturePostAndLetsItsAuthorPublishItImmediately(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $authorId = $this->userId($dbLayer, 'author');

        $I->login('author', 'author');
        $I->amOnPage('https://localhost/');

        $form = '.site-header-shell .post-create-template .post-inplace-edit-form';
        $futureAt = time() + 3600;
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/new', [
            'inplace_action' => 'create',
            'inplace_token'  => (string)$I->grabAttributeFrom($form . ' input[name="inplace_token"]', 'value'),
            'revision'       => '0',
            'title'          => 'Future inline post',
            'body'           => '<p>Not public yet.</p>',
            'tags'           => '',
            'published_at'   => (string)$futureAt,
        ]);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $created = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertTrue($created['scheduled']);
        $I->assertSame('Post scheduled', $created['message']);
        $I->assertArrayHasKey('foot_html', $created);
        $I->assertStringNotContainsString('data-register-reactions', $created['foot_html']);
        $I->assertStringNotContainsString('post-foot-comments', $created['foot_html']);
        $I->assertStringNotContainsString('post-foot-views', $created['foot_html']);

        $postId = (int)$created['id'];
        $stored = $dbLayer
            ->select('author_id, published, published_at, scheduled_at, revision')
            ->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $postId)
            ->execute()
            ->fetchAssoc();
        $I->assertIsArray($stored);
        $I->assertSame($authorId, (int)$stored['author_id']);
        $I->assertSame(0, (int)$stored['published']);
        $I->assertNull($stored['published_at']);
        $I->assertSame($futureAt, (int)$stored['scheduled_at']);

        $I->amOnPage('https://localhost' . $created['url']);
        $I->seeElement('.post-card.is-scheduled-preview[data-post-id="' . $postId . '"]');

        $editForm = '.post-card[data-post-id="' . $postId . '"] > .post-inplace-edit-form';
        $publishNow = time() - 1;
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
            'inplace_action' => 'edit',
            'inplace_token'  => (string)$I->grabAttributeFrom($editForm . ' input[name="inplace_token"]', 'value'),
            'revision'       => '1',
            'title'          => 'Future inline post',
            'body'           => '<p>Public now.</p>',
            'tags'           => '',
            'published_at'   => (string)$publishNow,
        ]);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $edited = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertFalse($edited['scheduled']);
        $I->assertStringContainsString('data-register-reactions', $edited['foot_html']);
        $I->assertStringContainsString('href="' . $created['url'] . '#add-comment"', $edited['foot_html']);

        $published = $dbLayer
            ->select('published, published_at, scheduled_at')
            ->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $postId)
            ->execute()
            ->fetchAssoc();
        $I->assertIsArray($published);
        $I->assertSame(1, (int)$published['published']);
        $I->assertSame($publishNow, (int)$published['published_at']);
        $I->assertSame(0, (int)$published['scheduled_at']);

        $I->logout();
        $I->amOnPage('https://localhost' . $created['url']);
        $I->seeResponseCodeIs(Response::HTTP_OK);
        $I->see('Public now.');
        $I->dontSeeElement('.post-scheduled-notice');
    }

    public function resumesDraftsWithoutPublishingOrSharingThem(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $createdAt = time() - 7200;
        $ownId = $this->insertPost($dbLayer, 'private-draft-preview', $this->userId($dbLayer, 'author'), $createdAt);
        $otherId = $this->insertPost($dbLayer, 'other-private-draft', $this->userId($dbLayer, 'admin'), $createdAt);
        $readOnlyId = $this->insertPost($dbLayer, 'read-only-private-draft', $this->userId($dbLayer, 'power_guest'), $createdAt);
        foreach ([$ownId, $otherId, $readOnlyId] as $id) {
            $dbLayer->update(ContentSchema::TABLE_NAME)
                ->set('published', '0')
                ->set('published_at', 'NULL')
                ->set('scheduled_at', '0')
                ->where('id = :id')->setParameter('id', $id)
                ->execute();
        }

        $I->amOnPage('https://localhost/private-draft-preview');
        $I->seeResponseCodeIs(Response::HTTP_NOT_FOUND);
        $I->dontSee('Private draft preview');

        $I->login('author', 'author');
        $I->amOnPage('https://localhost/private-draft-preview');
        $I->seeResponseCodeIs(Response::HTTP_OK);
        $I->seeElement('.post-card.is-draft-preview[data-post-id="' . $ownId . '"]');
        $I->seeElement('.post-draft-notice');
        $I->seeElement('meta[name="robots"][content="noindex, nofollow"]');
        $I->dontSeeElement('.post-card[data-analytics-content-type]');
        $I->dontSeeElement('.is-draft-preview .post-foot-views');
        $I->dontSeeElement('#comments-title');
        $I->dontSeeElement('#add-comment');
        $I->assertNull($I->grabHttpHeader('X-Register-Page-Cache'));
        $I->assertStringContainsString('private', (string)$I->grabHttpHeader('Cache-Control'));

        $form = '.post-card[data-post-id="' . $ownId . '"] > .post-inplace-edit-form';
        $token = (string)$I->grabAttributeFrom($form . ' input[name="inplace_token"]', 'value');
        $I->assertSame((string)$createdAt, $I->grabAttributeFrom($form . ' input[name="published_at"]', 'value'));

        $I->amOnPage('https://localhost/other-private-draft');
        $I->seeResponseCodeIs(Response::HTTP_NOT_FOUND);
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $otherId, [
            'inplace_action' => 'edit',
            'inplace_token' => $token,
            'revision' => '1',
            'title' => 'Forbidden draft edit',
            'body' => '<p>Forbidden</p>',
        ]);
        $I->seeResponseCodeIs(Response::HTTP_FORBIDDEN);

        // Changing a draft's date, even into the future, is not a publication command.
        $futureAt = time() + 3600;
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $ownId, [
            'inplace_action' => 'edit',
            'inplace_token' => $token,
            'revision' => '1',
            'title' => 'Resumed private draft',
            'body' => '<p>Still private after saving.</p>',
            'published_at' => (string)$futureAt,
        ]);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $edited = $I->grabJson();
        $I->assertIsArray($edited);
        $I->assertArrayHasKey('scheduled', $edited);
        $I->assertArrayHasKey('revision', $edited);
        $I->assertFalse($edited['scheduled']);
        $I->assertSame(2, $edited['revision']);

        $stored = $dbLayer->select('published, published_at, scheduled_at, body')
            ->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $ownId)
            ->execute()->fetchAssoc();
        $I->assertIsArray($stored);
        $I->assertSame(0, (int)$stored['published']);
        $I->assertSame(0, (int)$stored['scheduled_at']);
        $I->assertSame($futureAt, (int)$stored['published_at']);
        $I->assertSame('<p>Still private after saving.</p>', $stored['body']);

        $I->logout();
        $I->login('admin', 'admin');
        $I->amOnPage('https://localhost/private-draft-preview');
        $I->seeResponseCodeIs(Response::HTTP_OK);
        $I->seeElement('.post-card.is-draft-preview');

        $adminToken = (string)$I->grabAttributeFrom($form . ' input[name="inplace_token"]', 'value');
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $ownId, [
            'inplace_action' => 'edit',
            'inplace_token' => $adminToken,
            'revision' => '2',
            'title' => 'Resumed private draft',
            'body' => '<p>Administrator draft correction.</p>',
            'published_at' => (string)$createdAt,
        ]);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $adminEdited = $I->grabJson();
        $I->assertIsArray($adminEdited);
        $I->assertArrayHasKey('scheduled', $adminEdited);
        $I->assertFalse($adminEdited['scheduled']);
        $I->assertSame(0, (int)$dbLayer->select('published')->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $ownId)->execute()->result());

        $I->logout();
        foreach (['/private-draft-preview', '/private-draft-preview?utm_source=preview-check'] as $path) {
            $I->amOnPage('https://localhost' . $path);
            $I->seeResponseCodeIs(Response::HTTP_NOT_FOUND);
            $I->dontSee('Administrator draft correction.');
        }

        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $ownId, [
            'inplace_action' => 'edit',
            'inplace_token' => $token,
            'revision' => '3',
            'title' => 'Forbidden anonymous edit',
            'body' => '<p>Forbidden</p>',
        ]);
        $I->seeResponseCodeIs(Response::HTTP_FORBIDDEN);
        $I->login('power_guest', 'power_guest');
        $I->amOnPage('https://localhost/read-only-private-draft');
        $I->seeResponseCodeIs(Response::HTTP_NOT_FOUND);
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $readOnlyId, [
            'inplace_action' => 'edit',
            'inplace_token' => $token,
            'revision' => '1',
            'title' => 'Forbidden read-only edit',
            'body' => '<p>Forbidden</p>',
        ]);
        $I->seeResponseCodeIs(Response::HTTP_FORBIDDEN);
        $I->logout();
        $I->amOnPage('https://localhost/');
        $I->dontSee('Resumed private draft');
        $I->amOnPage('https://localhost/rss');
        $I->dontSee('Resumed private draft');
        $I->assertSame(0, (int)$dbLayer->select('COUNT(*)')->from(ContentViewSchema::TABLE_NAME)
            ->where('content_type = :type')->setParameter('type', ContentType::POST->value)
            ->andWhere('content_id = :id')->setParameter('id', $ownId)->execute()->result());
    }

    public function renamesPendingMediaAndReconcilesPublishedMediaAfterRecovery(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        /** @var PostMediaRepository $mediaRegistry */
        $mediaRegistry = $I->grabService(PostMediaRepository::class);
        $originalDate = (new \DateTimeImmutable('1991-01-30 12:00:00'))->getTimestamp();
        $updatedDate  = (new \DateTimeImmutable('2037-05-06 12:00:00'))->getTimestamp();
        $postId = $this->insertPost(
            $dbLayer,
            'redated-media-post',
            $this->userId($dbLayer, 'author'),
            $originalDate,
        );

        $I->login('author', 'author');
        $I->amOnPage('https://localhost/redated-media-post');

        $selector = '.post-card[data-post-id="' . $postId . '"] > .post-inplace-edit-form';
        $token = (string)$I->grabAttributeFrom($selector . ' input[name="inplace_token"]', 'value');
        $png = $this->temporaryFile((string)base64_decode(self::ONE_PIXEL_PNG, true));
        $wav = $this->temporaryFile($this->wavContents());
        $storedFiles = [];

        try {
            $I->sendPost(
                'https://localhost/_inplace/post/' . $postId,
                [
                    'inplace_action'       => 'media',
                    'inplace_token'        => $token,
                    'published_at'         => (string)$originalDate,
                    'media_retina'         => '0',
                    'media_width'          => '1',
                    'media_height'         => '1',
                    'media_display_width'  => '1',
                    'media_display_height' => '1',
                ],
                ['media' => new UploadedFile($png, 'optimized.png', 'image/png', null, true)],
            );
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $image = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
            $oldImageFile = $this->storedMediaPath((string)$image['url']);
            $storedFiles[] = $oldImageFile;

            $I->sendPost(
                'https://localhost/_inplace/post/' . $postId,
                [
                    'inplace_action' => 'media',
                    'inplace_token'  => $token,
                    'published_at'   => (string)$originalDate,
                ],
                ['media' => new UploadedFile($wav, 'recording.wav', 'audio/wav', null, true)],
            );
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $audio = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
            $oldAudioFile = $this->storedMediaPath((string)$audio['url']);
            $storedFiles[] = $oldAudioFile;

            $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
                'inplace_action' => 'media_redate',
                'inplace_token'  => $token,
                'published_at'   => (string)$updatedDate,
                'media_ids'      => $image['media_id'] . ',' . $audio['media_id'],
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $payload = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
            $I->assertSame('media_redate', $payload['action']);
            $I->assertSame(
                ['2037.05.06.png', '2037.05.06.1.wav'],
                array_column($payload['media'], 'name'),
            );
            $I->assertFileDoesNotExist($oldImageFile);
            $I->assertFileDoesNotExist($oldAudioFile);

            foreach ($payload['media'] as $media) {
                $storedFiles[] = $this->storedMediaPath((string)$media['url']);
                $I->assertFileExists($storedFiles[array_key_last($storedFiles)]);
            }

            $renamedMedia = $payload['media'];
            $mediaIds = array_column($renamedMedia, 'media_id');
            $bodyFromMedia = (static fn(array $media): string => implode('', array_map(static function (array $file): string {
                $attributes = ' src="' . $file['url'] . '" data-post-media-id="' . $file['media_id'] . '"';

                return $file['kind'] === 'image' ? '<img' . $attributes . ' alt="">'
                    : '<audio' . $attributes . ' controls></audio>';
            }, $media)));
            $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
                'inplace_action' => 'edit',
                'inplace_token'  => $token,
                'revision'       => '1',
                'title'          => 'Published media',
                'body'           => $bodyFromMedia($renamedMedia),
                'published_at'   => (string)$updatedDate,
                'tags'           => '',
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $revision = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['revision'];

            // A second tab restores its older copy after loading the new server revision.
            // Its old date must not rename published files, but it still needs their URLs.
            $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
                'inplace_action' => 'media_redate',
                'inplace_token'  => $token,
                'published_at'   => (string)$originalDate,
                'media_ids'      => implode(',', $mediaIds),
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $reconciled = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['media'];
            $I->assertSame($renamedMedia, $reconciled);
            $I->assertSame([], $mediaRegistry->ownedUploads($mediaIds, $this->userId($dbLayer, 'admin')));

            $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
                'inplace_action'     => 'edit',
                'inplace_token'      => $token,
                'revision'           => (string)$revision,
                'title'              => 'Restored copy',
                'body'               => '<p>Local addition</p>' . $bodyFromMedia($reconciled),
                'published_at'       => (string)$originalDate,
                'uploaded_media_ids' => '',
                'tags'               => '',
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $restored = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
            $I->assertSame($revision + 1, $restored['revision']);
            foreach ($renamedMedia as $media) {
                $I->assertStringContainsString('src="' . $media['url'] . '"', $restored['body_html']);
                $registered = $mediaRegistry->find($media['media_id']);
                $I->assertNotNull($registered);
                $I->assertSame(1, (int)$registered['usage_count']);
                $I->assertSame(0, (int)$registered['pending']);
                $I->assertFileExists($this->storedMediaPath($media['url']));
            }

            $I->assertFileDoesNotExist($oldImageFile);
            $I->assertFileDoesNotExist($oldAudioFile);

            $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
                'inplace_action' => 'media_release',
                'inplace_token'  => $token,
                'media_ids'      => $image['media_id'] . ',' . $audio['media_id'],
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            foreach ($renamedMedia as $media) {
                $I->assertFileExists($this->storedMediaPath($media['url']));
            }
        } finally {
            foreach ([$png, $wav, ...$storedFiles] as $filename) {
                if (is_file($filename)) {
                    unlink($filename);
                }
            }
        }
    }

    public function rejectsStaleMediaUrlsAndAllowsSavingAgain(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        /** @var PostMediaRepository $mediaRegistry */
        $mediaRegistry = $I->grabService(PostMediaRepository::class);
        $date = (new \DateTimeImmutable('1991-02-02 12:00:00'))->getTimestamp();
        $I->login('author', 'author');

        foreach (['audio', 'image'] as $kind) {
            foreach ([false, true] as $creating) {
                $date += 4 * 86400;
                $slug = 'media-race-' . $kind . ($creating ? '-create' : '-edit');
                $postId = $this->insertPost($dbLayer, $slug, $this->userId($dbLayer, 'author'), $date);
                $I->amOnPage('https://localhost/' . $slug);
                $form = $creating ? '.site-header-shell .post-create-template .post-inplace-edit-form'
                    : '.post-card[data-post-id="' . $postId . '"] > .post-inplace-edit-form';
                $token = (string)$I->grabAttributeFrom($form . ' input[name="inplace_token"]', 'value');
                $endpoint = 'https://localhost/_inplace/post/' . ($creating ? 'new' : $postId);
                $file = $this->temporaryFile($kind === 'audio' ? $this->wavContents() : (string)base64_decode(self::ONE_PIXEL_PNG, true));
                $storedFiles = [];
                $postCount = (int)$dbLayer->select('COUNT(*)')->from(ContentSchema::TABLE_NAME)->execute()->result();
                $tagCount = (int)$dbLayer->select('COUNT(*)')->from('tags')->execute()->result();
                $readPost = fn(): array|false => $dbLayer->select('title, body, revision')->from(ContentSchema::TABLE_NAME)
                    ->where('id = :id')->setParameter('id', $postId)->execute()->fetchAssoc();
                $before = $readPost();
                try {
                    $I->sendPost($endpoint, [
                        'inplace_action' => 'media', 'inplace_token' => $token, 'published_at' => (string)$date,
                        'media_retina' => '0', 'media_width' => '1', 'media_height' => '1',
                        'media_display_width' => '1', 'media_display_height' => '1',
                    ], ['media' => new UploadedFile($file, $kind === 'audio' ? 'clip.wav' : 'image.png',
                        $kind === 'audio' ? 'audio/wav' : 'image/png', null, true)]);
                    $I->seeResponseCodeIs(Response::HTTP_OK);
                    $upload = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
                    $mediaId = (int)$upload['media_id'];
                    $storedFiles[] = $this->storedMediaPath($upload['url']);
                    $redate = function (int $publishedAt) use ($I, $endpoint, $token, $mediaId, &$storedFiles): array {
                        $I->sendAjaxPostRequest($endpoint, [
                            'inplace_action' => 'media_redate', 'inplace_token' => $token,
                            'published_at' => (string)$publishedAt, 'media_ids' => (string)$mediaId,
                        ]);
                        $I->seeResponseCodeIs(Response::HTTP_OK);

                        $media = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['media'][0];
                        $storedFiles[] = $this->storedMediaPath($media['url']);

                        return $media;
                    };
                    $element = static function (string $url) use ($kind, $mediaId): string {
                        $attributes = ' src="' . $url . '" data-post-media-id="' . $mediaId . '"';

                        return $kind === 'image' ? '<img' . $attributes . ' alt="">' : '<audio' . $attributes . ' controls></audio>';
                    };
                    $first = $redate($date + 86400);
                    $second = $redate($date + 2 * 86400);
                    $I->assertFileDoesNotExist($this->storedMediaPath($first['url']));
                    // For images, also validate an older occurrence before a current
                    // occurrence of the same id; checking only the last src is unsafe.
                    $staleBody = $element($first['url']) . ($kind === 'image' ? $element($second['url']) : '');
                    $save = [
                        'inplace_action' => $creating ? 'create' : 'edit', 'inplace_token' => $token,
                        'revision' => $creating ? '0' : '1', 'title' => 'Concurrent media save',
                        'body' => $staleBody, 'published_at' => (string)($date + 86400),
                        'tags' => 'New race tag ' . $slug, 'uploaded_media_ids' => '',
                    ];
                    $I->sendAjaxPostRequest($endpoint, $save);
                    $I->seeResponseCodeIs(Response::HTTP_CONFLICT);
                    $failure = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
                    $I->assertSame('An attachment has changed in another window. Try saving again.', $failure['message']);
                    $I->assertSame($postCount, (int)$dbLayer->select('COUNT(*)')->from(ContentSchema::TABLE_NAME)->execute()->result());
                    $I->assertSame($before, $readPost());
                    $I->assertSame($tagCount, (int)$dbLayer->select('COUNT(*)')->from('tags')->execute()->result());
                    $I->assertSame(0, (int)$dbLayer->select('COUNT(*)')->from(ContentMediaSchema::USAGE_TABLE)
                        ->where('media_id = :id')->setParameter('id', $mediaId)->execute()->result());
                    $registered = $mediaRegistry->find($mediaId);
                    $I->assertNotNull($registered);
                    $I->assertSame(0, (int)$registered['usage_count']);
                    $I->assertSame(1, (int)$registered['pending']);
                    $I->assertFileExists($this->storedMediaPath($second['url']));

                    // Retrying goes through the same reconciliation as an ordinary save.
                    $current = $redate($date + 86400);
                    $save['body'] = $element($current['url']) . ($kind === 'image' ? $element($current['url']) : '');
                    $I->sendAjaxPostRequest($endpoint, $save);
                    $I->seeResponseCodeIs(Response::HTTP_OK);
                    $saved = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
                    $I->assertStringContainsString('src="' . $current['url'] . '"', $saved['body_html']);
                    $I->assertSame($postCount + (int)$creating, (int)$dbLayer->select('COUNT(*)')->from(ContentSchema::TABLE_NAME)->execute()->result());
                    $registered = $mediaRegistry->find($mediaId);
                    $I->assertNotNull($registered);
                    $I->assertSame(1, (int)$registered['usage_count']);
                    $I->assertSame(0, (int)$registered['pending']);
                    $I->assertFileExists($this->storedMediaPath($current['url']));
                } finally {
                    foreach (array_unique([$file, ...$storedFiles]) as $filename) {
                        if (is_file($filename)) unlink($filename);
                    }
                }
            }
        }
    }

    public function tracksCanonicalImagesAndDefersRemovalInsideAnEnclosingTransaction(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        /** @var PostMediaRepository $mediaRegistry */
        $mediaRegistry = $I->grabService(PostMediaRepository::class);
        $publishedAt = (new \DateTimeImmutable('1991-01-30 12:00:00'))->getTimestamp();
        $postId = $this->insertPost(
            $dbLayer,
            'tracked-media-post',
            $this->userId($dbLayer, 'author'),
            $publishedAt,
        );

        $I->login('author', 'author');
        $I->amOnPage('https://localhost/tracked-media-post');

        $selector = '.post-card[data-post-id="' . $postId . '"] > .post-inplace-edit-form';
        $token = (string)$I->grabAttributeFrom($selector . ' input[name="inplace_token"]', 'value');
        $temporaryFiles = [];
        $storedFiles = [];
        $upload = function () use (
            $I,
            $postId,
            $token,
            $publishedAt,
            &$temporaryFiles,
            &$storedFiles,
        ): array {
            $temporary = $this->temporaryFile((string)base64_decode(self::ONE_PIXEL_PNG, true));
            $temporaryFiles[] = $temporary;
            $I->sendPost(
                'https://localhost/_inplace/post/' . $postId,
                [
                    'inplace_action'       => 'media',
                    'inplace_token'        => $token,
                    'published_at'         => (string)$publishedAt,
                    'media_retina'         => '0',
                    'media_width'          => '1',
                    'media_height'         => '1',
                    'media_display_width'  => '1',
                    'media_display_height' => '1',
                ],
                ['media' => new UploadedFile($temporary, 'optimized.png', 'image/png', null, true)],
            );
            $payload = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
            if (isset($payload['url']) && \is_string($payload['url'])) {
                $storedFiles[] = $this->storedMediaPath($payload['url']);
            }

            return $payload;
        };

        try {
            $discarded = $upload();
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $discardedId = (int)$discarded['media_id'];
            $discardedFile = $this->storedMediaPath($discarded['url']);
            $I->assertFileExists($discardedFile);

            $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
                'inplace_action'     => 'edit',
                'inplace_token'      => $token,
                'revision'           => '1',
                'title'              => 'Tracked media post',
                'body'               => '<p>Original body</p>',
                'tags'               => '',
                'uploaded_media_ids' => (string)$discardedId,
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $unchanged = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
            $I->assertSame(2, $unchanged['revision']);
            $I->assertFileExists($discardedFile);
            $I->assertNotNull($mediaRegistry->find($discardedId));
            $I->assertSame(0, (int)$mediaRegistry->find($discardedId)['usage_count']);

            $first = $upload();
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $I->assertSame('1991.01.30.1.png', $first['name']);
            $firstId = (int)$first['media_id'];
            $firstFile = $this->storedMediaPath($first['url']);
            $I->assertFileExists($firstFile);
            $I->assertSame(
                '<img src="' . $first['url'] . '" data-post-media-id="' . $firstId
                . '" alt="Image width > height" width="1" height="1">',
                $mediaRegistry->completeImageDimensions(
                    '<img src="' . $first['url'] . '" data-post-media-id="' . $firstId
                    . '" alt="Image width > height" width="invalid">',
                ),
            );
            $fractionalDimensions = '<img src="' . $first['url'] . '" data-post-media-id="' . $firstId
                . '" alt="Retina image" width="280.5" height="158.5">';
            $I->assertSame(
                $fractionalDimensions,
                $mediaRegistry->completeImageDimensions($fractionalDimensions),
            );

            $otherEditorId = $this->userId($dbLayer, 'power_guest');
            $otherPostId = $this->insertPost($dbLayer, 'other-editor-media-post', $otherEditorId);
            $mediaRegistry->syncPost(
                $otherPostId,
                '<img src="' . $first['url'] . '" data-post-media-id="' . $firstId . '" alt="">',
                [],
                $otherEditorId,
            );
            $I->assertSame(0, (int)$dbLayer
                ->select('COUNT(*)')
                ->from(ContentMediaSchema::USAGE_TABLE)
                ->where('post_id = :post_id')->setParameter('post_id', $otherPostId)
                ->execute()
                ->result());

            $body = '<p><img src="' . $first['url'] . '" data-post-media-id="' . $firstId . '" alt=""></p>';
            $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
                'inplace_action'     => 'edit',
                'inplace_token'      => $token,
                'revision'           => '2',
                'title'              => 'Tracked media post',
                'body'               => $body,
                'tags'               => '',
                'uploaded_media_ids' => (string)$firstId,
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $saved = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
            $I->assertStringContainsString('width="1" height="1"', $saved['body_html']);
            $I->assertSame(
                '<p><img src="' . $first['url'] . '" data-post-media-id="' . $firstId
                . '" alt="" width="1" height="1"></p>',
                (string)$dbLayer
                    ->select('body')
                    ->from(ContentSchema::TABLE_NAME)
                    ->where('id = :id')->setParameter('id', $postId)
                    ->execute()
                    ->result(),
            );
            $I->assertSame(1, (int)$dbLayer
                ->select('usage_count')
                ->from(ContentMediaSchema::FILE_TABLE)
                ->where('id = :id')->setParameter('id', $firstId)
                ->execute()
                ->result());

            $second = $upload();
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $I->assertSame('1991.01.30.2.png', $second['name']);
            $secondId = (int)$second['media_id'];
            $secondFile = $this->storedMediaPath($second['url']);
            $I->assertFileExists($secondFile);
            $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
                'inplace_action' => 'media_release',
                'inplace_token'  => $token,
                'media_ids'      => (string)$secondId,
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $I->assertFileExists($secondFile);
            $I->assertNotNull($mediaRegistry->find($secondId));

            $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
                'inplace_action' => 'edit',
                'inplace_token'  => $token,
                'revision'       => '3',
                'title'          => 'Tracked media post',
                'body'           => '<p>The image has been removed.</p>',
                'tags'           => '',
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $I->assertFileExists($firstFile);
            $I->assertSame(1, (int)$dbLayer
                ->select('COUNT(*)')
                ->from(ContentMediaSchema::FILE_TABLE)
                ->where('id = :id')->setParameter('id', $firstId)
                ->execute()
                ->result());
            $retained = $mediaRegistry->find($firstId);
            $I->assertNotNull($retained);
            $I->assertSame(0, (int)$retained['usage_count']);
            $I->assertContains($firstId, array_column($mediaRegistry->staleUnusedMedia(time() + 1), 'id'));
        } finally {
            foreach ([...$temporaryFiles, ...$storedFiles] as $filename) {
                if (is_file($filename)) {
                    unlink($filename);
                }
            }
        }
    }

    public function preservesRecoveryUploadsAndDefersPrivateUploadCleanupWithinAnEnclosingTransaction(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        /** @var PostMediaRepository $mediaRegistry */
        $mediaRegistry = $I->grabService(PostMediaRepository::class);
        $publishedAt = (new \DateTimeImmutable('1991-02-01 12:00:00'))->getTimestamp();
        $postId = $this->insertPost($dbLayer, 'recovery-media-post', $this->userId($dbLayer, 'author'), $publishedAt);
        $I->login('author', 'author');
        $I->amOnPage('https://localhost/recovery-media-post');

        $selector = '.post-card[data-post-id="' . $postId . '"] > .post-inplace-edit-form';
        $token = (string)$I->grabAttributeFrom($selector . ' input[name="inplace_token"]', 'value');
        $temporaryFiles = [];
        $storedFiles = [];
        $upload = function () use ($I, $postId, $token, $publishedAt, &$temporaryFiles, &$storedFiles): array {
            $temporary = $this->temporaryFile((string)base64_decode(self::ONE_PIXEL_PNG, true));
            $temporaryFiles[] = $temporary;
            $I->sendPost('https://localhost/_inplace/post/' . $postId, [
                'inplace_action'       => 'media',
                'inplace_token'        => $token,
                'published_at'         => (string)$publishedAt,
                'media_retina'         => '0',
                'media_width'          => '1',
                'media_height'         => '1',
                'media_display_width'  => '1',
                'media_display_height' => '1',
            ], ['media' => new UploadedFile($temporary, 'optimized.png', 'image/png', null, true)]);
            $I->seeResponseCodeIs(Response::HTTP_OK);

            $payload = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
            $storedFiles[] = $this->storedMediaPath($payload['url']);

            return $payload;
        };

        try {
            // Establish the generated metadata before testing a genuinely unchanged save.
            $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
                'inplace_action' => 'edit',
                'inplace_token'  => $token,
                'revision'       => '1',
                'title'          => 'Recovery media post',
                'body'           => '<p>Original body</p>',
                'tags'           => '',
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $revision = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['revision'];
            $shared = $upload();
            $sharedId = (int)$shared['media_id'];
            $sharedFile = $this->storedMediaPath($shared['url']);
            foreach ([false, true] as $changed) {
                $private = $upload();
                $privateId = (int)$private['media_id'];
                // The browser omits files exposed through recovery from this cleanup list.
                // Exercise both the unchanged-save branch and syncPost after an ordinary edit.
                $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
                    'inplace_action'     => 'edit',
                    'inplace_token'      => $token,
                    'revision'           => (string)$revision,
                    'title'              => $changed ? 'Edited without attachment' : 'Recovery media post',
                    'body'               => $changed ? '<p>Text after undo.</p>' : '<p>Original body</p>',
                    'tags'               => '',
                    'uploaded_media_ids' => (string)$privateId,
                ]);
                $I->seeResponseCodeIs(Response::HTTP_OK);
                $saved = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
                $I->assertSame($changed ? $revision + 1 : $revision, $saved['revision']);
                $revision = $saved['revision'];
                $I->assertFileExists($this->storedMediaPath($private['url']));
                $I->assertNotNull($mediaRegistry->find($privateId));
                $I->assertSame(0, (int)$mediaRegistry->find($privateId)['usage_count']);
                $I->assertFileExists($sharedFile);
                $media = $mediaRegistry->find($sharedId);
                $I->assertNotNull($media);
                $I->assertSame(0, (int)$media['usage_count']);
                $I->assertSame(1, (int)$media['pending']);
            }

            // A restored editor can publish the retained file through its body,
            // even though the file is still excluded from the cleanup list.
            $body = '<p><img src="' . $shared['url'] . '" data-post-media-id="' . $sharedId . '" alt="Restored"></p>';
            $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
                'inplace_action'     => 'edit',
                'inplace_token'      => $token,
                'revision'           => (string)$revision,
                'title'              => 'Restored with attachment',
                'body'               => $body,
                'tags'               => '',
                'uploaded_media_ids' => '',
            ]);
            $I->seeResponseCodeIs(Response::HTTP_OK);
            $I->assertFileExists($sharedFile);
            $media = $mediaRegistry->find($sharedId);
            $I->assertNotNull($media);
            $I->assertSame(1, (int)$media['usage_count']);
            $I->assertSame(0, (int)$media['pending']);
        } finally {
            foreach ([...$temporaryFiles, ...$storedFiles] as $filename) {
                if (is_file($filename)) {
                    unlink($filename);
                }
            }
        }
    }

    public function deletesAPostTogetherWithCommentsAndTagRelations(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        /** @var CommentRepository $comments */
        $comments = $I->grabService(CommentRepository::class);
        /** @var TagRepository $tags */
        $tags = $I->grabService(TagRepository::class);
        /** @var LiveUpdateRepository $updates */
        $updates = $I->grabService(LiveUpdateRepository::class);

        $postId    = $this->insertPost($dbLayer, 'deletable-post', $this->userId($dbLayer, 'admin'));
        $contentId = ContentId::post($postId);
        $commentId = $comments->save(
            $contentId,
            'Reader',
            'reader@example.test',
            false,
            'This comment is deleted with the post.',
            '127.0.0.1',
            null,
        );
        $tagId = $this->insertTag($dbLayer);
        $tags->replace($contentId, [$tagId]);
        $I->setConfigValue(
            Manifest::INVENTORY_GENERATION_CONFIG_KEY,
            (string)Manifest::INVENTORY_GENERATION,
        );

        $I->login('admin', 'admin');
        $I->amOnPage('https://localhost/deletable-post');

        $selector = '.post-card[data-post-id="' . $postId . '"] > .post-delete-confirmation';
        $token    = (string)$I->grabAttributeFrom($selector . ' input[name="inplace_token"]', 'value');
        $revision = (string)$I->grabAttributeFrom($selector . ' input[name="revision"]', 'value');
        $cursor   = $updates->currentCursor();

        $I->sendAjaxPostRequest('https://localhost/_inplace/post/' . $postId, [
            'inplace_action' => 'delete',
            'inplace_token'  => $token,
            'revision'       => $revision,
            'return_to'      => '/deletable-post',
        ]);
        $I->seeResponseCodeIs(Response::HTTP_OK);

        $payload = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertIsArray($payload);
        $I->assertTrue($payload['success']);
        $I->assertSame('delete', $payload['action']);
        $I->assertSame($updates->currentCursor(), $payload['live_cursor']);
        $I->assertGreaterThan($cursor, $payload['live_cursor']);

        $I->assertSame(0, (int)$dbLayer
            ->select('COUNT(*)')
            ->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $postId)
            ->execute()
            ->result());
        $I->assertSame(0, (int)$dbLayer
            ->select('COUNT(*)')
            ->from(CommentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $commentId)
            ->execute()
            ->result());
        $I->assertSame(0, (int)$dbLayer
            ->select('COUNT(*)')
            ->from(ContentTagSchema::TABLE_NAME)
            ->where('content_type = :content_type')->setParameter('content_type', ContentType::POST->value)
            ->andWhere('content_id = :content_id')->setParameter('content_id', $postId)
            ->execute()
            ->result());
        $I->assertGreaterThan($cursor, $updates->currentCursor());
    }

    /** @return array<mixed> */
    private function contentRow(DbLayer $dbLayer, int $id): array
    {
        $row = $dbLayer->select('*')->from(ContentSchema::TABLE_NAME)->where('id = :id')->setParameter('id', $id)->execute()->fetchAssoc();
        if ($row === false) {
            throw new \RuntimeException('Test post not found: ' . $id);
        }

        return $row;
    }

    private function insertPost(DbLayer $dbLayer, string $slug, int $authorId, ?int $publishedAt = null): int
    {
        $timestamp = $publishedAt ?? time();
        $dbLayer
            ->insert(ContentSchema::TABLE_NAME)
            ->values([
                'content_type'    => ':content_type',
                'slug_scope'      => "'root'",
                'created_at'      => ':time',
                'published_at'    => ':time',
                'updated_at'      => ':time',
                'revision'        => '1',
                'title'           => ':title',
                'excerpt'         => "''",
                'body'            => "'<p>Original body</p>'",
                'published'       => '1',
                'featured'        => '0',
                'comments_enabled' => '1',
                'series'          => "''",
                'slug'            => ':slug',
                'author_id'       => ':author_id',
            ])
            ->setValue('id', (string)ContentIdAllocator::allocate($dbLayer))
            ->execute([
                'content_type' => ContentType::POST->value,
                'time'         => $timestamp,
                'title'        => ucfirst(str_replace('-', ' ', $slug)),
                'slug'         => $slug,
                'author_id'    => $authorId,
            ])
        ;

        return (int)$dbLayer->insertId();
    }

    private function insertTag(DbLayer $dbLayer): int
    {
        $dbLayer->insert('tags')->values([
            'name'        => "'Inplace tag'",
            'description' => "''",
            'modify_time' => ':modify_time',
            'url'         => "'inplace-tag'",
        ])->execute(['modify_time' => time()]);

        return (int)$dbLayer->insertId();
    }

    private function userId(DbLayer $dbLayer, string $login): int
    {
        return (int)$dbLayer
            ->select('id')
            ->from('users')
            ->where('login = :login')->setParameter('login', $login)
            ->execute()
            ->result()
        ;
    }

    private function temporaryFile(string $contents): string
    {
        $filename = tempnam(sys_get_temp_dir(), 'register_inplace_media_');
        if ($filename === false || file_put_contents($filename, $contents) === false) {
            throw new \RuntimeException('Unable to create a temporary inplace media fixture.');
        }

        return $filename;
    }

    private function wavContents(): string
    {
        $sample = "\x80";
        $format = pack('vvVVvv', 1, 1, 8000, 8000, 1, 8);

        return 'RIFF' . pack('V', 36 + \strlen($sample)) . 'WAVE'
            . 'fmt ' . pack('V', 16) . $format
            . 'data' . pack('V', \strlen($sample)) . $sample;
    }

    private function storedMediaPath(string $url): string
    {
        $url = (string)parse_url($url, PHP_URL_PATH);
        $prefix = '/_tests/_output/images';
        if (!str_starts_with($url, $prefix . '/')) {
            throw new \RuntimeException('Unexpected inplace media URL.');
        }

        return __DIR__ . '/../_output/images' . substr($url, \strlen($prefix));
    }
}
