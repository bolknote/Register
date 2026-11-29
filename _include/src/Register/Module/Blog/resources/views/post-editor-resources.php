<?php

declare(strict_types = 1);

/** @var callable $trans */
/** @var array{tag_suggestions_url: string, ai_enabled: bool, ai_alt_enabled: bool, recovery_user_id: int} $editor_config */

$config = [
    'editError' => $trans('Post editing failed'),
    'applyError' => $trans('Post update apply failed'),
    'invalidContent' => $trans('Invalid post content'),
    'deletedMessage' => $trans('Post deleted'),
    'listLabel' => $trans('Post list'),
    'titleLabel' => $trans('Post title'),
    'bodyLabel' => $trans('Post text'),
    'htmlBlockLabel' => $trans('HTML block'),
    'htmlBlockEdit' => $trans('Edit HTML code'),
    'htmlBlockDone' => $trans('Finish editing HTML code'),
    'htmlBlockCode' => $trans('HTML code'),
    'htmlBlockRemove' => $trans('Remove HTML block'),
    'htmlBlockPreview' => $trans('HTML preview'),
    'tagsLabel' => $trans('Post tags'),
    'tagSuggestionsLabel' => $trans('Post tag suggestions'),
    'removeTagLabel' => $trans('Remove post tag'),
    'invalidTags' => $trans('Invalid post tags'),
    'mediaQueued' => $trans('Post media queued'),
    'mediaOptimizing' => $trans('Post media optimizing'),
    'mediaUploading' => $trans('Post media uploading'),
    'mediaUploadFailed' => $trans('Post media upload failed'),
    'mediaOptimizerUnavailable' => $trans('Post image processor unavailable'),
    'mediaUnsupported' => $trans('Unsupported dropped media'),
    'mediaClipboardUnavailable' => $trans('Post clipboard media unavailable'),
    'mediaCaptionPlaceholder' => $trans('Add image caption'),
    'aiWorking' => $trans('AI working'),
    'aiFailed' => $trans('AI request failed'),
    'aiNetworkError' => $trans('AI network error'),
    'aiTimeout' => $trans('AI timeout'),
    'aiUnchanged' => $trans('AI result unchanged'),
    'aiSourceChanged' => $trans('AI source changed'),
    'aiMediaPending' => $trans('AI media pending'),
    'aiApplied' => $trans('AI changes applied'),
    'aiProofreadClean' => $trans('AI proofreading clean'),
    'aiAltWorking' => $trans('AI image alt working'),
    'aiAltApplied' => $trans('AI image alt applied'),
    'aiAltFailed' => $trans('AI image alt failed'),
    'invalidLink' => $trans('Invalid link address'),
    'discardChangesWarning' => $trans('Discard post changes warning'),
    'titlePlaceholder' => $trans('New post title'),
    'tagsPlaceholder' => $trans('Post tags placeholder'),
    'deleteWarning' => $trans('Delete warning'),
    'tagSuggestionsUrl' => $editor_config['tag_suggestions_url'],
    'aiAltEnabled' => $editor_config['ai_alt_enabled'],
    'recoveryUserId' => $editor_config['recovery_user_id'],
    'recoveryFound' => $trans('Post recovery found'),
    'recoveryChanged' => $trans('Post recovery server changed'),
    'recoveryRestore' => $trans('Post recovery restore'),
    'recoveryDiscard' => $trans('Post recovery discard'),
    'recoveryDiscardWarning' => $trans('Post recovery discard warning'),
    'recoveryRestored' => $trans('Post recovery restored'),
    'recoveryUnavailable' => $trans('Post recovery unavailable'),
    'recoveryMedia' => $trans('Post recovery media'),
    'recoveryMarkup' => $trans('Post recovery markup'),
    'saveTimeout' => $trans('Post save timeout'),
    'saveWorking' => $trans('Post saving'),
    'saveDone' => $trans('Post saved'),
    'publishLabel' => $trans('Publish post'),
    'confirmPublish' => $trans('Confirm post publication'),
    'publishWarning' => $trans('Post publication warning'),
    'confirmSchedule' => $trans('Confirm post scheduling'),
    'scheduleWarning' => $trans('Post scheduling warning'),
    'scheduleLabel' => $trans('Schedule post'),
    'publishConfirmationError' => $trans('Post publication confirmation failed'),
    'draftNotice' => $trans('Draft post preview'),
    'creationRecovered' => $trans('Post creation recovered'),
];
?>
<div id="post-editor-resources" hidden data-config="<?php echo register_htmlencode(json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)); ?>">
<template class="post-editor-readability-template">
    <aside class="post-editor-readability" aria-label="<?php echo register_htmlencode($trans('Readability')); ?>" hidden>
        <div class="post-editor-readability-anchor">
            <button class="post-editor-readability-badge" type="button" aria-expanded="false"
                aria-label="<?php echo register_htmlencode($trans('Flesch reading ease')); ?>">
                <span class="post-editor-readability-dial" aria-hidden="true">
                    <span data-readability-value="flesch">—</span>
                </span>
            </button>
            <div class="post-editor-readability-popover" hidden>
                <div class="post-editor-readability-content">
                    <div class="post-editor-readability-heading">
                        <span><?php echo $trans('Flesch reading ease'); ?></span>
                        <div class="post-editor-readability-result">
                            <strong class="post-editor-readability-score" data-readability-value="flesch">—</strong>
                            <span class="post-editor-readability-level"
                                data-unavailable="<?php echo register_htmlencode($trans('Readability score unavailable')); ?>"
                                data-very-difficult="<?php echo register_htmlencode($trans('Very difficult to read')); ?>"
                                data-difficult="<?php echo register_htmlencode($trans('Difficult to read')); ?>"
                                data-fairly-difficult="<?php echo register_htmlencode($trans('Fairly difficult to read')); ?>"
                                data-moderate="<?php echo register_htmlencode($trans('Moderate difficulty')); ?>"
                                data-easy="<?php echo register_htmlencode($trans('Easy to read')); ?>"><?php echo $trans('Readability score unavailable'); ?></span>
                        </div>
                    </div>
                    <div class="post-editor-readability-scale" role="img" hidden
                        aria-label="<?php echo register_htmlencode($trans('Flesch scale guide from 0 to 100. Higher means easier to read.')); ?>">
                        <div class="post-editor-readability-track" aria-hidden="true"></div>
                        <div class="post-editor-readability-ticks" aria-hidden="true">
                            <span>0</span><span>30</span><span>50</span><span>60</span><span>70</span><span>100</span>
                        </div>
                        <div class="post-editor-readability-scale-ends" aria-hidden="true">
                            <span><?php echo $trans('Harder to read'); ?></span><span><?php echo $trans('Easier to read'); ?></span>
                        </div>
                    </div>
                    <details>
                        <summary><?php echo $trans('Readability details'); ?></summary>
                        <dl>
                            <dt><?php echo $trans('Reading time'); ?></dt>
                            <dd data-readability-value="seconds">—</dd>
                            <dt><?php echo $trans('Average words per sentence'); ?></dt>
                            <dd data-readability-value="sentence">—</dd>
                            <dt><?php echo $trans('Sentences with 25 or more words'); ?></dt>
                            <dd data-readability-value="long">—</dd>
                            <dt><?php echo $trans('Rare word forms'); ?></dt>
                            <dd data-readability-value="rare">—</dd>
                            <dt><?php echo $trans('Total words'); ?></dt>
                            <dd data-readability-value="words">—</dd>
                            <dt><?php echo $trans('Syllables per Russian word'); ?></dt>
                            <dd data-readability-value="syllables">—</dd>
                            <dt><?php echo $trans('Flesch–Kincaid'); ?></dt>
                            <dd data-readability-value="grade">—</dd>
                            <dt><?php echo $trans('Matskovsky index'); ?></dt>
                            <dd data-readability-value="matskovsky">—</dd>
                            <dt><?php echo $trans('Distinct word forms'); ?></dt>
                            <dd data-readability-value="variety">—</dd>
                        </dl>
                    </details>
                </div>
            </div>
        </div>
    </aside>
