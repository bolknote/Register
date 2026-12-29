<?php

declare(strict_types = 1);

namespace integration;

use Register\Content\ContentIdAllocator;
use Register\Comment\CommentSchema;
use Register\Content\ContentId;
use Register\Content\ContentChangeDispatcher;
use Register\Content\ContentSchema;
use Register\Content\ContentType;
use Register\Content\TagRepository;
use Register\Core\Pdo\DbLayer;

class BlogPaginationCest
{
    public function testPaginationAppearsOnlyForMultiplePages(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $I->setConfigValue('REGISTER_MAX_ITEMS', '2');

        $this->insertPost($dbLayer, 1);
        $this->insertPost($dbLayer, 2);
        $this->insertPost($dbLayer, 3);

        $I->amOnPage('https://localhost/');
        $I->seeResponseCodeIs(200);
        $I->dontSeeElement('#menu');
        $I->seeElement('.blog-pagination');
        $I->seeElement('.blog-pagination [aria-current="page"]', ['innerText' => '1']);
        $I->seeElement('.blog-pagination a[href="/skip/2"]');
        $I->see('Post 3');
        $I->see('Post 2');
        $I->dontSee('Post 1');

        $I->amOnPage('https://localhost/skip/2');
        $I->seeResponseCodeIs(200);
        $I->seeElement('.blog-pagination [aria-current="page"]', ['innerText' => '2']);
        $I->seeElement('.blog-pagination a[href="/"]');
        $I->see('Post 1');
        $I->dontSee('Post 3');
    }

    public function testPaginationIsAbsentForOnePage(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $I->setConfigValue('REGISTER_MAX_ITEMS', '2');
        $this->insertPost($dbLayer, 1);

        $I->amOnPage('https://localhost/');
        $I->seeResponseCodeIs(200);
        $I->dontSeeElement('#menu');
        $I->dontSeeElement('.blog-pagination');
    }

    public function testOnlyOffsetArchivePagesAreExcludedFromSearchResults(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $I->setConfigValue('REGISTER_MAX_ITEMS', '2');

        $this->insertPost($dbLayer, 1);
        $this->insertPost($dbLayer, 2);
        $this->insertPost($dbLayer, 3);

        $I->amOnPage('https://localhost/');
        $I->dontSeeElement('meta[name="robots"][content*="noindex"]');

        $I->amOnPage('https://localhost/skip/0');
        $I->seeResponseCodeIs(200);
        $I->seeElement('meta[name="robots"][content="noindex, follow"]');

        $I->amOnPage('https://localhost/skip/2');
        $I->seeResponseCodeIs(200);
        $I->seeElement('meta[name="robots"][content="noindex, follow"]');

        $I->amOnPage('https://localhost/all/post-1');
        $I->seeResponseCodeIs(200);
        $I->dontSeeElement('meta[name="robots"][content*="noindex"]');
    }

    public function testTagPageUsesTheGlobalPaginationLimit(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        /** @var TagRepository $tagRepository */
        $tagRepository = $I->grabService(TagRepository::class);
        $I->setConfigValue('REGISTER_MAX_ITEMS', '2');

        $tagId = $this->insertTag($dbLayer, 'Paginated tag', 'paginated-tag');
        foreach ([1, 2, 3] as $number) {
            $postId = $this->insertPost($dbLayer, $number);
            $tagRepository->replace(ContentId::post($postId), [$tagId]);
        }

        $I->amOnPage('https://localhost/tags/paginated-tag/');
        $I->seeResponseCodeIs(200);
        $I->see('Post 3');
        $I->see('Post 2');
        $I->dontSee('Post 1');
        $I->seeElement('#content > .tag-post-list > .post-card');
        $I->seeElement('#content > .tag-post-list > .paging [aria-current="page"]', ['innerText' => '1']);
        $I->seeElement('#content > .tag-post-list > .paging a[href="/tags/paginated-tag/?p=2"]');
        $I->seeElement('link[rel="next"][href="/tags/paginated-tag/?p=2"]');

        $I->amOnPage('https://localhost/tags/paginated-tag/?p=2');
        $I->seeResponseCodeIs(200);
        $I->see('Post 1');
        $I->dontSee('Post 3');
        $I->seeElement('.paging [aria-current="page"]', ['innerText' => '2']);
        $I->seeElement('link[rel="prev"][href="/tags/paginated-tag/?p=1"]');
    }

