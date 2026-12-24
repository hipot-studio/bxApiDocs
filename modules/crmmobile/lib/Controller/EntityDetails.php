<?php

declare(strict_types = 1);

namespace Bitrix\CrmMobile\Controller;

use Bitrix\Catalog\Access\AccessController;
use Bitrix\Catalog\Access\ActionDictionary;
use Bitrix\Intranet\ActionFilter\IntranetUser;
use Bitrix\Mobile\Trait\PublicErrorsTrait;
use Bitrix\Catalog;
use Bitrix\Crm\Activity\TodoPingSettingsProvider;
use Bitrix\Crm\Component\EntityDetails\ComponentMode;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Conversion;
use Bitrix\Crm\Engine\ActionFilter\CheckReadMyCompanyPermission;
use Bitrix\Crm\Engine\ActionFilter\CheckReadPermission;
use Bitrix\Crm\Engine\ActionFilter\CheckWritePermission;
use Bitrix\Crm\Entity\PaymentDocumentsRepository;
use Bitrix\Crm\Exclusion\Manager;
use Bitrix\Crm\Field;
use Bitrix\Crm\Field\Collection;
use Bitrix\Crm\Integration\DocumentGeneratorManager;
use Bitrix\Crm\Integration\Im;
use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Item\Company;
use Bitrix\Crm\Item\Contact;
use Bitrix\Crm\Kanban\EntityActivityCounter;
use Bitrix\Crm\PhaseSemantics;
use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\ParentFieldManager;
use Bitrix\Crm\Service\PersonPhotoUploadToken;
use Bitrix\Crm\Settings\HistorySettings;
use Bitrix\Crm\Timeline\TimelineEntry;
use Bitrix\Crm\UI\EntitySelector;
use Bitrix\Crm\UserField\UserFieldManager;
use Bitrix\CrmMobile\AhaMoments\GoToChat;
use Bitrix\CrmMobile\AhaMoments\Yoochecks;
use Bitrix\CrmMobile\Command\SaveEntityCommand;
use Bitrix\CrmMobile\Controller\Filter\CheckRestrictions;
use Bitrix\CrmMobile\Entity\ClientBindingAccess;
use Bitrix\CrmMobile\Entity\ClientCreation;
use Bitrix\CrmMobile\Entity\FactoryProvider;
use Bitrix\CrmMobile\Entity\MultipleFieldAppender;
use Bitrix\CrmMobile\Integration\Crm\PersonPhoto;
use Bitrix\CrmMobile\ProductGrid\ProductGridQuery;
use Bitrix\CrmMobile\Query\EntityEditor;
use Bitrix\CrmMobile\SystemField\UnavailableFieldFilter;
use Bitrix\CrmMobile\UI\EntityEditor\ConversionSourceFiles;
use Bitrix\ImOpenlines\Security\Permissions;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Type\Dictionary;
use Bitrix\Main\UI\EntitySelector\EntityUsageTable;
use Bitrix\Mobile\Helpers\ReadsApplicationErrors;
use Bitrix\Mobile\UI\DetailCard\Configurator;
use Bitrix\Mobile\UI\DetailCard\Controller;
use Bitrix\Mobile\UI\DetailCard\Tabs;
use Bitrix\Main\Web\Json;
use Bitrix\Crm\Component\EntityDetails\TimelineMenuBar\MenuIdResolver;

Loader::requireModule('crm');

/**
 * Class EntityDetails
 *
 * @package Bitrix\CrmMobile\Controller
 */
class EntityDetails extends Controller
{
	use ReadsApplicationErrors;
	use PrimaryAutoWiredEntity;
	use PublicErrorsTrait;

	/** @var Factory|null */
	private $factory;

	/** @var Configurator */
	private $tabConfigurator;
	private ?array $header = null;

	private const ALLOWED_ENTITY_TYPES_WITH_TODO_NOTIFICATION = [
		\CCrmOwnerType::DealName,
		\CCrmOwnerType::LeadName,
	];

	private const STATIC_CONVERSION_QUERY_PARAMS = [
		'lead_id',
		'quote_id',
		'deal_id',
		Conversion\QuoteConversionWizard::QUERY_PARAM_SRC_ID,
		Conversion\DealConversionWizard::QUERY_PARAM_SRC_ID,
	];

