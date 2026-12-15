<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Core\Comment;

use Register\Core\Helper\StringHelper;

/**
 * Parses the deliberately small HTML dialect accepted from the comment editor.
 *
 * Legacy rows without a prefix remain renderable as BBCode/plain text. Canonical
 * rich comments carry a private prefix so rendering never has to guess whether
 * angle brackets are text or trusted, already-sanitized markup.
 */
final class CommentHtml
{
    private const string STORAGE_PREFIX = '<!--register-comment-html:v1-->';

    private const string WEB_TEXT_PARTS = '~(\$\$[\s\S]*?\$\$|(?<![\p{L}\p{M}\p{N}_@])https?://[^\s<>"\x27\x60«»“”‘’…]+)~iu';

    /** @var array<string, string> */
    private const array TAG_ALIASES = [
        'b'      => 'strong',
        'del'    => 's',
        'div'    => 'p',
        'h1'     => 'p',
        'h2'     => 'p',
        'h3'     => 'p',
        'h4'     => 'p',
        'h5'     => 'p',
        'h6'     => 'p',
        'i'      => 'em',
        'strike' => 's',
    ];

    /** @var array<string, true> */
    private const array ALLOWED_TAGS = [
        'a'          => true,
        'blockquote' => true,
        'br'         => true,
        'code'       => true,
        'em'         => true,
        'li'         => true,
        'ol'         => true,
        'p'          => true,
        'pre'        => true,
        's'          => true,
        'strong'     => true,
        'ul'         => true,
    ];

    /** @var array<string, true> */
    private const array DROPPED_TAGS = [
        'audio'    => true,
        'button'   => true,
        'canvas'   => true,
        'embed'    => true,
        'form'     => true,
        'iframe'   => true,
        'img'      => true,
        'input'    => true,
        'math'     => true,
        'object'   => true,
        'option'   => true,
        'script'   => true,
        'select'   => true,
        'source'   => true,
        'style'    => true,
        'svg'      => true,
        'template' => true,
        'textarea' => true,
        'track'    => true,
        'video'    => true,
    ];

    /** @var array<string, true> */
    private const array BLOCK_TAGS = [
        'blockquote' => true,
        'div'        => true,
        'figure'     => true,
        'h1'         => true,
        'h2'         => true,
        'h3'         => true,
        'h4'         => true,
        'h5'         => true,
        'h6'         => true,
        'li'         => true,
        'ol'         => true,
        'p'          => true,
        'pre'        => true,
        'ul'         => true,
    ];

    public static function sanitizeForStorage(string $input): string
    {
        return self::sanitizeForStorageWithPolicy($input, false);
    }

    /**
     * Sanitizes trusted importer output, including media copied into Register's managed directory
     * and semantic placeholders for attachments that were absent from the source archive.
     */
    public static function sanitizeImportedForStorage(string $input): string
    {
        return self::sanitizeForStorageWithPolicy($input, true);
    }

    /**
     * Converts the old plain-text/BBCode representation into canonical HTML storage.
     *
     * Managed comment attachments are the only media accepted here. Their paths were generated
     * and copied by the importer; arbitrary or remote media remains inert text.
     */
    public static function migrateLegacyForStorage(string $input): string
    {
        if (str_starts_with($input, self::STORAGE_PREFIX)) {
            return self::sanitizeForStorageWithPolicy($input, true);
        }

        return self::sanitizeForStorageWithPolicy(
            StringHelper::bbcodeToHtml(register_htmlencode($input), ''),
            true,
        );
    }

    private static function sanitizeForStorageWithPolicy(string $input, bool $allowManagedCommentMedia): string
    {
        if (str_starts_with($input, self::STORAGE_PREFIX)) {
            $input = substr($input, \strlen(self::STORAGE_PREFIX));
        }

        $html = self::sanitizeFragment($input, $allowManagedCommentMedia);
        if (self::plainTextFromHtml($html, false) === '') {
            return '';
        }

        return self::STORAGE_PREFIX . $html;
    }

    /** @param array<string, string> $telegramAttachmentLabels */
    public static function render(
        string $stored,
        string $wroteText,
        array $telegramAttachmentLabels = [],
    ): string
    {
        if (!str_starts_with($stored, self::STORAGE_PREFIX)) {
            return StringHelper::bbcodeToHtml(register_htmlencode($stored), $wroteText);
        }

        return self::sanitizeFragment(
            substr($stored, \strlen(self::STORAGE_PREFIX)),
            true,
            $telegramAttachmentLabels,
        );
    }

