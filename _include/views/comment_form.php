<?php

declare(strict_types = 1);

use Register\Core\Helper\StringHelper;

/** @var string $id */
/** @var string $action */
/** @var string $cancelReplyUrl */
/** @var string[] $syntaxHelpItems */
/** @var callable $trans */
/** @var string $antispamToken */
/** @var array<string, string> $commentFieldNames */
/** @var string|null $name */
/** @var string|null $email */
/** @var bool|null $subscribed */
/** @var string|null $text */
/** @var int|null $parent_id */
/** @var int|null $reply_number */
/** @var string|null $reply_name */
/** @var string|null $reply_target_url */
/** @var \Register\Core\Model\AuthenticatedPublicUser|null $authenticatedUser */

$name         ??= '';
$email        ??= '';
$subscribed   ??= false;
$text         ??= '';
$parent_id    = isset($parent_id) && $parent_id > 0 ? $parent_id : null;
$isReply      = $parent_id !== null;
$reply_number = isset($reply_number) && $reply_number > 0 ? $reply_number : 0;
$reply_name   ??= '';
$authenticatedUser ??= null;
$isCommentModerator = $authenticatedUser instanceof \Register\Core\Model\AuthenticatedPublicUser
    && $authenticatedUser->canHideComments;

$fieldName = static function (string $field) use ($commentFieldNames): string {
    if (!isset($commentFieldNames[$field])) {
        throw new \LogicException('A mutable comment field name is missing for "' . $field . '".');
    }

    return register_htmlencode($commentFieldNames[$field]);
};

$commentReturnPath = parse_url(html_entity_decode($action), PHP_URL_PATH);
if (!\is_string($commentReturnPath) || $commentReturnPath === '') {
    $commentReturnPath = '/';
}
$authLoginUrl = $makeLink('/auth') . '?return=' . rawurlencode($commentReturnPath . '#add-comment');
$authLogoutUrl = $makeLink('/auth/logout');

if ($authenticatedUser instanceof \Register\Core\Model\AuthenticatedPublicUser) {
    $name  = $authenticatedUser->commentName();
    $email = $authenticatedUser->email;
}

