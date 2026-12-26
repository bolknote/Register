<?php

declare(strict_types = 1);

use Register\Core\Http\TrustedScriptNonceInjector;
use Register\Module\Blog\Model\DeferredPostPageContext;

/** @var callable $trans */
/** @var $author string */
/** @var $title string */
/** @var $title_link string */
/** @var $time string */
/** @var $create_time int */
/** @var $display_date string */
/** @var $text string */
/** @var $tags array */
/** @var $link string */
/** @var $commented bool */
/** @var $comment_num int */
/** @var $favorite bool */
/** @var string $favoritePostsUrl */
/** @var bool $showComments */
/** @var bool $enabledComments */
/** @var string|null $deferred_author */
/** @var string|null $deferred_see_also */
/** @var bool $scheduled_preview */
/** @var bool $draft_preview */
/** @var array{action_url: string, token: string, revision: int, return_to: string, create: bool}|null $inplace */

$heading     = empty($title_link) ? 'h1' : 'h2';
$inplaceData = isset($inplace) && \is_array($inplace) ? $inplace : null;
$isCreating  = $inplaceData !== null && ($inplaceData['create'] ?? false) === true;
$isScheduledPreview = !empty($scheduled_preview);
$isDraftPreview = !empty($draft_preview);
$isPrivatePreview = $isScheduledPreview || $isDraftPreview;
$postId      = (int)$id;
$editFormId  = 'post-inplace-edit-' . $postId;
$toolsMenuId = 'post-tools-menu-' . $postId;
$deleteDialogTitleId = 'post-delete-title-' . $postId;
$deleteDialogDescriptionId = 'post-delete-description-' . $postId;
$tagNames    = array_values(array_map(
    static fn(array $tag): string => (string)($tag['title'] ?? ''),
    \is_array($tags ?? null) ? $tags : [],
));
$analyticsSection = (string)($tagNames[0] ?? '');
?>
<article
    class="post-card<?php echo $inplaceData !== null ? ' is-manageable' : ''; ?><?php echo $isCreating ? ' is-creating' : ''; ?><?php echo $isScheduledPreview ? ' is-scheduled-preview' : ''; ?><?php echo $isDraftPreview ? ' is-draft-preview' : ''; ?>"
    data-post-id="<?php echo $postId; ?>"
    data-post-date-mode="<?php echo $isCreating || !empty($date_auto) ? 'now' : 'fixed'; ?>"
<?php if ($heading === 'h1' && !$isCreating && !$isPrivatePreview): ?>
    data-analytics-content-type="post"
    data-analytics-content-id="<?php echo $postId; ?>"
    data-analytics-author="<?php echo isset($deferred_author)
        ? DeferredPostPageContext::attributePlaceholder(DeferredPostPageContext::AUTHOR, $postId)
        : register_htmlencode($author); ?>"
    data-analytics-section="<?php echo register_htmlencode($analyticsSection); ?>"
    data-analytics-published-at="<?php echo (int)$create_time; ?>"
<?php endif; ?>
<?php if ($isCreating): ?>
    data-post-creating
<?php endif; ?>
>
<?php if ($inplaceData !== null): ?>
<form
    id="<?php echo $editFormId; ?>"
    class="post-inplace-edit-form"
    method="post"
    action="<?php echo register_htmlencode($inplaceData['action_url']); ?>"
    hidden
>
    <input name="title" type="hidden" value="<?php echo register_htmlencode($title); ?>">
    <textarea name="body" hidden><?php echo register_htmlencode($text); ?></textarea>
    <input name="tags" type="hidden" value="<?php echo register_htmlencode(implode(', ', $tagNames)); ?>">
    <input name="published_at" type="hidden" value="<?php echo (int)$create_time; ?>">
    <input name="uploaded_media_ids" type="hidden" value="">
<?php if (!$isCreating): ?>
    <input name="original_tags" type="hidden" value="<?php echo register_htmlencode(implode(', ', $tagNames)); ?>">
    <input name="slug" type="hidden" value="<?php echo register_htmlencode((string)($url ?? '')); ?>">
<?php endif; ?>
    <input type="hidden" name="inplace_action" value="<?php echo $isCreating ? 'create' : 'edit'; ?>">
    <input type="hidden" name="inplace_token" value="<?php echo register_htmlencode($inplaceData['token']); ?>">
    <input type="hidden" name="revision" value="<?php echo $inplaceData['revision']; ?>">
    <input type="hidden" name="return_to" value="<?php echo register_htmlencode($inplaceData['return_to']); ?>">
