<?php

declare(strict_types = 1);

namespace integration;

use Register\Content\ContentId;
use Register\Content\ContentSchema;
use Register\Content\Tag;
use Register\Content\TagRepository;
use Register\Core\Pdo\DbLayer;
use Register\Live\LiveUpdateRepository;

final class EditorTagsCest
{
    public function textOnlySaveKeepsRenamedTagAndStaleTagChangesConflict(\IntegrationTester $I): void
    {
        [$id, $url, $values] = $this->post($I, 'Animal');
        $repository = $I->grabAdminService(TagRepository::class);
        $tagId = $repository->findOrCreateIdsByNames(['Animal'])[0];
        $this->rename($I, $tagId, 'Fauna');
        $I->sendAjaxPostRequest($url, [...$values, 'tags' => 'Animal, Plants']);
        $I->seeResponseCodeIs(409);
        $I->sendAjaxPostRequest($url, [...$values, 'body' => '<p>Updated.</p>']);
        $I->seeResponseCodeIs(200);
        $I->assertSame(['Fauna'], $this->storedPost($I, $id)['tags']);
        $I->assertSame([$tagId], array_column($repository->findForContent([ContentId::post($id)])['post:' . $id], 'id'));
        $I->assertNull($repository->findBySlug('animal-2'));
    }

    public function tagSpacingSurvivesAddingAnotherTag(\IntegrationTester $I): void
    {
        [$id, $url] = $this->post($I, 'Modern  Music');
        $I->amOnPage('https://localhost/');
        $values = $I->grabFormValues('.post-card[data-post-id="' . $id . '"] > .post-inplace-edit-form');
        $I->assertSame('Modern  Music', $values['tags']);
        $I->seeElement('.post-card[data-post-id="' . $id . '"] .post-tag-link[href="/tags/modern-music/"]');
        $I->sendAjaxPostRequest($url, [...$values, 'tags' => $values['tags'] . ', Live']);
        $I->seeResponseCodeIs(200);
        $I->assertSame(['Modern  Music', 'Live'], $this->storedPost($I, $id)['tags']);
    }

    public function adminCanRenameTagWithPunctuationWithoutChangingItsAddress(\IntegrationTester $I): void
    {
        $I->login('admin', 'admin');
        $repository = $I->grabAdminService(TagRepository::class);
        $id = $repository->findOrCreateIdsByNames(['C++'])[0];
        $url = 'https://localhost/_admin/index.php?entity=Tag&action=edit&id=' . $id;
        $I->amOnPage($url);
        $values = $I->grabFormValues('.edit-content > form');
        $I->sendAjaxPostRequest($url, [...$values, 'description' => 'New description']);
        $I->seeResponseCodeIs(200);
        $I->sendAjaxPostRequest($url, [...$values, 'name' => 'Two, names']);
        $I->seeResponseCodeIs(422);
        $I->assertSame('New description', $repository->findBySlug('c')?->description);
        $this->rename($I, $id, 'Язык «C++»');
        $renamed = $repository->findBySlug('c');
        $I->assertInstanceOf(Tag::class, $renamed);
        $I->assertSame('Язык «C++»', $renamed->name);
        $I->assertSame($id, $renamed->id);
    }

    public function pageTitleSavePreservesAllTagBindingsDespiteSqlLimitsAndRenames(\IntegrationTester $I): void
    {
        $I->login('admin', 'admin');
        $db = $I->grabAdminService(DbLayer::class);
        $repository = $I->grabAdminService(TagRepository::class);
        $pdo = $I->grabAdminService(\PDO::class);
        $id = (int)$db->select('id')->from(ContentSchema::TABLE_NAME)
            ->where("content_type = 'page'")->andWhere('parent_id IS NULL')->execute()->result();
        $contentId = ContentId::page($id);
        $names = array_map(static fn(int $i): string => str_repeat(chr(65 + $i), 130), range(0, 9));
        $ids = $repository->findOrCreateIdsByNames($names);
        $repository->replace($contentId, $ids);
        $mysql = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
        $url = 'https://localhost/_admin/index.php?entity=Article&action=edit&id=' . $id;
        if ($mysql) {
            $pdo->exec('SET SESSION group_concat_max_len=1024');
        }

        try {
            $I->amOnPage($url);
            $values = $I->grabFormValues('form[name="article-form"]');
            $I->assertSame(implode(', ', $names), $values['tags']);
            $this->rename($I, $ids[0], 'New name');
            $I->sendAjaxPostRequest($url, [...$values, 'title' => 'New title']);
            $I->seeResponseCodeIs(200);
            $I->assertSame($ids, array_column($repository->findForContent([$contentId])[(string)$contentId], 'id'));
        } finally {
            if ($mysql) {
                $pdo->exec('SET SESSION group_concat_max_len=DEFAULT');
            }
        }
    }

