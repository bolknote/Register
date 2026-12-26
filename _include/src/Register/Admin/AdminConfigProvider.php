<?php
/**
 * @copyright 2024-2025 Roman Parpalak
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Admin;

use Register\Comment\CommentRepository;
use Register\Comment\CommentSchema;
use Register\Comment\Antispam\SpamFeedbackService;
use Register\Content\ContentId;
use Register\Content\ContentChangeDispatcher;
use Register\Content\ContentPublicationScheduler;
use Register\Content\PublicationMetadataGenerator;
use Register\Content\Admin\ContentRevision;
use Register\Content\Admin\ContentRevisionService;
use Register\Content\Admin\RevisionTrackedVirtualFieldType;
use Register\Content\ContentSchema;
use Register\Content\ContentTagSchema;
use Register\Content\ContentType;
use Register\Content\TagRepository;
use Register\Live\LiveUpdateRepository;
use Register\Url\ContentSlugService;
use Register\Url\ContentUrlGenerator;
use Register\AdminYard\Config\AdminConfig;
use Register\AdminYard\Config\DbColumnFieldType;
use Register\AdminYard\Config\EntityConfig;
use Register\AdminYard\Config\FieldConfig;
use Register\AdminYard\Config\Filter;
use Register\AdminYard\Config\FilterLinkTo;
use Register\AdminYard\Config\LinkTo;
use Register\AdminYard\Config\LinkToEntityParams;
use Register\AdminYard\Config\VirtualFieldType;
use Register\AdminYard\Database\Key;
use Register\AdminYard\Database\LogicalExpression;
use Register\AdminYard\Database\PdoDataProvider;
use Register\AdminYard\Event\AfterLoadEvent;
use Register\AdminYard\Event\AfterSaveEvent;
use Register\AdminYard\Event\BeforeDeleteEvent;
use Register\AdminYard\Event\BeforeRenderEvent;
use Register\AdminYard\Event\BeforeSaveEvent;
use Register\AdminYard\Translator;
use Register\AdminYard\Validator\Length;
use Register\AdminYard\Validator\NotBlank;
use Register\Admin\Controller\CommentControllerFactory;
use Register\Admin\Controller\UserController;
use Register\Admin\Validator\IntegerRange;
use Register\Admin\Validator\Optional;
use Register\Admin\Validator\SecurePassword;
use Register\Admin\Validator\TagNames;
use Register\Core\Comment\Antispam\SpamMetricsRepository;
use Register\Core\Config\BoolProxy;
use Register\Core\Config\DynamicConfigProvider;
use Register\Core\Framework\StatefulServiceInterface;
use Register\Model\ArticleProvider;
use Register\Core\Model\AuthManager;
use Register\Core\Model\ExtensionCache;
use Register\Core\Model\PermissionChecker;
use Register\Core\Model\PasswordHasher;
use Register\Core\Model\PasswordPolicy;
use Register\Core\Model\SessionAudience;
use Register\Model\TagsProvider;
use Register\Core\Pdo\DbLayerException;
use Register\Core\Security\Audit\SecurityAuditLogger;
use Symfony\Component\HttpFoundation\RequestStack;

class AdminConfigProvider implements StatefulServiceInterface
{
    private const array USER_PERMISSION_FIELDS = [
        'view',
        'view_hidden',
        'hide_comments',
        'edit_comments',
        'create_articles',
        'edit_site',
        'edit_users',
    ];

    /**
     * @var AdminConfigExtenderInterface[]
     */
    private readonly array $adminConfigExtenders;

    private ?AdminConfig $cachedConfig = null;

    public function __construct(
        private readonly PermissionChecker        $permissionChecker,
        private readonly AuthManager              $authManager,
        private readonly DynamicConfigFormBuilder $dynamicConfigFormBuilder,
        private readonly DynamicConfigProvider    $dynamicConfigProvider,
        private readonly BoolProxy                $adminCut,
        private readonly Translator               $translator,
        private readonly ArticleProvider          $articleProvider,
        private readonly ContentRevisionService   $contentRevisionService,
        private readonly ContentSlugService       $contentSlugService,
        private readonly ContentUrlGenerator      $contentUrlGenerator,
        private readonly TagsProvider             $tagsProvider,
        private readonly TagRepository             $tagRepository,
        private readonly CommentRepository         $commentRepository,
        private readonly SpamFeedbackService       $spamFeedbackService,
        private readonly LiveUpdateRepository      $liveUpdateRepository,
        private readonly ExtensionCache           $extensionCache,
        private readonly ContentChangeDispatcher  $contentChangeDispatcher,
        private readonly ContentPublicationScheduler $contentPublicationScheduler,
        private readonly PublicationMetadataGenerator $publicationMetadataGenerator,
        private readonly CommentControllerFactory $commentControllerFactory,
        private readonly SpamMetricsRepository     $spamMetricsRepository,
        private readonly SecurityAuditLogger       $securityAuditLogger,
        private readonly RequestStack              $requestStack,
        private readonly string                   $dbType,
        private readonly string                   $dbPrefix,
        AdminConfigExtenderInterface              ...$adminConfigExtenders
    ) {
        if (!\in_array($dbType, ['mysql', 'pgsql', 'sqlite'], true)) {
            throw new \InvalidArgumentException('Unsupported database type: ' . $dbType);
        }

        $this->adminConfigExtenders = $adminConfigExtenders;
    }

    public function getAdminConfig(): AdminConfig
    {
        if ($this->cachedConfig instanceof \Register\AdminYard\Config\AdminConfig) {
            return $this->cachedConfig;
        }

        $adminConfig = new AdminConfig();
        $adminConfig->setMenuTemplate('_admin/templates/menu.php.inc');

        $articleEntity = new EntityConfig('Article', $this->dbPrefix . ContentSchema::TABLE_NAME);
        $articleEntity
            ->setEditTemplate('_admin/templates/article/edit.php.inc')
            ->setLimit(50)
            ->setSingularName($this->translator->trans('Page'))
            ->setEditTitle($this->translator->trans('Edit page'))
        ;

        $commentEntity = new EntityConfig('Comment', $this->dbPrefix . CommentSchema::TABLE_NAME);
        $commentStateSql = "CASE WHEN (SELECT moderator_label FROM {$this->dbPrefix}spam_assessments AS latest"
            . " WHERE latest.target_type = entity.content_type AND latest.comment_id = entity.id ORDER BY latest.id DESC LIMIT 1) = 'spam' THEN 'spam'"
            . " WHEN entity.shown = 1 THEN 'published' WHEN entity.sent = 0 THEN 'pending' ELSE 'hidden' END";
        $commentEntity
            ->setLimit(50)
            ->setListTemplate('_admin/templates/comment/list.php.inc')
            ->setPluralName($this->translator->trans('Comments'))
            ->setSingularName($this->translator->trans('Comment'))
            ->setEditTitle($this->translator->trans('Edit comment'))
            ->setEntityDisplayNameBuilder(fn(array $row): string => $this->buildCommentDetails($row))
            ->addField(new FieldConfig(
                name: 'id',
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT, true),
                useOnActions: []
            ))
            ->addField(new FieldConfig(
                name: 'content_type',
                label: $this->translator->trans('Content type'),
                control: 'select',
                options: [
                    ContentType::POST->value => $this->translator->trans('Post'),
                    ContentType::PAGE->value => $this->translator->trans('Page'),
                ],
                sortable: true,
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'content_id',
                label: $this->translator->trans('Content ID'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT),
                control: 'int_input',
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'content_title',
                label: $this->translator->trans('Content'),
                type: new VirtualFieldType(
                    "SELECT title FROM {$this->dbPrefix}" . ContentSchema::TABLE_NAME . ' AS content WHERE content.id = entity.content_id AND content.content_type = entity.content_type',
                ),
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: '_admin/templates/comment/view-content.php.inc',
            ))
            ->addField(new FieldConfig(
                name: 'parent_name',
                type: new VirtualFieldType(
                    "SELECT nick FROM {$this->dbPrefix}" . CommentSchema::TABLE_NAME . ' AS parent WHERE parent.id = entity.parent_id AND parent.content_id = entity.content_id AND parent.content_type = entity.content_type AND parent.deleted = 0'
                    . ($this->permissionChecker->isGranted(PermissionChecker::PERMISSION_VIEW_HIDDEN) ? '' : ' AND parent.shown = 1'),
                ),
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'parent_text',
                type: new VirtualFieldType(
                    "SELECT text FROM {$this->dbPrefix}" . CommentSchema::TABLE_NAME . ' AS parent WHERE parent.id = entity.parent_id AND parent.content_id = entity.content_id AND parent.content_type = entity.content_type AND parent.deleted = 0'
                    . ($this->permissionChecker->isGranted(PermissionChecker::PERMISSION_VIEW_HIDDEN) ? '' : ' AND parent.shown = 1'),
                ),
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'nick',
                label: $this->translator->trans('Author'),
                control: 'input',
                validators: [new Length(max: 50)],
                viewTemplate: '_admin/templates/comment/view-author.php',
            ))
            ->addField(new FieldConfig(
                name: 'email',
                label: $this->translator->trans('Email'),
                control: 'input',
                validators: [new Length(max: 80)],
                useOnActions: $this->permissionChecker->isGranted(PermissionChecker::PERMISSION_VIEW_HIDDEN) ? [FieldConfig::ACTION_EDIT, FieldConfig::ACTION_LIST] : [],
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'subscribed',
                label: $this->translator->trans('Subscribed to comments'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                control: 'checkbox',
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'time',
                label: $this->translator->trans('Date'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_UNIXTIME),
                control: 'datetime',
                sortable: true,
                useOnActions: [FieldConfig::ACTION_SHOW, FieldConfig::ACTION_LIST],
            ))
            ->addField(new FieldConfig(
                name: 'modify_time',
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_UNIXTIME),
                control: 'hidden_input',
                useOnActions: [FieldConfig::ACTION_EDIT],
            ))
            ->addField(new FieldConfig(
                name: 'text',
                label: $this->translator->trans('Comment'),
                control: 'textarea',
                viewTemplate: '_admin/templates/comment/view-text.php',
            ))
            ->addField(new FieldConfig(
                name: 'ip',
                label: $this->translator->trans('IP address'),
                sortable: true,
                useOnActions: $this->permissionChecker->isGranted(PermissionChecker::PERMISSION_VIEW_HIDDEN) ? [FieldConfig::ACTION_LIST] : [],
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'shown',
                label: $this->translator->trans('Published'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                control: 'checkbox',
                inlineEdit: $this->permissionChecker->isGranted(PermissionChecker::PERMISSION_HIDE_COMMENTS),
                useOnActions: [FieldConfig::ACTION_LIST],
            ))
            ->addField(new FieldConfig(
                name: 'sent',
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                control: 'checkbox',
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'good',
                label: $this->translator->trans('Good comment'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                control: 'checkbox',
                inlineEdit: $this->permissionChecker->isGranted(PermissionChecker::PERMISSION_EDIT_COMMENTS),
                useOnActions: [FieldConfig::ACTION_LIST],
            ))
            ->addField(new FieldConfig(
                name: 'spam_score',
                label: $this->translator->trans('Spam score'),
                type: new VirtualFieldType(
                    "SELECT score FROM {$this->dbPrefix}spam_assessments AS sa WHERE sa.target_type = entity.content_type AND sa.comment_id = entity.id ORDER BY sa.id DESC LIMIT 1"
                ),
                sortable: true,
                useOnActions: [FieldConfig::ACTION_LIST],
            ))
            ->addField(new FieldConfig(
                name: 'spam_label',
                label: $this->translator->trans('Spam label'),
                type: new VirtualFieldType(
                    "SELECT moderator_label FROM {$this->dbPrefix}spam_assessments AS sa WHERE sa.target_type = entity.content_type AND sa.comment_id = entity.id ORDER BY sa.id DESC LIMIT 1"
                ),
                sortable: true,
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'spam_reasons',
                label: $this->translator->trans('Spam reasons'),
                type: new VirtualFieldType(
                    "SELECT reasons FROM {$this->dbPrefix}spam_assessments AS sa WHERE sa.target_type = entity.content_type AND sa.comment_id = entity.id ORDER BY sa.id DESC LIMIT 1"
                ),
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: '_admin/templates/comment/view-spam-reasons.php',
            ))
            ->addFilter(new Filter(
                'queue',
                $this->translator->trans('Status'),
                'hidden_input',
                '(' . $commentStateSql . ') = %1$s',
                static fn(?string $value): ?string => in_array($value, [null, '', 'all'], true) ? null : $value,
            ))
            ->addFilter(new Filter(
                'comment_id',
                $this->translator->trans('Comment ID'),
                'hidden_input',
                'entity.id = %1$s',
                static fn(?string $value): ?int => $value !== null && $value !== '' ? (int)$value : null,
            ))
            ->addFilter(new Filter(
                'search',
                $this->translator->trans('Search'),
                'search_input',
                'text LIKE %1$s OR nick LIKE %1$s OR email LIKE %1$s OR ip LIKE %1$s',
                fn(string $value): ?string => $value !== '' ? '%' . $value . '%' : null
            ))
            ->addFilter(new Filter(
                'content_type',
                $this->translator->trans('Content type'),
                'radio',
                'content_type = %1$s',
                options: [
                    '' => $this->translator->trans('All'),
                    ContentType::POST->value => $this->translator->trans('Post'),
                    ContentType::PAGE->value => $this->translator->trans('Page'),
                ],
            ))
            ->addFilter(new Filter(
                'content_id',
                $this->translator->trans('Content ID'),
                'hidden_input',
                'content_id = %1$s',
                static fn(?string $value): ?int => $value !== null && $value !== '' ? (int)$value : null,
            ))
            ->addFilter(new Filter(
                'good',
                $this->translator->trans('Mark'),
                'radio',
                'good = %1$s',
                options: [
                    '' => $this->translator->trans('All'),
                    1  => $this->translator->trans('Good'),
                    0  => $this->translator->trans('Usual'),
                ],
            ))
            ->addFilter(new Filter(
                'published',
                $this->translator->trans('Published'),
                'hidden_input',
                'shown = %1$s',
                options: [
                    '' => $this->translator->trans('All'),
                    1  => $this->translator->trans('Yes'),
                    0  => $this->translator->trans('No'),
                ]
            ))
            ->addFilter(new Filter(
                'status',
                $this->translator->trans('Status'),
                'hidden_input',
                '(sent = 0 AND shown = 0) = (0 = %1$s)',
                options: [
                    '' => $this->translator->trans('All'),
                    0  => $this->translator->trans('Pending'),
                    1  => $this->translator->trans('Considered'),
                ]
            ))
            ->setControllerClassOrFactory($this->commentControllerFactory)
            ->setEnabledActions([
                FieldConfig::ACTION_LIST,
                ...$this->permissionChecker->isGranted(PermissionChecker::PERMISSION_EDIT_COMMENTS) ? [FieldConfig::ACTION_EDIT, FieldConfig::ACTION_DELETE] : [],
            ])
            ->setListActionsTemplate('_admin/templates/comment/list-actions.php.inc')
            ->addListener(EntityConfig::EVENT_BEFORE_LIST_RENDER, function (BeforeRenderEvent $event): void {
                if ($event->data === null) {
                    return;
                }

                $paths = [];
                foreach ($event->data['rows'] as $rowIndex => $row) {
                    $comment = $row['comment'];
                    $contentId = new ContentId(ContentType::from($comment['content_type']), $comment['content_id']);
                    $key = $comment['content_type'] . ':' . $comment['content_id'];
                    if (!array_key_exists($key, $paths)) {
                        $path = $this->contentUrlGenerator->path($contentId);
                        $paths[$key] = $path !== null ? html_entity_decode($this->contentUrlGenerator->linkPath($path), ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
                    }

                    $event->data['rows'][$rowIndex]['comment']['discussion_url'] = $paths[$key] !== null ? $paths[$key] . '#comments-title' : null;
                }
            })
            ->addListener(EntityConfig::EVENT_BEFORE_PATCH, static function (BeforeSaveEvent $event): void {
                if (($event->data['shown'] ?? false) === true) {
                    $event->context['publish_comment'] = true;
                }
            })
            ->addListener(EntityConfig::EVENT_BEFORE_UPDATE, static function (BeforeSaveEvent $event): void {
                $event->data['modify_time'] = time();
            })
            ->addListener(
                [EntityConfig::EVENT_AFTER_PATCH, EntityConfig::EVENT_AFTER_UPDATE],
                function (AfterSaveEvent $event): void {
                    $commentId = $this->requirePrimaryKey($event->primaryKey)->getIntId();
                    if (($event->context['publish_comment'] ?? false) === true) {
                        $this->spamFeedbackService->markHam($commentId);
                    }

                    $comment = $this->commentRepository->find($commentId);
                    if ($comment instanceof \Register\Comment\Comment) {
                        $this->liveUpdateRepository->publishComments($comment->contentId);
                    }
                },
            )
        ;

        $commentEntity->setReadAccessControl(new LogicalExpression(
            'available_comment',
            0,
            'entity.deleted = %s' . ($this->permissionChecker->isGranted(PermissionChecker::PERMISSION_VIEW_HIDDEN) ? '' : ' AND entity.shown = 1'),
        ));

        $isAdmin    = $this->permissionChecker->isGranted(PermissionChecker::PERMISSION_EDIT_USERS);
        $teamAccountSql = '(entity.view_hidden = 1 OR entity.hide_comments = 1 OR entity.edit_comments = 1'
            . ' OR entity.create_articles = 1 OR entity.edit_site = 1 OR entity.edit_users = 1)';
        $importedAccountSql = "(entity.login LIKE 'external_import_%' OR EXISTS ("
            . "SELECT 1 FROM {$this->dbPrefix}external_import_map AS user_import"
            . " WHERE user_import.target_type = 'user' AND user_import.target_id = entity.id))";
        $accountTypeSql = "CASE WHEN {$teamAccountSql} THEN 'team'"
            . " WHEN {$importedAccountSql} THEN 'imported' ELSE 'guest' END";
        $userEntity = new EntityConfig('User', $this->dbPrefix . 'users');
        $userEntity
            ->setPluralName($this->translator->trans('Users'))
            ->setSingularName($this->translator->trans('User'))
            ->setNewTitle($this->translator->trans('New user'))
            ->setEditTitle($this->translator->trans('Edit user'))
            ->setEntityDisplayNameBuilder(fn(array $row): string => $this->buildUserDisplayName($row))
            ->setControllerClassOrFactory(UserController::class)
            ->setLimit(50)
            ->setEnabledActions(
                [
                    ...$this->permissionChecker->isGrantedAny(PermissionChecker::PERMISSION_VIEW_HIDDEN, PermissionChecker::PERMISSION_EDIT_USERS) ? [FieldConfig::ACTION_LIST] : [],
                    ...$isAdmin ? [FieldConfig::ACTION_EDIT, FieldConfig::ACTION_DELETE, FieldConfig::ACTION_NEW] : [],
                ]
            )
            ->addField(new FieldConfig(
                name: 'id',
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT, true),
                useOnActions: []
            ))
            ->addField(new FieldConfig(
                name: 'login',
                label: $this->translator->trans('Login'),
                control: 'input',
                validators: [new NotBlank(), new Length(max: 25)],
                sortable: true,
                inlineEdit: false,
                useOnActions: [FieldConfig::ACTION_LIST, FieldConfig::ACTION_NEW, FieldConfig::ACTION_EDIT],
            ))
            ->addField(new FieldConfig(
                name: 'password',
                label: $this->translator->trans('Password'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_PASSWORD),
                control: 'password',
                validators: [new Optional(new SecurePassword())],
                useOnActions: [FieldConfig::ACTION_NEW, FieldConfig::ACTION_EDIT],
            ))
            ->addField(new FieldConfig(
                name: 'name',
                label: $this->translator->trans('Name'),
                hint: $this->translator->trans('Name help'),
                control: 'input',
                validators: [new Length(max: 80)],
                sortable: true,
                inlineEdit: true,
                viewTemplate: '_admin/templates/user/view-name.php.inc',
                inlineFormTemplate: '_admin/templates/user/inline-name.php.inc',
            ))
            ->addField(new FieldConfig(
                name: 'email',
                label: $this->translator->trans('Email'),
                hint: $this->translator->trans('Email help'),
                control: 'input',
                validators: [new Length(max: 80)],
                sortable: true,
                inlineEdit: true,
            ))
            ->addField(new FieldConfig(
                name: 'view',
                label: $this->translator->trans('view'),
                hint: $this->translator->trans('view help'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                control: 'checkbox',
                sortable: true,
                inlineEdit: false,
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'view_hidden',
                label: $this->translator->trans('view_hidden'),
                hint: $this->translator->trans('view_hidden help'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                control: 'checkbox',
                sortable: true,
                inlineEdit: false,
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'hide_comments',
                label: $this->translator->trans('hide_comments'),
                hint: $this->translator->trans('hide_comments help'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                control: 'checkbox',
                sortable: true,
                inlineEdit: false,
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'edit_comments',
                label: $this->translator->trans('edit_comments'),
                hint: $this->translator->trans('edit_comments help'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                control: 'checkbox',
                sortable: true,
                inlineEdit: false,
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'create_articles',
                label: $this->translator->trans('create_articles'),
                hint: $this->translator->trans('create_articles help'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                control: 'checkbox',
                sortable: true,
                inlineEdit: false,
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'edit_site',
                label: $this->translator->trans('edit_site'),
                hint: $this->translator->trans('edit_site help'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                control: 'checkbox',
                sortable: true,
                inlineEdit: false,
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'edit_users',
                label: $this->translator->trans('edit_users'),
                hint: $this->translator->trans('edit_users help'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                control: 'checkbox',
                sortable: true,
                inlineEdit: false,
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'roles',
                label: $this->translator->trans('Roles'),
                type: new VirtualFieldType('1'),
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: '_admin/templates/user/view-roles.php.inc',
            ))
            ->addField(new FieldConfig(
                name: 'identity_source',
                label: $this->translator->trans('Account source'),
                type: new VirtualFieldType(
                    "COALESCE((SELECT user_identity.provider FROM {$this->dbPrefix}auth_identities AS user_identity"
                    . " WHERE user_identity.user_id = entity.id ORDER BY user_identity.id LIMIT 1), CASE"
                    . " WHEN entity.login LIKE 'external_import_facebook_%' THEN 'import_facebook'"
                    . " WHEN entity.login LIKE 'external_import_legacy_email_%' THEN 'import_legacy'"
                    . " WHEN entity.login LIKE 'external_import_%' THEN 'import_external'"
                    . " ELSE 'local' END)"
                ),
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: '_admin/templates/user/view-identity-source.php.inc',
            ))
            ->addField(new FieldConfig(
                name: 'comment_count',
                label: $this->translator->trans('Comments'),
                type: new VirtualFieldType(
                    "SELECT COUNT(*) FROM {$this->dbPrefix}" . CommentSchema::TABLE_NAME
                    . ' AS user_comment WHERE user_comment.user_id = entity.id'
                ),
                sortable: true,
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: '_admin/templates/user/view-comment-count.php.inc',
            ))
            ->addFilter(new Filter(
                'account_type',
                $this->translator->trans('Account type'),
                'hidden_input',
                $accountTypeSql . ' = %1$s',
            ))
            ->addListener(EntityConfig::EVENT_BEFORE_LIST_RENDER, function (BeforeRenderEvent $event): void {
                if (!\is_array($event->data)) {
                    return;
                }

                $request = $this->requestStack->getCurrentRequest();
                $accountType = $request === null
                    ? UserController::ACCOUNT_TYPE_TEAM
                    : $request->query->getString('account_type', UserController::ACCOUNT_TYPE_TEAM);
                $visibleFields = $accountType === UserController::ACCOUNT_TYPE_TEAM
                    ? ['name', 'email', 'roles']
                    : ['name', 'email', 'identity_source', 'comment_count'];
                $visibleFieldMap = array_fill_keys($visibleFields, true);

                $event->data['userAccountType'] = $accountType;
                $event->data['header'] = array_intersect_key($event->data['header'], $visibleFieldMap);
                $event->data['hint'] = array_intersect_key($event->data['hint'], $visibleFieldMap);
                $event->data['sortableFields'] = array_values(array_intersect(
                    $event->data['sortableFields'],
                    $visibleFields,
                ));
                if (!\in_array($event->data['sortField'], $visibleFields, true)) {
                    $event->data['sortField'] = null;
                }

                foreach ($event->data['rows'] as &$row) {
                    $row['cells'] = array_intersect_key($row['cells'], $visibleFieldMap);
                }

                unset($row);
            })
            ->addListener(EntityConfig::EVENT_AFTER_EDIT_FETCH, function (AfterLoadEvent $event): void {
                if (\is_array($event->data)) {
                    $event->data['column_password'] = '';
                }
            })
            ->addListener(EntityConfig::EVENT_BEFORE_UPDATE, function (BeforeSaveEvent $event): void {
                $request = $this->requestStack->getCurrentRequest();
                if (!$request instanceof \Symfony\Component\HttpFoundation\Request) {
                    return;
                }

                foreach (self::USER_PERMISSION_FIELDS as $permission) {
                    $event->data[$permission] = $request->request->has($permission);
                }
            })
            ->addListener(EntityConfig::EVENT_BEFORE_CREATE, function (BeforeSaveEvent $event): void {
                if (($event->data['password'] ?? '') === '') {
                    array_push(
                        $event->errorMessages,
                        ...(new NotBlank())->getValidationErrors('', $this->translator),
                    );
                }

                $changedFields = [];
                foreach (['login', 'password', ...self::USER_PERMISSION_FIELDS] as $field) {
                    if (array_key_exists($field, $event->data) && ($field !== 'password' || $event->data[$field] !== '')) {
                        $changedFields[] = $field;
                    }
                }

                $event->context['security_changed_fields'] = $changedFields;
            })
            ->addListener(
                [EntityConfig::EVENT_BEFORE_PATCH, EntityConfig::EVENT_BEFORE_UPDATE],
                function (BeforeSaveEvent $event) use ($userEntity): void {
                    $columns = [
                        'id'    => FieldConfig::DATA_TYPE_INT,
                        'login' => FieldConfig::DATA_TYPE_STRING,
                    ];
                    foreach (self::USER_PERMISSION_FIELDS as $permission) {
                        $columns[$permission] = FieldConfig::DATA_TYPE_BOOL;
                    }

                    $oldData = $event->dataProvider->getEntity(
                        $userEntity->getTableName(),
                        $columns,
                        [],
                        [],
                        $this->requirePrimaryKey($event->primaryKey),
                    );
                    if (!\is_array($oldData) || !\is_string($oldData['column_login'] ?? null)) {
                        return;
                    }

                    $previousLogin = $oldData['column_login'];
                    $event->context['security_previous_login'] = $previousLogin;
                    $revokeSessions = isset($event->data['password'])
                        && \is_string($event->data['password'])
                        && $event->data['password'] !== '';
                    $changedFields = $revokeSessions ? ['password'] : [];
                    if (array_key_exists('login', $event->data) && (string)$event->data['login'] !== $previousLogin) {
                        $revokeSessions = true;
                        $changedFields[] = 'login';
                    }

                    foreach (self::USER_PERMISSION_FIELDS as $permission) {
                        if (array_key_exists($permission, $event->data)
                            && (bool)$event->data[$permission] !== (bool)($oldData['column_' . $permission] ?? false)) {
                            $revokeSessions = true;
                            $changedFields[] = $permission;
                        }
                    }

                    $event->context['security_revoke_sessions'] = $revokeSessions;
                    $event->context['security_changed_fields'] = $changedFields;
                },
            )
            ->addListener(
                [EntityConfig::EVENT_BEFORE_CREATE, EntityConfig::EVENT_BEFORE_UPDATE],
                function (BeforeSaveEvent $event): void {
                    $password = (string)($event->data['password'] ?? '');
                    $login = (string)($event->data['login'] ?? '');
                    if ($password !== '' && \in_array('contains_login', PasswordPolicy::violations($password, $login), true)) {
                        $event->errorMessages[] = $this->translator->trans('The password must not contain the login.');
                    }
                },
            )
            ->addListener(
                [EntityConfig::EVENT_BEFORE_PATCH, EntityConfig::EVENT_BEFORE_CREATE, EntityConfig::EVENT_BEFORE_UPDATE],
                function (BeforeSaveEvent $event): void {
                    if (($event->data['password'] ?? '') !== '') {
                        $event->data['password'] = PasswordHasher::hash($event->data['password']);
                    } else {
                        unset($event->data['password']);
                    }
                }
            )
            ->addListener(
                [EntityConfig::EVENT_AFTER_PATCH, EntityConfig::EVENT_AFTER_UPDATE],
                function (AfterSaveEvent $event): void {
                    $subjectUserId = $this->requirePrimaryKey($event->primaryKey)->getIntId();
                    if (($event->context['security_revoke_sessions'] ?? false) === true) {
                        $this->authManager->revokeUserSessions(
                            $subjectUserId,
                            \is_string($event->context['security_previous_login'] ?? null)
                                ? $event->context['security_previous_login']
                                : null,
                        );
                    }

                    $actorUserId = $this->permissionChecker->getUserId();
                    $changedFields = $event->context['security_changed_fields'] ?? [];
                    if ($actorUserId !== null && \is_array($changedFields) && $changedFields !== []) {
                        $this->securityAuditLogger->userChanged(
                            $actorUserId,
                            $subjectUserId,
                            'update',
                            array_values(array_filter($changedFields, \is_string(...))),
                        );
                    }
                },
            )
            ->addListener(EntityConfig::EVENT_AFTER_CREATE, function (AfterSaveEvent $event): void {
                $actorUserId = $this->permissionChecker->getUserId();
                $changedFields = $event->context['security_changed_fields'] ?? [];
                if ($actorUserId !== null && \is_array($changedFields)) {
                    $this->securityAuditLogger->userChanged(
                        $actorUserId,
                        $this->requirePrimaryKey($event->primaryKey)->getIntId(),
                        'create',
                        array_values(array_filter($changedFields, \is_string(...))),
                    );
                }
            })
            ->addListener(
                [EntityConfig::EVENT_BEFORE_CREATE, EntityConfig::EVENT_BEFORE_UPDATE],
                function (BeforeSaveEvent $event): void {
                    // Check that there are no users with the same login.
                    $otherUsersWithSameLogin = $event->dataProvider->getEntityList(
                        $this->dbPrefix . 'users',
                        ['login' => 'string', 'id' => 'int'], // not really used
                        conditions: [
                            new LogicalExpression('login', $event->data['login']),
                            ...$event->primaryKey instanceof Key ? [
                                new LogicalExpression('id', $event->primaryKey->getIntId(), 'id != %s'),
                            ] : [],
                        ]
                    );

                    if (\count($otherUsersWithSameLogin) > 0) {
                        $event->errorMessages[] = $this->translator->trans('Username exists', ['{{ login }}' => $event->data['login']]);
                    }
                }
            )
            ->addListener(
                [EntityConfig::EVENT_BEFORE_PATCH, EntityConfig::EVENT_BEFORE_UPDATE],
                function (BeforeSaveEvent $event): void {
                    if (!array_key_exists('edit_users', $event->data) || (bool)$event->data['edit_users']) {
                        return;
                    }

                    // Check that there are other admins except the current one to be edited.
                    $otherAdmins = $event->dataProvider->getEntityList(
                        $this->dbPrefix . 'users',
                        ['login' => 'string', 'id' => 'int'], // not really used
                        conditions: [
                            new LogicalExpression('edit_users', 1),
                            new LogicalExpression('id', $this->requirePrimaryKey($event->primaryKey)->getIntId(), 'id != %s'),
                        ]
                    );

                    if (\count($otherAdmins) === 0) {
                        $event->errorMessages[] = $this->translator->trans('No other admin');
                    }
                }
            )
            ->addListener(EntityConfig::EVENT_BEFORE_DELETE, function (BeforeDeleteEvent $event): void {
                // Check that there are other admins except the current one to be deleted.
                $otherAdmins = $event->dataProvider->getEntityList(
                    $this->dbPrefix . 'users',
                    ['login' => 'string', 'id' => 'int'], // not really used
                    conditions: [
                        new LogicalExpression('edit_users', 1),
                        new LogicalExpression('id', $event->primaryKey->getIntId(), 'id != %s'),
                    ]
                );

                if (\count($otherAdmins) === 0) {
                    $event->errorMessages[] = $this->translator->trans('No other admin delete');
                }
            })
        ;

        if (!$isAdmin) {
            $userEntity->setWriteAccessControl(new LogicalExpression('id', $this->permissionChecker->getUserId()));
        }

        $articleEntity
            ->setListTemplate('_admin/templates/page-list.php.inc')
            ->setPluralName($this->translator->trans('Pages'))
            ->addField(new FieldConfig(
                name: 'id',
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT, true),
                useOnActions: []
            ))
            ->addField(new FieldConfig(
                name: 'content_type',
                type: new DbColumnFieldType(defaultValue: ContentType::PAGE->value),
                useOnActions: [],
            ))
            ->addField(new FieldConfig(
                name: 'created_at',
                // @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_UNIXTIME, defaultValue: new \DateTimeImmutable()),
                useOnActions: [],
            ))
            ->addField(new FieldConfig(
                name: 'title',
                label: $this->translator->trans('Title'),
                control: 'input',
                validators: [new Length(max: 255)],
                sortable: true,
                actionOnClick: 'edit',
                viewTemplate: '_admin/templates/article/view-title.php',
            ))
            ->addField(new FieldConfig(
                name: 'tags',
                label: $this->translator->trans('Tags'),
                hint: $this->translator->trans('Tags help'),
                type: new VirtualFieldType((function (): string {
                    $tableName  = $this->dbPrefix . 'tags';
                    $tableName2 = $this->dbPrefix . ContentTagSchema::TABLE_NAME;
                    $tagQuery = "FROM $tableName AS t JOIN $tableName2 AS pt ON t.id = pt.tag_id WHERE pt.content_type = '" . ContentType::PAGE->value . "' AND pt.content_id = entity.id";
                    return match ($this->dbType) {
                        'pgsql' => "SELECT STRING_AGG(t.name, ', ' ORDER BY pt.id) $tagQuery",
                        // Sort the aggregate input explicitly, including on older SQLite versions.
                        'sqlite' => "SELECT GROUP_CONCAT(name, ', ') FROM (SELECT t.name $tagQuery ORDER BY pt.id)",
                        default => 'SELECT GROUP_CONCAT(t.name ORDER BY pt.id SEPARATOR ", ") ' . $tagQuery,
                    };
                })()),
                control: 'input',
                validators: [new TagNames($this->tagRepository)],
                sortable: true,
                useOnActions: [FieldConfig::ACTION_EDIT, FieldConfig::ACTION_LIST],
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'meta_keywords',
                label: $this->translator->trans('Meta keywords'),
                hint: $this->translator->trans('Meta help'),
                control: 'input',
                validators: [new Length(max: 255)],
                useOnActions: [FieldConfig::ACTION_EDIT],
            ))
            ->addField(new FieldConfig(
                name: 'meta_description',
                label: $this->translator->trans('Meta description'),
                hint: $this->translator->trans('Meta help'),
                control: 'input',
                validators: [new Length(max: 255)],
                useOnActions: [FieldConfig::ACTION_EDIT],
            ))
            ->addField(new FieldConfig(
                name: 'social_image',
                label: $this->translator->trans('Social image'),
                hint: $this->translator->trans('Social image help'),
                control: 'input',
                validators: [new Length(max: 2048)],
                useOnActions: [FieldConfig::ACTION_EDIT],
            ))
            ->addField(new FieldConfig(
                name: 'excerpt',
                label: $this->translator->trans('Excerpt'),
                hint: $this->translator->trans('Excerpt help'),
                control: 'input',
                useOnActions: [FieldConfig::ACTION_EDIT],
            ))
            ->addField(new FieldConfig(
                name: 'body',
                control: 'html_textarea',
                useOnActions: [FieldConfig::ACTION_EDIT],
            ))
            ->addField(new FieldConfig(
                name: 'published_at',
                label: $this->translator->trans('Create time'),
                // @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_UNIXTIME, defaultValue: new \DateTimeImmutable()),
                control: 'datetime',
                sortable: true,
                useOnActions: [FieldConfig::ACTION_EDIT],
                viewTemplate: '_admin/templates/date.php.inc',
            ))
            ->addField(new FieldConfig(
                name: 'scheduled_at',
                label: $this->translator->trans('Scheduled publication'),
                hint: $this->translator->trans('Scheduled publication help'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_UNIXTIME),
                control: 'datetime',
                sortable: true,
                useOnActions: [FieldConfig::ACTION_EDIT],
                viewTemplate: '_admin/templates/date.php.inc',
            ))
            ->addField(new FieldConfig(
                name: 'updated_at',
                label: $this->translator->trans('Modify time'),
                hint: $this->translator->trans('Modify time help'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_UNIXTIME),
                control: 'datetime',
                sortable: true,
                useOnActions: [FieldConfig::ACTION_EDIT],
                viewTemplate: '_admin/templates/date.php.inc',
            ))
            ->addField(new FieldConfig(
                name: 'published',
                label: $this->translator->trans('Published'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                control: 'checkbox',
                useOnActions: [FieldConfig::ACTION_EDIT],
            ))
            ->addField(new FieldConfig(
                name: 'parent_id',
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT),
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'section',
                label: $this->translator->trans('Page section'),
                type: new VirtualFieldType(
                    "SELECT parent.title FROM {$this->dbPrefix}" . ContentSchema::TABLE_NAME
                    . " AS parent WHERE parent.id = entity.parent_id AND parent.content_type = 'page'"
                    . ($this->permissionChecker->isGranted(PermissionChecker::PERMISSION_VIEW_HIDDEN)
                        ? ''
                        : ' AND (parent.published = 1 OR parent.author_id = ' . (int)$this->permissionChecker->getUserId() . ')'),
                ),
                sortable: true,
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: '_admin/templates/article/view-section.php.inc',
            ))
            ->addField(new FieldConfig(
                name: 'publication_state',
                label: $this->translator->trans('Publication status'),
                type: new VirtualFieldType(PublicationListState::sql(time())),
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: '_admin/templates/content/publication-state.php.inc',
            ))
            ->addField(new FieldConfig(
                name: 'publication_date',
                label: $this->translator->trans('Publication date'),
                type: new VirtualFieldType(PublicationListState::dateSql(time())),
                sortable: true,
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: '_admin/templates/content/publication-date.php.inc',
            ))
            ->addField(new FieldConfig(
                name: 'featured',
                label: $this->translator->trans('Favorite'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                control: 'checkbox',
                sortable: true,
                useOnActions: [
                    ...$this->permissionChecker->isGranted(PermissionChecker::PERMISSION_EDIT_SITE) ? [FieldConfig::ACTION_EDIT] : [],
                ],
                viewTemplate: '_admin/templates/article/view-favorite.php',
            ))
            ->addField(new FieldConfig(
                name: 'comments_enabled',
                label: $this->translator->trans('Commented'),
                hint: $this->translator->trans('Commented info'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                control: 'checkbox',
                useOnActions: [FieldConfig::ACTION_EDIT, FieldConfig::ACTION_LIST],
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'comments',
                label: $this->translator->trans('Comments'),
                type: new VirtualFieldType(
                    "SELECT CASE WHEN COUNT(*) > 0 THEN COUNT(*) ELSE NULL END FROM {$this->dbPrefix}" . CommentSchema::TABLE_NAME
                    . " WHERE content_type = 'page' AND content_id = entity.id AND deleted = 0"
                    . ($this->permissionChecker->isGranted(PermissionChecker::PERMISSION_VIEW_HIDDEN) ? '' : ' AND shown = 1'),
                    new LinkToEntityParams($commentEntity->getName(), ['content_id'], ['id']),
                ),
                sortable: true,
                useOnActions: [FieldConfig::ACTION_LIST],
                viewTemplate: '_admin/templates/article/view-comments.php'
            ))
            ->addField(new FieldConfig(
                name: 'slug',
                label: $this->translator->trans('URL part'),
                control: 'input',
                validators: [new Length(max: 255)],
                useOnActions: [FieldConfig::ACTION_EDIT],
            ))
            ->addField(new FieldConfig(
                name: 'template',
                label: $this->translator->trans('Template'),
                control: 'input',
                useOnActions: [FieldConfig::ACTION_EDIT],
            ))
            ->addField($userIdField = new FieldConfig(
                name: 'author_id',
                label: $this->translator->trans('Author'),
                type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT),
                control: 'select',
                linkToEntity: new LinkTo(
                    $userEntity,
                    "CASE WHEN COALESCE(name, '') = '' THEN login ELSE name END",
                    new LogicalExpression(
                        'page_author',
                        1,
                        'create_articles = 1 OR edit_site = 1 OR edit_users = 1 OR id IN ('
                        . "SELECT author_id FROM {$this->dbPrefix}" . ContentSchema::TABLE_NAME
                        . " WHERE content_type = 'page' AND author_id IS NOT NULL"
                        . ($this->permissionChecker->isGranted(PermissionChecker::PERMISSION_VIEW_HIDDEN)
                            ? ''
                            : ' AND (published = 1 OR author_id = ' . (int)$this->permissionChecker->getUserId() . ')')
                        . ')',
                    ),
                ),
                useOnActions: [
                    FieldConfig::ACTION_LIST,
                    ...$this->permissionChecker->isGranted(PermissionChecker::PERMISSION_EDIT_SITE) ? [FieldConfig::ACTION_EDIT] : [],
                ],
                viewTemplate: null,
            ))
            ->addField(new FieldConfig(
                name: 'revision',
                control: 'hidden_input',
                useOnActions: [FieldConfig::ACTION_EDIT],
            ))
            ->markAsDefault()
            ->setEnabledActions([
                FieldConfig::ACTION_LIST,
                ...$this->permissionChecker->isGrantedAny(
                    PermissionChecker::PERMISSION_CREATE_ARTICLES,
                    PermissionChecker::PERMISSION_EDIT_SITE,
                ) ? [FieldConfig::ACTION_EDIT] : [],
            ])// new and delete actions are on a custom structure page, disable them here
            ->setReadAccessControl(
                $this->permissionChecker->isGranted(PermissionChecker::PERMISSION_VIEW_HIDDEN)
                    ? new LogicalExpression('page_content_type', ContentType::PAGE->value, 'content_type = %s')
                    : new LogicalExpression('read_access_control_author_id', $this->permissionChecker->getUserId(), "content_type = 'page' AND (published = 1 OR author_id = %s)")
            )
            ->setWriteAccessControl(
                $this->permissionChecker->isGranted(PermissionChecker::PERMISSION_EDIT_SITE)
                    ? new LogicalExpression('page_content_type', ContentType::PAGE->value, 'content_type = %s')
                    : new LogicalExpression('write_access_control_author_id', $this->permissionChecker->getUserId(), "content_type = 'page' AND author_id = %s")
            )
            ->addListener([EntityConfig::EVENT_AFTER_EDIT_FETCH], function (AfterLoadEvent $event): void {
                if (\is_array($event->data)) {
                    // GROUP_CONCAT is suitable for the list preview only. MySQL may
                    // silently truncate it, even in the middle of a tag name.
                    $id = ContentId::page((int)$event->data['column_id']);
                    $event->data['virtual_tags'] = implode(', ', $this->tagRepository->namesForContent($id));
                }
            })
            ->addListener(EntityConfig::EVENT_BEFORE_EDIT_RENDER, function (BeforeRenderEvent $event): void {
                if (!\is_array($event->data)) {
                    throw new \LogicException('Article render data must be an array.');
                }

                $event->data['tagsList'] = $this->tagsProvider->getAllTags();

                $id = (int)$event->data['primaryKey']['id'];

                $event->data['commentsNum']  = $this->articleProvider->getCommentNum($id, $this->permissionChecker->isGranted(PermissionChecker::PERMISSION_VIEW_HIDDEN));
                $event->data['templateList'] = $this->articleProvider->getTemplateList();
                $event->data['statusData']   = $this->getArticleStatusData($id);
            })
            ->addListener(EntityConfig::EVENT_BEFORE_UPDATE, function (BeforeSaveEvent $event) use ($articleEntity): void {
                $this->contentPublicationScheduler->prepareForSave($event->data);

                $revisionFields = [];
                $revisionQueries = [];
                foreach ($articleEntity->getFields(FieldConfig::ACTION_EDIT) as $field) {
                    if ($field->type instanceof RevisionTrackedVirtualFieldType) {
                        $revisionFields[$field->name] = $field->type;
                        $revisionQueries[$field->name] = '(' . $field->type->getTitleSqlSubQuery() . ')';
                    }
                }

                $oldData = $event->dataProvider->getEntity(
                    $this->dbPrefix . ContentSchema::TABLE_NAME,
                    $articleEntity->getFieldDataTypes(FieldConfig::ACTION_EDIT, includePrimaryKey: true),
                    $revisionQueries,
                    [
                        new LogicalExpression('content_type', ContentType::PAGE->value),
                        ...$this->permissionChecker->isGranted(PermissionChecker::PERMISSION_EDIT_SITE) ? [] : [
                            new LogicalExpression('author_id', $this->permissionChecker->getUserId()),
                        ],
                    ],
                    $this->requirePrimaryKey($event->primaryKey)
                );

                if ($oldData === null) {
                    $event->errorMessages[] = 'Article not found';
                    return;
                }

                $editableFieldTypes = $articleEntity->getFieldDataTypes(FieldConfig::ACTION_EDIT);
                unset($editableFieldTypes['revision']);
                $event->data = $this->normalizePageEditorFields($event->data, $oldData, $editableFieldTypes);

                if ($this->adminCut->get()) {
                    $textParts = preg_split('#(<cut\\s*/?>|<p><cut /></p>)#', $event->data['body'], 2);
                    if ($textParts === false) {
                        throw new \RuntimeException('Unable to split an article at the cut marker.');
                    }

                    $event->data['excerpt'] = \count($textParts) > 1 ? $textParts[0] : '';
                }

                $metadata = $this->publicationMetadataGenerator->complete(
                    (string)$event->data['title'],
                    (string)$event->data['body'],
                    (string)$event->data['excerpt'],
                    (string)$event->data['meta_description'],
                    generateExcerpt: !$this->adminCut->get(),
                );
                $event->data['excerpt'] = $metadata->excerpt;
                $event->data['meta_description'] = $metadata->metaDescription;

                $articleId = $this->requirePrimaryKey($event->primaryKey)->getIntId();
                $urlStatus = $this->contentSlugService->pageStatus($articleId, (string)$event->data['slug']);
                if ((bool)$event->data['published'] && !\in_array($urlStatus, [ContentSlugService::STATUS_OK, ContentSlugService::STATUS_MAIN_PAGE], true)) {
                    $event->errorMessages[] = $this->urlStatusTitle($urlStatus);
                    return;
                }

                $contentId = ContentId::page($articleId);
                $storedTags = $this->tagRepository->namesForContent($contentId);
                $parameters = $this->requestStack->getCurrentRequest()?->request;
                $original = $parameters?->get('original_tags');
                $storedRevisionData = [...$oldData, 'column_tags' => array_map(mb_strtolower(...), $storedTags)];
                // A rename keeps the page revision. A different revision may
                // instead reflect an explicit change to the set of linked tags.
                if ($original === $event->data['tags'] && (string)$event->data['revision'] === (string)$oldData['column_revision']) {
                    $event->data['tags'] = implode(', ', $storedTags);
                }

                $revisionData = [...$event->data, 'tags' => $this->normalizePageTags((string)$event->data['tags'])];
                $event->context['tags_changed'] = $revisionData['tags'] !== $storedRevisionData['column_tags'];
                if ($event->context['tags_changed'] && \is_string($original)
                    && $this->normalizePageTags($original) !== $storedRevisionData['column_tags']
                ) {
                    $event->errorMessages[] = $this->translator->trans('Outdated version');
                    return;
                }

                foreach ($revisionFields as $name => $type) {
                    $revisionData[$name] = $type->revisionValue($event->data[$name]);
                    $storedRevisionData['column_' . $name] = $type->revisionValue($oldData['virtual_' . $name]);
                }

                $revision = $this->contentRevisionService->resolve(
                    $revisionData,
                    $storedRevisionData,
                    ['tags', ...array_keys($editableFieldTypes), ...array_keys($revisionFields)],
                );
                if (!$revision instanceof ContentRevision) {
                    $event->errorMessages[] = $this->translator->trans('Outdated version');
                    return;
                }

                $event->data['revision']        = $revision->value;
                $event->data[UrlHistoryDataProvider::EXPECTED_REVISION] = (string)$oldData['column_revision'];
                $event->context['new_revision'] = $revision->value;
                $event->context['article_id'] = $articleId;

                $newPublished = (bool)$event->data['published'];
                $oldPublished = (bool)$oldData['column_published'];
                $event->context['page_branch_changed'] = $newPublished !== $oldPublished
                    || (string)$event->data['slug'] !== (string)$oldData['column_slug'];
            })
            ->addListener(EntityConfig::EVENT_AFTER_UPDATE, function (AfterSaveEvent $event): void {
                $articleId = $event->context['article_id'];
                if ((bool)$event->context['page_branch_changed']) {
                    $this->contentChangeDispatcher->dispatchPageBranch($articleId);
                } else {
                    $this->contentChangeDispatcher->dispatch(ContentId::page($articleId));
                }

                $event->ajaxExtraResponse = [
                    ...$this->getArticleStatusData($event->context['article_id']),
                    'revision' => $event->context['new_revision'],
                ];
            })
            ->addListener([EntityConfig::EVENT_BEFORE_UPDATE, EntityConfig::EVENT_BEFORE_CREATE], function (BeforeSaveEvent $event): void {
                $event->context['tags'] = $event->data['tags'];
                unset($event->data['tags']);
            })
            ->addListener([EntityConfig::EVENT_AFTER_UPDATE, EntityConfig::EVENT_AFTER_CREATE], function (AfterSaveEvent $event): void {
                if (($event->context['tags_changed'] ?? true) === false) {
                    return;
                }

                $tagStr = $event->context['tags'];
                $tags   = array_map(trim(...), explode(',', $tagStr));
                $tags   = array_filter($tags, static fn(string $tag): bool => $tag !== '');

                $newTagIds = $this->tagRepository->findOrCreateIdsByNames(array_values($tags));

                $this->tagRepository->replace(
                    ContentId::page($this->requirePrimaryKey($event->primaryKey)->getIntId()),
                    array_map(intval(...), $newTagIds),
                );
            })
            ->addFilter(
                new Filter(
                    'search',
                    $this->translator->trans('Fulltext Search'),
                    'search_input',
                    'title LIKE %1$s OR body LIKE %1$s OR meta_keywords LIKE %1$s OR meta_description LIKE %1$s OR excerpt LIKE %1$s',
                    fn(string $value): ?string => $value !== '' ? '%' . $value . '%' : null
                )
            )
            ->addFilter(
                new Filter(
                    'tags',
                    $this->translator->trans('Tags'),
                    'search_input',
                    "id IN (SELECT at.content_id FROM " . $this->dbPrefix . ContentTagSchema::TABLE_NAME . " AS at JOIN " . $this->dbPrefix . "tags AS t ON t.id = at.tag_id WHERE at.content_type = '" . ContentType::PAGE->value . "' AND t.name LIKE %1\$s)",
                    fn(string $value): ?string => $value !== '' ? '%' . $value . '%' : null
                )
            )
            ->addFilter(
                new Filter(
                    'is_active',
                    $this->translator->trans('Published'),
                    'radio',
                    'published = %1$s',
                    options: [
                        '' => $this->translator->trans('All'),
                        1  => $this->translator->trans('Yes'),
                        0  => $this->translator->trans('No'),
                    ]
                )
            )
            ->addFilter(
                new Filter(
                    'created_from',
                    $this->translator->trans('Created after'),
                    'date',
                    'published_at >= %1$s',
                    fn(?string $value): int|false|null => $value !== null ? strtotime($value) : null
                )
            )
            ->addFilter(
                new Filter(
                    'created_to',
                    $this->translator->trans('Created before'),
                    'date',
                    'published_at < %1$s',
                    fn(?string $value): int|false|null => $value !== null ? strtotime($value) : null
                )
            )
            ->addFilter(new FilterLinkTo($userIdField, null))
        ;

        $adminConfig
            ->addEntity($articleEntity, 0)
            ->addEntity($commentEntity, 10)
            ->addEntity($userEntity, 50)
            ->addEntity((new EntityConfig('Tag', $this->dbPrefix . 'tags'))
                ->setPluralName($this->translator->trans('Tags'))
                ->setEditTitle($this->translator->trans('Edit tag'))
                ->setNewTitle($this->translator->trans('New tag'))
                ->addField(new FieldConfig(
                    name: 'id',
                    type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT, true),
                    useOnActions: []
                ))
                ->addField(new FieldConfig(
                    name: 'name',
                    label: $this->translator->trans('Tag'),
                    control: 'input',
                    validators: [
                        new NotBlank(),
                        new Length(max: TagRepository::MAX_NAME_LENGTH),
                    ],
                    sortable: true,
                    actionOnClick: 'edit'
                ))
                ->addListener([EntityConfig::EVENT_BEFORE_CREATE, EntityConfig::EVENT_BEFORE_UPDATE], function (BeforeSaveEvent $event): void {
                    $name = (string)$event->data['name'];
                    if (preg_match('/^[\p{L}\p{N}_\- !.]+$/uD', $name) === 1) {
                        return;
                    }

                    // Imported names may contain punctuation. Only the exact
                    // name of this row can be retained without a rename.
                    $current = $event->primaryKey === null ? null : $event->dataProvider->getEntity(
                        $this->dbPrefix . 'tags', ['id' => 'int', 'name' => 'string'], [], [], $event->primaryKey,
                    );
                    if (($current['column_name'] ?? null) !== $name) {
                        $event->errorMessages[] = $this->translator->trans('Tag name must contain only letters, numbers and spaces');
                    }
                })
                ->addField(new FieldConfig(
                    name: 'used_in_articles',
                    label: $this->translator->trans('Used in pages'),
                    hint: $this->translator->trans('Used in pages info'),
                    type: new VirtualFieldType(
                        "SELECT CAST(COUNT(*) AS CHAR) FROM " . $this->dbPrefix . ContentTagSchema::TABLE_NAME . " AS pt WHERE pt.content_type = '" . ContentType::PAGE->value . "' AND pt.tag_id = entity.id",
                        new LinkToEntityParams($articleEntity->getName(), ['tags'], ['name' /* tags.name */])
                    ),
                    sortable: true,
                    useOnActions: [FieldConfig::ACTION_LIST, FieldConfig::ACTION_SHOW]
                ))
            ->addField(new FieldConfig(
                name: 'description',
                label: $this->translator->trans('Tag description'),
                hint: $this->translator->trans('Tag description info'),
                control: 'textarea',
                useOnActions: [FieldConfig::ACTION_SHOW, FieldConfig::ACTION_EDIT, FieldConfig::ACTION_NEW]
            ))
                ->addField(new FieldConfig(
                    name: 'modify_time',
                    label: $this->translator->trans('Modify time'),
                    type: new DbColumnFieldType(FieldConfig::DATA_TYPE_UNIXTIME),
                    control: 'datetime',
                    sortable: true,
                    useOnActions: [FieldConfig::ACTION_EDIT, FieldConfig::ACTION_NEW, FieldConfig::ACTION_SHOW],
                ))
                ->addField(new FieldConfig(
                    name: 'url',
                    label: $this->translator->trans('URL part'),
                    control: 'input',
                    validators: [new Length(max: 255)],
                    sortable: true,
                    useOnActions: [FieldConfig::ACTION_EDIT, FieldConfig::ACTION_NEW, FieldConfig::ACTION_SHOW],
                ))
                ->addFilter(new Filter(
                    'search',
                    $this->translator->trans('Fulltext Search'),
                    'search_input',
                    'name LIKE %1$s OR description LIKE %1$s OR url LIKE %1$s',
                    fn(string $value): ?string => $value !== '' ? '%' . $value . '%' : null
                ))
            ->setEnabledActions([
                FieldConfig::ACTION_LIST,
                ...$this->permissionChecker->isGrantedAny(PermissionChecker::PERMISSION_CREATE_ARTICLES, PermissionChecker::PERMISSION_EDIT_SITE) ? [FieldConfig::ACTION_NEW, FieldConfig::ACTION_EDIT] : [],
                ...$this->permissionChecker->isGranted(PermissionChecker::PERMISSION_EDIT_SITE) ? [FieldConfig::ACTION_DELETE] : [],
            ])
            ->setEntityDisplayNameBuilder(fn(array $row): string => $this->buildTagDisplayName($row)),
                20
            )
        ;
        if ($this->permissionChecker->isGranted(PermissionChecker::PERMISSION_VIEW_HIDDEN)) {
            $adminConfig
                ->addEntity(
                    (new EntityConfig('Config', $this->dbPrefix . 'config'))
                        ->setPluralName($this->translator->trans('Settings'))
                        ->addField(new FieldConfig(
                            name: 'name',
                            type: new DbColumnFieldType(FieldConfig::DATA_TYPE_STRING, true),
                        ))
                        ->addField($this->dynamicConfigFormBuilder->getValueFieldConfig())
                        ->setEnabledActions([FieldConfig::ACTION_LIST])
                        ->addListener(EntityConfig::EVENT_BEFORE_LIST_RENDER, function (BeforeRenderEvent $event): void {
                            if (!\is_array($event->data)
                                || !isset($event->data['header'], $event->data['rows'])
                                || !\is_array($event->data['header'])
                                || !\is_array($event->data['rows'])) {
                                throw new \UnexpectedValueException('Config table render data is incomplete.');
                            }

                            $this->dynamicConfigFormBuilder->transformConfigTable('Config', $event->data['header'], $event->data['rows']);
                        })
                        ->addListener(EntityConfig::EVENT_AFTER_PATCH, function (AfterSaveEvent $event): void {
                            $this->dynamicConfigProvider->regenerate();
                            $parameter = $this->requirePrimaryKey($event->primaryKey)->toArray()['name'] ?? null;
                            switch ($parameter) {
                                case 'REGISTER_FAVORITE_URL':
                                case 'REGISTER_TAGS_URL':
                                    $this->extensionCache->clearRoutesCache();
                            }

                            $actorUserId = $this->permissionChecker->getUserId();
                            if ($actorUserId !== null && \is_string($parameter)) {
                                $this->securityAuditLogger->configurationChanged(
                                    $actorUserId,
                                    $parameter,
                                    $this->dynamicConfigFormBuilder->isSecretParameter($parameter),
                                );
                            }
                        })
                        ->setListTemplate('_admin/templates/config/list.php.inc')
                    , 40
                );

            $sessionEntity = new EntityConfig('Session', $this->dbPrefix . 'users_online');
            $sessionEntity
                ->setPluralName($this->translator->trans('Sessions'))
                ->setSingularName($this->translator->trans('Session'))
                ->setEntityDisplayNameBuilder(fn(array $row): string => $this->buildSessionDetails($row))
                ->addField(new FieldConfig(
                    name: 'challenge',
                    type: new DbColumnFieldType(FieldConfig::DATA_TYPE_STRING, true),
                    useOnActions: [],
                ))
                ->addField(new FieldConfig(
                    name: 'time',
                    label: $this->translator->trans('Last action time'),
                    type: new DbColumnFieldType(FieldConfig::DATA_TYPE_UNIXTIME),
                    sortable: true,
                ))
                ->addField(new FieldConfig(
                    name: 'login',
                    label: $this->translator->trans('Login'),
                    sortable: true,
                ))
                ->addField(new FieldConfig(
                    name: 'audience',
                    label: $this->translator->trans('Session type'),
                    control: 'select',
                    options: [
                        SessionAudience::ADMIN->value => $this->translator->trans('Administrative session'),
                        SessionAudience::PUBLIC->value => $this->translator->trans('Public session'),
                    ],
                    sortable: true,
                    useOnActions: [FieldConfig::ACTION_LIST],
                ))
                ->addField(new FieldConfig(
                    name: 'ip',
                    label: $this->translator->trans('IP address'),
                ))
                ->addField(new FieldConfig(
                    name: 'ua',
                    label: $this->translator->trans('Browser'),
                    viewTemplate: '_admin/templates/session/view-user-agent.php',
                ))
                ->addField(new FieldConfig(
                    name: 'current',
                    type: new VirtualFieldType("(CASE WHEN challenge = '" . $this->authManager->getCurrentSessionStorageKey() . "' THEN '1' ELSE '' END)"),
                ))
                ->setEnabledActions([FieldConfig::ACTION_LIST, FieldConfig::ACTION_DELETE])
                ->setReadAccessControl($this->permissionChecker->isGranted(PermissionChecker::PERMISSION_EDIT_USERS) ? null : new LogicalExpression('login', $this->permissionChecker->getUserLogin()))
                ->setListActionsTemplate('_admin/templates/session/list-actions.php.inc');

            $adminConfig->addEntity($sessionEntity, 80);
        }

        if ($this->permissionChecker->isGranted(PermissionChecker::PERMISSION_EDIT_USERS)) {
            $adminConfig->addEntity(
                (new EntityConfig('SpamAssessment', $this->dbPrefix . 'spam_assessments'))
                    ->setSingularName($this->translator->trans('Antispam decision'))
                    ->setPluralName($this->translator->trans('Antispam report'))
                    ->setEntityDisplayNameBuilder(static fn(array $row): string => '#' . (string)($row['column_id'] ?? ''))
                    ->addField(new FieldConfig(
                        name: 'id',
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT, true),
                        sortable: true,
                        useOnActions: [FieldConfig::ACTION_LIST, FieldConfig::ACTION_SHOW],
                    ))
                    ->addField(new FieldConfig(
                        name: 'created_at',
                        label: $this->translator->trans('Date'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_UNIXTIME),
                        sortable: true,
                        useOnActions: [FieldConfig::ACTION_LIST, FieldConfig::ACTION_SHOW],
                    ))
                    ->addField(new FieldConfig(
                        name: 'target_type',
                        label: $this->translator->trans('Comment type'),
                        sortable: true,
                        useOnActions: [FieldConfig::ACTION_LIST, FieldConfig::ACTION_SHOW],
                        viewTemplate: null,
                    ))
                    ->addField(new FieldConfig(
                        name: 'comment_id',
                        label: $this->translator->trans('Comment ID'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT),
                        sortable: true,
                        useOnActions: [FieldConfig::ACTION_LIST, FieldConfig::ACTION_SHOW],
                        viewTemplate: null,
                    ))
                    ->addField(new FieldConfig(
                        name: 'comment_author',
                        type: new VirtualFieldType("SELECT nick FROM {$this->dbPrefix}" . CommentSchema::TABLE_NAME . ' AS comment WHERE comment.id = entity.comment_id AND comment.content_type = entity.target_type AND comment.deleted = 0'),
                        useOnActions: [FieldConfig::ACTION_LIST, FieldConfig::ACTION_SHOW],
                        viewTemplate: null,
                    ))
                    ->addField(new FieldConfig(
                        name: 'comment_text',
                        label: $this->translator->trans('Comment'),
                        type: new VirtualFieldType("SELECT text FROM {$this->dbPrefix}" . CommentSchema::TABLE_NAME . ' AS comment WHERE comment.id = entity.comment_id AND comment.content_type = entity.target_type AND comment.deleted = 0'),
                        useOnActions: [FieldConfig::ACTION_LIST, FieldConfig::ACTION_SHOW],
                        viewTemplate: '_admin/templates/antispam/view-comment.php',
                    ))
                    ->addField(new FieldConfig(
                        name: 'score',
                        label: $this->translator->trans('Spam score'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT),
                        sortable: true,
                        useOnActions: [FieldConfig::ACTION_LIST, FieldConfig::ACTION_SHOW],
                    ))
                    ->addField(new FieldConfig(
                        name: 'status',
                        label: $this->translator->trans('Local decision'),
                        sortable: true,
                        useOnActions: [FieldConfig::ACTION_LIST, FieldConfig::ACTION_SHOW],
                        viewTemplate: '_admin/templates/antispam/view-status.php',
                    ))
                    ->addField(new FieldConfig(
                        name: 'shadow_status',
                        label: $this->translator->trans('Akismet decision'),
                        sortable: true,
                        useOnActions: [FieldConfig::ACTION_SHOW],
                        viewTemplate: '_admin/templates/antispam/view-status.php',
                    ))
                    ->addField(new FieldConfig(
                        name: 'moderator_label',
                        label: $this->translator->trans('Moderator decision'),
                        sortable: true,
                        useOnActions: [FieldConfig::ACTION_LIST, FieldConfig::ACTION_SHOW],
                        viewTemplate: '_admin/templates/antispam/view-status.php',
                    ))
                    ->addField(new FieldConfig(
                        name: 'quality',
                        label: $this->translator->trans('Quality result'),
                        type: new VirtualFieldType(
                            "CASE WHEN moderator_label IS NULL OR status NOT IN ('ham', 'spam', 'blatant') THEN NULL WHEN moderator_label = 'ham' AND status IN ('spam', 'blatant') THEN 'false_positive' WHEN moderator_label = 'spam' AND status = 'ham' THEN 'false_negative' ELSE 'correct' END",
                        ),
                        sortable: true,
                        useOnActions: [FieldConfig::ACTION_LIST, FieldConfig::ACTION_SHOW],
                        viewTemplate: '_admin/templates/antispam/view-status.php',
                    ))
                    ->addField(new FieldConfig(
                        name: 'reasons',
                        label: $this->translator->trans('Spam reasons'),
                        useOnActions: [FieldConfig::ACTION_SHOW],
                        viewTemplate: '_admin/templates/comment/view-spam-reasons.php',
                    ))
                    ->addField(new FieldConfig(
                        name: 'model_version',
                        label: $this->translator->trans('Model version'),
                        useOnActions: [FieldConfig::ACTION_SHOW],
                    ))
                    ->addField(new FieldConfig(
                        name: 'source',
                        label: $this->translator->trans('Decision source'),
                        useOnActions: [FieldConfig::ACTION_SHOW],
                    ))
                    ->addFilter(new Filter(
                        'target_type',
                        $this->translator->trans('Comment type'),
                        'radio',
                        'target_type = %1$s',
                        options: [
                            ''        => $this->translator->trans('All'),
                            'page'    => $this->translator->trans('Page comments'),
                            'post'    => $this->translator->trans('Blog comments'),
                        ],
                    ))
                    ->addFilter(new Filter(
                        'local_status',
                        $this->translator->trans('Local decision'),
                        'radio',
                        'status = %1$s',
                        options: [
                            ''        => $this->translator->trans('All'),
                            'ham'     => $this->translator->trans('Not spam'),
                            'spam'    => $this->translator->trans('Spam'),
                            'blatant' => $this->translator->trans('Quarantine'),
                        ],
                    ))
                    ->addFilter(new Filter(
                        'quality',
                        $this->translator->trans('Quality result'),
                        'radio',
                        "(CASE WHEN moderator_label IS NULL OR status NOT IN ('ham', 'spam', 'blatant') THEN NULL WHEN moderator_label = 'ham' AND status IN ('spam', 'blatant') THEN 'false_positive' WHEN moderator_label = 'spam' AND status = 'ham' THEN 'false_negative' ELSE 'correct' END) = %1\$s",
                        options: [
                            ''               => $this->translator->trans('All'),
                            'false_positive' => $this->translator->trans('False positive'),
                            'false_negative' => $this->translator->trans('False negative'),
                            'correct'        => $this->translator->trans('Correct decision'),
                        ],
                    ))
                    ->setEnabledActions([FieldConfig::ACTION_LIST, FieldConfig::ACTION_SHOW])
                    ->setLimit(100)
                    ->addListener(EntityConfig::EVENT_BEFORE_LIST_RENDER, function (BeforeRenderEvent $event): void {
                        if (!\is_array($event->data)) {
                            throw new \UnexpectedValueException('Antispam report render data is incomplete.');
                        }

                        $event->data['metrics'] = $this->spamMetricsRepository->summarize();
                        $event->data['modelStatus'] = $this->spamMetricsRepository->describeModel();
                    })
                    ->setListTemplate('_admin/templates/antispam/report-list.php.inc'),
                67,
            );

            $adminConfig->addEntity(
                (new EntityConfig('SpamSignalPolicy', $this->dbPrefix . 'spam_signal_policies'))
                    ->setSingularName($this->translator->trans('Spam signal weight'))
                    ->setPluralName($this->translator->trans('Spam signal weights'))
                    ->setEditTitle($this->translator->trans('Edit spam signal weight'))
                    ->setEntityDisplayNameBuilder(fn(array $row): string => $this->translator->trans(
                        'Spam policy ' . (string)($row['column_signal_code'] ?? ''),
                    ))
                    ->addField(new FieldConfig(
                        name: 'signal_code',
                        label: $this->translator->trans('Spam signal'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_STRING, true),
                        sortable: true,
                        useOnActions: [FieldConfig::ACTION_LIST],
                        viewTemplate: '_admin/templates/antispam/view-policy-name.php',
                    ))
                    ->addField(new FieldConfig(
                        name: 'weight',
                        label: $this->translator->trans('Signal weight'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT),
                        control: 'int_input',
                        validators: [new IntegerRange(-100, 100)],
                        sortable: true,
                    ))
                    ->addField(new FieldConfig(
                        name: 'enabled',
                        label: $this->translator->trans('Enabled'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                        control: 'checkbox',
                        inlineEdit: true,
                    ))
                    ->setEnabledActions([FieldConfig::ACTION_LIST, FieldConfig::ACTION_EDIT]),
                68,
            );

            $adminConfig->addEntity(
                (new EntityConfig('SpamRatePolicy', $this->dbPrefix . 'spam_rate_policies'))
                    ->setSingularName($this->translator->trans('Comment rate limit'))
                    ->setPluralName($this->translator->trans('Comment rate limits'))
                    ->setEditTitle($this->translator->trans('Edit comment rate limit'))
                    ->setEntityDisplayNameBuilder(fn(array $row): string => $this->translator->trans(
                        'Spam policy ' . (string)($row['column_bucket_type'] ?? ''),
                    ))
                    ->addField(new FieldConfig(
                        name: 'bucket_type',
                        label: $this->translator->trans('Rate limit key'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_STRING, true),
                        sortable: true,
                        useOnActions: [FieldConfig::ACTION_LIST],
                        viewTemplate: '_admin/templates/antispam/view-policy-name.php',
                    ))
                    ->addField(new FieldConfig(
                        name: 'request_limit',
                        label: $this->translator->trans('Request limit'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT),
                        control: 'int_input',
                        validators: [new IntegerRange(1, 1_000)],
                        sortable: true,
                    ))
                    ->addField(new FieldConfig(
                        name: 'window_seconds',
                        label: $this->translator->trans('Rate window, seconds'),
                        hint: $this->translator->trans('Rate window help'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT),
                        control: 'int_input',
                        validators: [new IntegerRange(10, 30 * 24 * 60 * 60)],
                        sortable: true,
                    ))
                    ->addField(new FieldConfig(
                        name: 'enabled',
                        label: $this->translator->trans('Enabled'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL),
                        control: 'checkbox',
                        inlineEdit: true,
                    ))
                    ->setEnabledActions([FieldConfig::ACTION_LIST, FieldConfig::ACTION_EDIT]),
                69,
            );

            $adminConfig->addEntity(
                (new EntityConfig('SpamRule', $this->dbPrefix . 'spam_rules'))
                    ->setSingularName($this->translator->trans('Spam rule'))
                    ->setPluralName($this->translator->trans('Spam rules'))
                    ->setNewTitle($this->translator->trans('New spam rule'))
                    ->setEditTitle($this->translator->trans('Edit spam rule'))
                    ->setEntityDisplayNameBuilder(static fn(array $row): string => (string)($row['column_pattern'] ?? ''))
                    ->addField(new FieldConfig(
                        name: 'id',
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT, true),
                        useOnActions: [],
                    ))
                    ->addField(new FieldConfig(
                        name: 'type',
                        label: $this->translator->trans('Rule type'),
                        control: 'select',
                        options: [
                            'domain'       => $this->translator->trans('Link domain'),
                            'email_domain' => $this->translator->trans('Email domain'),
                            'phrase'       => $this->translator->trans('Text phrase'),
                        ],
                        validators: [new NotBlank()],
                        sortable: true,
                    ))
                    ->addField(new FieldConfig(
                        name: 'pattern',
                        label: $this->translator->trans('Rule pattern'),
                        hint: $this->translator->trans('Rule pattern help'),
                        control: 'input',
                        validators: [new NotBlank(), new Length(max: 255)],
                        sortable: true,
                    ))
                    ->addField(new FieldConfig(
                        name: 'weight',
                        label: $this->translator->trans('Rule weight'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT, defaultValue: 20),
                        control: 'int_input',
                        sortable: true,
                    ))
                    ->addField(new FieldConfig(
                        name: 'action',
                        label: $this->translator->trans('Rule action'),
                        type: new DbColumnFieldType(defaultValue: 'score'),
                        control: 'select',
                        options: [
                            'score' => $this->translator->trans('Add to score'),
                            'block' => $this->translator->trans('Block immediately'),
                        ],
                    ))
                    ->addField(new FieldConfig(
                        name: 'enabled',
                        label: $this->translator->trans('Enabled'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_BOOL, defaultValue: 1),
                        control: 'checkbox',
                        inlineEdit: true,
                    ))
                    ->addField(new FieldConfig(
                        name: 'expires_at',
                        label: $this->translator->trans('Rule expires'),
                        hint: $this->translator->trans('Rule expires help'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_UNIXTIME),
                        control: 'datetime',
                        sortable: true,
                    ))
                    ->addField(new FieldConfig(
                        name: 'note',
                        label: $this->translator->trans('Note'),
                        control: 'textarea',
                        useOnActions: [FieldConfig::ACTION_SHOW, FieldConfig::ACTION_EDIT, FieldConfig::ACTION_NEW],
                    ))
                    ->addFilter(new Filter(
                        'search',
                        $this->translator->trans('Search'),
                        'search_input',
                        'pattern LIKE %1$s OR note LIKE %1$s',
                        fn(string $value): ?string => $value !== '' ? '%' . $value . '%' : null,
                    ))
                    ->setEnabledActions([
                        FieldConfig::ACTION_LIST,
                        FieldConfig::ACTION_NEW,
                        FieldConfig::ACTION_EDIT,
                        FieldConfig::ACTION_DELETE,
                    ]),
                70,
            );

            $adminConfig->addEntity(
                (new EntityConfig('Queue', $this->dbPrefix . 'queue'))
                    ->setLimit(50)
                    ->setSingularName($this->translator->trans('Queue item'))
                    ->setPluralName($this->translator->trans('Queue'))
                    ->addField(new FieldConfig(
                        name: 'id',
                        label: $this->translator->trans('Job identifier'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_STRING, true),
                    ))
                    ->addField(new FieldConfig(
                        name: 'code',
                        label: $this->translator->trans('Handler'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_STRING, true),
                    ))
                    ->addField(new FieldConfig(
                        name: 'payload',
                        label: $this->translator->trans('Payload'),
                    ))
                    ->addField(new FieldConfig(
                        name: 'generation',
                        label: $this->translator->trans('Generation'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT),
                    ))
                    ->addField(new FieldConfig(
                        name: 'created_at',
                        label: $this->translator->trans('Created'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_UNIXTIME),
                    ))
                    ->addField(new FieldConfig(
                        name: 'updated_at',
                        label: $this->translator->trans('Updated'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_UNIXTIME),
                    ))
                    ->addField(new FieldConfig(
                        name: 'available_at',
                        label: $this->translator->trans('Available'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_UNIXTIME),
                    ))
                    ->addField(new FieldConfig(
                        name: 'attempts',
                        label: $this->translator->trans('Attempts'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_INT),
                    ))
                    ->addField(new FieldConfig(
                        name: 'last_error',
                        label: $this->translator->trans('Last error'),
                    ))
                    ->addField(new FieldConfig(
                        name: 'failed_at',
                        label: $this->translator->trans('Failed'),
                        type: new DbColumnFieldType(FieldConfig::DATA_TYPE_STRING),
                        viewTemplate: '_admin/templates/unixtime.php.inc',
                    ))
                    ->setEnabledActions([FieldConfig::ACTION_LIST])
                , 90
            );
        }

        foreach ($this->adminConfigExtenders as $adminConfigExtender) {
            $adminConfigExtender->extend($adminConfig);
        }

        $adminConfig->setLayoutTemplate('_admin/templates/layout.php.inc');

        return $this->cachedConfig = $adminConfig;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function buildCommentDetails(array $row): string
    {
        $author = \trim((string)($row['column_nick'] ?? ''));
        $text   = $this->buildTextPreview($row['column_text'] ?? null);

        $parts = array_filter([$author, $text], static fn(string $value): bool => $value !== '');

        return implode(' — ', $parts);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function buildSessionDetails(array $row): string
    {
        $login  = \trim((string)($row['column_login'] ?? ''));
        $ip     = \trim((string)($row['column_ip'] ?? ''));
        $pieces = array_filter([$login, $ip], static fn(string $value): bool => $value !== '');

        return implode(', ', $pieces);
    }

    private function buildTextPreview(?string $text): string
    {
        $text = \trim((string)$text);
        if ($text === '') {
            return '';
        }

        $text = (string)\preg_replace('/\\s+/u', ' ', $text);
        $limit = 80;
        if (\mb_strlen($text) > $limit) {
            return \mb_substr($text, 0, $limit - 1) . '…';
        }

        return $text;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function buildUserDisplayName(array $row): string
    {
        $login = \trim((string)($row['column_login'] ?? ''));
        $name  = \trim((string)($row['column_name'] ?? ''));

        if ($name !== '') {
            return $name;
        }

        if (str_starts_with($login, 'external_import_')) {
            return $this->translator->trans('Unnamed imported commenter');
        }

        if ($login === '' || str_starts_with($login, 'external_')) {
            return $this->translator->trans('Unnamed guest');
        }

        return $login;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function buildTagDisplayName(array $row): string
    {
        return \trim((string)($row['column_name'] ?? ''));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $storedData
     * @param array<string, string> $fieldTypes
     * @return array<string, mixed>
     */
    private function normalizePageEditorFields(array $data, array $storedData, array $fieldTypes): array
    {
        foreach ($fieldTypes as $field => $type) {
            // An unselected author is submitted as an empty string and stored as NULL.
            if ($type === FieldConfig::DATA_TYPE_INT && $data[$field] === '') {
                $data[$field] = null;
            }

            if ($type !== FieldConfig::DATA_TYPE_UNIXTIME) {
                continue;
            }

            $submittedDate = $data[$field];
            $storedDate = $storedData['column_' . $field];
            // Datetime controls display minutes. Preserve hidden seconds on an unchanged date.
            if ($submittedDate instanceof \DateTimeImmutable && $storedDate instanceof \DateTimeImmutable
                && $submittedDate->format('Y-m-d\TH:i') === $storedDate->format('Y-m-d\TH:i')) {
                $data[$field] = $storedDate;
            }
        }

        return $data;
    }

    /** @return list<string> */
    private function normalizePageTags(string $tags): array
    {
        // Match tag persistence: whitespace, duplicate names and letter case are insignificant.
        $names = array_map(static fn(string $name): string => mb_strtolower(trim($name)), explode(',', $tags));
        return array_values(array_unique(array_filter($names, static fn(string $name): bool => $name !== '')));
    }

    #[\Override]
    public function clearState(): void
    {
        $this->cachedConfig = null;
    }

    /**
     * @throws \Register\AdminYard\Database\DataProviderException
     * @throws \PDOException
     * @param string[] $tags
     * @return array<mixed>
     */
    public static function tagIdsFromTags(PdoDataProvider $dataProvider, array $tags, string $dbPrefix): array
    {
        $existingTags = $dataProvider->getEntityList(
            $dbPrefix . 'tags',
            [
                'name' => FieldConfig::DATA_TYPE_STRING,
                'id'   => FieldConfig::DATA_TYPE_INT,
            ],
            conditions: [new LogicalExpression('name', array_map(mb_strtolower(...), $tags), 'LOWER(name) IN (%s)')],
        );

        $existingTagsMap = array_column($existingTags, 'column_name', 'column_id');
        $existingTagsMap = array_map(mb_strtolower(...), $existingTagsMap);
        $existingTagsMap = array_flip($existingTagsMap);

        $tagIds = [];
        foreach ($tags as $tag) {
            if (!isset($existingTagsMap[mb_strtolower($tag)])) {
                $dataProvider->createEntity($dbPrefix . 'tags', [
                    'name'        => FieldConfig::DATA_TYPE_STRING,
                    'description' => FieldConfig::DATA_TYPE_STRING,
                    'url'         => FieldConfig::DATA_TYPE_STRING,
                    'modify_time' => FieldConfig::DATA_TYPE_INT,
                ], [
                    'name'        => $tag,
                    'description' => '',
                    'url'         => $tag,
                    'modify_time' => 0,
                ]);
                $newTagId = $dataProvider->lastInsertId();
            } else {
                $newTagId = $existingTagsMap[mb_strtolower($tag)];
            }

            $tagIds[] = $newTagId;
        }

        return $tagIds;
    }

    /**
     * @throws DbLayerException
     * @return array<string, mixed>
     */
    private function getArticleStatusData(int $articleId): array
    {
        $urlStatus                    = $this->contentSlugService->pageStatus($articleId);
        $templateStatus               = $this->articleProvider->templateStatus($articleId);
        $path                         = $this->contentUrlGenerator->pagePath($articleId);

        return [
            'url'            => $path === null ? '' : $this->contentUrlGenerator->linkPath($path),
            'urlStatus'      => $urlStatus,
            'urlTitle'       => $this->urlStatusTitle($urlStatus),
            'templateStatus' => $templateStatus,
            'templateTitle'  => match ($templateStatus) {
                'empty' => $this->translator->trans('Template empty'),
                'ok' => '',
                default => $this->translator->trans('Template unavailable'),
            }
        ];
    }

    private function urlStatusTitle(string $urlStatus): string
    {
        return match ($urlStatus) {
            ContentSlugService::STATUS_EMPTY => $this->translator->trans('URL empty'),
            ContentSlugService::STATUS_NOT_UNIQUE => $this->translator->trans('URL not unique'),
            ContentSlugService::STATUS_TOO_LONG => $this->translator->trans(\Register\Url\ContentUrlCollisionException::PATH_TOO_LONG),
            ContentSlugService::STATUS_MAIN_PAGE => $this->translator->trans('URL on mainpage'),
            ContentSlugService::STATUS_OK => '',
            default => $this->translator->trans('URL unavailable'),
        };
    }

    private function requirePrimaryKey(?Key $primaryKey): Key
    {
        return $primaryKey ?? throw new \LogicException('This admin event requires a primary key.');
    }
}