</template>
<template class="post-publish-template">
    <dialog class="post-media-conflict-dialog post-publish-confirmation" aria-modal="true">
        <header>
            <span><?php echo $trans('Editor'); ?></span>
            <h2 data-publish-heading></h2>
            <p class="post-publish-title" data-publish-title></p>
            <p data-publish-message></p>
        </header>
        <div class="post-media-conflict-actions post-publish-actions">
            <button type="button" data-publish-action="cancel" autofocus><?php echo $trans('Continue post editing'); ?></button>
            <button type="button" class="is-primary" data-publish-action="confirm"></button>
        </div>
    </dialog>
</template>
<template class="post-editor-context-menu-template">
    <div class="post-editor-context-menu" role="menu" aria-label="<?php echo register_htmlencode($trans('Editor context menu')); ?>" tabindex="-1">
        <header class="post-editor-context-header">
            <div class="post-editor-context-heading">
                <span class="post-editor-context-kicker"><?php echo $trans('Editor'); ?></span>
                <strong data-context-selection-only><?php echo $trans('Selected text'); ?></strong>
                <strong data-context-caret-only><?php echo $trans('Cursor position'); ?></strong>
                <strong data-context-image-only hidden><?php echo $trans('Image'); ?></strong>
            </div>
            <button class="post-editor-context-close" type="button" data-context-action="close-menu" aria-label="<?php echo register_htmlencode($trans('Close editor menu')); ?>" title="<?php echo register_htmlencode($trans('Close editor menu')); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" /></svg></button>
        </header>

        <div class="post-editor-context-main">