    private function rename(\IntegrationTester $I, int $tagId, string $name): void
    {
        $url = 'https://localhost/_admin/index.php?entity=Tag&action=edit&id=' . $tagId;
        $I->amOnPage($url);
        $I->sendAjaxPostRequest($url, [...$I->grabFormValues('.edit-content > form'), 'name' => $name]);
        $I->seeResponseCodeIs(200);
    }

    public function suggestedNamesWithPunctuationReuseExistingTagsOnPosts(\IntegrationTester $I): void
    {
        $repository = $I->grabService(TagRepository::class);
        $names = ['Серия «Белый парус»', 'C++', 'Выпуск №5'];
        $ids = $repository->findOrCreateIdsByNames($names);
        [$id, $url, $values] = $this->post($I, 'Mixed, Серия «Белый парус»');
        $I->assertSame(['Mixed', $names[0]], $this->storedPost($I, $id)['tags']);
        $I->amOnPage('https://localhost/_inplace/tags');
        $I->seeResponseCodeIs(200);

        $suggestions = $I->grabJson();
        $I->assertIsArray($suggestions);
        foreach ($names as $name) {
            $I->assertContains($name, $suggestions['tags']);
        }

        $before = $this->storedPost($I, $id);
        $I->sendAjaxPostRequest($url, [...$values, 'tags' => "C++, invalid\x01name"]);
        $I->seeResponseCodeIs(422);
        $I->assertSame($before, $this->storedPost($I, $id));
        $I->assertNull($repository->findBySlug('invalid-name'));

        $tags = 'серия «белый парус», C++, Выпуск №5, c++';
        $I->sendAjaxPostRequest($url, [...$values, 'tags' => $tags]);
        $I->seeResponseCodeIs(200);

        $contentId = ContentId::post($id);
        $assigned = $repository->findForContent([$contentId])[(string)$contentId];
        $I->assertSame($ids, array_column($assigned, 'id'));
        $I->assertSame($names, array_column($assigned, 'name'));

        $I->sendAjaxPostRequest($url, [...$values, 'tags' => $tags, 'body' => '<p>Updated.</p>',
            'revision' => (string)((int)$values['revision'] + 1)]);
        $I->seeResponseCodeIs(200);
        $I->assertSame($names, $this->storedPost($I, $id)['tags']);
    }

    public function pageEditorCanAssignAnExistingNameWithPunctuation(\IntegrationTester $I): void
    {
        $I->login('admin', 'admin');
        $db = $I->grabAdminService(DbLayer::class);
        $repository = $I->grabAdminService(TagRepository::class);
        $ids = $repository->findOrCreateIdsByNames(['Серия «Белый парус»', 'C++']);
        $id = (int)$db->select('id')->from(ContentSchema::TABLE_NAME)
            ->where("content_type = 'page'")->andWhere('parent_id IS NULL')->execute()->result();
        $url = 'https://localhost/_admin/index.php?entity=Article&action=edit&id=' . $id;
        $I->amOnPage($url);
        $values = $I->grabFormValues('form[name="article-form"]');
        $I->sendAjaxPostRequest($url, [...$values, 'tags' => 'Серия «Белый парус», C++']);
        $I->seeResponseCodeIs(200);

        $contentId = ContentId::page($id);
        $I->assertSame($ids, array_column($repository->findForContent([$contentId])[(string)$contentId], 'id'));
    }

    public function quotedDisplayNamesAndSymbolsSurvivePostCreationAndEditing(\IntegrationTester $I): void
    {
        $names = ['Series «ABC»', 'C++', 'C#', 'Books & "More"'];
        [$id, $url, $values] = $this->post($I, implode(', ', $names));
        $I->assertSame($names, $this->storedPost($I, $id)['tags']);
        $I->assertSame(implode(', ', $names), $values['tags']);
        $I->seeElement('.post-tag-link[href="/tags/series-abc/"]');
        $I->seeElement('.post-tag-link[href="/tags/c-2/"]');
        $I->sendAjaxPostRequest($url, [...$values, 'tags' => $values['tags'] . ', Another']);
        $I->seeResponseCodeIs(200);
        $I->assertSame([...$names, 'Another'], $this->storedPost($I, $id)['tags']);
    }

