<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Auth;

use Psr\Log\LoggerInterface;
use Register\Url\ContentUrlGenerator;
use Register\Core\Framework\ControllerInterface;
use Register\Core\Framework\Exception\AccessDeniedException;
use Register\Core\Helper\StringHelper;
use Register\Core\Model\AuthProvider;
use Register\Core\Model\UrlBuilder;
use Register\Core\Http\Cache\EarlyPageCache;
use Register\Core\Security\Audit\SecurityAuditLogger;
use Register\Core\Security\Http\SameOriginRequestGuard;
use Register\Core\Template\HtmlTemplateProvider;
use Register\Module\VisitorIdentity\VisitorIdentityManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Public sign-in, sign-out, provider callback and unread-comment routes. */
final readonly class PublicAuthController implements ControllerInterface
{
    public function __construct(
        private AuthProvider                  $authProvider,
        private PublicSessionManager          $sessionManager,
        private PublicAuthRepository          $repository,
        private PublicOAuthClient             $oauthClient,
        private MagicLinkService              $magicLinkService,
        private PublicAuthRenderer            $renderer,
        private PublicAuthFormToken           $formToken,
        private CommentNotificationRepository $notifications,
        private ContentUrlGenerator           $contentUrlGenerator,
        private HtmlTemplateProvider          $templateProvider,
        private UrlBuilder                    $urlBuilder,
        private TranslatorInterface           $translator,
        private LoggerInterface               $logger,
        private VisitorIdentityManager         $visitorIdentityManager,
        private SameOriginRequestGuard         $sameOriginRequestGuard,
        private RequestStack                   $requestStack,
        private EarlyPageCache                 $earlyPageCache,
    ) {
    }

    #[\Override]
    public function handle(Request $request): Response
    {
        $action = $request->attributes->getString('auth_action', 'page');

        try {
            return match ($action) {
                'page'           => $this->page($request),
                'password'       => $this->password($request),
                'logout'         => $this->logout($request),
                'email'          => $this->requestEmail($request),
                'email_callback' => $this->emailCallback($request),
                'oauth_start'    => $this->oauthStart($request),
                'oauth_callback' => $this->oauthCallback($request),
                'unread'         => $this->unread($request),
                'check_email'    => $this->checkEmail($request),
                default => new Response('Not found.', Response::HTTP_NOT_FOUND),
            };
        } catch (MagicLinkRateLimitException $exception) {
            $response = $this->error(
                $request,
                $this->translator->trans('Too many sign-in links. Try again later.'),
                Response::HTTP_TOO_MANY_REQUESTS,
            );
            $response->headers->set('Retry-After', (string)$exception->retryAfter);

            return $response;
        } catch (AccessDeniedException) {
            return $this->error(
                $request,
                $this->translator->trans('Unable to sign in. Please try again.'),
                Response::HTTP_FORBIDDEN,
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($request, $exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $throwable) {
            $this->logger->error('Public authentication request failed.', [
                'action'    => $action,
                'exception' => $throwable,
            ]);

            if ($action === 'email_callback' && PendingCommentRecovery::fromRequest($request) !== null) {
                return $this->checkEmail(
                    $request,
                    $this->translator->trans('This confirmation link is invalid or has expired. Request a new link below; your comment is still saved.'),
                    Response::HTTP_GONE,
                );
            }

            return $this->error(
                $request,
                $this->translator->trans('Unable to sign in. Please try again.'),
                Response::HTTP_BAD_GATEWAY,
            );
        }
    }

    private function page(Request $request): Response
    {
        $authPath = $this->urlBuilder->rawLink('/auth');
        $parameters = $request->getPathInfo() === '/auth'
            ? PublicAuthCacheRequest::fromUri($authPath . '?' . http_build_query($request->query->all()), $authPath)
            : null;
        if ($parameters === null || $this->authProvider->hasAuthenticatedPublicSession($request)
            || !$this->earlyPageCache->canStore($parameters->cacheServer($request->server->all()))) {
            return $this->messagePage($this->translator->trans('Sign in'), $this->renderer->renderPanel($request), '/auth');
        }

        $deadline = PHP_INT_MAX;
        $expire = static function (int $expires) use (&$deadline): void { $deadline = min($deadline, $expires); };
        $request->attributes->set(PublicAuthCacheRequest::RETURN_ATTRIBUTE, $parameters->returnPath);
        try {
            $response = $this->messagePage($this->translator->trans('Sign in'), $this->renderer->renderPanel($request, $expire), '/auth');
        } finally {
            $request->attributes->remove(PublicAuthCacheRequest::RETURN_ATTRIBUTE);
        }

        $renderQuery = $parameters->queryFree ? '' : http_build_query(['mode' => $parameters->mode, 'return' => PublicAuthCacheRequest::RETURN_MARKER]);
        $renderRequest = $request->duplicate(
            query: ['mode' => $parameters->mode, 'return' => PublicAuthCacheRequest::RETURN_MARKER],
            server: array_replace($request->server->all(), ['REQUEST_URI' => $authPath . ($renderQuery === '' ? '' : '?' . $renderQuery), 'QUERY_STRING' => $renderQuery]),
        );
        $renderRequest->attributes->set(PublicAuthCacheRequest::RETURN_ATTRIBUTE, PublicAuthCacheRequest::RETURN_MARKER);

        $this->requestStack->push($renderRequest);
        try {
            $public = $this->messagePage($this->translator->trans('Sign in'), $this->renderer->renderPanel($renderRequest, $expire), '/auth');
        } finally {
            $this->requestStack->pop();
        }

        $template = (string)$public->getContent();
        $request->attributes->set(PublicAuthPageSnapshot::ATTRIBUTE, new PublicAuthPageSnapshot($parameters, $template));
        $response->setEtag(md5((string)$response->getContent()), true);
        $response->headers->set(EarlyPageCache::DEADLINE_HEADER, (string)$deadline);
        return $response;
    }

    private function password(Request $request): Response
    {
        $this->requirePostToken($request);
        $returnPath = PublicReturnPath::normalize($request->request->getString('return_path'));
        $response = $this->sessionManager->loginWithPassword($request);
        if (!$response->isSuccessful()) {
            if ($this->wantsJson($request)) {
                return $response;
            }

            return $this->error($request, $this->translator->trans('Incorrect login or password'), $response->getStatusCode());
        }

        $login = trim($request->request->getString('login'));
        $userId = $this->repository->findUserIdByLogin($login);
        if ($userId !== null) {
            $this->repository->ensureNotificationBaseline($userId);
            $this->visitorIdentityManager->recordInteraction($request, $userId);
        }

        return $this->success($request, $response, $returnPath);
    }

    private function logout(Request $request): Response
    {
        if (!$request->isMethod(Request::METHOD_POST)) {
            return new Response('Logout requires POST.', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }

        if (!$this->sessionManager->logoutCsrfTokenMatches($request, $request->request->getString('csrf_token'))) {
            return $this->error($request, $this->translator->trans('The session has changed. Reload the page.'), Response::HTTP_FORBIDDEN);
        }

        $returnPath = PublicReturnPath::normalize($request->request->getString('return_path'));
        return $this->success($request, $this->sessionManager->logout($request), $returnPath);
    }

    private function requestEmail(Request $request): Response
    {
        $this->requirePostToken($request);
        $email = mb_strtolower(trim($request->request->getString('email')));
        if (!StringHelper::isValidEmail($email)) {
            throw new \InvalidArgumentException($this->translator->trans('Enter a valid email address'));
        }

        $name = mb_substr(trim($request->request->getString('name')), 0, 80);
        $returnPath = PublicReturnPath::normalize($request->request->getString('return_path'));
        $this->magicLinkService->requestLogin($request, $email, $name, $returnPath);
        $checkEmailUrl = $this->urlBuilder->rawLink('/auth/check-email');

        if ($this->wantsJson($request)) {
            return $this->json(['success' => true, 'redirect' => $checkEmailUrl]);
        }

        return new RedirectResponse($checkEmailUrl);
    }

    private function checkEmail(Request $request, string $error = '', int $status = Response::HTTP_OK): Response
    {
        $recovery = PendingCommentRecovery::fromRequest($request);
        $draft = $recovery === null ? null : $this->repository->pendingComment($recovery->hash());
        if ($draft === null || $recovery === null) {
            $confirmedReturnPath = $recovery === null ? null : $this->repository->confirmedPendingCommentReturnPath($recovery->hash());
            if ($confirmedReturnPath !== null) {
                return $this->confirmedCommentPage($confirmedReturnPath, true);
            }

            $missingDraft = $request->isMethod(Request::METHOD_POST) || $request->query->has('draft');
            $message = $missingDraft
                ? 'This saved comment is not available in this browser.'
                : 'We sent a one-time sign-in link. It is valid for 15 minutes.';
            $response = $this->messagePage($this->translator->trans('Check your email'), '<p>' . register_htmlencode($this->translator->trans($message)) . '</p>');
            $response->setStatusCode($missingDraft ? Response::HTTP_NOT_FOUND : Response::HTTP_OK);

            return $this->privateResponse($response);
        }

        if ($request->isMethod(Request::METHOD_POST)) {
            return $this->resendPendingComment($request, $draft, $recovery);
        }

        if ($error === '') {
            $error = match ($request->query->getString('delivery')) {
                'limited' => $this->translator->trans('Too many sign-in links. Try again later.'),
                'failed' => $this->translator->trans('Unable to send the confirmation email. Your comment is saved; try again.'),
                default => '',
            };
        }

        return $this->pendingCommentPage($draft, $recovery, (string)$draft['email'], $error, $status);
    }

    /** @param array<string, mixed> $draft */
    private function resendPendingComment(Request $request, array $draft, PendingCommentRecovery $recovery): Response
    {
        $email = $request->request->getString('email');
        if (!$recovery->matchesFormToken($request->request->getString('auth_token'))) {
            return $this->pendingCommentPage($draft, $recovery, $email, $this->translator->trans('The form has expired. Reload the page.'), Response::HTTP_FORBIDDEN);
        }

        try {
            $this->magicLinkService->resendVerification($request, $recovery, $email);
        } catch (MagicLinkRateLimitException $exception) {
            $response = $this->pendingCommentPage($draft, $recovery, $email, $this->translator->trans('Too many sign-in links. Try again later.'), Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string)$exception->retryAfter);

            return $response;
        } catch (\InvalidArgumentException $exception) {
            return $this->pendingCommentPage($draft, $recovery, $email, $exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\RuntimeException $exception) {
            $this->logger->error('Pending comment email delivery failed.', ['exception' => $exception]);

            return $this->pendingCommentPage($draft, $recovery, $email, $this->translator->trans('Unable to send the confirmation email. Your comment is saved; try again.'), Response::HTTP_BAD_GATEWAY);
        }

        return $this->privateResponse(new RedirectResponse($this->urlBuilder->rawLink('/auth/check-email', ['draft=' . $recovery->draftId]), Response::HTTP_SEE_OTHER));
    }

    /** @param array<string, mixed> $draft */
    private function pendingCommentPage(array $draft, PendingCommentRecovery $recovery, string $email, string $error, int $status): Response
    {
        $response = $this->messagePage($this->translator->trans('Confirm your comment'), $this->renderer->renderPendingComment($draft, $recovery, $email, $error));
        $response->setStatusCode($status);

        return $this->privateResponse($response);
    }

    private function privateResponse(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    private function confirmedCommentPage(string $returnPath, bool $alreadyConfirmed): Response
    {
        $title = $alreadyConfirmed ? 'Comment already confirmed' : 'Comment confirmed';
        $message = $alreadyConfirmed
            ? 'Your comment has already been confirmed.'
            : 'Your comment is confirmed and awaiting moderation.';

        return $this->privateResponse($this->messagePage(
            $this->translator->trans($title),
            '<p role="status">' . register_htmlencode($this->translator->trans($message)) . '</p>'
                . '<p><a href="' . register_htmlencode(PublicReturnPath::normalize($returnPath)) . '">'
                . register_htmlencode($this->translator->trans('Return to the article')) . '</a></p>',
        ));
    }

    private function emailCallback(Request $request): Response
    {
        try {
            $result = $this->magicLinkService->consume(
                $request->query->getString('token'),
                PendingCommentRecovery::fromRequest($request),
            );
        } catch (CommentAlreadyConfirmedException $exception) {
            return $this->confirmedCommentPage($exception->returnPath, true);
        }

        $returnPath = $result['return_path'];
        if ($result['comment_id'] !== null && $result['published']) {
            $returnPath = (preg_replace('/#.*$/D', '', $returnPath) ?? $returnPath)
                . '#comment-' . $result['comment_id'];
        }

        $session = $this->sessionManager->loginVerifiedUser(
            $request,
            $result['user_id'],
            true,
            SecurityAuditLogger::AUTH_EMAIL_MAGIC,
        );
        $this->visitorIdentityManager->recordInteraction($request, $result['user_id']);

        if ($result['comment_id'] !== null && !$result['published']) {
            $response = $this->confirmedCommentPage($returnPath, false);
            $this->copyCookies($session, $response);
        } else {
            $response = $this->redirectWithCookies($session, $returnPath);
        }

        if ($result['comment_id'] !== null) {
            $receipt = $result['draft_version'] === '' ? (string)$result['comment_id'] : 'v1.' . $result['draft_version'];
            $response->headers->setCookie(Cookie::create('comment_form_sent', $receipt, httpOnly: false));
            $response->headers->setCookie(Cookie::create('comment_path_sent', $this->urlBuilder->rawLink(explode('#', $returnPath, 2)[0]), httpOnly: false));
        }

        return $response;
    }

    private function oauthStart(Request $request): Response
    {
        if (!$request->isMethod(Request::METHOD_POST)) {
            // Only the controller opts its invariant refusal into the early cache. This
            // keeps route overrides, callbacks and future method changes authoritative.
            return new Response('OAuth start requires POST.', Response::HTTP_METHOD_NOT_ALLOWED, [
                'Allow' => Request::METHOD_POST,
                'Content-Type' => 'text/plain; charset=utf-8',
                'X-Register-Page-Cache' => 'method-not-allowed',
            ]);
        }

        $this->requirePostToken($request);
        $provider = $request->attributes->getString('provider');
        $returnPath = PublicReturnPath::normalize($request->request->getString('return_path', $request->query->getString('return')));

        return $this->oauthClient->authorizationResponse($request, $provider, $returnPath);
    }

    private function oauthCallback(Request $request): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        $provider = $request->attributes->getString('provider');
        $identity = $this->oauthClient->exchange($request, $provider);
        $userId = $this->repository->findOrCreateIdentity(
            $identity->provider,
            $identity->subject,
            $identity->email,
            $identity->displayName,
            $identity->avatarUrl,
        );
        $auditMethod = match ($identity->provider) {
            'vk'      => SecurityAuditLogger::AUTH_VK,
            'mail_ru' => SecurityAuditLogger::AUTH_MAIL_RU,
            'ok_ru'   => SecurityAuditLogger::AUTH_OK_RU,
            default   => SecurityAuditLogger::AUTH_YANDEX,
        };
        $session = $this->sessionManager->loginVerifiedUser($request, $userId, true, $auditMethod);
        $this->visitorIdentityManager->recordInteraction($request, $userId);

        $response = $this->redirectWithCookies($session, $identity->returnPath);
        $this->oauthClient->clearFlowCookie($request, $response);

        return $response;
    }

    private function unread(Request $request): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        $user = $this->authProvider->getAuthenticatedPublicUser($request);
        if (!$user instanceof \Register\Core\Model\AuthenticatedPublicUser) {
            return new RedirectResponse($this->urlBuilder->rawLink('/auth', [
                'return=' . rawurlencode($request->getRequestUri()),
            ]));
        }

        $notification = $this->notifications->firstUnread($user);
        if (!$notification instanceof CommentNotification) {
            return new RedirectResponse($this->urlBuilder->rawLink('/'));
        }

        $contentPath = $this->contentUrlGenerator->path($notification->contentId, true);
        if ($contentPath === null) {
            return new RedirectResponse($this->urlBuilder->rawLink('/'));
        }

        return new RedirectResponse($this->urlBuilder->rawLink($contentPath, [
            'comment_unread=' . $notification->commentId,
        ]) . '#comment-' . $notification->commentId);
    }

    private function requirePostToken(Request $request): void
    {
        if (!$request->isMethod(Request::METHOD_POST)) {
            throw new \InvalidArgumentException('This action requires POST.');
        }

        if ($this->sameOriginRequestGuard->violation($request, requireBrowserEvidence: true) !== null) {
            throw new AccessDeniedException();
        }

        if (!$this->formToken->matches($request->request->getString('auth_token'))) {
            throw new \InvalidArgumentException($this->translator->trans('The form has expired. Reload the page.'));
        }
    }

    private function success(Request $request, JsonResponse $session, string $returnPath): Response
    {
        if ($this->wantsJson($request)) {
            $payload = ['success' => true, 'redirect' => $returnPath];
            $response = $this->json($payload);
            $this->copyCookies($session, $response);

            return $response;
        }

        return $this->redirectWithCookies($session, $returnPath);
    }

    private function redirectWithCookies(JsonResponse $session, string $returnPath): RedirectResponse
    {
        $response = new RedirectResponse(PublicReturnPath::normalize($returnPath));
        $this->copyCookies($session, $response);

        return $response;
    }

    private function copyCookies(Response $source, Response $target): void
    {
        foreach ($source->headers->getCookies(ResponseHeaderBag::COOKIES_FLAT) as $cookie) {
            $target->headers->setCookie($cookie);
        }
    }

    private function messagePage(string $title, string $html, ?string $canonicalPath = null): Response
    {
        $template = $this->templateProvider->getTemplate('service.php');
        $template
            ->putInPlaceholder('head_title', $title)
            ->putInPlaceholder('title', $title)
            ->putInPlaceholder('text', $html)
        ;

        if ($canonicalPath !== null) {
            $template->putInPlaceholder('canonical_path', $canonicalPath);
        }

        return $template->toHttpResponse();
    }

    private function error(Request $request, string $message, int $status): Response
    {
        if ($this->wantsJson($request)) {
            return $this->json(['success' => false, 'message' => $message], $status);
        }

        $response = $this->messagePage(
            $this->translator->trans('Unable to sign in'),
            '<p>' . register_htmlencode($message) . '</p>',
        );
        $response->setStatusCode($status);

        return $response;
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse($payload, $status);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function wantsJson(Request $request): bool
    {
        return $request->isXmlHttpRequest()
            || str_contains((string)$request->headers->get('Accept'), 'application/json');
    }
}
