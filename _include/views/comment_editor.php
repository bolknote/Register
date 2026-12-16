<?php

declare(strict_types = 1);

/** @var callable $trans */
/** @var string $editorId */
/** @var string|null $editorName */
/** @var string $editorValue */
/** @var int|null $editorRows */
/** @var bool|null $isReply */

$editorRows ??= 9;
$editorName ??= 'text';
$replyEditor = $editorId === 'comment-text' && ($isReply ?? false);
$editorHtml = \Register\Core\Comment\CommentHtml::editorHtml($editorValue, $trans('Wrote'), [
    'attachment' => $trans('Telegram attachment unavailable'),
    'photo' => $trans('Telegram image unavailable'),
    'video' => $trans('Telegram video unavailable'),
    'audio' => $trans('Telegram audio unavailable'),
    'multiple' => $trans('Telegram attachments unavailable'),
]);

?>
<div class="comment-editor" data-comment-editor>
    <div class="comment-editor-toolbar" role="toolbar" aria-label="<?php echo register_htmlencode($trans('Comment editor toolbar')); ?>" hidden>
        <button type="button" data-comment-command="bold" title="<?php echo register_htmlencode($trans('Bold')); ?>" aria-label="<?php echo register_htmlencode($trans('Bold')); ?>"><strong>B</strong></button>
        <button type="button" data-comment-command="italic" title="<?php echo register_htmlencode($trans('Italic')); ?>" aria-label="<?php echo register_htmlencode($trans('Italic')); ?>"><em>I</em></button>
        <button type="button" data-comment-command="strikeThrough" title="<?php echo register_htmlencode($trans('Strike')); ?>" aria-label="<?php echo register_htmlencode($trans('Strike')); ?>"><s>S</s></button>
        <span class="comment-editor-toolbar-separator" aria-hidden="true"></span>
        <button type="button" data-comment-command="link" title="<?php echo register_htmlencode($trans('Link')); ?>" aria-label="<?php echo register_htmlencode($trans('Link')); ?>">
            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M9.4 14.6 14.6 9.4M7.1 17H5.8a3.8 3.8 0 0 1 0-7.6h3.1M16.9 7h1.3a3.8 3.8 0 1 1 0 7.6h-3.1" /></svg>
        </button>
        <button type="button" data-comment-command="formatBlock" data-comment-command-value="blockquote" title="<?php echo register_htmlencode($trans('Quote')); ?>" aria-label="<?php echo register_htmlencode($trans('Quote')); ?>">“</button>
        <button type="button" data-comment-command="insertUnorderedList" title="<?php echo register_htmlencode($trans('Bulleted list')); ?>" aria-label="<?php echo register_htmlencode($trans('Bulleted list')); ?>">•≡</button>
        <button type="button" data-comment-command="insertOrderedList" title="<?php echo register_htmlencode($trans('Numbered list')); ?>" aria-label="<?php echo register_htmlencode($trans('Numbered list')); ?>">1≡</button>
        <span class="comment-editor-toolbar-separator" aria-hidden="true"></span>
        <button type="button" data-comment-command="removeFormat" title="<?php echo register_htmlencode($trans('Clear formatting')); ?>" aria-label="<?php echo register_htmlencode($trans('Clear formatting')); ?>">Tx</button>
        <?php if ($editorId === 'comment-text'): ?>
        <button type="button" class="comment-formatting-toggle" aria-controls="comment-formatting" aria-expanded="false"
                title="<?php echo register_htmlencode($trans('Formatting help')); ?>" aria-label="<?php echo register_htmlencode($trans('Formatting help')); ?>" hidden>?</button>
        <?php endif; ?>
    </div>
    <div class="comment-editor-link-panel" data-comment-link-panel hidden>
        <label>
            <span><?php echo $trans('Link address'); ?></span>
            <input type="url" inputmode="url" autocomplete="url" placeholder="https://" data-comment-link-input>
        </label>
        <div class="comment-editor-link-actions">
            <button type="button" data-comment-link-apply><?php echo $trans('Apply link'); ?></button>
            <button type="button" data-comment-link-remove><?php echo $trans('Remove link'); ?></button>
            <button type="button" data-comment-link-cancel><?php echo $trans('Cancel'); ?></button>
        </div>
    </div>
    <div
        class="comment-editor-surface"
        id="<?php echo register_htmlencode($editorId); ?>-editor"
        role="textbox"
        aria-multiline="true"
        aria-labelledby="<?php echo $replyEditor ? 'comment-reply-title' : register_htmlencode($editorId) . '-label'; ?>"
        data-placeholder="<?php echo register_htmlencode($trans($replyEditor ? 'Reply editor placeholder' : 'Comment editor placeholder')); ?>"
        <?php if ($editorId === 'comment-text'): ?>
        data-comment-placeholder="<?php echo register_htmlencode($trans('Comment editor placeholder')); ?>"
        data-reply-placeholder="<?php echo register_htmlencode($trans('Reply editor placeholder')); ?>"
        <?php endif; ?>
        contenteditable="true"
        spellcheck="true"
        hidden
    ></div>
    <textarea
        class="comment-editor-source"
        id="<?php echo register_htmlencode($editorId); ?>"
        cols="50"
        rows="<?php echo $editorRows; ?>"
        <?php if ($replyEditor): ?>
        aria-labelledby="comment-reply-title"
        placeholder="<?php echo register_htmlencode($trans('Reply editor placeholder')); ?>"
        <?php endif; ?>
        name="<?php echo register_htmlencode($editorName); ?>"
        maxlength="65535"
    ><?php echo register_htmlencode($editorHtml); ?></textarea>
</div>