    public function editTagInPlaceKeepsItsAddressAndPosts(\IntegrationTester $I): void
    {
        $db = $I->grabService(DbLayer::class);
        /** @var TagRepository $tags */
        $tags = $I->grabService(TagRepository::class);
        $id = $this->insertTag($db, 'Topic', 'stable-address');
        $this->insertTag($db, 'Another', 'taken');
        $post = ContentId::post($this->insertPost($db, 1));
        $tags->replace($post, [$id]);
        $db->update('tags')->set('description', ':description')->where('id = :id')
            ->execute(['id' => $id, 'description' => '<p>Original.</p>']);
        $page = 'https://localhost/tags/stable-address/';
        $action = 'https://localhost/_inplace/tag/' . $id;
        $I->amOnPage($page);
        $I->see('Original.');
        $I->dontSeeElement('#content > hr');
        $I->dontSeeElement('.tag-editor');
        $I->sendAjaxPostRequest($action, ['title' => 'Guest']);
        $I->seeResponseCodeIs(403);

        $I->login('author', 'author');
        $I->amOnPage($page);
        $I->seeElement('.tag-editor .post-edit-start');
        $I->dontSeeElement('.tag-editor .post-delete-start');

        $form = $I->grabFormValues('.tag-editor > .post-inplace-edit-form');
        $I->assertSame('<p>Original.</p>', $form['body']);
        $I->sendAjaxPostRequest($action, [...$form, 'inplace_token' => 'invalid']);
        $I->seeResponseCodeIs(403);
        foreach (['', ' ', 'a,b', 'a;b', "a\nb", "a\x00b", '#prefixed', str_repeat('z', 192), 'ANOTHER'] as $name) {
            $I->sendAjaxPostRequest($action, [...$form, 'title' => $name]);
            $I->seeResponseCodeIs(422);
        }

        $name = 'Серия «Маяк» — C++ & C#';
        $I->sendAjaxPostRequest($action, [...$form, 'title' => $name, 'body' => '<p>With <strong>style</strong>.</p>']);
        $I->seeResponseCodeIs(200);
        $I->sendAjaxPostRequest($action, [...$form, 'title' => 'Stale']);
        $I->seeResponseCodeIs(409);
        $I->assertSame([$name], $tags->namesForContent($post));
        $I->assertSame($id, $tags->findBySlug('stable-address')?->id);
        $I->amOnPage($page);
        $I->see($name, 'h1 .tag-title');
        $I->see('style', '.tag-editor .body strong');
        $I->see($name, '.tag-post-list a[href="/tags/stable-address/"]');
        $I->dontSeeElement('#content > hr');

        $form = $I->grabFormValues('.tag-editor > .post-inplace-edit-form');
        $I->assertSame($name, $form['title']);
        $I->assertArrayNotHasKey('url', $form);
        $I->assertArrayNotHasKey('slug', $form);
        $I->sendAjaxPostRequest($action, [...$form, 'body' => '']);
        $I->seeResponseCodeIs(200);
        $I->assertSame('', $tags->findBySlug('stable-address')->description);
    }

    public function testAuthorizedAuthorCanEditPostFromTagPage(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        /** @var TagRepository $tagRepository */
        $tagRepository = $I->grabService(TagRepository::class);
        $authorId = $this->userId($dbLayer, 'author');
        $postId   = $this->insertPost($dbLayer, 1, $authorId);
        $tagId    = $this->insertTag($dbLayer, 'Editable tag', 'editable-tag');
        $tagRepository->replace(ContentId::post($postId), [$tagId]);

        $I->login('author', 'author');
        $I->amOnPage('https://localhost/tags/editable-tag/');
        $I->seeResponseCodeIs(200);
        $I->seeElement('.site-header-tools .post-create-start[data-editor-shortcut="create"]');

        $createForm = '.site-header-shell .post-create-template .post-inplace-edit-form';
        $createTags = (string)$I->grabAttributeFrom($createForm . ' input[name="tags"]', 'value');
        $I->assertSame(
            'Editable tag',
            $createTags,
        );
        $I->seeElement(
            '.site-header-shell .post-create-template .post-tag-link[href="/tags/editable-tag/"]',
            ['innerText' => 'Editable tag'],
        );
        $I->seeElement(
            '.tag-post-list > .post-card.is-manageable[data-post-id="' . $postId . '"] > .post-inplace-tools',
        );
        $I->seeElement(
            '.tag-post-list > .post-card[data-post-id="' . $postId . '"] '
                . '> .post-inplace-edit-form[action="/_inplace/post/' . $postId . '"]',
        );

        $I->sendAjaxPostRequest('https://localhost/_inplace/post/new', [
            'inplace_action' => 'create',
            'inplace_token'  => (string)$I->grabAttributeFrom(
                $createForm . ' input[name="inplace_token"]',
                'value',
            ),
            'revision'       => '0',
            'title'          => 'Created from a tag page',
            'body'           => '<p>Created with the current tag.</p>',
            'tags'           => $createTags,
            'published_at'   => (string)time(),
        ]);
        $I->seeResponseCodeIs(200);

        $payload = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertSame('Editable tag', $payload['tags'][0]['name'] ?? null);
        $I->assertSame('/tags/editable-tag/', $payload['tags'][0]['url'] ?? null);
    }

