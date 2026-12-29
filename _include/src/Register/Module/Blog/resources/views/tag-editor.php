<?php

declare(strict_types = 1);

/** @var callable $trans */
/** @var \Register\Content\Tag $tag */
/** @var array{action_url: string, token: string} $controls */

$isTag = true;
$isCreating = false;
$toolsMenuId = 'tag-tools-menu-' . $tag->id;
?>
<section class="tag-editor post-card is-manageable" data-tag-id="<?php echo $tag->id; ?>">
    <form class="post-inplace-edit-form" method="post" action="<?php echo register_htmlencode($controls['action_url']); ?>" hidden>
        <input name="inplace_token" type="hidden" value="<?php echo register_htmlencode($controls['token']); ?>">
        <input name="revision" type="hidden" value="<?php echo $tag->revision(); ?>">
        <input name="title" type="hidden" value="<?php echo register_htmlencode($tag->name); ?>">
        <textarea name="body" hidden><?php echo register_htmlencode($tag->description); ?></textarea>
    </form>
    <p class="post-inplace-error post-inplace-edit-error" role="alert" tabindex="-1" hidden></p>
    <p class="post-inplace-status" role="status" hidden></p>
    <h1><span class="tag-title post-title-text" data-post-inplace-title data-placeholder="<?php echo register_htmlencode($trans('Tag name')); ?>"><?php echo register_htmlencode($tag->name); ?></span></h1>
    <?php include __DIR__ . '/post-tools.php'; ?>
    <div class="post body" data-post-inplace-body data-placeholder="<?php echo register_htmlencode($trans('Tag description')); ?>"><?php echo $tag->description; ?></div>
</section>