<?php if ($editor_config['ai_enabled']): ?>
            <section class="post-editor-context-section" data-context-selection-only>
                <h3><span class="post-editor-ai-mark" aria-hidden="true">✦</span> <?php echo $trans('AI for selection'); ?></h3>
                <button type="button" role="menuitem" data-context-ai-action="proofread">
                    <span><?php echo $trans('Proofread'); ?></span>
                </button>
                <button type="button" role="menuitem" data-context-ai-action="improve">
                    <span><?php echo $trans('Improve text'); ?></span>
                </button>
                <button type="button" role="menuitem" data-context-ai-action="shorten">
                    <span><?php echo $trans('Shorten text'); ?></span>
                </button>
            </section>

            <section class="post-editor-context-section" data-context-caret-only>
                <h3><span class="post-editor-ai-mark" aria-hidden="true">✦</span> <?php echo $trans('AI for whole text'); ?></h3>
                <button type="button" role="menuitem" data-context-ai-action="proofread">
                    <span><?php echo $trans('Proofread'); ?></span>
                </button>
                <button type="button" role="menuitem" data-context-ai-action="improve">
                    <span><?php echo $trans('Improve text'); ?></span>
                </button>
                <button type="button" role="menuitem" data-context-ai-action="shorten">
                    <span><?php echo $trans('Shorten text'); ?></span>
                </button>
                <button type="button" role="menuitem" data-context-ai-action="title">
                    <span><?php echo $trans('Suggest title'); ?></span>
                </button>
                <button type="button" role="menuitem" data-context-ai-action="tags">
                    <span><?php echo $trans('Suggest tags'); ?></span>
                </button>
            </section>