    public function creatingAPostRejectsOversizedTagsAndAcceptsTheUnicodeBoundary(\IntegrationTester $I): void
    {
        $I->login('admin', 'admin');
        $I->amOnPage('https://localhost/');

        $db = $I->grabService(DbLayer::class);
        $count = (int)$db->select('COUNT(*)')->from(ContentSchema::TABLE_NAME)->execute()->result();
        $tagCount = (int)$db->select('COUNT(*)')->from('tags')->execute()->result();
        $values = [
            'inplace_action' => 'create',
            'inplace_token' => (string)$I->grabAttributeFrom('.site-header-shell .post-create-template input[name="inplace_token"]', 'value'),
            'title' => 'Tag length boundary', 'body' => '<p>New post body.</p>',
            'published_at' => (string)(time() - 60), 'tags' => 'New tag, ' . str_repeat('Д', 192),
        ];
        $url = 'https://localhost/_inplace/post/new';
        $I->sendAjaxPostRequest($url, $values);
        $I->seeResponseCodeIs(422);
        $I->assertSame($count, (int)$db->select('COUNT(*)')->from(ContentSchema::TABLE_NAME)->execute()->result());
        $I->assertSame($tagCount, (int)$db->select('COUNT(*)')->from('tags')->execute()->result());

        $I->sendAjaxPostRequest($url, [...$values, 'tags' => str_repeat('Д', 191)]);
        $I->seeResponseCodeIs(200);
        $I->assertJsonSubResponseEquals(str_repeat('Д', 191), ['tags', 0, 'name']);
        $I->assertSame($count + 1, (int)$db->select('COUNT(*)')->from(ContentSchema::TABLE_NAME)->execute()->result());
    }

    public function editingAPostRejectsOversizedTagsWithoutChangingContent(\IntegrationTester $I): void
    {
        [$id, $url, $values] = $this->post($I);
        $db = $I->grabService(DbLayer::class);
        $before = $this->storedPost($I, $id);
        $tagCount = (int)$db->select('COUNT(*)')->from('tags')->execute()->result();
        $I->sendAjaxPostRequest($url, [...$values, 'body' => '<p>Retry this text.</p>', 'tags' => 'New tag, ' . str_repeat('Д', 192)]);
        $I->seeResponseCodeIs(422);
        $I->assertSame($before, $this->storedPost($I, $id));
        $I->assertSame($tagCount, (int)$db->select('COUNT(*)')->from('tags')->execute()->result());

        $I->sendAjaxPostRequest($url, [...$values, 'body' => '<p>Retry this text.</p>', 'tags' => str_repeat('Д', 191)]);
        $I->seeResponseCodeIs(200);
        $I->assertJsonSubResponseEquals((int)$values['revision'] + 1, ['revision']);
        $I->assertSame('<p>Retry this text.</p>', $this->storedPost($I, $id)['body']);
        $I->assertSame([str_repeat('Д', 191)], $this->storedPost($I, $id)['tags']);
    }

    public function equivalentPostTagsDoNotCreateRevisionsOrConflicts(\IntegrationTester $I): void
    {
        [$id, $url, $values] = $this->post($I);
        $before = $this->storedPost($I, $id);
        $updates = $I->grabService(LiveUpdateRepository::class);
        $cursor = $updates->currentCursor();
        $equivalent = [...$values, 'tags' => ' #mixed, ДВА, Mixed, два '];
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $I->sendAjaxPostRequest($url, $equivalent);
            $I->seeResponseCodeIs(200);
            $I->assertJsonSubResponseEquals((int)$values['revision'], ['revision']);
            $I->assertSame($before, $this->storedPost($I, $id));
            $I->assertSame($cursor, $updates->currentCursor());
        }