    public function testPostAuthorsAppearOnlyOnAMultiAuthorSite(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $authorId = $this->userId($dbLayer, 'author');
        $adminId  = $this->userId($dbLayer, 'admin');
        $this->setUserName($dbLayer, $authorId, 'Author name');
        $this->setUserName($dbLayer, $adminId, 'Admin name');

        $this->insertPost($dbLayer, 1, $authorId);

        $I->amOnPage('https://localhost/');
        $I->dontSeeElement('.post.author:not(:empty)');
        $I->amOnPage('https://localhost/all/post-1');
        $I->dontSeeElement('.post.author:not(:empty)');

        $secondPostId = $this->insertPost($dbLayer, 2, $adminId);
        /** @var ContentChangeDispatcher $changeDispatcher */
        $changeDispatcher = $I->grabService(ContentChangeDispatcher::class);
        $changeDispatcher->dispatch(ContentId::post($secondPostId));

        $I->amOnPage('https://localhost/');
        $I->seeElement('.post.author:not(:empty)');
        $I->see($this->userName($dbLayer, $authorId), '.post.author');
        $I->see($this->userName($dbLayer, $adminId), '.post.author');
    }

    public function testPostTagsRenderAsUnlabelledPills(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        /** @var TagRepository $tagRepository */
        $tagRepository = $I->grabService(TagRepository::class);
        $postId = $this->insertPost($dbLayer, 1);
        $firstTagId = $this->insertTag($dbLayer, 'First tag', 'first-tag');
        $secondTagId = $this->insertTag($dbLayer, 'Second tag', 'second-tag');
        $tagRepository->replace(ContentId::post($postId), [$firstTagId, $secondTagId]);

        $I->amOnPage('https://localhost/');
        $I->seeResponseCodeIs(200);
        $I->seeElement('.post-foot-meta > .post-foot-tags.post-tag-list[aria-label="Tags"] + .post-foot-views');
        $I->seeElement('.post-foot-meta .post-tag-values .post-tag-link[href="/tags/first-tag/"]');
        $I->seeElement('.post-foot-meta .post-tag-values .post-tag-link[href="/tags/second-tag/"]');
        $I->dontSeeElement('.post-foot-tags-label');
        $I->assertStringNotContainsString('</a>, <a', $I->grabResponse());
    }

    public function testCommentCountLinksToTheCommentsHeading(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $postId  = $this->insertPost($dbLayer, 1);
        $this->insertComment($dbLayer, $postId);

        $I->amOnPage('https://localhost/');
        $I->seeResponseCodeIs(200);
        $I->seeElement('.post-foot-comments a[href="/all/post-1#comments-title"][data-comment-count="1"]');

        $I->amOnPage('https://localhost/all/post-1');
        $I->seeElement('#comments-title');
    }

    public function testScheduledPostIsVisibleOnlyToItsAuthorAsAPreview(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $authorId = $this->userId($dbLayer, 'author');
        $postId = $this->insertScheduledPost($dbLayer, 'scheduled-preview', $authorId, time() + 3600);

        $I->amOnPage('https://localhost/');
        $I->dontSee('Scheduled preview');
        $I->amOnPage('https://localhost/all/scheduled-preview');
        $I->seeResponseCodeIs(404);

        $I->login('author', 'author');
        $I->amOnPage('https://localhost/');
        $I->see('Scheduled preview');
        $I->seeElement('.post-card.is-scheduled-preview[data-post-id="' . $postId . '"]');
        $I->see('Scheduled — visible only to you for now', '.post-scheduled-notice');

        $I->amOnPage('https://localhost/all/scheduled-preview');
        $I->seeResponseCodeIs(200);
        $I->seeElement('.post-card.is-scheduled-preview[data-post-id="' . $postId . '"]');
        $I->seeElement('meta[name="robots"][content="noindex, nofollow"]');
        $I->dontSeeElement('.post-card[data-analytics-content-type="post"]');
        $I->dontSeeElement('#comments-title');

        $I->logout();
        $I->amOnPage('https://localhost/all/scheduled-preview');
        $I->seeResponseCodeIs(404);
    }