<?php endif; ?>

            <section class="post-editor-context-section">
                <h3><?php echo $trans('Inline formatting'); ?></h3>
                <div class="post-editor-format-row" role="group" aria-label="<?php echo register_htmlencode($trans('Inline formatting')); ?>">
                    <button type="button" data-context-action="bold" title="<?php echo register_htmlencode($trans('Bold')); ?>" aria-label="<?php echo register_htmlencode($trans('Bold')); ?>"><strong>B</strong></button>
                    <button type="button" data-context-action="italic" title="<?php echo register_htmlencode($trans('Italic')); ?>" aria-label="<?php echo register_htmlencode($trans('Italic')); ?>"><em>I</em></button>
                    <button type="button" data-context-action="strike" title="<?php echo register_htmlencode($trans('Strike')); ?>" aria-label="<?php echo register_htmlencode($trans('Strike')); ?>"><s>S</s></button>
                    <button type="button" data-context-action="inline-code" data-context-selection-only title="<?php echo register_htmlencode($trans('Inline code')); ?>" aria-label="<?php echo register_htmlencode($trans('Inline code')); ?>"><span class="post-editor-inline-code-glyph" aria-hidden="true">tt</span></button>
                    <button type="button" data-context-action="open-link" title="<?php echo register_htmlencode($trans('Link')); ?>" aria-label="<?php echo register_htmlencode($trans('Link')); ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9.5 14.5 14.5 9.5M7.4 16.6l-1.2 1.2a3.1 3.1 0 0 1-4.4-4.4l3.4-3.4a3.1 3.1 0 0 1 4.4 0M16.6 7.4l1.2-1.2a3.1 3.1 0 0 1 4.4 4.4L18.8 14a3.1 3.1 0 0 1-4.4 0" /></svg>
                    </button>
                    <button type="button" data-context-action="clear-format" title="<?php echo register_htmlencode($trans('Clear formatting')); ?>" aria-label="<?php echo register_htmlencode($trans('Clear formatting')); ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 19 14-14M9 5h10M14 5 7.8 19M5 19h6" /></svg>
                    </button>
                </div>
            </section>

            <section class="post-editor-context-section">
                <h3><?php echo $trans('Block style'); ?></h3>
                <div class="post-editor-block-row" role="group" aria-label="<?php echo register_htmlencode($trans('Block style')); ?>">
                    <button type="button" data-context-action="paragraph" title="<?php echo register_htmlencode($trans('Paragraph')); ?>" aria-label="<?php echo register_htmlencode($trans('Paragraph')); ?>">¶</button>
                    <button type="button" data-context-action="h2" title="<?php echo register_htmlencode($trans('Header 2')); ?>" aria-label="<?php echo register_htmlencode($trans('Header 2')); ?>">H2</button>
                    <button type="button" data-context-action="h3" title="<?php echo register_htmlencode($trans('Header 3')); ?>" aria-label="<?php echo register_htmlencode($trans('Header 3')); ?>">H3</button>
                    <button type="button" data-context-action="h4" title="<?php echo register_htmlencode($trans('Header 4')); ?>" aria-label="<?php echo register_htmlencode($trans('Header 4')); ?>">H4</button>
                    <button type="button" data-context-action="quote" title="<?php echo register_htmlencode($trans('Quote')); ?>" aria-label="<?php echo register_htmlencode($trans('Quote')); ?>">❝</button>
                    <button type="button" data-context-action="code" title="<?php echo register_htmlencode($trans('CODE')); ?>" aria-label="<?php echo register_htmlencode($trans('CODE')); ?>">&lt;/&gt;</button>
                    <button type="button" data-context-action="unordered-list" title="<?php echo register_htmlencode($trans('UL')); ?>">•≡</button>
                    <button type="button" data-context-action="ordered-list" title="<?php echo register_htmlencode($trans('OL')); ?>">1≡</button>
                </div>
            </section>

            <section class="post-editor-context-section" data-context-caret-only>
                <h3><?php echo $trans('Insert entity'); ?></h3>
                <div class="post-editor-entity-grid">
                    <button type="button" role="menuitem" data-context-action="html">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m8 7-5 5 5 5m8-10 5 5-5 5M14 4l-4 16" /></svg>
                        <span><?php echo $trans('HTML block'); ?></span>
                    </button>
                    <button type="button" role="menuitem" data-context-action="media">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="13" height="12" rx="2" /><path d="m5.5 13 3-3 4.8 4.8M12.5 7.5h.01M19 8v9.5a2.5 2.5 0 1 1-2-2.45V10l4-1" /></svg>
                        <span><?php echo $trans('Media'); ?></span>
                    </button>
                    <button type="button" role="menuitem" data-context-action="open-link">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9.5 14.5 14.5 9.5M7.4 16.6l-1.2 1.2a3.1 3.1 0 0 1-4.4-4.4l3.4-3.4a3.1 3.1 0 0 1 4.4 0M16.6 7.4l1.2-1.2a3.1 3.1 0 0 1 4.4 4.4L18.8 14a3.1 3.1 0 0 1-4.4 0" /></svg>
                        <span><?php echo $trans('Link'); ?></span>
                    </button>
                    <button type="button" role="menuitem" data-context-action="divider">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12h16" /></svg>
                        <span><?php echo $trans('Divider'); ?></span>
                    </button>
                </div>
            </section>

            <section class="post-editor-context-section post-editor-context-utility">
                <button type="button" role="menuitem" data-context-action="undo" aria-label="<?php echo register_htmlencode($trans('Undo')); ?>" title="<?php echo register_htmlencode($trans('Undo')); ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10h11a7 7 0 0 1 7 7M3 10l5-5M3 10l5 5" /></svg><kbd>⌘Z</kbd>
                </button>
                <button type="button" role="menuitem" data-context-action="redo" aria-label="<?php echo register_htmlencode($trans('Redo')); ?>" title="<?php echo register_htmlencode($trans('Redo')); ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 10H10a7 7 0 0 0-7 7M21 10l-5-5M21 10l-5 5" /></svg><kbd>⇧⌘Z</kbd>
                </button>
                <button type="button" role="menuitem" data-context-action="copy" data-context-selection-only aria-label="<?php echo register_htmlencode($trans('Copy')); ?>" title="<?php echo register_htmlencode($trans('Copy')); ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="8" y="8" width="12" height="12" rx="2" /><path d="M16 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h3" /></svg><kbd>⌘C</kbd>
                </button>
                <button type="button" role="menuitem" data-context-action="cut" data-context-selection-only aria-label="<?php echo register_htmlencode($trans('Cut')); ?>" title="<?php echo register_htmlencode($trans('Cut')); ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="6" cy="6" r="3" /><circle cx="6" cy="18" r="3" /><path d="m8.1 8.1 12.9 12.9M8.1 15.9 21 3" /></svg><kbd>⌘X</kbd>
                </button>
                <button type="button" role="menuitem" data-context-action="select-all" data-context-caret-only aria-label="<?php echo register_htmlencode($trans('Select all')); ?>" title="<?php echo register_htmlencode($trans('Select all')); ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="4" width="16" height="16" rx="2" stroke-dasharray="3 3" /></svg><kbd>⌘A</kbd>
                </button>
            </section>
            <section class="post-editor-context-section post-editor-document-actions">
                <button type="button" role="menuitem" data-context-action="save-draft" hidden>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h8l4 4v14H6ZM14 3v5h4M9 12h6M9 16h6"/></svg>
                    <?php echo $trans('Save post draft'); ?>
                </button>
                <button type="button" role="menuitem" data-context-action="discard-changes">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
                    <?php echo $trans('Discard edits'); ?>
                </button>
            </section>
        </div>

        <div class="post-editor-link-panel" hidden>
            <button class="post-editor-link-back" type="button" data-context-action="link-back">← <?php echo $trans('Back'); ?></button>
            <label>
                <span><?php echo $trans('Link address'); ?></span>
                <input type="text" inputmode="url" autocomplete="off" data-context-link-input placeholder="https://">
            </label>
            <p class="post-editor-link-error" role="alert" hidden></p>
            <div class="post-editor-link-actions">
                <button type="button" data-context-action="remove-link"><?php echo $trans('Remove link'); ?></button>
                <button type="button" class="post-editor-link-apply" data-context-action="apply-link"><span><?php echo $trans('Apply'); ?></span><kbd>↵</kbd></button>
            </div>
        </div>

        <div class="post-editor-image-panel" hidden>
            <div class="post-editor-image-options">
                <div class="post-editor-image-tools" role="group" aria-label="<?php echo register_htmlencode($trans('Image')); ?>">
                    <button type="button" data-context-action="open-link" title="<?php echo register_htmlencode($trans('Link')); ?>" aria-label="<?php echo register_htmlencode($trans('Link')); ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9.5 14.5 14.5 9.5M7.4 16.6l-1.2 1.2a3.1 3.1 0 0 1-4.4-4.4l3.4-3.4a3.1 3.1 0 0 1 4.4 0M16.6 7.4l1.2-1.2a3.1 3.1 0 0 1 4.4 4.4L18.8 14a3.1 3.1 0 0 1-4.4 0" /></svg>
                        <span class="visually-hidden"><?php echo $trans('Link'); ?></span>
                    </button>
                    <button type="button" data-context-action="edit-image-caption" data-caption-placeholder="<?php echo register_htmlencode($trans('Type image caption')); ?>" title="<?php echo register_htmlencode($trans('Image caption')); ?>" aria-label="<?php echo register_htmlencode($trans('Image caption')); ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2" /><path d="M7 15h10M7 11h7" /></svg>
                        <span class="visually-hidden"><?php echo $trans('Image caption'); ?></span>
                    </button>
