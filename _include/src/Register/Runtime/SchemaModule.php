<?php
/**
 * @copyright 2026 Roman Parpalak
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Runtime;

use Register\Schema\AnalyticsEventSchemaMigration;
use Register\Schema\AnalyticsBlogSchemaMigration;
use Register\Schema\AnalyticsWebVitalsSchemaMigration;
use Register\Module\BaseModuleInstaller;
use Register\Module\BaseModuleRegistry;
use Register\Schema\BulkPublicationSchemaMigration;
use Register\Schema\CommentPrivacySchemaMigration;
use Register\Schema\CommentConfirmationReceiptSchemaMigration;
use Register\Schema\ContentAuthorIndexSchemaMigration;
use Register\Schema\ContentMediaSchemaMigration;
use Register\Schema\ContentMediaIdentitySchemaMigration;
use Register\Schema\ContentIdentitySchemaMigration;
use Register\Content\ContentViewSpool;
use Register\Schema\ContentViewSpoolSchemaMigration;
use Register\Schema\PendingCommentSpamSchemaMigration;
use Register\Schema\PendingCommentRecoverySchemaMigration;
use Register\Schema\ExternalImportSchemaMigration;
use Register\Schema\ExternalAuthorSchemaMigration;
use Register\Schema\FuturePublicationSchemaMigration;
use Register\Schema\PublicAuthSchemaMigration;
use Register\Schema\QueueLeaseSchemaMigration;
use Register\Schema\QueuePrioritySchemaMigration;
use Register\Schema\PostUrlNamespaceSchemaMigration;
use Register\Schema\PostCreateOperationSchemaMigration;
use Register\Schema\ReactionEmojiCollationSchemaMigration;
use Register\Schema\ReactionEmojiHashSchemaMigration;
use Register\Schema\SchemaManager;
use Register\Schema\SchemaMigrationInterface;
use Register\Schema\SchemaMigrator;
use Register\Schema\SessionAudienceSchemaMigration;
use Register\Schema\SocialEngagementSchemaMigration;
use Register\Schema\VisitorUserSchemaMigration;
use Register\Schema\UrlHistorySchemaMigration;
use Register\Core\Framework\Container;
use Register\Core\Framework\ContainerModuleInterface;
use Register\Core\Pdo\DbLayer;
use Register\Core\Queue\QueuePublisher;

final readonly class SchemaModule implements ContainerModuleInterface
{
    #[\Override]
    public function buildContainer(Container $container): void
    {
        $container->set(
            BaseModuleInstaller::class,
            fn(Container $container): BaseModuleInstaller => new BaseModuleInstaller(
                $container->get(BaseModuleRegistry::class),
            ),
        );
        $container->set(
            ContentMediaSchemaMigration::class,
            new ContentMediaSchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            PublicAuthSchemaMigration::class,
            new PublicAuthSchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            VisitorUserSchemaMigration::class,
            new VisitorUserSchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            SocialEngagementSchemaMigration::class,
            new SocialEngagementSchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            CommentPrivacySchemaMigration::class,
            new CommentPrivacySchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            ExternalImportSchemaMigration::class,
            new ExternalImportSchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            QueueLeaseSchemaMigration::class,
            new QueueLeaseSchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            ContentAuthorIndexSchemaMigration::class,
            new ContentAuthorIndexSchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            PendingCommentSpamSchemaMigration::class,
            new PendingCommentSpamSchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            AnalyticsEventSchemaMigration::class,
            new AnalyticsEventSchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            SessionAudienceSchemaMigration::class,
            new SessionAudienceSchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            AnalyticsBlogSchemaMigration::class,
            new AnalyticsBlogSchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            AnalyticsWebVitalsSchemaMigration::class,
            new AnalyticsWebVitalsSchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            ContentViewSpoolSchemaMigration::class,
            new ContentViewSpoolSchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            FuturePublicationSchemaMigration::class,
            static fn(Container $container): FuturePublicationSchemaMigration => new FuturePublicationSchemaMigration(
                $container->get(QueuePublisher::class),
            ),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            UrlHistorySchemaMigration::class,
            new UrlHistorySchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            ReactionEmojiHashSchemaMigration::class,
            new ReactionEmojiHashSchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            ReactionEmojiCollationSchemaMigration::class,
            new ReactionEmojiCollationSchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            QueuePrioritySchemaMigration::class,
            new QueuePrioritySchemaMigration(),
            [SchemaMigrationInterface::class],
        );
        $container->set(
            PostUrlNamespaceSchemaMigration::class,
            static fn(Container $container): PostUrlNamespaceSchemaMigration => new PostUrlNamespaceSchemaMigration(
                $container->get(\PDO::class),
                static function (array $contentIds) use ($container): void {
                    $container->get(\Register\Content\ContentChangeDispatcher::class)->dispatch(...$contentIds);
                },
            ),
            [SchemaMigrationInterface::class],
        );
        $container->set(PostCreateOperationSchemaMigration::class, new PostCreateOperationSchemaMigration(), [SchemaMigrationInterface::class]);
        $container->set(ContentMediaIdentitySchemaMigration::class, new ContentMediaIdentitySchemaMigration(), [SchemaMigrationInterface::class]);
        $container->set(PendingCommentRecoverySchemaMigration::class, new PendingCommentRecoverySchemaMigration(), [SchemaMigrationInterface::class]);
        $container->set(CommentConfirmationReceiptSchemaMigration::class, new CommentConfirmationReceiptSchemaMigration(), [SchemaMigrationInterface::class]);
        $container->set(
            ContentIdentitySchemaMigration::class,
            static fn(Container $container): ContentIdentitySchemaMigration => new ContentIdentitySchemaMigration($container->get(ContentViewSpool::class)),
            [SchemaMigrationInterface::class],
        );
        $container->set(ExternalAuthorSchemaMigration::class, new ExternalAuthorSchemaMigration(), [SchemaMigrationInterface::class]);
        $container->set(
            BulkPublicationSchemaMigration::class,
            static fn(Container $container): BulkPublicationSchemaMigration => new BulkPublicationSchemaMigration(
                $container->get(FuturePublicationSchemaMigration::class),
            ),
            [SchemaMigrationInterface::class],
        );
        $container->set(SchemaMigrator::class, fn(Container $container): SchemaMigrator => new SchemaMigrator(
            $container->get(DbLayer::class),
            $container->getByTag(SchemaMigrationInterface::class),
        ));
        $container->set(SchemaManager::class, fn(Container $container): SchemaManager => new SchemaManager(
            $container->get(DbLayer::class),
            $container,
            $container->get(BaseModuleInstaller::class),
            $container->get(SchemaMigrator::class),
        ));
    }
}