    /** @param array<string, string> $telegramAttachmentLabels */
    public static function editorHtml(
        string $stored,
        string $wroteText,
        array $telegramAttachmentLabels = [],
    ): string
    {
        return self::render($stored, $wroteText, $telegramAttachmentLabels);
    }

    public static function plainText(string $stored, bool $includeLinkTargets = true): string
    {
        if (!str_starts_with($stored, self::STORAGE_PREFIX)) {
            return trim(html_entity_decode(
                StringHelper::bbcodeToMail($stored),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8',
            ));
        }

        $html = self::sanitizeFragment(substr($stored, \strlen(self::STORAGE_PREFIX)), true);

        return self::plainTextFromHtml($html, $includeLinkTargets);
    }

    /** Formats notification text without changing storage, rendering or spam-analysis text. */
    public static function mailText(string $stored): string
    {
        if (!str_starts_with($stored, self::STORAGE_PREFIX)) {
            return self::plainText($stored);
        }

        $html = self::sanitizeFragment(substr($stored, \strlen(self::STORAGE_PREFIX)), true);
        $body = self::parseFragment($html);
        if (!$body instanceof \DOMElement) {
            return '';
        }

        return str_replace("\u{00A0}", ' ', trim(self::mailChildrenText($body), "\n"));
    }

    /** @param array<string, string> $telegramAttachmentLabels */
    private static function sanitizeFragment(
        string $input,
        bool $allowManagedCommentMedia = false,
        array $telegramAttachmentLabels = [],
    ): string
    {
        $body = self::parseFragment($input);
        if (!$body instanceof \DOMElement) {
            return '';
        }

        $html = '';
        foreach ($body->childNodes as $child) {
            $html .= self::sanitizeNode($child, $allowManagedCommentMedia, $telegramAttachmentLabels);
        }

        $html = trim($html);
        if ($telegramAttachmentLabels !== []) {
            $html = preg_replace(
                '~(?:<br>\s*){1,2}(?=<span class="comment-media-missing")~u',
                '',
                $html,
            ) ?? $html;
        }

        return preg_replace('/(?:<br>\s*)+\z/u', '', $html) ?? $html;
    }