?>
<section class="comment-form-block" id="add-comment" aria-labelledby="<?php echo $isReply ? 'comment-reply-title' : 'comment-form-title'; ?>"<?php if ($isReply): ?> data-replying<?php endif; ?>>
    <h2 class="comment form" id="comment-form-title"<?php if ($isReply): ?> hidden<?php endif; ?>><?php echo $trans('Post a comment'); ?></h2>
    <div class="comment-reply-context"<?php if (!$isReply): ?> hidden<?php endif; ?>>
        <span id="comment-reply-title"><?php echo $trans('Replying to'); ?>
            <a class="comment-reply-target" href="<?php echo register_htmlencode($reply_target_url ?? ($reply_number > 0 ? '#' . $reply_number : '#comments-title')); ?>"><?php echo $reply_name !== '' ? StringHelper::nameHtml($reply_name) : '№&nbsp;' . $reply_number; ?></a>
        </span>
        <a class="comment-reply-cancel" href="<?php echo register_htmlencode($action); ?>" data-register-native-navigation data-keep-text="<?php echo register_htmlencode($trans('Keep reply text')); ?>"><?php echo $trans('Cancel reply'); ?></a>
    </div>
    <?php if ($authenticatedUser instanceof \Register\Core\Model\AuthenticatedPublicUser): ?>
    <div class="comment-public-auth">
        <span class="comment-public-auth-copy"><?php echo $trans('Commenting as'); ?> <strong><?php echo StringHelper::nameHtml($authenticatedUser->displayName()); ?></strong></span>
        <form class="comment-public-auth-logout public-auth-logout-form" method="post" action="<?php echo register_htmlencode($authLogoutUrl); ?>" data-public-auth-form="logout">
            <input type="hidden" name="csrf_token" value="<?php echo register_htmlencode($authenticatedUser->publicLogoutCsrfToken()); ?>">
            <input type="hidden" name="return_path" value="<?php echo register_htmlencode($commentReturnPath . '#add-comment'); ?>">
            <button type="submit"><?php echo $trans('Sign out'); ?></button>
        </form>
    </div>
    <?php endif; ?>
    <form method="post" name="post_comment" id="comment-form" data-comment-submit-flow data-comment-auth-url="<?php echo register_htmlencode($authLoginUrl); ?>" data-comment-review="<?php echo register_htmlencode($trans('The draft changed during sign-in. Review your comment before sending.')); ?>" data-comment-empty="<?php echo register_htmlencode($trans('Write your comment before sending.')); ?>" data-comment-heading="<?php echo register_htmlencode($trans('Identify yourself to send your comment')); ?>" data-comment-hint="<?php echo register_htmlencode($trans('Choose how to send your comment')); ?>" data-comment-storage-error="<?php echo register_htmlencode($trans('Unable to save your comment in this browser. Keep this page open and try again.')); ?>" action="<?php echo register_htmlencode($action); ?>">
        <div class="input text comment-text-input">
            <label id="comment-text-label" for="comment-text"<?php if ($isReply): ?> class="visually-hidden"<?php endif; ?>><?php echo $trans('Your comment'); ?></label>
            <?php
            $editorId    = 'comment-text';
            $editorName  = $commentFieldNames['text'];
            $editorValue = $text;
            $editorRows  = 9;
            require __DIR__ . '/comment_editor.php';
            ?>
        </div>
        <?php if ($authenticatedUser instanceof \Register\Core\Model\AuthenticatedPublicUser): ?>
        <div class="comment-authenticated-identity" hidden>
            <input type="hidden" name="<?php echo $fieldName('name'); ?>" value="<?php echo register_htmlencode($name); ?>">
            <input type="hidden" name="<?php echo $fieldName('email'); ?>" value="<?php echo register_htmlencode($email); ?>">
        </div>
        <?php else: ?>
        <div class="comment-identity" data-comment-guest-identity>
            <noscript><p><?php echo $trans('Confirm your email before the comment is published.'); ?></p></noscript>
            <p class="input name">
                <label for="comment-name"><?php echo $trans('Your name'); ?></label>
                <input id="comment-name" type="text" name="<?php echo $fieldName('name'); ?>" value="<?php echo register_htmlencode($name); ?>" maxlength="50" size="40" autocomplete="name" />
            </p>
            <p class="input email">
                <label for="comment-email"><?php echo $trans('Your email'); ?></label>
                <input id="comment-email" type="email" name="<?php echo $fieldName('email'); ?>" value="<?php echo register_htmlencode($email); ?>" maxlength="80" size="40" autocomplete="email" />
                <small><?php echo $trans('Email privacy note'); ?></small>
            </p>
        </div>
        <?php endif; ?>
        <?php if (!$isCommentModerator): ?>
        <div class="comment-options">
            <label for="subscribed" title="<?php echo $trans('Subscribe label title'); ?>"><input type="checkbox" id="subscribed" name="<?php echo $fieldName('subscribed'); ?>" <?php if ($subscribed) echo 'checked="checked" '; ?>/><?php echo $trans('Subscribe label'); ?></label>
        </div>
        <?php endif; ?>
        <details class="comment-formatting" id="comment-formatting">
            <summary><?php echo $trans('Formatting help'); ?></summary>
            <div class="comment-syntax"><?php foreach ($syntaxHelpItems as $item) { echo $item . "\n"; } ?></div>
        </details>
        <p class="visually-hidden" aria-hidden="true">
            <label>Homepage
                <input class="comment-form-trap" type="text" name="<?php echo $fieldName('homepage'); ?>" value="" tabindex="-1" autocomplete="off" /></label>
        </p>
        <input class="comment-form-id" type="hidden" name="<?php echo $fieldName('id'); ?>" value="<?php echo register_htmlencode($id); ?>" />
        <input type="hidden" name="antispam_token" value="<?php echo register_htmlencode($antispamToken); ?>" />
        <input class="comment-parent-id" type="hidden" name="<?php echo $fieldName('parent_id'); ?>" value="<?php echo $parent_id ?? ''; ?>" />
        <input class="comment-reply-number" type="hidden" name="<?php echo $fieldName('reply_number'); ?>" value="<?php echo $reply_number; ?>" />
        <input class="comment-reply-name" type="hidden" name="<?php echo $fieldName('reply_name'); ?>" value="<?php echo register_htmlencode($reply_name); ?>" />
        <p class="input buttons">
            <input class="comment-submit" type="submit" name="submit" value="<?php echo $trans($isReply ? 'Reply' : 'Send comment'); ?>"
                   data-comment-label="<?php echo register_htmlencode($trans('Send comment')); ?>" data-reply-label="<?php echo register_htmlencode($trans('Reply')); ?>" />
        </p>
    </form>
    <a class="comment-form-origin" href="<?php echo register_htmlencode($cancelReplyUrl); ?>" hidden></a>
</section>
