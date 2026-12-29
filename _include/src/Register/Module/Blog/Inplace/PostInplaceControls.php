<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Module\Blog\Inplace;

use Register\Ai\AiSettings;
use Register\Core\Model\AuthenticatedPublicUser;
use Register\Core\Model\AuthProvider;
use Register\Core\Model\UrlBuilder;
use Symfony\Component\HttpFoundation\Request;

/** Builds public editing controls only for users allowed to mutate the post. */
final readonly class PostInplaceControls
{
    public function __construct(
        private AuthProvider               $authProvider,
        private PostInplaceTokenManager    $tokenManager,
        private UrlBuilder                 $urlBuilder,
        private AiSettings                 $aiSettings,
    ) {
    }

    /** @return array{action_url: string, token: string}|null */
    public function forTag(Request $request, int $tagId): ?array
    {
        $editor = $this->editorForCreate($request);
        if ($editor === null) {
            return null;
        }

        return [
            'action_url' => $this->urlBuilder->rawLink('/_inplace/tag/' . $tagId),
            'token' => $this->tokenManager->issueForTag($editor, $tagId),
        ];
    }

    /**
     * @return array{action_url: string, token: string, revision: int, return_to: string, create: false}|null
     */
    public function forPost(Request $request, int $postId, ?int $authorId, int $revision): ?array
    {
        $editor = $this->editorForPost($request, $authorId);
        if (!$editor instanceof AuthenticatedPublicUser || $postId <= 0 || $revision < 0) {
            return null;
        }

        return [
            'action_url'    => $this->urlBuilder->rawLink('/_inplace/post/' . $postId),
            'token'         => $this->tokenManager->issue($editor, $postId),
            'revision'      => $revision,
            'return_to'     => $request->getPathInfo(),
            'create'        => false,
        ];
    }

    /** @return array{action_url: string, token: string, revision: int, return_to: string, create: true, editor_name: string}|null */
    public function forCreate(Request $request): ?array
    {
        $editor = $this->editorForCreate($request);
        if (!$editor instanceof AuthenticatedPublicUser) {
            return null;
        }

        return [
            'action_url'     => $this->urlBuilder->rawLink('/_inplace/post/new'),
            'token'          => $this->tokenManager->issueForCreate($editor),
            'revision'       => 0,
            'return_to'      => $request->getPathInfo(),
            'create'         => true,
            'editor_name'    => $editor->displayName(),
        ];
    }

    /** @return array{tag_suggestions_url: string, ai_enabled: bool, ai_alt_enabled: bool, recovery_user_id: int}|null */
    public function forPage(Request $request): ?array
    {
        $editor = $this->editorForCreate($request);
        if ($editor === null) {
            return null;
        }

        return [
            'tag_suggestions_url' => $this->urlBuilder->rawLink('/_inplace/tags'),
            'ai_enabled' => $this->aiSettings->isConfigured(),
            'ai_alt_enabled' => $this->aiSettings->autoAltAvailable(),
            'recovery_user_id' => $editor->id,
        ];
    }

    public function editorForCreate(Request $request): ?AuthenticatedPublicUser
    {
        return $this->authProvider->getAuthenticatedContentEditor($request);
    }

    public function editorForPost(Request $request, ?int $authorId): ?AuthenticatedPublicUser
    {
        $editor = $this->authProvider->getAuthenticatedContentEditor($request);
        if ($editor === null) {
            return null;
        }

        if (!$editor->canEditSite && ($authorId === null || $authorId !== $editor->id)) {
            return null;
        }

        return $editor;
    }

}