	private const AHA_MOMENTS_DELAY_AFTER_CREATION_SECONDS = 3600;

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new IntranetUser(),
		];
	}

	public function configureActions(): array
	{
		$actions = parent::configureActions();

		$actions['getAvailableEntityTypes'] = [
			'+prefilters' => [new CloseSession()],
		];

		$readActions = [
			self::getTabActionName('main'),
			self::getTabActionName('products'),
			self::getTabActionName('timeline'),
			'loadTabCounters',
			'loadToDoNotificationParams',
			'getRequiredFields',
			'getEntityTotalAmount',
			'getEntityDocuments',
		];
		foreach ($readActions as $action)
		{
			$actions[$action] = [
				'+prefilters' => [
					new CloseSession(),
					new CheckReadPermission(),
					new CheckReadMyCompanyPermission(),
				],
			];
		}

		$writeActions = ['add', 'addInternal', 'update', 'updateInternal'];
		foreach ($writeActions as $action)
		{
			$actions[$action] = [
				'+prefilters' => [
					new CheckWritePermission(),
				],
			];
		}

		foreach ($actions as &$action)
		{
			$action['+prefilters'][] = new CheckRestrictions();
		}

		return $actions;
	}

	public function loadTabConfigAction(): array
	{
		return $this->getConfigurator()->toArray();
	}

	public function loadTabCountersAction(Item $entity): array
	{
		$entityTypeId = $entity->getEntityTypeId();
		$entityId = $entity->getId();

		return $this->getConfigurator()->mapTabs(function (Tabs\Base $tab) use ($entityTypeId, $entityId)  {
			$value = 0;

			switch ($tab->getId())
			{
				case 'timeline':
					$counter = new EntityActivityCounter($entityTypeId, [$entityId]);
					$deadlinesCount = $counter->getDeadlinesCount($entityId);
					$incomingCount = $counter->getIncomingCount($entityId);
					$value = $deadlinesCount + $incomingCount;
					break;
			}

			return [
				'id' => $tab->getId(),
				'counter' => $value,
			];
		});
	}

	public function getTabIds(): array
	{
		$tabs = $this->getConfigurator()->toArray();

		return array_column($tabs['tabs'], 'id');
	}

	public function getAvailableEntityTypesAction(array $categories = []): array
	{
		return FactoryProvider::getFactoriesMetaData($categories);
	}

	private function getEntityIdFromSourceList(): int
	{
		return (int)$this->findInSourceParametersList('entityId');
	}

	private function getEntityTypeIdFromSourceList(): ?int
	{
		$entityTypeId = (int)$this->findInSourceParametersList('entityTypeId');
		if (!$entityTypeId)
		{
			$entityTypeName = $this->findInSourceParametersList('entityTypeName');
			if ($entityTypeName)
			{
				$entityTypeId = \CCrmOwnerType::ResolveID($entityTypeName);
			}
		}

		return $entityTypeId ?: null;
	}

	private function getFactory(): Factory
	{
		if ($this->factory === null)
		{
			$entityTypeId = $this->getEntityTypeIdFromSourceList();
			if ($entityTypeId)
			{
				$this->factory = Container::getInstance()->getFactory($entityTypeId);
			}

			if (!$this->factory)
			{
				throw new \DomainException('Could not load factory instance.');
			}
		}

		return $this->factory;
	}

	private function loadEntity(): ?Item
	{
		$entityId = $this->getEntityIdFromSourceList();

		if ($entityId)
		{
			return $this->getFactory()->getItem($entityId);
		}

		return null;
	}

	private function getConfigurator(): Configurator
	{
		if ($this->tabConfigurator === null)
		{
			$configurator = new Configurator($this);
			$configurator->addTab((new Tabs\Editor('main')));
			$configurator->addTab(new Tabs\Timeline('timeline'));

			if ($this->getFactory()->isLinkWithProductsEnabled())
			{
				$configurator->addTab(new Tabs\CrmProduct('products'));
			}

			$this->tabConfigurator = $configurator;
		}

		return $this->tabConfigurator;
	}

	/**
	 * @param Factory $factory
	 * @param Item $entity
	 * @param CurrentUser $currentUser
	 * @return array
	 */
	public function loadMainAction(Factory $factory, Item $entity, CurrentUser $currentUser): array
	{
		$sourceClient = $this->getClientCreationSource($entity);
		if ($this->getErrors())
		{
			return [];
		}

		$this->registerEntityViewedEvent($factory, $entity);

		$entityEditorQuery = new EntityEditor(
			$factory,
			$entity,
			$this->getEditorParams($entity),
			$sourceClient,
			$this->getConversionSourceFiles($factory, $entity),
		);
		$editor = $entityEditorQuery->execute();
		$personPhotoUpload = $this->preparePersonPhotoUpload($factory, $entity, $editor);
		$result = ['editor' => $editor];
		$photoParams = $personPhotoUpload === null ? [] : ['personPhotoUpload' => $personPhotoUpload];

		if ($entity->isNew())
		{
			return array_merge(
				$result,
				[
					'params' => [
						'permissions' => $this->getPermissions($entity),
						...$photoParams,
					],
				]
			);
		}

		$permissions = $this->getPermissions($entity);

		return array_merge(
			$result,
			[
				'header' => $this->getEntityHeader($entity),
				'params' => [
					...$photoParams,
					'permissions' => $permissions,
					'restrictions' => [
						'conversion' => RestrictionManager::isConversionPermitted(),
					],
					'qrUrl' => $this->getDesktopLink($entity),
					'timelinePushTag' => $this->subscribeToTimelinePushEvents($entity, $currentUser),
					'todoNotificationParams' => $this->getTodoNotificationParams($factory, $entity, $permissions),
					'isAutomationAvailable' => $this->getIsAutomationAvailable($entity->getEntityTypeId()),
					'isBizProcAvailable' => $this->getIsBizProcAvailable($entity->getEntityTypeId()),
					'bizProcStarterConfig' => $this->getBizProcStarterConfig($entity),
					'isLinkWithProductsEnabled' => $this->isLinkWithProductsEnabled(),
					'isDocumentGenerationEnabled' => $this->isDocumentGenerationEnabled(),
					'isClientEnabled' => $this->isClientEnabled(),
					'isChatSupported' => Im\Chat::isEntitySupported($entity->getEntityTypeId()),
					'isCategoriesEnabled' => $this->isCategoriesEnabled(),
					'documentGeneratorProvider' => $this->getDocumentGeneratorProvider($entity->getEntityTypeId()),
					'ahaMoments' => $this->getAhaMoments($entity),
					'linkedUserFields' => $this->getLinkedUserFields(),
					'floatingMenuItemsSettings' => $this->getFloatingMenuItemsSettings($entity, $currentUser),
					'isCalendarSharingEnabled' => RestrictionManager::getCalendarSharingRestriction()->hasPermission(),
				],
			]
		);
	}

	private function preparePersonPhotoUpload(Factory $factory, Item $entity, array &$editor): ?array
	{
		if (!PersonPhoto::isSupported())
		{
			return null;
		}
		$field = $factory->getFieldsCollection()->getField('PHOTO');
		if (!$factory instanceof Factory\Dynamic || !$factory->isPersonEnabled()
			|| $field === null || !PersonPhoto::isDiskManaged($field))
		{
			return null;
		}
		$params = $this->getEditorParams($entity);
		$target = [
			'userId' => (int)CurrentUser::get()->getId(),
			'fieldName' => 'PHOTO',
			'entityTypeId' => $entity->getEntityTypeId(),
			'entityId' => $entity->isNew() || $this->isCopyMode() ? 0 : $entity->getId(),
			'categoryId' => $entity->isNew() || $this->isCopyMode()
				? (int)($params['CATEGORY_ID'] ?? $entity->getCategoryId())
				: (int)$entity->getCategoryId(),
		];
		$result = (new PersonPhotoUploadToken())->issue($target);
		$envelope = $result->isSuccess() ? $result->getData() : null;
		if ($envelope !== null)
		{
			$envelope['context'] = ['cid' => $envelope['controlId'], 'draftKey' => $envelope['context']['draftKey']];
		}
		foreach (['ENTITY_FIELDS', 'ENTITY_SCHEME', 'ENTITY_AVAILABLE_FIELDS', 'ENTITY_AVAILABLE_FIELDS_INFO'] as $key)
		{
			if (isset($editor[$key]) && is_array($editor[$key]))
			{
				$this->preparePersonPhotoUploadFields($editor[$key], $envelope);
			}
		}

		return $envelope;
	}

	private function preparePersonPhotoUploadFields(array &$fields, ?array $envelope): void
	{
		foreach ($fields as &$field)
		{
			if (!is_array($field))
			{
				continue;
			}
			if (($field['name'] ?? null) === 'PHOTO' && ($field['data']['DYNAMIC_PERSON_PHOTO'] ?? false) === true)
			{
				$field['data']['uploadController'] = [
					'endpoint' => 'crm.service.personPhotoTemporaryUploaderController',
					'options' => $envelope === null ? [] : [
						'uploadToken' => $envelope['uploadToken'],
						'context' => $envelope['context'],
					],
				];
				if ($envelope === null)
				{
					$field['editable'] = false;
				}
			}
			if (isset($field['elements']) && is_array($field['elements']))
			{
				$this->preparePersonPhotoUploadFields($field['elements'], $envelope);
			}
		}
	}

	private function getConversionSourceFiles(Factory $factory, Item $entity): ?ConversionSourceFiles
	{
		$conversionWizard = $entity->isNew() ? $this->getConversionWizard() : null;

		return $conversionWizard ? ConversionSourceFiles::fromWizard($factory, $conversionWizard) : null;
	}

	private function getEditorParams(Item $entity): array
	{
		$params = [
			'ENABLE_SEARCH_HISTORY' => 'N',
			'ENTITY_TYPE_ID' => $entity->getEntityTypeId(),
			'ENTITY_ID' => $entity->getId(),
		];

		if ($entity->isCategoriesSupported())
		{
			$params['CATEGORY_ID'] = $entity->getCategoryId();
		}

		$categoryId = $this->findInSourceParametersList('categoryId');
		if ($categoryId !== null)
		{
			$params['CATEGORY_ID'] = (int)$categoryId;
		}

		if ($this->isCopyMode())
		{
			$params['COMPONENT_MODE'] = ComponentMode::COPING;
		}

		$this->prepareEditorConversionParams($params, $entity->getEntityTypeId());

		$contactId = $this->findInSourceParametersList('contact_id');
		if ($contactId)
		{
			$params['DEFAULT_CONTACT_ID'] = $contactId;
		}

		$phone = $this->findInSourceParametersList('phone');
		if ($phone)
		{
			$params['DEFAULT_PHONE_VALUE'] = $phone;
		}

		$originId = $this->findInSourceParametersList('origin_id');
		if ($originId)
		{
			$params['ORIGIN_ID'] = $originId;
		}

		return $params;
	}

	private function hasClientCreationContext(): bool
	{
		foreach ($this->getSourceParametersList() as $parameters)
		{
			if ($parameters instanceof Dictionary)
			{
				$parameters = $parameters->getValues();
			}

			if (array_key_exists('sourceEntityTypeId', $parameters))
			{
				return true;
			}
		}

		return false;
	}

	private function getClientCreationSource(Item $entity, ?int $categoryId = null): ?Item
	{
		if (!$entity->isNew() || !$this->hasClientCreationContext())
		{
			return null;
		}

		$sourceEntityTypeId = $this->findInSourceParametersList('sourceEntityTypeId');
		$sourceEntityId = $this->findInSourceParametersList('sourceEntityId');
		foreach ([$sourceEntityTypeId, $sourceEntityId] as $value)
		{
			if (
				(!is_int($value) && !is_string($value))
				|| filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
			)
			{
				$this->addError(ErrorCode::getNotFoundError());

				return null;
			}
		}

		$conversionParameters = Conversion\EntityConversionWizard::getQueryParamSource();
		$conflictingParameters = [
			'copy',
			'client',
			'contact_id',
			...self::STATIC_CONVERSION_QUERY_PARAMS,
			...array_values($conversionParameters),
		];
		foreach ($conflictingParameters as $parameter)
		{
			if ($this->findInSourceParametersList($parameter))
			{
				$this->addError(ErrorCode::getAccessDeniedError());

				return null;
			}
		}

		$container = Container::getInstance();
		$clientCreation = new ClientCreation(
			$container,
			$container->getUserPermissions(),
			$container->getIntranetToolsManager(),
		);
		$result = $clientCreation->resolveSource((int)$sourceEntityTypeId, (int)$sourceEntityId);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$source = $result->getData()['source'];
		$categoryId ??= $entity->isCategoriesSupported() ? $entity->getCategoryId() : null;
		$result = $clientCreation->checkTarget($source, $entity->getEntityTypeId(), $categoryId);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $source;
	}

	private function getCommonPermissions(): array
	{
		return [
			'openLinesAccess' => $this->hasOpenLinesAccess(),
			'productCatalogAccess' => $this->hasProductCatalogAccess(),
		];
	}

	private function hasProductCatalogAccess(): bool
	{
		if (!Loader::includeModule('catalog'))
		{
			return false;
		}

		return Catalog\Access\AccessController::getCurrent()->check(
			Catalog\Access\ActionDictionary::ACTION_CATALOG_READ
		);
	}

	private function prepareEditorConversionParams(array &$params, int $entityTypeId): void
	{
		$conversionWizard = $this->getConversionWizard();
		if ($conversionWizard !== null)
		{
			$conversionContextParams = $conversionWizard->prepareEditorContextParams(\CCrmOwnerType::ResolveName($entityTypeId));
			$params = array_merge($params, $conversionContextParams);
		}
	}

	private function isCopyMode(): bool
	{
		return (bool)$this->findInSourceParametersList('copy');
	}

	public function loadToDoNotificationParamsAction(Factory $factory, Item $entity): ?array
	{
		return $this->getTodoNotificationParams($factory, $entity);
	}

	protected function getTodoNotificationParams(Factory $factory, Item $entity, array $permissions = null): ?array
	{
		if (!is_array($permissions))
		{
			$permissions = $this->getEntityPermissions($entity);
		}

		if (
			empty($permissions['update'])
			|| !in_array($factory->getEntityName(), self::ALLOWED_ENTITY_TYPES_WITH_TODO_NOTIFICATION, true)
		)
		{
			return null;
		}

		if (!$factory->isStagesEnabled())
		{
			return null;
		}

		$entityTypeId = $entity->getEntityTypeId();
		$categoryId = $factory->isCategoriesSupported() ? $entity->getCategoryId() : null;
		$counter = new EntityActivityCounter($entityTypeId, [$entity->getId()]);

		return [
			'reminders' => (new TodoPingSettingsProvider($entityTypeId, (int)$categoryId))->fetchForJsComponent(),
			'notificationSupported' => $factory->isSmartActivityNotificationSupported(),
			'notificationEnabled' => $factory->isSmartActivityNotificationEnabled(),
			'plannedActivityCounter' => $counter->getCounters()[$entity->getId()]['N'] ?? 0,
			'user' => \CCrmViewHelper::getUserInfo(),
			'isFinalStage' => (
				$factory->isStagesSupported()
				&& $factory->getStageSemantics((string)$entity->getStageId()) !== PhaseSemantics::PROCESS
			),
		];
	}

	private function getIsAutomationAvailable(int $entityTypeId): bool
	{
		return \Bitrix\Crm\Automation\Factory::isAutomationAvailable($entityTypeId);
	}

	private function getIsBizProcAvailable(int $entityTypeId): bool
	{
		return (
			Loader::includeModule('bizproc')
			&& \CBPRuntime::isFeatureEnabled()
			&& \Bitrix\Main\ModuleManager::isModuleInstalled('bizprocmobile')
			&& \Bitrix\Crm\Automation\Factory::isBizprocDesignerEnabled((int)$entityTypeId)
		);
	}

	private function getBizProcStarterConfig(Item $entity): array
	{
		if (Loader::includeModule('bizproc'))
		{
			$factory = $this->getFactory();
			$entityTypeId = $factory->getEntityTypeId();
			$documentType = \CCrmBizProcHelper::ResolveDocumentType($entityTypeId);
			$documentId =  \CCrmBizProcHelper::ResolveDocumentId($entityTypeId, $entity->getId());

			return [
				'signedDocument' => \CBPDocument::signParameters([$documentType, $documentId[2]]),
				'documentType' => $documentType[2],
			];
		}

		return [];
	}

	private function isLinkWithProductsEnabled(): bool
	{
		return $this->getFactory()->isLinkWithProductsEnabled();
	}

	private function isDocumentGenerationEnabled(): bool
	{
		return $this->getFactory()->isDocumentGenerationEnabled();
	}

	private function isClientEnabled(): bool
	{
		return $this->getFactory()->isClientEnabled();
	}

	private function isCategoriesEnabled(): bool
	{
		$isCategoriesEnabled = $this->getFactory()->isCategoriesEnabled();
		$entityTypeId = $this->getFactory()->getEntityTypeId();

		if ($entityTypeId === \CCrmOwnerType::Deal)
		{
			return true;
		}

		if (\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId) && $isCategoriesEnabled)
		{
			return true;
		}

		return false;
	}

	private function getDocumentGeneratorProvider(int $entityTypeId): ?string
	{
		$manager = DocumentGeneratorManager::getInstance();
		if (!$manager->isEnabled())
		{
			return null;
		}

		$providersMap = $manager->getCrmOwnerTypeProvidersMap();
		return $providersMap[$entityTypeId] ?? null;
	}

	private function getLinkedUserFields(): array
	{
		$entityTypeName = $this->getFactory()->getEntityName();

		$result = [];
		foreach (UserFieldManager::getLinkedUserFieldsMap() as $userFieldName => $userField)
		{
			$result[$userFieldName] = UserFieldManager::isEntityEnabledInUserField($userField, $entityTypeName);
		}

		return $result;
	}

	private function getPermissions(Item $entity): array
	{
		return array_merge(
			$this->getCommonPermissions(),
			$this->getEntityPermissions($entity)
		);
	}

	private function getEntityPermissions(Item $entity): array
	{
		if ($entity->isNew())
		{
			return [];
		}

		$userPermissions = Container::getInstance()->getUserPermissions();

		$entityTypeId = $entity->getEntityTypeId();
		$entityId = $entity->getId();

		if ($entityTypeId === \CCrmOwnerType::Company && \CCrmCompany::isMyCompany($entityId))
		{
			$myCompanyPermissions = $userPermissions->myCompany();

			return [
				'add' => $myCompanyPermissions->canAdd(),
				'read' => $myCompanyPermissions->canRead(),
				'update' => $myCompanyPermissions->canUpdate(),
				'delete' => $myCompanyPermissions->canDelete(),
				'exclude' => false,
			];
		}

		$categoryId = $entity->isCategoriesSupported() ? $entity->getCategoryId() : null;

		return [
			'add' =>
				is_null($categoryId)
					? $userPermissions->entityType()->canAddItems($entityTypeId)
					: $userPermissions->entityType()->canAddItemsInCategory($entityTypeId, $categoryId),
			'read' => $userPermissions->item()->canRead($entityTypeId, $entityId),
			'update' => $userPermissions->item()->canUpdate($entityTypeId, $entityId),
			'delete' => $userPermissions->item()->canDelete($entityTypeId, $entityId),
			'exclude' => $userPermissions->exclusion()->canEditItems(),
		];
	}

	private function hasOpenLinesAccess(): bool
	{
		if (!Loader::includeModule('imopenlines'))
		{
			return false;
		}

		return Permissions::createWithCurrentUser()
			->canPerform(Permissions::ENTITY_LINES, Permissions::ACTION_MODIFY)
		;
	}

	public function getDesktopLink(Item $entity): ?string
	{
		$entityTypeId = $entity->getEntityTypeId();
		$entityId = $entity->getId();
		$categoryId = $entity->isCategoriesSupported() ? $entity->getCategoryId() : null;

		$url = Container::getInstance()->getRouter()->getItemDetailUrl($entityTypeId, $entityId, $categoryId);
		if ($url)
		{
			return $url->getLocator();
		}

		return null;
	}

	private function subscribeToTimelinePushEvents(Item $entity, CurrentUser $currentUser): ?string
	{
		$pushTag = null;
		if (Loader::includeModule('pull'))
		{
			$pushTag = TimelineEntry::prepareEntityPushTag($entity->getEntityTypeId(), $entity->getId());
			\CPullWatch::Add($currentUser->getId(), $pushTag);
		}

		return $pushTag;
	}

	private function registerEntityViewedEvent(Factory $factory, Item $entity): void
	{
		if (!$entity->isNew() && HistorySettings::getCurrent()->isViewEventEnabled())
		{
			$trackedObject = $factory->getTrackedObject($entity);
			Container::getInstance()->getEventHistory()->registerView($trackedObject);
		}
	}

	public function loadProductsAction(Item $entity, ?string $currencyId = null): array
	{
		$this->prepareConversionItemProducts($entity);
		$this->prepareCopyItemProducts($entity);

		return (new ProductGridQuery($entity, $currencyId))->execute();
	}

	private function prepareCopyItemProducts(Item $entity): void
	{
		if (
			!$this->isCopyMode()
			|| !Loader::includeModule('catalog')
			|| AccessController::getCurrent()->checkByValue(
				ActionDictionary::ACTION_PRICE_ENTITY_EDIT,
				(string)$entity->getEntityTypeId(),
			)
		)
		{
			return;
		}

		Container::getInstance()->getProductRowChecker()->updateCatalogPricesForItem($entity);
	}

	private function prepareConversionItemProducts(Item $entity): void
	{
		$conversionWizard = $this->getConversionWizard();
		if ($conversionWizard !== null)
		{
			$conversionWizard->converter?->fillDestinationItemWithDataFromSourceItem(
				$entity,
				[Item::FIELD_NAME_PRODUCTS]
			);
		}
	}

	public function loadTimelineAction(Factory $factory, Item $entity, CurrentUser $currentUser): array
	{
		$result = $this->forward(Timeline::class, 'loadTimeline');
		if (is_array($result))
		{
			return array_merge($result, [
				'params' => [
					'todoNotificationParams' => $this->getTodoNotificationParams($factory, $entity),
				],
			]);
		}

		return [];
	}

	/**
	 * @param Factory $factory
	 * @param Item $entity
	 * @param array $fieldCodes
	 * @return array
	 */
	public function getRequiredFieldsAction(Factory $factory, Item $entity, array $fieldCodes = []): array
	{
		$sourceClient = $this->getClientCreationSource($entity);
		if ($this->getErrors())
		{
			return [];
		}

		$entityEditorQuery = new EntityEditor(
			$factory,
			$entity,
			$this->getEditorParams($entity),
			$sourceClient,
			$this->getConversionSourceFiles($factory, $entity),
		);

		return $entityEditorQuery->execute($fieldCodes);
	}

	public function excludeEntityAction(Item $entity): void
	{
		try
		{
			// permissions are checked inside
			Manager::excludeEntity($entity->getEntityTypeId(), $entity->getId());
		}
		catch (SystemException $e)
		{
			$error = new Error($e->getMessage());
			$errors = $this->markErrorsAsPublic([$error]);
			$this->addErrors($errors);
		}
	}

	public function deleteEntityAction(Factory $factory, Item $entity): void
	{
		$operation = $factory->getDeleteOperation($entity);
		// permissions are checked inside
		$result = $operation->launch();
		if (!$result->isSuccess())
		{
			$errors = $this->markErrorsAsPublic($result->getErrors());
			$this->addErrors($errors);
		}
	}

	public function addInternalAction(
		Factory $factory,
		Item $entity,
		array $data,
		?int $categoryId = null,
		bool $isCreationFromSelector = false,
		?array $client = [],
		?array $analyticsData = null,
		?array $personPhotoUpload = null,
	): ?int
	{
		$validationCategoryId = $categoryId;
		if ($validationCategoryId === null && isset($data[Item::FIELD_NAME_CATEGORY_ID]))
		{
			$validationCategoryId = (int)$data[Item::FIELD_NAME_CATEGORY_ID];
		}
		$this->getClientCreationSource($entity, $validationCategoryId);
		if ($this->getErrors())
		{
			return null;
		}

		// setCompatibleData overrides all previous filled fields, so we need to fill category explicitly
		if ($categoryId !== null && $entity->isCategoriesSupported())
		{
			$data[Item::FIELD_NAME_CATEGORY_ID] = $categoryId;
		}
		$entityTypeName = $factory->getEntityName();
		Container::getInstance()->getContext()->getAnalytics()->setFromArray($analyticsData ?? []);
		//When converting from a lead, you do not need to create a link between the elements, because it happens in crm.lead.show
		$isNeedAttachConversionItem = true;
		$conversionWizard = $this->getConversionWizard();
		if ($conversionWizard !== null)
		{
			$isNeedAttachConversionItem = $this->prepareConversionData($conversionWizard, $entityTypeName, $data);
			$this->prepareConversionFileFields($factory, $conversionWizard, $data);

			if (!isset($data[Item::FIELD_NAME_PRODUCTS]) || !is_array($data[Item::FIELD_NAME_PRODUCTS]))
			{
				$this->prepareConversionItemProducts($entity);
			}
		}

		if (!empty($client['company']) && $entity->getEntityTypeId() === \CCrmOwnerType::Contact)
		{
			$data['COMPANY_IDS'] = $client['company'];
		}

		$photoCopyFrom = null;
		if ($this->isCopyMode())
		{
			$photoCopyFrom = $this->prepareCopyData($factory, $entity, $data);
			if ($this->getErrors())
			{
				return null;
			}
		}

		$command = new SaveEntityCommand($factory, $entity, $data, null, $personPhotoUpload);
		if ($photoCopyFrom !== null)
		{
			$command->setPhotoCopyFrom($photoCopyFrom);
		}
		$result = $this->executeSaveEntityCommand($command);

		if (!$result->isSuccess())
		{
			$errors = $this->markErrorsAsPublic($result->getErrors());
			$this->addErrors($errors);

			return null;
		}

		$entityId = (int)$result->getData()['ID'];

		if ($conversionWizard !== null)
		{
			if ($isNeedAttachConversionItem)
			{
				$conversionWizard->attachNewlyCreatedEntity($entityTypeName, $entityId);
			}

			$this->clearConversionParams();
		}

		if ($isCreationFromSelector && $entityId)
		{
			$this->saveEntityInSelectorRecent($factory, $entityId);
		}

		return $entityId;
	}

	private function clearConversionParams(): void
	{
		$conversionQueryParams = Conversion\EntityConversionWizard::getQueryParamSource();
		$conversionParamList = [...self::STATIC_CONVERSION_QUERY_PARAMS, $conversionQueryParams['ENTITY_ID']];
		$sourceParametersList = $this->getSourceParametersList();

		foreach ($conversionParamList as $conversionParam)
		{
			foreach ($sourceParametersList as &$parameterList)
			{
				if (isset($parameterList[$conversionParam]))
				{
					$parameterList[$conversionParam] = null;
				}
			}
		}

		$this->setSourceParametersList($sourceParametersList);
	}

	private function getConversionParams(): ?array
	{
		$entityId = null;
		$entityTypeId = null;
		$conversionQueryParams = Conversion\EntityConversionWizard::getQueryParamSource();
		$conversionParamList = [...self::STATIC_CONVERSION_QUERY_PARAMS, $conversionQueryParams['ENTITY_ID']];
		foreach ($conversionParamList as $conversionParam)
		{
			$value = (int)($this->findInSourceParametersList($conversionParam) ?? 0);
			if ($value > 0)
			{
				$entityId = $value;
			}
			else
			{
				continue;
			}

			if ($conversionParam === $conversionQueryParams['ENTITY_ID'])
			{
				$entityTypeId = $this->findInSourceParametersList($conversionQueryParams['ENTITY_TYPE_ID']);
			}
			elseif (
				$conversionParam === Conversion\QuoteConversionWizard::QUERY_PARAM_SRC_ID
				|| $conversionParam
				=== 'quote_id'
			)
			{
				$entityTypeId = \CCrmOwnerType::Quote;
			}
			elseif ($conversionParam === 'lead_id')
			{
				$entityTypeId = \CCrmOwnerType::Lead;
			}
			elseif (
				$conversionParam === Conversion\DealConversionWizard::QUERY_PARAM_SRC_ID
				|| $conversionParam
				=== 'deal_id'
			)
			{
				$entityTypeId = \CCrmOwnerType::Deal;
			}
		}

		if (\CCrmOwnerType::IsDefined($entityTypeId) && $entityId > 0)
		{
			return [
				'ENTITY_TYPE_ID' => (int)($entityTypeId ?? 0),
				'ENTITY_ID' => $entityId,
			];
		}

		return null;
	}

	private function getConversionWizard(): ?Conversion\EntityConversionWizard
	{
		$conversionParams = $this->getConversionParams();
		if ($conversionParams !== null)
		{
			return Conversion\ConversionManager::loadWizardByParams($conversionParams);
		}

		return null;
	}

	private function prepareConversionData(
		Conversion\EntityConversionWizard $conversionWizard,
		string $entityTypeName,
		array &$data,
	): bool
	{
		$conversionContext = $conversionWizard->prepareEditorContextParams($entityTypeName);
		$isConversionLead = $conversionContext['CONVERSION_SOURCE']['entityTypeId'] === \CCrmOwnerType::Lead;
		if ($isConversionLead)
		{
			$data = array_merge($data, $conversionContext);

			return false;
		}

		return true;
	}

	/**
	 * The form of a converted item shows the files of the source by their ids, which do not belong to the new item
	 * and would be dropped on save: the new item gets copies of them, as on the web.
	 */
	private function prepareConversionFileFields(
		Factory $factory,
		Conversion\EntityConversionWizard $conversionWizard,
		array &$data,
	): void
	{
		$sourceFiles = ConversionSourceFiles::fromWizard($factory, $conversionWizard);
		if ($sourceFiles)
		{
			$this->prepareCopyFileFields($factory->getFieldsCollection(), $data, $sourceFiles->getValues());
		}
	}

	private function prepareCopyData(Factory $factory, Item $entity, array &$data): ?ItemIdentifier
	{
		$photoField = $factory->getFieldsCollection()->getField('PHOTO');
		$isManagedPhoto = PersonPhoto::isSupported()
			&& $factory instanceof Factory\Dynamic && $factory->isPersonEnabled()
			&& $photoField !== null && PersonPhoto::isDiskManaged($photoField);
		$sourceEntity = $this->getSourceEntity($factory, $entity);
		if (!$sourceEntity)
		{
			if ($isManagedPhoto)
			{
				$this->addError(ErrorCode::getAccessDeniedError());
			}

			return null;
		}

		$sourceFields = $sourceEntity->getCompatibleData();
		if (empty($sourceFields))
		{
			return null;
		}

		if ($factory->isLinkWithProductsEnabled())
		{
			$this->prepareCopyProductRows($data, $sourceFields, $entity);
		}

		$this->prepareCopyUnavailableFields($factory, $entity, $sourceEntity, $sourceFields, $data);
		$this->prepareCopyFileFields($factory->getFieldsCollection(), $data, $sourceFields);

		return $isManagedPhoto && (int)$sourceEntity->get('PHOTO') > 0
			? ItemIdentifier::createByItem($sourceEntity)
			: null
		;
	}

	private function getSourceEntity(Factory $factory, Item $entity): ?Item
	{
		$sourceEntityId = (int)$this->findInSourceParametersList('sourceEntityId');
		if (!$sourceEntityId)
		{
			return null;
		}

		$userPermissions = Container::getInstance()->getUserPermissions();
		$hasReadPermission = $userPermissions->item()->canRead(
			$entity->getEntityTypeId(),
			$sourceEntityId
		);
		if (!$hasReadPermission)
		{
			return null;
		}

		return $factory->getItem($sourceEntityId);
	}

	/**
	 * The form of a copy carries only the fields the reader sees, so a value closed to them is taken from
	 * the source item, in the shape the form would send it. A value the form did send is kept.
	 *
	 * Only a field closed both in the pipeline of the source and in the pipeline of the copy is taken: a field
	 * open in the pipeline of the copy would show the reader a value the source does not show them. A client
	 * hidden in the pipeline of the copy takes its visible parts out of the form too, and such a part is taken
	 * from the source as well - unless the pipeline of the source or of the copy closes it, the way the web card
	 * does ({@see \Bitrix\Crm\Component\EntityDetails\FactoryBased::completeCopyFromSource()}).
	 */
	private function prepareCopyUnavailableFields(
		Factory $factory,
		Item $entity,
		Item $sourceEntity,
		array $sourceFields,
		array &$data,
	): void
	{
		$readerId = Container::getInstance()->getContext()->getUserId();
		$isCategoriesSupported = $sourceEntity->isCategoriesSupported();
		$closedInTheSource = (new UnavailableFieldFilter(
			$factory->getEntityTypeId(),
			$readerId,
			$isCategoriesSupported ? $sourceEntity->getCategoryId() : null,
		));
		$closedInTheCopy = (new UnavailableFieldFilter(
			$factory->getEntityTypeId(),
			$readerId,
			$isCategoriesSupported ? self::categoryIdOfTheCopy($factory, $entity, $data) : null,
		));
		$hiddenInTheSource = $closedInTheSource->hiddenFieldNames();
		$hiddenInTheCopy = $closedInTheCopy->hiddenFieldNames();
		$unavailableFieldNames = array_unique([
			...array_intersect($hiddenInTheSource, $hiddenInTheCopy),
			...array_diff(
				$closedInTheCopy->partsOfTheHiddenClient($hiddenInTheCopy),
				$hiddenInTheCopy,
				$hiddenInTheSource,
			),
		]);

		$fieldsMap = $factory->getFieldsMap();
		$fieldCollection = $factory->getFieldsCollection();
		foreach ($unavailableFieldNames as $fieldName)
		{
			$compatibleFieldName = $fieldsMap[$fieldName] ?? $fieldName;
			if (array_key_exists($fieldName, $data) || array_key_exists($compatibleFieldName, $data))
			{
				continue;
			}

			if ($sourceEntity->hasField(Item::FIELD_NAME_FM) && \CCrmFieldMulti::IsSupportedType($fieldName))
			{
				$data[$fieldName] = self::prepareCopyMultiFieldValues($sourceEntity, $fieldName);

				continue;
			}

			$field = $fieldCollection->getField($fieldName);
			if (
				$field === null
				|| !$field->isValueCanBeChanged()
				|| $field->isAutoGenerated()
				|| !array_key_exists($compatibleFieldName, $sourceFields)
			)
			{
				continue;
			}

			if ($field->getType() === Field::TYPE_CRM_ENTITY)
			{
				$parentId = (int)$sourceFields[$compatibleFieldName];
				if ($parentId > 0)
				{
					$data[$fieldName] = self::prepareCopyParentValue($fieldName, $parentId);
				}

				continue;
			}

			$data[$fieldName] = $field->getType() === Field::TYPE_DATE || $field->getType() === Field::TYPE_DATETIME
				? self::prepareCopyDateValue($field, $factory->getEntityTypeId(), $sourceEntity->get($fieldName))
				: $sourceFields[$compatibleFieldName]
			;
		}
	}

	private static function categoryIdOfTheCopy(Factory $factory, Item $entity, array $data): ?int
	{
		$categoryId = $data[Item::FIELD_NAME_CATEGORY_ID] ?? $entity->getCategoryId();
		if ($categoryId === null || $categoryId === '')
		{
			return $factory->getDefaultCategory()?->getId();
		}

		return (int)$categoryId;
	}

	/**
	 * The values of one type of a multifield as the form sends new ones.
	 */
	private static function prepareCopyMultiFieldValues(Item $sourceEntity, string $typeId): array
	{
		$values = [];
		foreach ($sourceEntity->getFm()->filterByType($typeId)->getAll() as $value)
		{
			$values[] = [
				'id' => 'n' . count($values),
				'value' => [
					'VALUE' => $value->getValue(),
					'VALUE_TYPE' => $value->getValueType(),
				],
			];
		}

		return $values;
	}

	/**
	 * A link to a parent in the shape the saving command takes from the form - a pair of the type and the id of the
	 * parent, which it turns back into the id ({@see SaveEntityCommand::prepareCrmEntityField()}); a bare id it drops.
	 */
	private static function prepareCopyParentValue(string $fieldName, int $parentId): array
	{
		$parentEntityTypeId = ParentFieldManager::getEntityTypeIdFromFieldName($fieldName);

		return [[mb_strtolower(\CCrmOwnerType::ResolveName($parentEntityTypeId)), $parentId]];
	}

	/**
	 * A date as the timestamp the form sends, which the saving command turns back into the same date.
	 */
	private static function prepareCopyDateValue(Field $field, int $entityTypeId, mixed $value): mixed
	{
		$isShiftedByOffset = $field->getType() === Field::TYPE_DATE
			|| \CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId)
		;
		$offset = $isShiftedByOffset ? \CTimeZone::getOffset() : 0;

		$toTimestamp = static function (mixed $date) use ($offset): mixed {
			return $date instanceof Date ? $date->getTimestamp() - $offset : $date;
		};

		return is_array($value) ? array_map($toTimestamp, $value) : $toTimestamp($value);
	}

	private function prepareCopyProductRows(array &$data, array $sourceFields, Item $entity): void
	{
		if (!isset($data[Item::FIELD_NAME_PRODUCTS]) && isset($sourceFields[Item::FIELD_NAME_PRODUCTS]))
		{
			$data[Item::FIELD_NAME_PRODUCTS] = $sourceFields[Item::FIELD_NAME_PRODUCTS];
			if (
				!empty($data[Item::FIELD_NAME_PRODUCTS])
				&& is_array($data[Item::FIELD_NAME_PRODUCTS])
				&& Loader::includeModule('catalog')
				&& !AccessController::getCurrent()->checkByValue(
					ActionDictionary::ACTION_PRICE_ENTITY_EDIT,
					(string)$entity->getEntityTypeId(),
				)
			)
			{
				$data[Item::FIELD_NAME_PRODUCTS] =
					Container::getInstance()->getProductRowChecker()->updateCatalogPrices(
						$data[Item::FIELD_NAME_PRODUCTS],
						$data['CURRENCY_ID'] ?? null,
					)
				;
			}
		}

		if (!empty($data[Item::FIELD_NAME_PRODUCTS]) && is_array($data[Item::FIELD_NAME_PRODUCTS]))
		{
			foreach ($data[Item::FIELD_NAME_PRODUCTS] as &$productRow)
			{
				unset($productRow['ID']);
			}
		}
	}

	private function prepareCopyFileFields(Collection $fieldCollection, array &$data, array $sourceFields): void
	{
		foreach ($fieldCollection as $fieldName => $field)
		{
			if (!$field || $field->getType() !== 'file'
				|| PersonPhoto::isDiskManaged($field))
			{
				continue;
			}

			if (empty($data[$fieldName]))
			{
				continue;
			}

			// check if the file id is in the source entity to which we have permissions, exclude random file ids
			if ($field->isMultiple())
			{
				foreach ($data[$fieldName] as &$value)
				{
					if (
						is_numeric($value)
						&& !empty($sourceFields[$fieldName])
						&& is_array($sourceFields[$fieldName])
						&& in_array($value, $sourceFields[$fieldName], true)
					)
					{
						$value = [
							'value' => \CFile::MakeFileArray((int)$value),
							'copy' => true,
						];
					}
				}
			}
			elseif (
				is_numeric($data[$fieldName])
				&& !empty($sourceFields[$fieldName])
				&& $data[$fieldName] === $sourceFields[$fieldName]
			)
			{
				$data[$fieldName] = [
					'value' => \CFile::MakeFileArray((int)$data[$fieldName]),
					'copy' => true,
				];
			}
		}
	}

	private function saveEntityInSelectorRecent(Factory $factory, int $entityId): void
	{
		$entityTypeName = $factory->getEntityName();

		EntityUsageTable::merge([
			'USER_ID' => $this->getCurrentUser()?->getId(),
			'CONTEXT' => EntitySelector::CONTEXT,
			'ENTITY_ID' => $entityTypeName,
			'ITEM_ID' => $entityId,
		]);
	}

	/**
	 * @param array $appendMultipleFields names of the fields of `$data` added to instead of overwritten: a list
	 * item carries only the primary client, and a union built by the caller would silently unbind the rest.
	 * A multiple field is appended to, a single one is set only while empty; any other named field leaves the save.
	 */
	public function updateInternalAction(
		Factory $factory,
		Item $entity,
		array $data = [],
		?array $personPhotoUpload = null,
		array $appendMultipleFields = [],
	): ?int
	{
		$data = MultipleFieldAppender::append($factory, $entity, $data, $appendMultipleFields);

		$accessResult = ClientBindingAccess::check($entity, $data, Container::getInstance()->getUserPermissions());
		if (!$accessResult->isSuccess())
		{
			$this->addErrors($this->markErrorsAsPublic($accessResult->getErrors()));

			return null;
		}

		$command = new SaveEntityCommand($factory, $entity, $data, null, $personPhotoUpload);
		$result = $this->executeSaveEntityCommand($command);
		if (!$result->isSuccess())
		{
			$errors = $this->markErrorsAsPublic($result->getErrors());
			$this->addErrors($errors);

			return null;
		}

		return $result->getData()['ID'] ?? null;
	}

	protected function executeSaveEntityCommand(SaveEntityCommand $command): \Bitrix\Main\Result
	{
		return $command->execute();
	}

	protected function getEntityTitle(): string
	{
		return '';
	}

	protected function getEntityHeader(Item $entity = null): ?array
	{
		if ($this->header === null)
		{
			$text = '';
			$detailText = '';
			$imageUrl = null;

			if (!$entity)
			{
				$entity = $this->loadEntity();
			}

			if ($entity && !$entity->isNew())
			{
				if ($this->isCopyMode())
				{
					$typeName = mb_strtoupper(\CCrmOwnerType::ResolveName($entity->getEntityTypeId()));
					$text = Loc::getMessage("M_CRM_ENTITY_DETAILS_COPY_TEXT_{$typeName}");
					if (!$text)
					{
						$text = Loc::getMessage('M_CRM_ENTITY_DETAILS_COPY_TEXT');
					}
				}
				else
				{
					$text = (string)$entity->getHeading();
					$detailText = $this->getHeaderDetailText($entity);
				}

				$logo = null;
				$size = null;

				if ($entity->getEntityTypeId() === \CCrmOwnerType::Contact)
				{
					$logo = $entity->get(Contact::FIELD_NAME_PHOTO);
					$size = ['width' => 200, 'height' => 200];
				}
				elseif ($entity->getEntityTypeId() === \CCrmOwnerType::Company)
				{
					$logo = $entity->get(Company::FIELD_NAME_LOGO);
					$size = ['width' => 300, 'height' => 300];
				}
				elseif (PersonPhoto::isSupported()
					&& \CCrmOwnerType::isPossibleDynamicTypeId($entity->getEntityTypeId()))
				{
					$factory = Container::getInstance()->getFactory($entity->getEntityTypeId());
					$photoField = $factory?->getFieldsCollection()->getField('PHOTO');
					if ($factory instanceof Factory\Dynamic && $photoField !== null
						&& PersonPhoto::isDiskManaged($photoField))
					{
						$result = Container::getInstance()->getRouter()->getPersonPhotoUrls(
							(int)CurrentUser::get()->getId(),
							[['typeId' => $entity->getEntityTypeId(), 'itemId' => $entity->getId()]],
							'preview',
							true,
						);
						$photo = $result->isSuccess() ? ($result->getData()[$entity->getId()] ?? null) : null;
						if (is_array($photo) && ($photo['id'] ?? null) === (int)$entity->get('PHOTO'))
						{
							$imageUrl = $photo['url'];
						}
					}
				}

				if (!empty($logo))
				{
					$imageUrl = \CFile::ResizeImageGet(
						$logo,
						$size,
						BX_RESIZE_IMAGE_EXACT,
						false,
						false,
						true
					);
					$imageUrl = $imageUrl['src'] ?? null;
				}
			}

			$this->header = [
				'text' => $text,
				'detailText' => $detailText,
				'imageUrl' => $imageUrl,
			];
		}

		return $this->header;
	}

	private function getHeaderDetailText(Item $entity): string
	{
		if ($entity->getEntityTypeId() === \CCrmOwnerType::Deal)
		{
			if ($entity->get(Item\Deal::FIELD_NAME_IS_REPEATED_APPROACH))
			{
				return Loc::getMessage('M_CRM_ENTITY_DETAILS_REPEATED_APPROACH_DEAL') ?? '';
			}

			if ($entity->getIsReturnCustomer())
			{
				return Loc::getMessage('M_CRM_ENTITY_DETAILS_REPEATED_DEAL') ?? '';
			}
		}
		elseif ($entity->getEntityTypeId() === \CCrmOwnerType::Lead)
		{
			if ($entity->getIsReturnCustomer())
			{
				return Loc::getMessage('M_CRM_ENTITY_DETAILS_REPEATED_LEAD') ?? '';
			}
		}

		return $this->getFactory()->getEntityDescription();
	}

	public function getEntityTotalAmountAction(Item $entity): array
	{
		/**
		 * @var PaymentDocumentsRepository $repository
		 */
		$repository = ServiceLocator::getInstance()->get('crm.entity.paymentDocumentsRepository');
		$data = $repository->getDocumentsForEntity($entity->getEntityTypeId(), $entity->getId())->getData();

		return [
			'totalAmount' => $data['TOTAL_AMOUNT'] ?? 0,
			'currencyId' => $data['CURRENCY_ID'] ?? '',
		];
	}

	public function getEntityDocumentsAction(Item $entity): array
	{
		/**
		 * @var PaymentDocumentsRepository $repository
		 */
		$repository = ServiceLocator::getInstance()->get('crm.entity.paymentDocumentsRepository');
		$data = $repository->getDocumentsForEntity($entity->getEntityTypeId(), $entity->getId())->getData();

		return [
			'documents' => $data['DOCUMENTS'] ?? [],
			'totalAmount' => $data['TOTAL_AMOUNT'] ?? 0,
			'currencyId' => $data['CURRENCY_ID'] ?? '',
		];
	}

	private function getFloatingMenuItemsSettings(Item $entity, CurrentUser $currentUser): ?array
	{
		$categoryId = $entity->isCategoriesSupported() ? $entity->getCategoryId() : null;
		$entityTypeId = $entity->getEntityTypeId();
		$userId = $currentUser->getId();
		$menuId = MenuIdResolver::getMenuId($entityTypeId, (string)$userId, $categoryId);

		$options = \CUserOptions::GetOption('ui', $menuId, []);
		$settings = $options['settings'] ?? null;
		if (!$settings)
		{
			return null;
		}
		$menuItemsSettings =  Json::decode($settings);

		$preparedMenuItemsSettings = [];
		foreach ($menuItemsSettings as $key => $value)
		{
			$preparedMenuItemsSettings[str_replace($menuId.'_', '', $key)] = [
				'position' => $value['sort'],
				'disabled' => $value['isDisabled'],
				'pinned' => $value['isPinned'],
			];
		}

		return $preparedMenuItemsSettings;
	}

	private function getAhaMoments(Item $entity): array
	{
		if (!$this->needShowAhaMoments($entity))
		{
			return [];
		}

		$ahaMoments = [
			'goToChat' => (GoToChat::getInstance())->canShow(),
		];

		if ($entity->getEntityTypeId() === \CCrmOwnerType::Deal)
		{
			$ahaMoments['yoochecks'] = (Yoochecks::getInstance())->canShow();
		}

		return $ahaMoments;
	}

	private function needShowAhaMoments(Item $entity): bool
	{
		$timeCreated = $entity->getCreatedTime();
		if ($timeCreated)
		{
			$secondsSinceCreation = (new DateTime())->getTimestamp() - $timeCreated->getTimestamp();

			return $secondsSinceCreation > self::AHA_MOMENTS_DELAY_AFTER_CREATION_SECONDS;
		}

		return false;
	}
}