        $I->sendAjaxPostRequest($url, [...$values, 'body' => '<p>From another open tab.</p>']);
        $I->seeResponseCodeIs(200);
        $I->assertJsonSubResponseEquals((int)$values['revision'] + 1, ['revision']);
        $I->sendAjaxPostRequest($url, [...$values, 'revision' => (string)((int)$values['revision'] + 1),
            'body' => '<p>From another open tab.</p>', 'tags' => 'два, MIXED']);
        $I->seeResponseCodeIs(200);
        $I->assertJsonSubResponseEquals((int)$values['revision'] + 2, ['revision']);
        $I->assertSame(['Два', 'Mixed'], $this->storedPost($I, $id)['tags']);
    }

    public function pageTagLengthIsValidatedBeforeWritingContent(\IntegrationTester $I): void
    {
        $I->login('admin', 'admin');
        $db = $I->grabAdminService(DbLayer::class);
        $id = (int)$db->select('id')->from(ContentSchema::TABLE_NAME)
            ->where("content_type = 'page'")->andWhere('parent_id IS NULL')->execute()->result();
        $url = 'https://localhost/_admin/index.php?entity=Article&action=edit&id=' . $id;
        $I->amOnPage($url);
        $values = $I->grabFormValues('form[name="article-form"]');
        $before = $db->select('*')->from(ContentSchema::TABLE_NAME)->where('id = :id')->setParameter('id', $id)->execute()->fetchAssoc();
        $tagCount = (int)$db->select('COUNT(*)')->from('tags')->execute()->result();
        $I->sendAjaxPostRequest($url, [...$values, 'body' => '<p>Retry this page.</p>', 'tags' => 'New tag, ' . str_repeat('Д', 192)]);
        $I->seeResponseCodeIs(422);

        $payload = $I->grabJson();
        $I->assertIsArray($payload);
        $I->assertStringContainsString('191', $payload['field_errors']['tags'][0]);
        $I->assertSame($before, $db->select('*')->from(ContentSchema::TABLE_NAME)->where('id = :id')->setParameter('id', $id)->execute()->fetchAssoc());
        $I->assertSame($tagCount, (int)$db->select('COUNT(*)')->from('tags')->execute()->result());

        // Validate each name, allowing a combined list longer than the single-name limit.
        $I->sendAjaxPostRequest($url, [...$values, 'body' => '<p>Retry this page.</p>',
            'tags' => ' ' . str_repeat('Д', 191) . ' , ' . str_repeat('A', 191) . ' ']);
        $I->seeResponseCodeIs(200);
        $I->assertJsonSubResponseEquals((int)$values['revision'] + 1, ['revision']);
        $I->assertSame('<p>Retry this page.</p>', $db->select('body')->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $id)->execute()->result());
    }

    public function tagManagementRejectsNamesLargerThanTheStorageColumn(\IntegrationTester $I): void
    {
        $I->login('admin', 'admin');
        $id = $I->grabAdminService(TagRepository::class)->findOrCreateIdsByNames(['Managed tag'])[0];
        $url = 'https://localhost/_admin/index.php?entity=Tag&action=edit&id=' . $id;
        $I->amOnPage($url);
        $values = $I->grabFormValues('.edit-content > form');
        $db = $I->grabAdminService(DbLayer::class);
        $tagCount = (int)$db->select('COUNT(*)')->from('tags')->execute()->result();
        $I->sendAjaxPostRequest($url, [...$values, 'name' => str_repeat('Д', 192), 'url' => 'short-valid-url']);
        $I->seeResponseCodeIs(422);

        $payload = $I->grabJson();
        $I->assertIsArray($payload);
        $I->assertStringContainsString('191', $payload['field_errors']['name'][0]);
        $I->assertSame($tagCount, (int)$db->select('COUNT(*)')->from('tags')->execute()->result());
        $I->assertSame('Managed tag', $db->select('name')->from('tags')
            ->where('id = :id')->setParameter('id', $id)->execute()->result());
        $I->sendAjaxPostRequest($url, [...$values, 'name' => str_repeat('Д', 191), 'url' => 'short-valid-url']);
        $I->seeResponseCodeIs(200);
        $I->assertSame(str_repeat('Д', 191), $db->select('name')->from('tags')
            ->where('url = :url')->setParameter('url', 'short-valid-url')->execute()->result());
    }

    /** @return array{int, string, array<string, mixed>} */
    private function post(\IntegrationTester $I, string $tags = 'Mixed, Два'): array
    {
        $I->login('admin', 'admin');
        $I->amOnPage('https://localhost/');
        $I->sendAjaxPostRequest('https://localhost/_inplace/post/new', [
            'inplace_action' => 'create',
            'inplace_token' => (string)$I->grabAttributeFrom('.site-header-shell .post-create-template input[name="inplace_token"]', 'value'),
            'title' => 'Tag revision fixture', 'body' => '<p>Original post.</p>',
            'published_at' => (string)(time() - 60), 'tags' => $tags,
        ]);
        $I->seeResponseCodeIs(200);

        $payload = $I->grabJson();
        $I->assertIsArray($payload);
        $id = (int)$payload['id'];
        $I->amOnPage('https://localhost' . $payload['url']);

        return [$id, 'https://localhost/_inplace/post/' . $id,
            $I->grabFormValues('.post-card[data-post-id="' . $id . '"] > .post-inplace-edit-form')];
    }

    /** @return array<string, mixed> */
    private function storedPost(\IntegrationTester $I, int $id): array
    {
        $stored = $I->grabService(DbLayer::class)->select('title, body, revision, updated_at')->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $id)->execute()->fetchAssoc();
        $I->assertIsArray($stored);
        $contentId = ContentId::post($id);
        $stored['tags'] = array_map(static fn(Tag $tag): string => $tag->name,
            $I->grabService(TagRepository::class)->findForContent([$contentId])[(string)$contentId]);

        return $stored;
    }
}
