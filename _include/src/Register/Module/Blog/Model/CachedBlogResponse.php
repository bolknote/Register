<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Module\Blog\Model;

use Symfony\Component\HttpFoundation\Response;
use Register\Core\Http\Cache\EarlyPageCache;

/** Serializable HTTP response snapshot stored before request-level CSP and compression processing. */
final readonly class CachedBlogResponse
{
    /**
     * @param array<string, list<string|null>> $headers
     * @param array<string, string>|null $dependencies
     */
    private function __construct(
        private string $content,
        private int    $status,
        private array  $headers,
        private ?string $dependencyVersion,
        private ?string $dependencyScope,
        private ?int    $validUntil,
        private ?int    $refreshAt,
        private ?string $headerToken,
        private ?array  $dependencies,
    ) {
    }

    /** @param array<string, string> $dependencies */
    public static function fromResponse(
        Response $response,
        ?string $dependencyVersion = null,
        ?int $validUntil = null,
        ?string $dependencyScope = null,
        ?int $refreshAt = null,
        ?string $headerToken = null,
        array $dependencies = [],
    ): ?self
    {
        $content = $response->getContent();
        if (!\is_string($content)
            || $response->getStatusCode() !== Response::HTTP_OK
            || $response->headers->getCookies() !== []
        ) {
            return null;
        }

        return new self(
            $content,
            $response->getStatusCode(),
            $response->headers->all(),
            $dependencyVersion,
            $dependencyScope,
            $validUntil,
            $refreshAt,
            $headerToken,
            $dependencies,
        );
    }

    /** @return array<string, string> */
    public function dependencies(): array
    {
        // Serialized snapshots from earlier releases lack this property.
        return $this->dependencies ?? [];
    }

    public function matchesDependencyVersion(?string $dependencyVersion): bool
    {
        return $this->dependencyVersion === $dependencyVersion;
    }

    public function dependencyScope(): ?string
    {
        return $this->dependencyScope;
    }

    public function isFreshAt(int $timestamp): bool
    {
        return ($this->validUntil === null || $timestamp < $this->validUntil)
            && $timestamp < ($this->refreshAt() ?? PHP_INT_MAX);
    }

    public function refreshAt(): ?int
    {
        // Existing serialized responses only carry their stricter validUntil.
        return $this->refreshAt ?? null;
    }

    public function headerToken(): ?string
    {
        return $this->headerToken ?? null;
    }

    public function toResponse(?string $freshToken = null): Response
    {
        $response = new Response($this->content, $this->status, $this->headers);
        $token = $this->headerToken();
        if ($token !== null && $freshToken !== null && $token !== $freshToken) {
            $body = str_replace($token, $freshToken, $this->content);
            $response->setContent($body);
            $response->setEtag(md5($body), true);
            $response->headers->remove('Last-Modified');
            $response->headers->remove('Content-Length');
        }

        if ($this->validUntil !== null) {
            $response->headers->set(EarlyPageCache::DEADLINE_HEADER, (string)$this->validUntil);
        }

        return $response;
    }
}
