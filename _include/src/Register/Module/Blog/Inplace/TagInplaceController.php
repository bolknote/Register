<?php

declare(strict_types = 1);

namespace Register\Module\Blog\Inplace;

use Register\Content\TagRepository;
use Register\Core\Framework\ControllerInterface;
use Register\Module\Blog\Model\BlogPageCache;
use Register\Url\UrlHistoryService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class TagInplaceController implements ControllerInterface
{
    public function __construct(
        private PostInplaceControls $controls,
        private TagRepository $tags,
        private UrlHistoryService $history,
        private BlogPageCache $cache,
        private TranslatorInterface $translator,
    ) {
    }

    #[\Override]
    public function handle(Request $request): JsonResponse
    {
        $id = $request->attributes->getInt('id');
        $controls = $this->controls->forTag($request, $id);
        $fields = $request->request;
        if ($controls === null || !hash_equals($controls['token'], $fields->getString('inplace_token'))) {
            return $this->result(403, 'Post editing token expired');
        }

        if (!$fields->has('title') || !$fields->has('body')) {
            return $this->result(422, 'Invalid tag details');
        }

        $name = trim($fields->getString('title'));
        $description = $fields->getString('body');
        if (str_contains($description, "\0") || \strlen($description) > 65535 || !mb_check_encoding($description, 'UTF-8')) {
            return $this->result(422, 'Invalid tag details');
        }

        // Share the lock with tag creation and with name/URL changes in the admin panel.
        $result = $this->history->run(function () use ($id, $fields, $name, $description): JsonResponse {
            $tag = $this->tags->findById($id);
            if ($tag === null || $tag->revision() !== $fields->getString('revision')) {
                return $this->result(409, 'Tag changed');
            }

            if ($name !== $tag->name) {
                if (!TagRepository::isValidNewName($name)) {
                    return $this->result(422, 'Invalid tag name');
                }

                if ($this->tags->nameTaken($name, $id)) {
                    return $this->result(422, 'Duplicate tag name');
                }
            }

            $this->tags->updateDetails($id, $name, $description);

            return $this->result(200);
        });

        if ($result->isSuccessful()) {
            // A rename also changes list pages and every footer that includes this tag.
            $this->cache->invalidateAll();
        }

        return $result;
    }

    private function result(int $status, ?string $message = null): JsonResponse
    {
        return new JsonResponse(
            $message === null ? ['success' => true, 'action' => 'tag'] : ['success' => false, 'message' => $this->translator->trans($message)],
            $status,
            ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'],
        );
    }
}