</form>
<p class="post-inplace-error post-inplace-edit-error" role="alert" tabindex="-1" hidden></p>
<dialog
    class="post-delete-confirmation"
    aria-modal="true"
    aria-labelledby="<?php echo $deleteDialogTitleId; ?>"
    aria-describedby="<?php echo $deleteDialogDescriptionId; ?>"
    hidden
>
    <h2 id="<?php echo $deleteDialogTitleId; ?>"><?php echo $trans('Confirm post deletion'); ?></h2>
    <p id="<?php echo $deleteDialogDescriptionId; ?>"><?php echo register_htmlencode(sprintf($trans('Delete warning'), $title)); ?></p>
    <form class="post-inplace-delete-form" method="post" action="<?php echo register_htmlencode($inplaceData['action_url']); ?>">
        <input type="hidden" name="inplace_action" value="delete">
        <input type="hidden" name="inplace_token" value="<?php echo register_htmlencode($inplaceData['token']); ?>">
        <input type="hidden" name="revision" value="<?php echo $inplaceData['revision']; ?>">
        <input type="hidden" name="return_to" value="<?php echo register_htmlencode($inplaceData['return_to']); ?>">
        <p class="post-inplace-error" role="alert" tabindex="-1" hidden></p>
        <div class="post-inplace-actions">
            <button class="post-delete-cancel" type="button"><?php echo $trans('Cancel post deletion'); ?></button>
            <button class="post-delete-confirm" type="submit"><?php echo $trans('Confirm post deletion'); ?></button>
        </div>
    </form>
</dialog>
<p class="post-inplace-status" role="status" hidden></p>
<?php endif; ?>
<?php if ($isScheduledPreview): ?>
<p class="post-scheduled-notice" role="status"><?php echo register_htmlencode($trans('Scheduled post preview')); ?></p>
<?php endif; ?>
<?php if ($isDraftPreview): ?>
<p class="post-draft-notice" role="status"><?php echo register_htmlencode($trans('Draft post preview')); ?></p>
<?php endif; ?>
<div class="post author"><?php echo $deferred_author ?? (!empty($author) ? register_htmlencode($author) : ''); ?></div>
<<?php echo $heading; ?> class="post head">
<?php if (!empty($title_link)) {?>
	<a href="<?php echo register_htmlencode($title_link); ?>"><span class="post-title-text"<?php echo $inplaceData !== null ? ' data-post-inplace-title' : ''; ?>><?php echo register_htmlencode($title); ?></span></a>
<?php } else {?>
	<span class="post-title-text"<?php echo $inplaceData !== null ? ' data-post-inplace-title' : ''; ?>><?php echo register_htmlencode($title); ?></span>
<?php } ?>
<?php if (!empty($favorite) && $favorite !== 2) {?>
    <a href="<?php echo $favoritePostsUrl; ?>" class="favorite-star" title="<?php echo $trans('Favorite posts'); ?>">★</a>
<?php } elseif (!empty($favorite)) {?>
    <span class="favorite-star" title="<?php echo $trans('Favorite posts'); ?>">★</span>
<?php } ?>
</<?php echo $heading; ?>>
<div class="post time">
    <time datetime="<?php echo gmdate(DATE_ATOM, (int)$create_time); ?>"<?php if (trim($display_date ?? '') === ''): ?> data-local-time="datetime" data-locale="<?php echo register_htmlencode($trans('locale')); ?>"<?php endif; ?>><?php echo register_htmlencode($time); ?></time>
<?php if ($inplaceData !== null): ?>
    <button class="post-inplace-date-button" type="button" title="<?php echo register_htmlencode($trans('Post publication date')); ?>" aria-label="<?php echo register_htmlencode($trans('Post publication date')); ?>" hidden>
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <rect x="4" y="5.5" width="16" height="14" rx="2"></rect>
            <path d="M8 3.5v4M16 3.5v4M4 9.5h16"></path>
        </svg>
    </button>
    <input class="post-inplace-datetime" type="datetime-local" step="1" tabindex="-1" aria-label="<?php echo register_htmlencode($trans('Post publication date')); ?>" hidden>
    <button class="post-inplace-date-now" type="button" title="<?php echo register_htmlencode($trans('Use current publication time')); ?>" aria-label="<?php echo register_htmlencode($trans('Use current publication time')); ?>" hidden>
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8"/><path d="M12 7v5l3 2"/></svg>
    </button>