    private function insertPost(DbLayer $dbLayer, int $number, ?int $authorId = null): int
    {
        $dbLayer
            ->insert(ContentSchema::TABLE_NAME)
            ->setValue('content_type', ':content_type')->setParameter('content_type', ContentType::POST->value)
            ->setValue('slug_scope', "'root'")
            ->setValue('created_at', ':time')->setParameter('time', 1_700_000_000 + $number)
            ->setValue('published_at', ':time')
            ->setValue('updated_at', ':time')
            ->setValue('revision', '1')
            ->setValue('title', ':title')->setParameter('title', 'Post ' . $number)
            ->setValue('excerpt', "''")
            ->setValue('body', ':text')->setParameter('text', '<p>Text ' . $number . '</p>')
            ->setValue('published', '1')
            ->setValue('featured', '0')
            ->setValue('comments_enabled', '1')
            ->setValue('series', "''")
            ->setValue('slug', ':url')->setParameter('url', 'all/post-' . $number)
            ->setValue('author_id', ':author_id')->setParameter('author_id', $authorId)
            ->setValue('id', (string)ContentIdAllocator::allocate($dbLayer))
            ->execute()
        ;

        return (int)$dbLayer->insertId();
    }

    private function insertScheduledPost(DbLayer $dbLayer, string $slug, int $authorId, int $scheduledAt): int
    {
        $dbLayer
            ->insert(ContentSchema::TABLE_NAME)
            ->values([
                'content_type'     => ':content_type',
                'slug_scope'       => "'root'",
                'slug'             => ':slug',
                'created_at'       => ':created_at',
                'published_at'     => 'NULL',
                'scheduled_at'     => ':scheduled_at',
                'updated_at'       => ':created_at',
                'revision'         => '1',
                'title'            => "'Scheduled preview'",
                'excerpt'          => "''",
                'body'             => "'<p>Private until publication.</p>'",
                'published'        => '0',
                'featured'         => '0',
                'comments_enabled' => '1',
                'series'           => "''",
                'author_id'        => ':author_id',
            ])
            ->setValue('id', (string)ContentIdAllocator::allocate($dbLayer))
            ->execute([
                'content_type' => ContentType::POST->value,
                'slug'         => 'all/' . $slug,
                'created_at'   => time(),
                'scheduled_at' => $scheduledAt,
                'author_id'    => $authorId,
            ])
        ;

        return (int)$dbLayer->insertId();
    }

    private function insertTag(DbLayer $dbLayer, string $name, string $slug): int
    {
        $dbLayer->insert('tags')->values([
            'name'        => ':name',
            'description' => "''",
            'modify_time' => ':modify_time',
            'url'         => ':url',
        ])->execute([
            'name'        => $name,
            'modify_time' => time(),
            'url'         => $slug,
        ]);

        return (int)$dbLayer->insertId();
    }

    private function insertComment(DbLayer $dbLayer, int $postId): void
    {
        $dbLayer->insert(CommentSchema::TABLE_NAME)->values([
            'content_type' => ':content_type',
            'content_id'   => ':content_id',
            'time'         => ':time',
            'ip'           => "'127.0.0.1'",
            'nick'         => "'Reader'",
            'email'        => "'reader@example.test'",
            'shown'        => '1',
            'text'         => "'Comment'",
        ])->execute([
            'content_type' => ContentType::POST->value,
            'content_id'   => $postId,
            'time'         => time(),
        ]);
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

    private function userName(DbLayer $dbLayer, int $userId): string
    {
        return (string)$dbLayer
            ->select('name')
            ->from('users')
            ->where('id = :id')->setParameter('id', $userId)
            ->execute()
            ->result()
        ;
    }

    private function setUserName(DbLayer $dbLayer, int $userId, string $name): void
    {
        $dbLayer
            ->update('users')
            ->set('name', ':name')->setParameter('name', $name)
            ->where('id = :id')->setParameter('id', $userId)
            ->execute()
        ;
    }
}