    /** @param array<string, string> $telegramAttachmentLabels */
    private static function sanitizeNode(
        \DOMNode $node,
        bool $allowManagedCommentMedia,
        array $telegramAttachmentLabels,
        bool $linkifyText = true,
    ): string
    {
        if ($node instanceof \DOMText) {
            $text = $node->nodeValue ?? '';

            return $linkifyText ? self::autoLinkText($text) : self::encodeAttribute($text);
        }

        if (!$node instanceof \DOMElement) {
            return '';
        }

        $sourceTag = mb_strtolower($node->tagName);
        if ($allowManagedCommentMedia && $sourceTag === 'span' && self::hasClass($node, 'comment-sticker')) {
            $source = self::managedCommentMediaSource($node->getAttribute('data-animation'));
            if ($source !== null && str_ends_with($source, '.json')) {
                $fallback = mb_substr(trim($node->textContent), 0, 16);
                $fallback = $fallback !== '' ? $fallback : '✦';
                return '<span class="comment-sticker" data-animation="' . self::encodeAttribute($source) . '">'
                    . htmlspecialchars($fallback, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>';
            }

            return '';
        }

        if (
            $allowManagedCommentMedia
            && $sourceTag === 'span'
            && self::hasClass($node, 'comment-media-missing')
        ) {
            $kind = self::telegramAttachmentKind($node->getAttribute('data-kind'));
            $count = self::telegramAttachmentCount($node->getAttribute('data-count'));
            if ($telegramAttachmentLabels !== []) {
                return self::telegramAttachmentPlaceholderHtml(
                    $kind,
                    $count,
                    $telegramAttachmentLabels,
                );
            }

            $children = '';
            foreach ($node->childNodes as $child) {
                $children .= self::sanitizeNode($child, $allowManagedCommentMedia, [], $linkifyText);
            }

            if (trim(strip_tags($children)) === '') {
                $children = 'Telegram attachment unavailable';
            }

            return '<span class="comment-media-missing" data-kind="' . $kind
                . '" data-count="' . $count . '">' . $children . '</span>';
        }

        if (
            $sourceTag === 'em'
            && $telegramAttachmentLabels !== []
            && self::isLegacyTelegramAttachmentPlaceholder($node->textContent)
        ) {
            return self::telegramAttachmentPlaceholderHtml(
                'attachment',
                1,
                $telegramAttachmentLabels,
            );
        }

        if (in_array($sourceTag, ['img', 'video', 'audio'], true)) {
            if (!$allowManagedCommentMedia) {
                return '';
            }

            $source = self::managedCommentMediaSource($node->getAttribute('src'));
            if ($source === null) {
                return '';
            }

            $encodedSource = self::encodeAttribute($source);
            $stickerVideo = self::hasClass($node, 'comment-sticker-video')
                ? ' class="comment-sticker-video" autoplay loop muted playsinline' : '';
            return match ($sourceTag) {
                'img' => '<img src="' . $encodedSource . '" alt="" loading="lazy" decoding="async">',
                'video' => '<video src="' . $encodedSource . '"' . $stickerVideo . ' controls preload="metadata"></video>',
                'audio' => '<audio src="' . $encodedSource . '" controls preload="metadata"></audio>',
            };
        }

        if (isset(self::DROPPED_TAGS[$sourceTag])) {
            return '';
        }

        $tag = self::TAG_ALIASES[$sourceTag] ?? $sourceTag;
        $href = $tag === 'a' ? self::safeHref($node->getAttribute('href')) : null;
        $unlinked = $tag === 'span' && $node->hasAttribute('data-comment-no-autolink');
        $linkifyChildren = $linkifyText && !$unlinked && $href === null && !in_array($tag, ['code', 'pre'], true);
        $children = '';
        foreach ($node->childNodes as $child) {
            $children .= self::sanitizeNode($child, $allowManagedCommentMedia, $telegramAttachmentLabels, $linkifyChildren);
        }

        if (
            $allowManagedCommentMedia
            && in_array($sourceTag, ['figure', 'span'], true)
            && self::hasClass($node, 'comment-media')
            && self::hasManagedCommentMediaChild($node)
        ) {
            $class = self::hasClass($node, 'comment-sticker-media') ? 'comment-media comment-sticker-media' : 'comment-media';
            return '<' . $sourceTag . ' class="' . $class . '">' . $children . '</' . $sourceTag . '>';
        }

        if ($sourceTag === 'span') {
            $children = self::applySafeSpanStyle($children, $node->getAttribute('style'));

            return $unlinked ? '<span data-comment-no-autolink="">' . $children . '</span>' : $children;
        }

        if (!isset(self::ALLOWED_TAGS[$tag])) {
            return $children;
        }

        if ($tag === 'br') {
            return '<br>';
        }

        if ($tag === 'a') {
            if ($href === null) {
                return $children;
            }

            $class = $allowManagedCommentMedia
                && self::hasClass($node, 'comment-media-file')
                && self::managedCommentMediaSource($href) !== null
                    ? ' class="comment-media-file"'
                    : '';

            return '<a' . $class . ' href="' . self::encodeAttribute($href) . '" rel="nofollow ugc">'
                . $children . '</a>';
        }

        return '<' . $tag . '>' . $children . '</' . $tag . '>';
    }

    private static function autoLinkText(string $text): string
    {
        if (!str_contains($text, '://')) {
            return self::encodeAttribute($text);
        }

        $parts = preg_split(self::WEB_TEXT_PARTS, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return self::encodeAttribute($text);
        }

        $html = '';
        foreach ($parts as $index => $part) {
            // Odd parts are either a complete formula or a candidate URL.
            if ($index % 2 === 0 || str_starts_with($part, '$$')) {
                $html .= self::encodeAttribute($part);
                continue;
            }

            $unmatchedClosings = [
                ')' => substr_count($part, ')') - substr_count($part, '('),
                ']' => substr_count($part, ']') - substr_count($part, '['),
                '}' => substr_count($part, '}') - substr_count($part, '{'),
            ];
            $urlLength = \strlen($part);
            while ($urlLength > 0) {
                $character = $part[$urlLength - 1];
                if (($unmatchedClosings[$character] ?? 0) > 0) {
                    --$unmatchedClosings[$character];
                } elseif (!in_array($character, ['.', ',', ';', ':', '!', '?'], true)) {
                    break;
                }

                --$urlLength;
            }

            $url = substr($part, 0, $urlLength);
            if (!self::isWebAddress($url)) {
                $html .= self::encodeAttribute($part);
                continue;
            }

            $encodedUrl = self::encodeAttribute($url);
            $html .= '<a href="' . $encodedUrl . '" rel="nofollow ugc">' . $encodedUrl . '</a>'
                . self::encodeAttribute(substr($part, $urlLength));
        }

        return $html;
    }

    private static function isWebAddress(string $url): bool
    {
        $parts = parse_url($url);
        if (!isset($parts['host']) || isset($parts['user']) || self::safeHref($url) === null) {
            return false;
        }

        $host = $parts['host'];
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        // parse_url may replace individual bytes in UTF-8 hosts. Check the
        // original authority and retain its spelling in both href and label.
        return preg_match('~^https?://[\p{L}\p{M}\p{N}_-]+(?:\.[\p{L}\p{M}\p{N}_-]+)*\.?(?::[0-9]+)?(?:[/?#]|$)~iu', $url) === 1;
    }

    private static function hasClass(\DOMElement $node, string $expected): bool
    {
        $classes = preg_split('/\s+/u', trim($node->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY);

        return is_array($classes) && in_array($expected, $classes, true);
    }

    private static function telegramAttachmentKind(string $kind): string
    {
        $kind = mb_strtolower(trim($kind));

        return in_array($kind, ['photo', 'video', 'audio', 'attachment'], true)
            ? $kind
            : 'attachment';
    }

    private static function telegramAttachmentCount(string $count): int
    {
        return preg_match('/^[1-9][0-9]{0,2}$/D', $count) === 1 ? (int)$count : 1;
    }

    private static function isLegacyTelegramAttachmentPlaceholder(string $text): bool
    {
        return str_starts_with(
            trim($text),
            'Telegram attachment is not contained in the JSON:',
        );
    }

    /** @param array<string, string> $labels */
    private static function telegramAttachmentPlaceholderHtml(string $kind, int $count, array $labels): string
    {
        $labelKey = $count > 1 ? 'multiple' : $kind;
        $label = trim($labels[$labelKey] ?? $labels['attachment'] ?? 'Telegram attachment unavailable');
        if ($count > 1) {
            $label = str_replace('%count%', (string)$count, $label);
        }

        $html = '<span class="comment-media-missing" data-kind="' . $kind
            . '" data-count="' . $count . '" role="note">'
            . '<span class="comment-media-missing-label">'
            . self::encodeAttribute($label)
            . '</span>';
        return $html . '</span>';
    }

    private static function hasManagedCommentMediaChild(\DOMElement $node): bool
    {
        foreach ($node->childNodes as $child) {
            if (
                $child instanceof \DOMElement
                && in_array(mb_strtolower($child->tagName), ['img', 'video', 'audio'], true)
                && self::managedCommentMediaSource($child->getAttribute('src')) !== null
            ) {
                return true;
            }
        }

        return false;
    }

    private static function managedCommentMediaSource(string $source): ?string
    {
        $source = trim($source);
        if (
            preg_match('~^/(?:[A-Za-z0-9._@%-]+/)*_pictures/(?:telegram/comments|bolknote/comments)/[A-Za-z0-9._/@%-]+$~D', $source) !== 1
        ) {
            return null;
        }

        foreach (explode('/', substr($source, 1)) as $segment) {
            $decoded = rawurldecode($segment);
            if (in_array($decoded, ['', '.', '..'], true) || str_contains($decoded, '/')
                || str_contains($decoded, '\\') || preg_match('/[\x00-\x1f\x7f]/', $decoded) === 1
            ) {
                return null;
            }
        }

        return $source;
    }

    private static function applySafeSpanStyle(string $children, string $style): string
    {
        $normalized = mb_strtolower($style);
        if (preg_match('/(?:^|;)\s*font-weight\s*:\s*(?:bold|[6-9]00)\b/u', $normalized) === 1) {
            $children = '<strong>' . $children . '</strong>';
        }

        if (preg_match('/(?:^|;)\s*font-style\s*:\s*italic\b/u', $normalized) === 1) {
            $children = '<em>' . $children . '</em>';
        }

        if (preg_match('/(?:^|;)\s*text-decoration(?:-line)?\s*:[^;]*\bline-through\b/u', $normalized) === 1) {
            return '<s>' . $children . '</s>';
        }

        return $children;
    }

    private static function safeHref(string $href): ?string
    {
        $href = trim($href);
        if (
            $href === ''
            || str_starts_with($href, '//')
            || str_contains($href, '\\')
            || preg_match('/[\x00-\x20\x7f]/u', $href) === 1
        ) {
            return null;
        }

        if (preg_match('/^([a-z][a-z0-9+.-]*):/iu', $href, $matches) === 1) {
            $scheme = mb_strtolower($matches[1]);
            if (!in_array($scheme, ['http', 'https', 'mailto'], true)) {
                return null;
            }
        }

        return $href;
    }

    private static function encodeAttribute(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private static function plainTextFromHtml(string $html, bool $includeLinkTargets): string
    {
        $body = self::parseFragment($html);
        if (!$body instanceof \DOMElement) {
            return '';
        }

        $text = '';
        foreach ($body->childNodes as $child) {
            $text .= self::nodeText($child, $includeLinkTargets);
        }

        $text = str_replace("\u{00A0}", ' ', $text);
        $text = preg_replace('/[ \t]+\n/u', "\n", $text) ?? $text;
        $text = preg_replace('/\n[ \t]+/u', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;

        return trim($text);
    }

    private static function nodeText(\DOMNode $node, bool $includeLinkTargets, bool $forMail = false): string
    {
        if ($node instanceof \DOMText) {
            return $node->nodeValue ?? '';
        }

        if (!$node instanceof \DOMElement) {
            return '';
        }

        $tag = mb_strtolower($node->tagName);
        if ($tag === 'br') {
            return "\n";
        }

        if (in_array($tag, ['img', 'video', 'audio'], true)) {
            return self::managedCommentMediaSource($node->getAttribute('src')) ?? '';
        }

        $text = $forMail ? self::mailChildrenText($node) : '';
        if (!$forMail) {
            foreach ($node->childNodes as $child) {
                $text .= self::nodeText($child, $includeLinkTargets);
            }
        }

        if ($tag === 'a' && $includeLinkTargets) {
            $href = self::safeHref($node->getAttribute('href'));
            if ($href !== null && trim($text) !== $href) {
                $text .= ' (' . $href . ')';
            }
        }

        if ($tag === 'li') {
            return '- ' . trim($text) . "\n";
        }

        if ($forMail && $tag === 'blockquote') {
            return implode("\n", array_map(
                static fn(string $line): string => $line === '' ? '>' : '> ' . $line,
                explode("\n", trim($text, "\n")),
            ));
        }

        return !$forMail && isset(self::BLOCK_TAGS[$tag]) ? $text . "\n" : $text;
    }

    private static function mailChildrenText(\DOMNode $node): string
    {
        $separatorLength = in_array($node->nodeName, ['ul', 'ol'], true) ? 1 : 2;
        $text = '';
        $previousWasBlock = false;
        foreach ($node->childNodes as $child) {
            $childText = self::nodeText($child, true, true);
            if ($childText === '') {
                continue;
            }

            // Ignore source indentation around blocks, but keep spaces between inline tags
            // and the exact indentation/line breaks inside preformatted text.
            if ($child instanceof \DOMText && trim($childText) === '' && $node->nodeName !== 'pre'
                && ($previousWasBlock || ($child->nextSibling !== null && self::isBlockNode($child->nextSibling)))
            ) {
                continue;
            }

            $childIsBlock = self::isBlockNode($child);
            if ($text !== '' && ($previousWasBlock || $childIsBlock)) {
                $before = rtrim($text, "\n");
                $after = ltrim($childText, "\n");
                // Supply a block boundary without collapsing explicit <br> or code newlines.
                $breaks = max($separatorLength, \strlen($text) - \strlen($before) + \strlen($childText) - \strlen($after));
                if ($after === '') {
                    // Each empty paragraph still contributes its own explicit line breaks.
                    $breaks = max($separatorLength, \strlen($text) - \strlen($before)) + \strlen($childText);
                }

                $text = $before . str_repeat("\n", $breaks) . $after;
            } else {
                $text .= $childText;
            }

            $previousWasBlock = $childIsBlock;
        }

        return $text;
    }

    private static function isBlockNode(\DOMNode $node): bool
    {
        return $node instanceof \DOMElement && isset(self::BLOCK_TAGS[mb_strtolower($node->tagName)]);
    }

    private static function parseFragment(string $html): ?\DOMElement
    {
        $document = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadHTML(
                '<?xml encoding="UTF-8"><!doctype html><html><body>' . $html . '</body></html>',
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT,
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (!$loaded) {
            return null;
        }

        $body = $document->getElementsByTagName('body')->item(0);

        return $body instanceof \DOMElement ? $body : null;
    }
}