<?php if ($editor_config['ai_alt_enabled']): ?>
                    <button type="button" data-context-action="generate-image-alt" title="<?php echo register_htmlencode($trans('Generate image alt with AI')); ?>" aria-label="<?php echo register_htmlencode($trans('Generate image alt with AI')); ?>">
                        <span aria-hidden="true">✦</span>
                        <span class="visually-hidden"><?php echo $trans('Generate image alt with AI'); ?></span>
                    </button>
<?php endif; ?>
                </div>
                <label class="post-editor-image-retina" title="<?php echo register_htmlencode($trans('Show image at half size')); ?>">
                    <input type="checkbox" role="switch" data-context-image-retina aria-label="<?php echo register_htmlencode($trans('For Retina')); ?>">
                    <span class="post-editor-image-switch" aria-hidden="true"></span>
                    <span><?php echo $trans('For Retina'); ?></span>
                </label>
            </div>
            <label class="post-editor-image-alt">
                <span><?php echo $trans('Alternative text'); ?></span>
                <textarea rows="3" autocomplete="off" data-context-image-alt-input></textarea>
            </label>
            <div class="post-editor-image-size">
                <span><?php echo $trans('Display size'); ?></span>
                <output data-context-image-dimensions data-unavailable="<?php echo register_htmlencode($trans('Image size unavailable')); ?>"></output>
            </div>
        </div>
    </div>
