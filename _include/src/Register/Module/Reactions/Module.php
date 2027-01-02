<?php
/**
 * @copyright 2026 Evgeny Stepanischev
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Module\Reactions;

use Register\Content\ContentId;
use Register\Content\ContentRenderedEvent;
use Register\Content\ContentRepository;
use Register\Content\ContentType;
use Register\Module\VisitorIdentity\JsonMutationGuard;
use Register\Module\VisitorIdentity\VisitorIdentityManager;
use Register\Core\Asset\AssetPack;
use Register\Core\Asset\PublicAssetUrl;
use Register\Core\Framework\Container;
use Register\Core\Framework\ContainerAwareListenerModuleInterface;
use Register\Core\Framework\ContainerModuleInterface;
use Register\Core\Framework\RoutingModuleInterface;
use Register\Core\Model\AuthProvider;
use Register\Core\Pdo\DbLayer;
use Register\Module\Blog\Model\BlogPageCache;
use Register\Core\Template\TemplateAssetEvent;
use Register\Core\Template\TemplateEvent;
use Register\Core\Translation\ExtensibleTranslator;
use Register\Module\Analytics\BotDetector;
use Register\Module\Analytics\NonInteractiveRequestDetector;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Contracts\Translation\TranslatorInterface;

final class Module implements ContainerModuleInterface, ContainerAwareListenerModuleInterface, RoutingModuleInterface
{
    private const string MARKER_PATTERN = '~<!-- register_reactions:(page|post):([1-9][0-9]*) -->~';

    #[\Override]
    public function buildContainer(Container $container): void
    {
        $container->set('register_reactions_translator', static function (Container $container): TranslatorInterface {
            /** @var ExtensibleTranslator $translator */
            $translator = $container->get('translator');
            $translator->attachLoader('register_reactions', static fn(string $lang): array => require ($dir = __DIR__ . '/resources/lang/') . (file_exists($dir . $lang . '.php') ? $lang : 'English') . '.php');

            return $translator;
        });
        $container->set(ReactionRepository::class, static fn(Container $container): ReactionRepository => new ReactionRepository(
            $container->get(DbLayer::class),
        ));
        $container->set(ReactionAggregateRepository::class, static fn(Container $container): ReactionAggregateRepository => new ReactionAggregateRepository(
            $container->get(DbLayer::class),
            $container->get(BlogPageCache::class),
        ));
        $container->set(ReactionRenderer::class, static fn(Container $container): ReactionRenderer => new ReactionRenderer(
            $container->get(ReactionRepository::class),
            $container->get('register_reactions_translator'),
            $container->getStringParameter('base_path'),
        ));
        $container->set(ReactionController::class, static fn(Container $container): ReactionController => new ReactionController(
            $container->get(ReactionRepository::class),
            $container->get(ContentRepository::class),
            $container->get(VisitorIdentityManager::class),
            $container->get(JsonMutationGuard::class),
            $container->get(AuthProvider::class),
            $container->get(BlogPageCache::class),
        ));
        $container->set(ReactionBatchController::class, static fn(Container $container): ReactionBatchController => new ReactionBatchController(
            $container->get(DbLayer::class),
            $container->get(ReactionRepository::class),
            $container->get(VisitorIdentityManager::class),
            $container->get(BotDetector::class),
        ));
    }

    #[\Override]
    public function registerListeners(EventDispatcherInterface $eventDispatcher, Container $container): void
    {
        $eventDispatcher->addListener(ContentRenderedEvent::class, static function (ContentRenderedEvent $event) use ($container): void {
            $text = $event->template->getFromPlaceholder('text');
            if (!\is_string($text)) {
                return;
            }

            if (preg_match(self::MARKER_PATTERN, $text) !== 1) {
                $container->get(BlogPageCache::class)->dependOnReactions([$event->contentId]);
                $reactions = $container->get(ReactionRenderer::class)->render($event->contentId);
                $event->template->putInPlaceholder('text', $text . "\n" . $reactions);
            }
        });

        $eventDispatcher->addListener(TemplateEvent::EVENT_PRE_REPLACE, static function (TemplateEvent $event) use ($container): void {
            $text    = $event->htmlTemplate->getFromPlaceholder('text');
            $matches = [];
            if (!\is_string($text) || preg_match_all(self::MARKER_PATTERN, $text, $matches, PREG_SET_ORDER) < 1) {
                return;
            }

            $contentIdsByMarker = [];
            foreach ($matches as $match) {
                $contentIdsByMarker[$match[0]] = new ContentId(ContentType::from($match[1]), (int)$match[2]);
            }

            $ids = array_values($contentIdsByMarker);
            $container->get(BlogPageCache::class)->dependOnReactions($ids);
            $rendered = $container->get(ReactionRenderer::class)->renderMany($ids);
            foreach ($contentIdsByMarker as $marker => $contentId) {
                $event->htmlTemplate->registerPlaceholder($marker, $rendered[(string)$contentId]);
            }
        });

        $eventDispatcher->addListener(TemplateAssetEvent::class, static function (TemplateAssetEvent $event) use ($container): void {
            $assetUrl = new PublicAssetUrl(
                $container->getStringParameter('public_root_dir'),
                $container->getStringParameter('base_path'),
            );
            $event->assetPack->addCss($assetUrl->versioned('/_assets/register/reactions/reactions.css'));

            $request = $container->get(RequestStack::class)->getCurrentRequest();
            if ($request instanceof Request && $container->get(NonInteractiveRequestDetector::class)->reason($request) !== null) {
                return;
            }

            $event->assetPack->addJs($assetUrl->versioned('/_assets/register/reactions/reactions.js'), [AssetPack::OPTION_DEFER]);
        });
    }

    #[\Override]
    public function registerRoutes(RouteCollection $routes): void
    {
        $routes->add('register_reactions_batch', new Route(
            '/_reactions',
            ['_controller' => ReactionBatchController::class],
            methods: ['GET'],
        ));
        $routes->add('register_reactions', new Route(
            '/_reactions/{type}/{id}',
            ['_controller' => ReactionController::class],
            requirements: ['type' => 'page|post', 'id' => '[1-9][0-9]*'],
            methods: ['GET', 'POST'],
        ));
    }
}