<?php endif; ?>
</div>
<?php if ($inplaceData !== null): ?>
<nav class="post-inplace-tools" aria-label="<?php echo $trans('Post tools'); ?>">
    <button class="post-inplace-button post-tools-menu-toggle" type="button" title="<?php echo register_htmlencode($trans('Post tools')); ?>" aria-label="<?php echo register_htmlencode($trans('Post tools')); ?>" aria-controls="<?php echo $toolsMenuId; ?>" aria-expanded="false">
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <circle cx="6" cy="12" r="1.5" />
            <circle cx="12" cy="12" r="1.5" />
            <circle cx="18" cy="12" r="1.5" />
        </svg>
    </button>
    <div class="post-tools-overflow" id="<?php echo $toolsMenuId; ?>">
    <button class="post-inplace-button post-edit-start" type="button" title="<?php echo $trans('Edit post inplace'); ?>" aria-label="<?php echo $trans('Edit post inplace'); ?>"<?php echo $isCreating ? ' hidden' : ''; ?>>
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <path d="M5.2 18.8 6.4 14.4 16.6 4.2a2.1 2.1 0 0 1 3 3L9.4 17.4l-4.2 1.4Z" />
            <path d="m14.7 6.1 3.2 3.2M6.4 14.4l3 3" />
        </svg>
        <span class="post-inplace-button-label"><?php echo $trans('Edit post inplace'); ?></span>
    </button>
    <button class="post-inplace-button post-delete-start" type="button" title="<?php echo $trans('Delete post inplace'); ?>" aria-label="<?php echo $trans('Delete post inplace'); ?>"<?php echo $isCreating ? ' hidden' : ''; ?>>
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <path d="M7.2 8.2 8 19.3h8l.8-11.1M5.2 6.2h13.6M9 6.2V4.5h6v1.7M10.2 10.3v6.4M13.8 10.3v6.4" />
        </svg>
        <span class="post-inplace-button-label"><?php echo $trans('Delete post inplace'); ?></span>
    </button>
    </div>
    <button class="post-inplace-button post-edit-menu" type="button" title="<?php echo register_htmlencode($trans('Editor tools')); ?>" aria-label="<?php echo register_htmlencode($trans('Editor tools')); ?>" aria-haspopup="menu" aria-expanded="false" hidden>
        <span class="post-edit-menu-face">
            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                <path d="M4 6h3m4 0h9M4 12h9m4 0h3M4 18h3m4 0h9" />
                <circle cx="9" cy="6" r="2" /><circle cx="15" cy="12" r="2" /><circle cx="9" cy="18" r="2" />
            </svg>
        </span>
    </button>
    <button class="post-inplace-button post-edit-draft" type="button" title="<?php echo register_htmlencode($trans('Save post draft')); ?>" aria-label="<?php echo register_htmlencode($trans('Save post draft')); ?>" hidden>
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 3h8l4 4v14H6ZM14 3v5h4M9 12h6M9 16h6"/></svg>
    </button>
    <button class="post-inplace-button post-edit-save" type="button" title="<?php echo $trans('Save post changes'); ?>" aria-label="<?php echo $trans('Save post changes'); ?>" data-editor-shortcut="save" hidden>
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <path d="m5 12.2 4.2 4.2L19 6.8" />
        </svg>
        <span class="post-edit-save-label"><?php echo $trans('Save'); ?></span>
    </button>
    <button class="post-inplace-button post-edit-cancel" type="button" title="<?php echo $trans('Cancel post changes'); ?>" aria-label="<?php echo $trans('Cancel post changes'); ?>" data-editor-shortcut="cancel" hidden>
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <path d="m7 7 10 10M17 7 7 17" />
        </svg>
    </button>
</nav>
<?php endif; ?>
<?php
	echo '<div class="post body" data-post-inplace-body>'
        . TrustedScriptNonceInjector::markTrustedHtml($text)
        . '</div>';
	if (!empty($see_also))
		include __DIR__ . '/see_also.php';
	elseif (!empty($deferred_see_also))
		echo $deferred_see_also;
	include __DIR__ . '/post-foot.php';
?>
</article>