</template>
<template class="post-image-caption-toolbar-template">
    <div class="post-media-caption-toolbar" role="toolbar" aria-label="<?php echo register_htmlencode($trans('Caption tools')); ?>" contenteditable="false">
        <div class="post-media-caption-toolbar-actions">
            <button type="button" data-caption-action="commit" title="<?php echo register_htmlencode($trans('Finish caption')); ?>" aria-label="<?php echo register_htmlencode($trans('Finish caption')); ?>">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 4 4L19 6" /></svg>
            </button>
            <button type="button" data-caption-action="cancel" title="<?php echo register_htmlencode($trans('Cancel')); ?> — Esc" aria-label="<?php echo register_htmlencode($trans('Cancel')); ?>">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" /></svg>
            </button>
        </div>
        <div class="post-media-caption-fonts" role="group" aria-label="<?php echo register_htmlencode($trans('Caption fonts')); ?>">
            <button type="button" class="is-font-sans" data-caption-font="sans" title="<?php echo register_htmlencode($trans('Sans-serif')); ?>" aria-label="<?php echo register_htmlencode($trans('Sans-serif')); ?>">Aa</button>
            <button type="button" class="is-font-serif" data-caption-font="serif" title="<?php echo register_htmlencode($trans('Serif')); ?>" aria-label="<?php echo register_htmlencode($trans('Serif')); ?>">Aa</button>
            <button type="button" class="is-font-mono" data-caption-font="mono" title="<?php echo register_htmlencode($trans('Monospace')); ?>" aria-label="<?php echo register_htmlencode($trans('Monospace')); ?>">Aa</button>
            <button type="button" class="is-font-display" data-caption-font="display" title="<?php echo register_htmlencode($trans('Display font')); ?>" aria-label="<?php echo register_htmlencode($trans('Display font')); ?>">Aa</button>
        </div>
        <div class="post-media-caption-backgrounds" role="group" aria-label="<?php echo register_htmlencode($trans('Caption backgrounds')); ?>">
            <button type="button" data-caption-background="none" title="<?php echo register_htmlencode($trans('No background')); ?>" aria-label="<?php echo register_htmlencode($trans('No background')); ?>"><span class="is-none"></span></button>
            <button type="button" data-caption-background="dark" title="<?php echo register_htmlencode($trans('Dark background')); ?>" aria-label="<?php echo register_htmlencode($trans('Dark background')); ?>"><span class="is-dark"></span></button>
            <button type="button" data-caption-background="light" title="<?php echo register_htmlencode($trans('Light background')); ?>" aria-label="<?php echo register_htmlencode($trans('Light background')); ?>"><span class="is-light"></span></button>
            <button type="button" data-caption-background="accent" title="<?php echo register_htmlencode($trans('Accent background')); ?>" aria-label="<?php echo register_htmlencode($trans('Accent background')); ?>"><span class="is-accent"></span></button>
        </div>
    </div>
