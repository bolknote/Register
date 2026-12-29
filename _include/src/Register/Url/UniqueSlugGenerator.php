<?php
/**
 * @copyright 2026 Roman Parpalak
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Url;

final readonly class UniqueSlugGenerator
{
    private const int MAX_ATTEMPTS = 10_000;

    public function __construct(private SlugGenerator $slugGenerator)
    {
    }

    /**
     * @param callable(string): bool $isAvailable
     */
    public function generate(
        string $title,
        callable $isAvailable,
        string $emptyFallback = 'content',
        int $maxLength = SlugGenerator::MAX_LENGTH,
    ): string {
        $base = rtrim(substr($this->slugGenerator->generate($title), 0, $maxLength), '-');
        if ($base === '') {
            $base = $emptyFallback;
        }

        $slug   = $base;
        $suffix = 2;
        while (!$isAvailable($slug)) {
            if ($suffix > self::MAX_ATTEMPTS) {
                throw new \OverflowException('Unable to generate a unique content slug.');
            }

            $suffixPart = '-' . $suffix;
            $slug       = rtrim(
                substr($base, 0, $maxLength - strlen($suffixPart)),
                '-',
            ) . $suffixPart;
            ++$suffix;
        }

        return $slug;
    }
}
