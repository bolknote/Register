<?php

declare(strict_types = 1);

/** @var callable $trans */
/** @var bool $isTag */
/** @var bool $isCreating */
$toolsLabel = register_htmlencode($trans($isTag ? 'Tag tools' : 'Post tools'));
$editLabel = register_htmlencode($trans($isTag ? 'Edit tag inplace' : 'Edit post inplace'));
?>
<nav class="post-inplace-tools" aria-label="<?php echo $toolsLabel; ?>">
    <button class="post-inplace-button post-tools-menu-toggle" type="button" title="<?php echo $toolsLabel; ?>" aria-label="<?php echo $toolsLabel; ?>" aria-controls="<?php echo $toolsMenuId; ?>" aria-expanded="false">
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <circle cx="6" cy="12" r="1.5" />
            <circle cx="12" cy="12" r="1.5" />
            <circle cx="18" cy="12" r="1.5" />
        </svg>
    </button>
    <div class="post-tools-overflow" id="<?php echo $toolsMenuId; ?>">
    <button class="post-inplace-button post-edit-start" type="button" title="<?php echo $editLabel; ?>" aria-label="<?php echo $editLabel; ?>"<?php echo $isCreating ? ' hidden' : ''; ?>>
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <path d="M5.2 18.8 6.4 14.4 16.6 4.2a2.1 2.1 0 0 1 3 3L9.4 17.4l-4.2 1.4Z" />
            <path d="m14.7 6.1 3.2 3.2M6.4 14.4l3 3" />
        </svg>
        <span class="post-inplace-button-label"><?php echo $editLabel; ?></span>
    </button>
<?php if (!$isTag): ?>
    <button class="post-inplace-button post-delete-start" type="button" title="<?php echo $trans('Delete post inplace'); ?>" aria-label="<?php echo $trans('Delete post inplace'); ?>"<?php echo $isCreating ? ' hidden' : ''; ?>>
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <path d="M7.2 8.2 8 19.3h8l.8-11.1M5.2 6.2h13.6M9 6.2V4.5h6v1.7M10.2 10.3v6.4M13.8 10.3v6.4" />
        </svg>
        <span class="post-inplace-button-label"><?php echo $trans('Delete post inplace'); ?></span>
    </button>
<?php endif; ?>
    </div>
    <button class="post-inplace-button post-edit-menu" type="button" title="<?php echo register_htmlencode($trans('Editor tools')); ?>" aria-label="<?php echo register_htmlencode($trans('Editor tools')); ?>" aria-haspopup="menu" aria-expanded="false" hidden>
        <span class="post-edit-menu-face">
            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                <path d="M4 6h3m4 0h9M4 12h9m4 0h3M4 18h3m4 0h9" />
                <circle cx="9" cy="6" r="2" /><circle cx="15" cy="12" r="2" /><circle cx="9" cy="18" r="2" />
            </svg>
        </span>
    </button>
<?php if (!$isTag): ?>
    <button class="post-inplace-button post-edit-draft" type="button" title="<?php echo register_htmlencode($trans('Save post draft')); ?>" aria-label="<?php echo register_htmlencode($trans('Save post draft')); ?>" hidden>
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 3h8l4 4v14H6ZM14 3v5h4M9 12h6M9 16h6"/></svg>
    </button>
<?php endif; ?>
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
