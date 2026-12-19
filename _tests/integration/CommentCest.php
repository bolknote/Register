<?php
/**
 * @copyright 2024 Roman Parpalak
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace integration;

use Register\Content\ContentIdAllocator;
use Register\Auth\PublicAuthSettings;
use Register\Auth\PublicAuthRepository;
use Register\Comment\Antispam\SpamAssessmentRepository;
use Register\Comment\CommentChangedEvent;
use Register\Comment\CommentChangeKind;
use Register\Comment\CommentSchema;
use Register\Comment\CommentImport;
use Register\Comment\CommentImportService;
use Register\Comment\CommentRepository;
use Register\Content\ContentId;
use Register\Content\ContentSchema;
use Register\Content\ContentType;
use Register\Comment\Antispam\SpamFeedbackService;
use Register\Core\Comment\Antispam\SpamAssessment;
use Register\Core\Comment\CommentHtml;
use Register\Core\Model\UserpicSchema;
use Register\Core\Pdo\DbLayer;
use Register\Module\VisitorIdentity\Manifest as VisitorIdentityManifest;
use Register\Module\VisitorIdentity\VisitorIdentityManager;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class CommentCest
{
    public function testDeferredGuestFormLoadsRussianCommentTranslations(\IntegrationTester $I): void
    {
        $I->setConfigValue('REGISTER_LANGUAGE', 'Russian');
        /** @var \Register\Core\Comment\CommentFormRenderer $renderer */
        $renderer = $I->grabService(\Register\Core\Comment\CommentFormRenderer::class);
        $request = \Symfony\Component\HttpFoundation\Request::create('https://localhost/example');
        $html = $renderer->render($request, ['id' => '1'], $renderer->createSession($request));
        $I->assertStringContainsString('После подтверждения почты первый комментарий будет проверен перед публикацией.', $html);
        $I->assertStringContainsString('Отправить комментарий', $html);
        $I->assertStringNotContainsString('Confirm your email before', $html);
        $I->assertStringNotContainsString('Send confirmation link', $html);
    }

    public function _before(\IntegrationTester $I): void
    {
        $I->setConfigValue(PublicAuthSettings::EMAIL_ENABLED_CONFIG_KEY, '1');
    }

    public function testReplyButtonOpensAFormWithoutJavascriptAndDoesNotPublishAnything(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $articleId = $this->insertArticle($dbLayer);
        $parentId = $this->insertComment($dbLayer, $articleId, 'Reply recipient', 'parent@example.test');
        $countBefore = (int)$dbLayer->select('COUNT(*)')->from(CommentSchema::TABLE_NAME)->execute()->result();

        $I->amOnPage('/thread-test');
        $I->seeElement('form.comment-reply-form[method="post"] button.comment-reply[type="submit"]');
        $I->dontSeeElement('#add-comment[data-replying]');
        $I->dontSeeElement('a.comment-reply');
        $I->assertSame((string)$parentId, $I->grabAttributeFrom('button.comment-reply', 'value'));

        $I->sendPost('https://localhost/thread-test', ['comment_reply' => (string)$parentId, 'reply_number' => '1']);
        $I->seeResponseCodeIs(200);
        $I->seeElement('#comment-form');
        $I->seeElement('#add-comment[data-replying][aria-labelledby="comment-reply-title"]');
        $I->seeElement('#comment-form-title[hidden]');
        $I->seeElement('.comment-reply-target[href$="/thread-test#comment-' . $parentId . '"]');
        $I->see('Cancel reply', '.comment-reply-cancel');
        $I->seeElement('#comment-text[placeholder="Write a reply…"][aria-labelledby="comment-reply-title"]');
        $I->seeElement('.comment-submit[value="Reply"]');
        $I->seeElement('.comment-formatting summary');
        $I->see('Reply recipient', '.comment-reply-context');
        $I->assertSame((string)$parentId, $I->grabAttributeFrom('.comment-parent-id', 'value'));
        $I->assertSame('1', $I->grabAttributeFrom('.comment-reply-number', 'value'));
        $I->seeElement('a.comment-reply-cancel[href$="/thread-test"]');
        $I->dontSee('Please enter your comment');
        $I->assertSame($countBefore, (int)$dbLayer->select('COUNT(*)')->from(CommentSchema::TABLE_NAME)->execute()->result());
        $I->assertSame([], $I->grabPublicAuthMails());

        $I->login('admin', 'admin');
        $I->sendPost('https://localhost/thread-test', ['comment_reply' => (string)$parentId, 'reply_number' => '1']);
        $I->seeResponseCodeIs(200);
        $I->see('admin', '.comment-public-auth');
        $I->assertSame($countBefore, (int)$dbLayer->select('COUNT(*)')->from(CommentSchema::TABLE_NAME)->execute()->result());
    }

    public function testReplySelectionRejectsAnInvalidHiddenOrForeignParent(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $articleId = $this->insertArticle($dbLayer);
        $parentId = $this->insertComment($dbLayer, $articleId, 'Reply recipient', 'parent@example.test');

        foreach (['', 'invalid', '0', '99999999999999999999999999'] as $parent) {
            $I->sendPost('/thread-test', ['comment_reply' => $parent]);
            $I->seeResponseCodeIs(404);
            $I->dontSeeElement('#comment-form');
        }

        $I->sendPost('/missing-page', ['comment_reply' => (string)$parentId]);
        $I->seeResponseCodeIs(404);
        $I->dontSeeElement('#comment-form');

        $dbLayer->update(CommentSchema::TABLE_NAME)->set('shown', '0')->where('id = :id')->setParameter('id', $parentId)->execute();
        $I->sendPost('/thread-test', ['comment_reply' => (string)$parentId]);
        $I->seeResponseCodeIs(404);
        $I->dontSeeElement('#comment-form');
    }

    public function testReplySelectionRespectsClosedComments(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $articleId = $this->insertArticle($dbLayer);
        $parentId = $this->insertComment($dbLayer, $articleId, 'Reply recipient', 'parent@example.test');
        $I->setConfigValue('REGISTER_ENABLED_COMMENTS', '0');

        $I->sendPost('/thread-test', ['comment_reply' => (string)$parentId]);
        $I->seeResponseCodeIs(403);
        $I->dontSeeElement('#comment-form');
    }

    public function testPreviewAcceptsAnEmptyParentId(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $this->insertArticle($dbLayer);
        $countBefore = (int)$dbLayer->select('COUNT(*)')->from(CommentSchema::TABLE_NAME)->execute()->result();

        $I->sendPost('https://localhost/thread-test', [
            'name'         => 'Preview author',
            'email'        => 'preview@example.test',
            'text'         => 'Top-level preview text',
            'parent_id'    => '',
            'reply_number' => '0',
            'reply_name'   => '',
            'preview'      => '1',
        ]);

        $I->seeResponseCodeIs(200);
        $I->see('Top-level preview text');
        $I->seeElement('.comment-preview-item');
        $I->seeElement('.comment-preview-item .comment-userpic-fallback');
        $I->dontSeeElement('.comment-preview-item .comment-reply');
        $I->assertSame($countBefore, (int)$dbLayer->select('COUNT(*)')->from(CommentSchema::TABLE_NAME)->execute()->result());
    }

    public function testGuestSignInLinksInTheHeaderAndCommentFormDiscourageCrawlers(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $this->insertArticle($dbLayer);

        $I->amOnPage('https://localhost/thread-test');

        $I->seeElement('.public-auth-login-button[rel="nofollow"][data-public-auth-open]');
        $I->dontSeeElement('.comment-public-auth-login');
        $I->dontSeeElement('.comment-public-auth');
        $I->seeElement('#comment-form[data-comment-submit-flow][data-comment-auth-url]');
        $I->seeElement('.comment-submit[value="Send comment"]');
    }

    public function testGuestAddressBecomesOneLinkAfterEmailConfirmationAndModeration(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $this->insertArticle($dbLayer);
        $address = 'https://example.test/article?a=1&b=2#section';
        $text = 'Read (' . $address . ').';
        $I->sendPost('https://localhost/thread-test', [
            'name'  => 'Reader',
            'email' => 'reader@example.test',
            'text'  => $text,
        ]);
        $I->seeResponseCodeIs(302);
        $I->amOnPage($this->callbackUrl($I->grabPublicAuthMails()[0]['message']));
        $I->see('Your comment is confirmed and awaiting moderation.', '[role="status"]');

        $comment = $dbLayer->select('id', 'text')->from(CommentSchema::TABLE_NAME)
            ->where('nick = :nick')->setParameter('nick', 'Reader')->execute()->fetchAssoc();
        $I->assertIsArray($comment);
        $I->assertSame($text, CommentHtml::plainText((string)$comment['text']));
        $I->assertSame($text, CommentHtml::mailText((string)$comment['text']));

        /** @var SpamFeedbackService $feedback */
        $feedback = $I->grabService(SpamFeedbackService::class);
        $I->assertTrue($feedback->markHam((int)$comment['id'], ContentType::PAGE));
        $I->amOnPage('https://localhost/thread-test');
        $I->see($address, '.comment-body a[href="' . $address . '"][rel="nofollow ugc"]');
        $I->assertSame([$address], $I->grabMultiple('.comment-body a'));
    }

    public function testSavesATopLevelCommentWithAnEmptyParentId(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $this->insertArticle($dbLayer);

        $I->sendPost('https://localhost/thread-test', [
            'name'      => 'Top-level author',
            'email'     => 'top-level@example.test',
            'text'      => 'Top-level comment text',
            'parent_id' => '',
        ]);

        $I->seeResponseCodeIs(302);
        $I->assertSame(0, (int)$dbLayer
            ->select('COUNT(*)')
            ->from(CommentSchema::TABLE_NAME)
            ->where('nick = :nick')->setParameter('nick', 'Top-level author')
            ->execute()
            ->result());
        $I->amOnPage($this->callbackUrl($I->grabPublicAuthMails()[0]['message']));
        $I->seeResponseCodeIs(200);
        $I->see('Your comment is confirmed and awaiting moderation.', '[role="status"]');

        $comment = $dbLayer
            ->select('parent_id', 'text')
            ->from(CommentSchema::TABLE_NAME)
            ->where('nick = :nick')->setParameter('nick', 'Top-level author')
            ->execute()
            ->fetchAssoc()
        ;
        $I->assertIsArray($comment);
        $I->assertNull($comment['parent_id']);
        $I->assertSame('Top-level comment text', CommentHtml::plainText((string)$comment['text']));
    }

    public function testNonExistentPage(\IntegrationTester $I): void
    {
        $I->sendPost('https://localhost/some-non-existent-url', [
            'name'  => 'Name',
            'email' => 'a@example.com',
            'text'  => 'text',
        ]);
        $I->see('The destination page cannot be detected due to an error');
    }

    public function testAuthenticatedOwnerUsesAccountIdentityInTheRichEditor(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        /** @var VisitorIdentityManager $identityManager */
        $identityManager = $I->grabService(VisitorIdentityManager::class);
        $this->insertArticle($dbLayer);
        $dbLayer
            ->update('users')
            ->set('email', "''")
            ->where("login = 'admin'")
            ->execute()
        ;

        $I->sendJson('https://localhost/_visitor/resolve', [
            'trackPage' => false,
        ], headers: ['Origin' => 'https://localhost']);
        $resolved = $I->grabJson();
        $I->assertIsArray($resolved);
        $visitorId = $identityManager->visitorIdFromToken((string)($resolved['token'] ?? ''));
        $I->assertNotNull($visitorId);

        $I->login('admin', 'admin');
        $I->amOnPage('https://localhost/thread-test');
        $I->seeElement('#comment-form [data-comment-editor]');
        $I->seeElement('#comment-form .comment-editor-toolbar');
        $I->see('You:', '.comment-public-auth');
        $I->see('admin', '.comment-public-auth');
        $I->dontSeeElement('#comment-form [data-comment-guest-identity]');
        $I->dontSeeElement('#comment-form .comment-options');
        $I->dontSeeElement('#comment-form input[name="show_email"]');
        $I->dontSeeElement('#comment-form .comment-preview');

        $I->sendPost('https://localhost/thread-test', [
            'name'       => 'Spoofed name',
            'email'      => 'spoofed@example.test',
            'subscribed' => '1',
            'text'       => '<p><strong>Owner</strong> comment</p>',
        ]);
        $I->seeResponseCodeIs(302);

        $comment = $dbLayer
            ->select('nick', 'email', 'user_id', 'visitor_id', 'subscribed', 'text')
            ->from(CommentSchema::TABLE_NAME)
            ->where('nick = :nick')->setParameter('nick', 'admin')
            ->execute()
            ->fetchAssoc()
        ;
        $I->assertIsArray($comment);
        $I->assertSame('admin', $comment['nick']);
        $I->assertSame('', $comment['email']);

        $userId = (int)$dbLayer->select('id')->from('users')->where("login = 'admin'")->execute()->result();
        $I->assertSame($userId, (int)$comment['user_id']);
        $I->assertSame($visitorId, $comment['visitor_id']);
        $I->assertSame(0, (int)$comment['subscribed']);
        $I->assertSame(1, (int)$dbLayer
            ->select('COUNT(*)')
            ->from(VisitorIdentityManifest::USER_LINK_TABLE)
            ->where('visitor_id = :visitor_id')->setParameter('visitor_id', $visitorId)
            ->andWhere('user_id = :user_id')->setParameter('user_id', $userId)
            ->execute()
            ->result());
        $I->assertSame('Owner comment', CommentHtml::plainText((string)$comment['text']));
        $I->assertStringContainsString('<strong>Owner</strong>', (string)$comment['text']);
    }

    public function testAuthenticatedParticipantCanSubscribeToADiscussion(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $this->insertArticle($dbLayer);

        $I->login('guest', 'guest');
        $I->amOnPage('https://localhost/thread-test');
        $I->seeElement('#comment-form .comment-options #subscribed');
    }

    public function testAuthenticatedCommentUsesTheNewestUserpicByCreationTime(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $this->insertArticle($dbLayer);

        $userId = (int)$dbLayer
            ->select('id')
            ->from('users')
            ->where("login = 'admin'")
            ->execute()
            ->result()
        ;

        $newestUserpicId = $this->insertUserpic($dbLayer, 'newest', 200);
        $staleUserpicId  = $this->insertUserpic($dbLayer, 'stale', 100);
        $I->assertGreaterThan($newestUserpicId, $staleUserpicId);

        foreach ([$newestUserpicId, $staleUserpicId] as $userpicId) {
            $dbLayer
                ->insert(UserpicSchema::USER_LINK_TABLE_NAME)
                ->setValue('user_id', ':user_id')->setParameter('user_id', $userId)
                ->setValue('userpic_id', ':userpic_id')->setParameter('userpic_id', $userpicId)
                ->execute()
            ;
        }

        $I->login('admin', 'admin');
        $I->sendPost('https://localhost/thread-test', [
            'text' => 'Comment with the chronologically newest userpic',
        ]);
        $I->seeResponseCodeIs(302);

        $savedUserpicId = (int)$dbLayer
            ->select('userpic_id')
            ->from(CommentSchema::TABLE_NAME)
            ->where('user_id = :user_id')->setParameter('user_id', $userId)
            ->orderBy('id DESC')
            ->limit(1)
            ->execute()
            ->result()
        ;
        $I->assertSame($newestUserpicId, $savedUserpicId);
    }

    public function testSavesAndRendersAReplyAsARealBranch(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $articleId = $this->insertArticle($dbLayer);
        $parentId  = $this->insertComment($dbLayer, $articleId, 'Parent', 'reader@example.test');

        $I->sendPost('https://localhost/thread-test', [
            'name'         => 'Reply author',
            'email'        => 'reply@example.test',
            'text'         => 'A nested reply',
            'parent_id'    => (string)$parentId,
            'reply_number' => '1',
            'reply_name'   => 'Parent',
        ]);
        $I->seeResponseCodeIs(302);
        $I->assertSame(0, (int)$dbLayer
            ->select('COUNT(*)')
            ->from(CommentSchema::TABLE_NAME)
            ->where('nick = :nick')->setParameter('nick', 'Reply author')
            ->execute()
            ->result());
        $I->amOnPage($this->callbackUrl($I->grabPublicAuthMails()[0]['message']));
        $I->seeResponseCodeIs(200);
        $I->see('Your comment is confirmed and awaiting moderation.', '[role="status"]');

        $reply = $dbLayer
            ->select('id', 'parent_id', 'text', 'shown')
            ->from(CommentSchema::TABLE_NAME)
            ->where('nick = :nick')->setParameter('nick', 'Reply author')
            ->execute()
            ->fetchAssoc()
        ;
        $I->assertIsArray($reply);
        $I->assertSame($parentId, (int)$reply['parent_id']);
        $I->assertSame('A nested reply', CommentHtml::plainText((string)$reply['text']));
        $I->assertSame(0, (int)$reply['shown']);

        /** @var SpamFeedbackService $feedback */
        $feedback = $I->grabService(SpamFeedbackService::class);
        $I->assertTrue($feedback->markHam((int)$reply['id'], ContentType::PAGE));

        $I->amOnPage('https://localhost/thread-test');
        $I->seeElement(
            '[data-comment-id="' . $parentId . '"] .comment-children [data-comment-id="' . (int)$reply['id'] . '"]'
        );
        $I->seeElement('[data-comment-id="' . $parentId . '"] .comment-reply');
    }

    public function testRendersAStoredUserpicWithoutAPlaceholder(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $articleId = $this->insertArticle($dbLayer);

        $dbLayer
            ->insert('userpics')
            ->setValue('storage_key', "'userpics/example.jpg'")
            ->setValue('content_hash', ':content_hash')->setParameter('content_hash', str_repeat('a', 64))
            ->setValue('mime_type', "'image/jpeg'")
            ->setValue('width', '80')
            ->setValue('height', '80')
            ->setValue('byte_size', '1024')
            ->setValue('created_time', ':time')->setParameter('time', time())
            ->execute()
        ;
        $userpicId = (int)$dbLayer->insertId();
        $commentId = $this->insertComment($dbLayer, $articleId, 'Userpic author', 'avatar@example.test', $userpicId);

        $I->amOnPage('https://localhost/thread-test');
        $I->seeElement('[data-comment-id="' . $commentId . '"].has-userpic');
        $I->seeElement(
            '[data-comment-id="' . $commentId . '"] .comment-userpic img[src="/_tests/_output/images/userpics/example.jpg"]'
        );
        $I->dontSeeElement('[data-comment-id="' . $commentId . '"] .comment-userpic-fallback');
    }

    public function testImportedEditPreservesAnExistingGuestUserpic(\IntegrationTester $I): void
    {
        /** @var DbLayer $db */
        $db = $I->grabService(DbLayer::class);
        $contentId = ContentId::page($this->insertArticle($db));
        $userpicId = $this->insertUserpic($db, 'imported-guest', time());
        $commentId = $this->insertComment($db, $contentId->value, 'Imported author', '', $userpicId);
        /** @var CommentImportService $importer */
        $importer = $I->grabService(CommentImportService::class);
        $I->assertTrue($importer->synchronize($commentId, new CommentImport(
            $contentId, 'Imported author', 'An updated imported comment', null, time(),
        )));
        /** @var CommentRepository $comments */
        $comments = $I->grabService(CommentRepository::class);
        $I->assertSame($userpicId, $comments->find($commentId)?->userpicId);
    }

    public function testRendersInitialsWhenACommentHasNoStoredUserpic(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $articleId = $this->insertArticle($dbLayer);
        $commentId = $this->insertComment(
            $dbLayer,
            $articleId,
            'Евгений Степанищев (bolknote.ru)',
            'author@example.test',
        );

        $I->amOnPage('https://localhost/thread-test');
        $selector = '[data-comment-id="' . $commentId . '"]';
        $I->seeElement($selector . '.has-userpic');
        $I->see('ЕС', $selector . ' .comment-userpic-fallback');
        $I->seeElement($selector . ' .comment-userpic-fallback[class*="comment-userpic-color-"]');
        $I->dontSeeElement($selector . ' .comment-userpic img');
    }

    public function testRejectsAReplyToAnUnavailableComment(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $countBefore = (int)$dbLayer->select('COUNT(*)')->from(CommentSchema::TABLE_NAME)->execute()->result();

        $I->sendPost('https://localhost/', [
            'name'      => 'Reply author',
            'email'     => 'reply@example.test',
            'text'      => 'Must not be saved',
            'parent_id' => '999999',
        ]);

        $I->seeResponseCodeIs(200);
        $I->see('The comment you replied to is no longer available');
        $I->assertSame($countBefore, (int)$dbLayer->select('COUNT(*)')->from(CommentSchema::TABLE_NAME)->execute()->result());
    }

    public function testModeratorCanEditAndRemoveSpamWithoutBreakingTheThread(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer  = $I->grabService(DbLayer::class);
        $articleId = $this->insertArticle($dbLayer);
        $parentId  = $this->insertComment($dbLayer, $articleId, 'Suspicious author', 'spam@example.test', text: 'Original suspicious text');
        $childId   = $this->insertComment($dbLayer, $articleId, 'Reader', 'reader@example.test', parentId: $parentId, text: 'Visible answer');

        $I->amOnPage('https://localhost/thread-test');
        $I->dontSeeElement('[data-comment-id="' . $parentId . '"] > .comment-moderation');

        $I->login('admin', 'admin');
        $I->amOnPage('https://localhost/thread-test');
        $I->seeElement('[data-comment-id="' . $parentId . '"] > .comment-moderation');

        $editToken = (string)$I->grabAttributeFrom(
            '[data-comment-id="' . $parentId . '"] > .comment-edit-form input[name="moderation_token"]',
            'value',
        );
        $I->sendPost('https://localhost/comment-moderate', [
            'moderation_action' => 'edit',
            'target_type'       => ContentType::PAGE->value,
            'comment_id'        => (string)$parentId,
            'comment_anchor'    => '1',
            'moderation_token'  => $editToken,
            'return_to'         => '/thread-test',
            'text'              => 'Edited suspicious text',
        ]);
        $I->seeResponseCodeIs(303);

        $I->amOnPage('https://localhost/thread-test');
        $I->see('Edited suspicious text');

        $spamToken = (string)$I->grabAttributeFrom(
            '[data-comment-id="' . $parentId . '"] > .comment-moderation [data-moderation-action="spam"] input[name="moderation_token"]',
            'value',
        );
        $I->sendPost('https://localhost/comment-moderate', [
            'moderation_action' => 'spam',
            'target_type'       => ContentType::PAGE->value,
            'comment_id'        => (string)$parentId,
            'comment_anchor'    => '1',
            'moderation_token'  => $spamToken,
            'return_to'         => '/thread-test',
        ]);
        $I->seeResponseCodeIs(303);

        $I->amOnPage('https://localhost/thread-test');
        $I->dontSeeElement('[data-comment-id="' . $parentId . '"].is-spam');
        $I->dontSee('Edited suspicious text');
        $I->dontSee('Suspicious author');
        $I->seeElement('[data-comment-id="' . $parentId . '"].is-deleted > .comment-tombstone');
        $I->seeElement('[data-comment-id="' . $parentId . '"] .comment-children [data-comment-id="' . $childId . '"]');
        $I->see('Visible answer');

        /** @var SpamFeedbackService $spamFeedbackService */
        $spamFeedbackService = $I->grabService(SpamFeedbackService::class);
        $I->assertTrue($spamFeedbackService->markHam($parentId, ContentType::PAGE));

        $I->amOnPage('https://localhost/thread-test');
        $I->dontSeeElement('[data-comment-id="' . $parentId . '"].is-spam');
        $I->dontSeeElement('[data-comment-id="' . $parentId . '"] > .comment-moderation [data-moderation-action="ham"]');
        $I->seeElement('[data-comment-id="' . $parentId . '"] > .comment-moderation [data-moderation-action="spam"]');
        $I->see('Edited suspicious text');

        $spamToken = (string)$I->grabAttributeFrom(
            '[data-comment-id="' . $parentId . '"] > .comment-moderation [data-moderation-action="spam"] input[name="moderation_token"]',
            'value',
        );
        $I->sendPost('https://localhost/comment-moderate', [
            'moderation_action' => 'spam',
            'target_type'       => ContentType::PAGE->value,
            'comment_id'        => (string)$parentId,
            'comment_anchor'    => '1',
            'moderation_token'  => $spamToken,
            'return_to'         => '/thread-test',
        ]);
        $I->seeResponseCodeIs(303);

        $I->logout();
        $I->amOnPage('https://localhost/thread-test');
        $I->dontSee('Edited suspicious text');
        $I->dontSee('Suspicious author');
        $I->seeElement('[data-comment-id="' . $parentId . '"].is-deleted > .comment-tombstone');
        $I->seeElement('[data-comment-id="' . $parentId . '"] .comment-children [data-comment-id="' . $childId . '"]');
        $I->see('Visible answer');
    }

    public function testMarkedSpamDisappearsFromModeratorThread(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer   = $I->grabService(DbLayer::class);
        $articleId = $this->insertArticle($dbLayer);
        $commentId = $this->insertComment(
            $dbLayer,
            $articleId,
            'Spam author',
            'spam-leaf@example.test',
            text: 'Standalone spam must disappear',
        );
        $selector = '[data-comment-id="' . $commentId . '"]';

        $I->login('moderator', 'moderator');
        $I->amOnPage('https://localhost/thread-test');
        $I->seeElement($selector);

        $spamToken = (string)$I->grabAttributeFrom(
            $selector . ' > .comment-moderation [data-moderation-action="spam"] input[name="moderation_token"]',
            'value',
        );
        $I->sendPost('https://localhost/comment-moderate', [
            'moderation_action' => 'spam',
            'target_type'       => ContentType::PAGE->value,
            'comment_id'        => (string)$commentId,
            'comment_anchor'    => '1',
            'moderation_token'  => $spamToken,
            'return_to'         => '/thread-test',
        ]);
        $I->seeResponseCodeIs(303);

        $I->amOnPage('https://localhost/thread-test');
        $I->dontSeeElement($selector);
        $I->dontSee('Standalone spam must disappear');
        $I->dontSee('Spam author');
    }

    public function testAutomaticallyFlaggedPendingSpamRemainsVisibleToModeratorForDecision(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer   = $I->grabService(DbLayer::class);
        $articleId = $this->insertArticle($dbLayer);
        $commentId = $this->insertComment(
            $dbLayer,
            $articleId,
            'Suspicious author',
            'automatic-spam@example.test',
            text: 'Automatic spam verdict still needs a human decision',
        );
        $dbLayer
            ->update(CommentSchema::TABLE_NAME)
            ->set('shown', '0')
            ->set('sent', '0')
            ->where('id = :id')->setParameter('id', $commentId)
            ->execute()
        ;

        /** @var SpamAssessmentRepository $assessmentRepository */
        $assessmentRepository = $I->grabService(SpamAssessmentRepository::class);
        $assessmentRepository->save(
            new SpamAssessment(
                80,
                ['automatic_signal' => 80],
                str_repeat('t', 64),
                str_repeat('e', 64),
                str_repeat('i', 64),
                [],
            ),
            'spam',
            'local',
            ContentType::PAGE,
            $commentId,
        );

        $selector = '[data-comment-id="' . $commentId . '"]';
        $I->amOnPage('https://localhost/thread-test');
        $I->dontSee('Automatic spam verdict still needs a human decision');

        $I->login('moderator', 'moderator');
        $I->amOnPage('https://localhost/thread-test#comment-' . $commentId);
        $I->seeElement($selector . '.is-hidden');
        $I->seeElement('#comment-' . $commentId);
        $I->see('Automatic spam verdict still needs a human decision');
        $I->seeElement($selector . ' > .comment-moderation [data-moderation-action="show"]');
        $I->seeElement($selector . ' > .comment-moderation [data-moderation-action="spam"]');
    }

    public function testModeratorCanHideAndShowACommentFromThePublicThread(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer   = $I->grabService(DbLayer::class);
        $articleId = $this->insertArticle($dbLayer);
        $commentId = $this->insertComment(
            $dbLayer,
            $articleId,
            'Visibility author',
            'visibility@example.test',
            text: 'Visibility can be moderated in place',
        );
        $selector = '[data-comment-id="' . $commentId . '"]';

        $I->login('moderator', 'moderator');
        $I->amOnPage('https://localhost/thread-test');
        $I->seeElement($selector . ' > .comment-moderation [data-moderation-action="hide"]');
        $I->dontSeeElement($selector . ' > .comment-moderation [data-moderation-action="show"]');

        $hideToken = (string)$I->grabAttributeFrom(
            $selector . ' > .comment-moderation [data-moderation-action="hide"] input[name="moderation_token"]',
            'value',
        );
        $I->sendPost('https://localhost/comment-moderate', [
            'moderation_action' => 'hide',
            'target_type'       => ContentType::PAGE->value,
            'comment_id'        => (string)$commentId,
            'comment_anchor'    => '1',
            'moderation_token'  => $hideToken,
            'return_to'         => '/thread-test',
        ]);
        $I->seeResponseCodeIs(303);
        $I->assertSame(['shown' => 0, 'sent' => 1], $this->commentVisibility($dbLayer, $commentId));

        $I->amOnPage('https://localhost/thread-test');
        $I->seeElement($selector . '.is-hidden');
        $I->seeElement($selector . ' > .comment-moderation [data-moderation-action="show"]');
        $I->dontSeeElement($selector . ' > .comment-moderation [data-moderation-action="hide"]');
        $I->seeElement($selector . ' > .comment-actions .comment-reply[hidden][aria-disabled="true"]');

        $showToken = (string)$I->grabAttributeFrom(
            $selector . ' > .comment-moderation [data-moderation-action="show"] input[name="moderation_token"]',
            'value',
        );
        $I->sendPost('https://localhost/comment-moderate', [
            'moderation_action' => 'show',
            'target_type'       => ContentType::PAGE->value,
            'comment_id'        => (string)$commentId,
            'comment_anchor'    => '1',
            'moderation_token'  => $showToken,
            'return_to'         => '/thread-test',
        ]);
        $I->seeResponseCodeIs(303);
        $I->assertSame(['shown' => 1, 'sent' => 1], $this->commentVisibility($dbLayer, $commentId));

        $I->amOnPage('https://localhost/thread-test');
        $I->dontSeeElement($selector . '.is-hidden');
        $I->seeElement($selector . ' > .comment-moderation [data-moderation-action="hide"]');
        $I->dontSeeElement($selector . ' > .comment-moderation [data-moderation-action="show"]');
        $I->seeElement($selector . ' > .comment-actions .comment-reply:not([hidden])');

        $I->logout();
        $I->amOnPage('https://localhost/thread-test');
        $I->see('Visibility can be moderated in place');
    }

    public function testShowingACommentPublishesBeforeSubscriberNotificationAndAllowsReplies(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer   = $I->grabService(DbLayer::class);
        $articleId = $this->insertArticle($dbLayer);
        $subscriberId = $this->insertComment(
            $dbLayer,
            $articleId,
            'Subscribed reader',
            'subscriber@example.test',
            text: 'Subscribed root comment',
        );
        /** @var PublicAuthRepository $authRepository */
        $authRepository = $I->grabService(PublicAuthRepository::class);
        $subscriberUserId = $authRepository->findOrCreateIdentity(
            'email',
            'subscriber@example.test',
            'subscriber@example.test',
            'Subscribed reader',
        );
        $commentId = $this->insertComment(
            $dbLayer,
            $articleId,
            'Pending author',
            'pending@example.test',
            text: 'Pending comment to reveal',
        );
        $dbLayer
            ->update(CommentSchema::TABLE_NAME)
            ->set('subscribed', '1')
            ->set('user_id', ':user_id')->setParameter('user_id', $subscriberUserId)
            ->where('id = :id')->setParameter('id', $subscriberId)
            ->execute()
        ;
        $dbLayer
            ->update(CommentSchema::TABLE_NAME)
            ->set('shown', '0')
            ->set('sent', '0')
            ->where('id = :id')->setParameter('id', $commentId)
            ->execute()
        ;

        $I->login('moderator', 'moderator');
        $I->amOnPage('https://localhost/thread-test');

        $selector = '[data-comment-id="' . $commentId . '"]';
        $showToken = (string)$I->grabAttributeFrom(
            $selector . ' > .comment-moderation [data-moderation-action="show"] input[name="moderation_token"]',
            'value',
        );

        $subscriberMailCountAtPublication = null;
        /** @var \Symfony\Component\EventDispatcher\EventDispatcherInterface $eventDispatcher */
        $eventDispatcher = $I->grabService(EventDispatcherInterface::class);
        $eventDispatcher->addListener(
            CommentChangedEvent::class,
            static function (CommentChangedEvent $event) use (
                $I,
                $commentId,
                &$subscriberMailCountAtPublication,
            ): void {
                if ($event->commentId === $commentId && $event->kind === CommentChangeKind::PUBLISHED) {
                    $subscriberMailCountAtPublication = count($I->grabSubscriberMails());
                }
            },
        );

        $I->sendPost('https://localhost/comment-moderate', [
            'moderation_action' => 'show',
            'target_type'       => ContentType::PAGE->value,
            'comment_id'        => (string)$commentId,
            'comment_anchor'    => '2',
            'moderation_token'  => $showToken,
            'return_to'         => '/thread-test',
        ]);

        $I->seeResponseCodeIs(303);
        $I->assertSame(0, $subscriberMailCountAtPublication);
        $I->assertCount(1, $I->grabSubscriberMails());
        $I->assertSame(['shown' => 1, 'sent' => 1], $this->commentVisibility($dbLayer, $commentId));

        $I->sendPost('https://localhost/thread-test', [
            'name'      => 'Moderator reply',
            'email'     => 'moderator@example.test',
            'text'      => 'Reply immediately after publication',
            'parent_id' => (string)$commentId,
        ]);

        $I->seeResponseCodeIs(302);
        $I->assertSame(
            1,
            (int)$dbLayer
                ->select('COUNT(*)')
                ->from(CommentSchema::TABLE_NAME)
                ->where('parent_id = :parent_id')->setParameter('parent_id', $commentId)
                ->execute()
                ->result(),
        );
    }

    public function testDeletedCommentBecomesATombstoneAndKeepsItsReplies(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer  = $I->grabService(DbLayer::class);
        $articleId = $this->insertArticle($dbLayer);
        $parentId  = $this->insertComment($dbLayer, $articleId, 'Former author', 'former@example.test', text: 'Text that will be deleted');
        $childId   = $this->insertComment($dbLayer, $articleId, 'Reply author', 'reply@example.test', parentId: $parentId, text: 'Reply that stays');

        $I->login('admin', 'admin');
        $I->amOnPage('https://localhost/thread-test');

        $deleteToken = (string)$I->grabAttributeFrom(
            '[data-comment-id="' . $parentId . '"] > .comment-moderation [data-moderation-action="delete"] input[name="moderation_token"]',
            'value',
        );
        $I->sendPost('https://localhost/comment-moderate', [
            'moderation_action' => 'delete',
            'target_type'       => ContentType::PAGE->value,
            'comment_id'        => (string)$parentId,
            'comment_anchor'    => '1',
            'moderation_token'  => $deleteToken,
            'return_to'         => '/thread-test',
        ]);
        $I->seeResponseCodeIs(200);
        $I->seeElement('form input[name="undo_token"]');

        $I->sendPost('https://localhost/comment-moderate', [
            'moderation_action' => 'edit',
            'target_type'       => ContentType::PAGE->value,
            'comment_id'        => (string)$parentId,
            'comment_anchor'    => '1',
            'moderation_token'  => $deleteToken,
            'return_to'         => '/thread-test',
            'text'              => 'Attempted resurrection',
        ]);
        $I->seeResponseCodeIs(404);

        $I->logout();
        $I->amOnPage('https://localhost/thread-test');
        $I->seeElement('[data-comment-id="' . $parentId . '"].is-deleted > .comment-tombstone');
        $I->see('Comment deleted');
        $I->dontSee('Text that will be deleted');
        $I->dontSee('Former author');
        $I->seeElement('[data-comment-id="' . $parentId . '"] .comment-children [data-comment-id="' . $childId . '"]');
        $I->see('Reply that stays');
    }

    public function testModerationToolsFollowSeparateUserPermissions(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer   = $I->grabService(DbLayer::class);
        $articleId = $this->insertArticle($dbLayer);
        $commentId = $this->insertComment($dbLayer, $articleId, 'Author', 'author@example.test');
        $selector  = '[data-comment-id="' . $commentId . '"] > .comment-moderation';

        $I->login('power_moderator', 'power_moderator');
        $I->amOnPage('https://localhost/thread-test');
        $I->seeElement($selector . ' .comment-edit-start');
        $I->dontSeeElement($selector . ' [data-moderation-action="hide"]');
        $I->dontSeeElement($selector . ' [data-moderation-action="show"]');
        $I->dontSeeElement($selector . ' [data-moderation-action="delete"]');
        $I->dontSeeElement($selector . ' [data-moderation-action="spam"]');

        $I->logout();
        $I->login('moderator', 'moderator');
        $I->amOnPage('https://localhost/thread-test');
        $I->dontSeeElement($selector . ' .comment-edit-start');
        $I->seeElement($selector . ' [data-moderation-action="hide"]');
        $I->dontSeeElement($selector . ' [data-moderation-action="show"]');
        $I->seeElement($selector . ' [data-moderation-action="delete"]');
        $I->seeElement($selector . ' [data-moderation-action="spam"]');
        $I->dontSeeElement($selector . ' [data-moderation-action="ham"]');
    }

    /** @return array{shown: int, sent: int} */
    private function commentVisibility(DbLayer $dbLayer, int $commentId): array
    {
        $row = $dbLayer
            ->select('shown', 'sent')
            ->from(CommentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $commentId)
            ->execute()
            ->fetchAssoc()
        ;
        if (!is_array($row)) {
            throw new \RuntimeException('The moderated comment disappeared.');
        }

        return ['shown' => (int)$row['shown'], 'sent' => (int)$row['sent']];
    }

    private function callbackUrl(string $message): string
    {
        if (preg_match('~https?://[^\s]+/auth/email/callback\?token=[A-Za-z0-9_-]+~', $message, $matches) !== 1) {
            throw new \RuntimeException('The test email contains no callback URL.');
        }

        return $matches[0];
    }

    private function insertArticle(DbLayer $dbLayer): int
    {
        $dbLayer
            ->insert(ContentSchema::TABLE_NAME)
            ->setValue('content_type', ':content_type')->setParameter('content_type', ContentType::PAGE->value)
            ->setValue('parent_id', '1')
            ->setValue('slug_scope', "'root'")
            ->setValue('title', "'Thread test'")
            ->setValue('excerpt', "''")
            ->setValue('body', "'Page text'")
            ->setValue('created_at', ':time')->setParameter('time', time())
            ->setValue('published_at', ':time')
            ->setValue('updated_at', ':time')
            ->setValue('revision', '1')
            ->setValue('sort_order', '0')
            ->setValue('published', '1')
            ->setValue('featured', '0')
            ->setValue('comments_enabled', '1')
            ->setValue('slug', "'thread-test'")
            ->setValue('template', "'site.php'")
            ->setValue('id', (string)ContentIdAllocator::allocate($dbLayer))
            ->execute()
        ;

        return (int)$dbLayer->insertId();
    }

    private function insertComment(
        DbLayer $dbLayer,
        int     $articleId,
        string  $nick,
        string  $email,
        ?int    $userpicId = null,
        ?int    $parentId = null,
        string  $text = 'Parent text',
    ): int
    {
        $dbLayer
            ->insert(CommentSchema::TABLE_NAME)
            ->setValue('content_type', ':content_type')->setParameter('content_type', ContentType::PAGE->value)
            ->setValue('content_id', ':content_id')->setParameter('content_id', $articleId)
            ->setValue('parent_id', ':parent_id')->setParameter('parent_id', $parentId)
            ->setValue('userpic_id', ':userpic_id')->setParameter('userpic_id', $userpicId)
            ->setValue('time', ':time')->setParameter('time', time())
            ->setValue('ip', "'127.0.0.1'")
            ->setValue('nick', ':nick')->setParameter('nick', $nick)
            ->setValue('email', ':email')->setParameter('email', $email)
            ->setValue('subscribed', '0')
            ->setValue('shown', '1')
            ->setValue('sent', '1')
            ->setValue('good', '0')
            ->setValue('text', ':text')->setParameter('text', $text)
            ->execute()
        ;

        return (int)$dbLayer->insertId();
    }

    private function insertUserpic(DbLayer $dbLayer, string $name, int $createdTime): int
    {
        $hash = hash('sha256', $name);

        $dbLayer
            ->insert(UserpicSchema::TABLE_NAME)
            ->setValue('storage_key', ':storage_key')->setParameter('storage_key', 'userpics/' . $hash . '.jpg')
            ->setValue('content_hash', ':content_hash')->setParameter('content_hash', $hash)
            ->setValue('mime_type', "'image/jpeg'")
            ->setValue('width', '80')
            ->setValue('height', '80')
            ->setValue('byte_size', '1024')
            ->setValue('source_url', ':source_url')->setParameter('source_url', 'https://example.test/' . $name . '.jpg')
            ->setValue('created_time', ':created_time')->setParameter('created_time', $createdTime)
            ->execute()
        ;

        return (int)$dbLayer->insertId();
    }
}