</template>
<template class="post-recovery-discard-template">
    <div class="post-media-conflict-backdrop post-recovery-discard-backdrop">
        <section class="post-media-conflict-dialog post-recovery-discard-dialog" role="dialog" aria-modal="true" aria-label="<?php echo register_htmlencode($trans('Post recovery discard')); ?>" tabindex="-1">
            <header>
                <span><?php echo $trans('Editor'); ?></span>
                <h2><?php echo $trans('Post recovery discard'); ?></h2>
                <p><?php echo $trans('Post recovery discard warning'); ?></p>
            </header>
            <div class="post-media-conflict-actions post-recovery-discard-actions">
                <button type="button" class="is-danger" data-recovery-discard-action="confirm"><?php echo $trans('Post recovery discard'); ?></button>
                <button type="button" class="is-primary" data-recovery-discard-action="cancel"><?php echo $trans('Post recovery keep'); ?></button>
            </div>
        </section>
    </div>
</template>
<template class="post-discard-changes-template">
    <div class="post-media-conflict-backdrop post-discard-changes-backdrop">
        <section class="post-media-conflict-dialog post-discard-changes-dialog" role="dialog" aria-modal="true" aria-label="<?php echo register_htmlencode($trans('Discard unsaved post changes')); ?>" tabindex="-1">
            <header>
                <span><?php echo $trans('Editor'); ?></span>
                <h2><?php echo $trans('Discard unsaved post changes'); ?></h2>
                <p><?php echo $trans('Discard post changes warning'); ?></p>
            </header>
            <div class="post-media-conflict-actions post-discard-changes-actions">
                <button type="button" class="is-danger" data-discard-changes-action="discard"><?php echo $trans('Discard post changes'); ?></button>
                <button type="button" class="is-primary" data-discard-changes-action="continue"><?php echo $trans('Continue post editing'); ?></button>
            </div>
        </section>
    </div>
</template>
</div>
