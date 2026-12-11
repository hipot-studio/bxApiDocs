<?php

namespace Bitrix\Crm\Component\EntityDetails;

use Bitrix\Crm\Attribute\FieldAttributeManager;
use Bitrix\Crm\Category\Entity\Category;
use Bitrix\Crm\Category\PermissionEntityTypeHelper;
use Bitrix\Crm\Component\ComponentError;
use Bitrix\Crm\Component\EntityDetails;
use Bitrix\Crm\Component\EntityDetails\ClientContacts\ClientHeaderPreparer;
use Bitrix\Crm\Component\EntityDetails\ClientContacts\ContactsWindow;
use Bitrix\Crm\Component\EntityDetails\ClientTab\ClientTabBuilder;
use Bitrix\Crm\Component\EntityDetails\Files\CopyFilesOnItemClone;
use Bitrix\Crm\Controller\Entity;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Entity\EntityEditorOptionBuilder;
use Bitrix\Crm\EO_Status;
use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\SettingsHub;
use Bitrix\Crm\Field;
use Bitrix\Crm\Format\Money;
use Bitrix\Crm\Integration;
use Bitrix\Crm\Integration\Analytics\Builder;
use Bitrix\Crm\Integration\Analytics\KanbanCreateOrigin;
use Bitrix\Crm\Integration\DocumentGeneratorManager;
use Bitrix\Crm\Integration\IntranetManager;
use Bitrix\Crm\Integration\UI\EntityEditor\DefaultEntityConfig\DynamicDefaultEntityConfig;
use Bitrix\Crm\Integration\UI\EntityEditor\SupportsEditorProvider;
use Bitrix\Crm\Integration\UI\RichTextFile\FieldConfigurator as RichTextFileFieldConfigurator;
use Bitrix\Crm\Integrity\DuplicateControl;
use Bitrix\Crm\Integrity\DynamicDuplicateSearch;
use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\MessageSender\Channel\ChannelRepository;
use Bitrix\Crm\Multifield;
use Bitrix\Crm\PhaseSemantics;
use Bitrix\Crm\Product\Url\ProductBuilder;
use Bitrix\Crm\Recurring\Entity\Dynamic;
use Bitrix\Crm\Recurring\RecurringFieldEditorAdapter;
use Bitrix\Crm\Relation;
use Bitrix\Crm\RelationIdentifier;
use Bitrix\Crm\Requisite\EntityLink;
use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Crm\Security\StagePermissions;
use Bitrix\Crm\Service\ClientRecentCategoryResolver;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\EditorAdapter;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\UserPermissions\ConfigurationCallSite;
use Bitrix\Crm\Service\UserPermissions\ConfigurationScope;
use Bitrix\Crm\Service\UserPermissions\Event;
use Bitrix\Crm\Service\Operation;
use Bitrix\Crm\Service\ParentFieldManager;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\SystemField\CompositeFieldRegistry;
use Bitrix\Crm\V2\Internal\Service\SystemField\HiddenRequiredFieldGuard;
use Bitrix\Crm\V2\Internal\Service\SystemField\SurfaceAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Fileman\UserField\Types\AddressType;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Engine\Response\Json;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ObjectException;
use Bitrix\Main\Request;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserField\Dispatcher;
use Bitrix\Main\UserField\Types\DateTimeType;
use Bitrix\Main\UserField\Types\DoubleType;
use Bitrix\Main\Web\Uri;
use Bitrix\UI\Buttons;
use Bitrix\UI\Buttons\JsCode;
use Bitrix\UI\Toolbar\ButtonLocation;
use CCrmComponentHelper;
use CCrmOwnerType;
use CLists;
use CUtil;

abstract class FactoryBased extends BaseComponent implements Controllerable, SupportsEditorProvider
{
	use Traits\EditorInitialMode;
	use Traits\InitializeAdditionalFieldsData;
	use Traits\InitializeExternalContextId;

	public const TAB_NAME_EVENT = 'tab_event';
	public const TAB_NAME_PRODUCTS = 'tab_products';
	public const TAB_NAME_TREE = 'tab_tree';
	public const TAB_NAME_BIZPROC = 'tab_bizproc';
	public const TAB_NAME_AUTOMATION = 'tab_automation';
	public const TAB_NAME_ORDERS = 'tab_order';
	public const TAB_LISTS_PREFIX = 'tab_lists_';

	protected const MAX_ENTITIES_IN_TAB = 20;

	private const CATEGORY_SELECTOR_CONTAINER_ID = 'crm-details-category-changer-container';

	/** @var Factory */
	protected $factory;
	/** @var Item */
	protected $item;
	protected ?Item $copiedItemFrom = null;
	protected $operation;
	/** @var Category */
	protected $category;
	protected $categoryId;
	/** @var EO_Status */
	protected $stage;
	/** @var EditorAdapter */
	protected $editorAdapter;
	protected $context;
	protected $parentIdentifiers;
	protected $isReadOnly;

	private bool $isSearchHistoryEnabled = true;

	/** @var string[]|null Memo of {@see getUnavailableSystemFieldNames()} for this request. */
	private ?array $unavailableSystemFieldNames = null;
	private bool $isContactsWindowMode = false;
	private bool $isOpenedAsPage = false;
	private bool $isContactsWindowMarkerGiven = false;
	private mixed $contactsWindowMarker = null;

	//@codingStandardsIgnoreStart
	public function onPrepareComponentParams($arParams): array
	{
		$arParams['ENTITY_TYPE_ID'] = (int)($arParams['ENTITY_TYPE_ID'] ?? CCrmOwnerType::Undefined);
		$arParams['ENTITY_ID'] = (int)($arParams['ENTITY_ID'] ?? 0);

		$this->fillParameterFromRequest('categoryId', $arParams);
		$this->fillParameterFromRequest('parentId', $arParams);
		$this->fillParameterFromRequest('parentTypeId', $arParams);

		// the parameters of the page are prepared here before executeComponent(), see resolveContactsWindowMode()
		$this->isOpenedAsPage = true;

		return parent::onPrepareComponentParams($arParams);
	}

	public function initializeParams(array $params): void
	{
		$mergedParams = array_merge($this->arParams, $params);
		$this->arParams = $this->onPrepareComponentParams($mergedParams);
		// the editor data of the card for another consumer (the editor provider), not the page
		$this->isOpenedAsPage = false;

		if (isset($this->arParams['CATEGORY_ID']) && is_numeric($this->arParams['CATEGORY_ID']))
		{
			$this->setCategoryId((int)$this->arParams['CATEGORY_ID']);
		}

		if (!empty($this->arParams['ENABLE_SEARCH_HISTORY']))
		{
			$this->enableSearchHistory($this->arParams['ENABLE_SEARCH_HISTORY'] === 'Y');
		}
	}

	public function setEntityTypeID(int $id): void
	{
		$this->arParams['ENTITY_TYPE_ID'] = $id;
	}

	public function getEntityTypeID(): int
	{
		return (int)($this->arParams['ENTITY_TYPE_ID'] ?? CCrmOwnerType::Undefined);
	}

	public function setEntityID($entityID): void
	{
		$this->entityID = $entityID;
		$this->arParams['ENTITY_ID'] = $entityID;

		$this->userFields = null;
		$this->userFieldInfos = null;
	}
	//@codingStandardsIgnoreEnd

	public function enableSearchHistory($enable): void
	{
		$this->isSearchHistoryEnabled = (bool)$enable;
	}

	public function init(): void
	{
		parent::init();
		$this->initializeExternalContextId();
		Loc::loadMessages(__FILE__);
		if($this->getErrors())
		{
			return;
		}

		$entityTypeId = $this->getEntityTypeID();
		if($entityTypeId > 0)
		{
			$this->factory = Container::getInstance()->getFactory($entityTypeId);
		}
		if(!$this->factory)
		{
			$this->addError(ComponentError::ENTITY_NOT_FOUND);
			return;
		}

		$this->entityTypeId = $entityTypeId;
		//@codingStandardsIgnoreStart
		$id = (int) ($this->arParams['ENTITY_ID'] ?? 0);
		//@codingStandardsIgnoreEnd

		$this->isContactsWindowMode = $this->resolveContactsWindowMode($id);

		if( ($id <= 0) || ($this->isCopyMode()) )
		{
			$this->item = $this->factory->createItem();

			$this->fillParentFields();
		}
		else
		{
			$this->item = $this->factory->getItems([
				'select' => $this->getSelect(),
				'filter' => ['=ID' => $id],
			])[0] ?? null;

			if (!$this->item)
			{
				$this->errorCollection[] = new Error(Loc::getMessage('CRM_TYPE_ITEM_NOT_FOUND'));

				return;
			}
		}

		$this->entityID = $this->item->getId();

		if($this->factory->isCategoriesSupported())
		{
			if($this->item->isNew())
			{
				//@codingStandardsIgnoreStart
				$categoryId = $this->arParams['categoryId'] ?? $this->categoryId;
				//@codingStandardsIgnoreEnd

				if($categoryId > 0)
				{
					$this->category = $this->factory->getCategory($categoryId);
					if(!$this->category)
					{
						$this->errorCollection[] = new Error(Loc::getMessage('CRM_TYPE_CATEGORY_NOT_FOUND_ERROR'));
						return;
					}
				}
				else
				{
					$this->category = $this->findBestCategoryAvailableForAdding();
					if(!$this->category)
					{
						$this->errorCollection[] = new Error(Loc::getMessage('CRM_COMMON_ERROR_ACCESS_DENIED'));
						return;
					}
				}

				$this->item->setCategoryId($this->category->getId());
			}
			else
			{
				$this->category = $this->factory->getCategory($this->item->getCategoryId());
				if(!$this->category)
				{
					$this->errorCollection[] = new Error(Loc::getMessage('CRM_TYPE_CATEGORY_NOT_FOUND_ERROR'));
					return;
				}
			}
		}

		$categoryId = $this->category ? $this->category->getId() : 0;
		$this->setCategoryId($categoryId);

		if(!$this->tryToDetectMode())
		{
			return;
		}

		if ($this->isCopyMode())
		{
			$this->isContactsWindowMode = false;
		}

		if($this->factory->isStagesSupported() && $this->item->isNew())
		{
			$this->factory->setStartStageIdPermittedForUser($this->item);
		}

		$userFieldEntityID = $this->getUserFieldEntityID();
		if($userFieldEntityID !== '')
		{
			$this->userType = new \CCrmUserType(Application::getUserTypeManager(), $userFieldEntityID);
			$this->userFieldDispatcher = Dispatcher::instance();
		}

		if ($id <= 0)
		{
			$this->fillItemFromRequest();
		}

		$this->editorAdapter = $this->factory->getEditorAdapter();
	}

	/**
	 * The window of the block "Client" (ContactsWindow): the opening of the page decides by the "Contacts" tab,
	 * a save and a reload of the page - by the marker the page sends back, whatever the flag is at that moment.
	 * The other consumers of init() (the quick editor of the kanban, the editor provider) know nothing about
	 * the window and save the contacts they got: they get all the contacts, as without the window.
	 */
	private function resolveContactsWindowMode(int $id): bool
	{
		if (!$this->factory->isClientEnabled() || $this->isCopyRequested())
		{
			return false;
		}

		if ($this->isContactsWindowMarkerGiven)
		{
			return ContactsWindow::isModeRequested($this->getEntityTypeID(), $id, $this->contactsWindowMarker);
		}

		return $this->isOpenedAsPage
			&& (new ClientTabBuilder())->isContactsTabActive($this->getEntityTypeID(), $id, $id <= 0)
		;
	}

	/**
	 * The mode of the component is detected after the item is read: a copy is recognized by its request here.
	 */
	private function isCopyRequested(): bool
	{
		//@codingStandardsIgnoreStart
		return $this->isCopyMode()
			|| (int)($this->arParams['COMPONENT_MODE'] ?? 0) === ComponentMode::COPING
			|| $this->getRequestParamOrDefault('copy', '') !== ''
		;
		//@codingStandardsIgnoreEnd
	}

	private function acceptContactsWindowMarker(mixed $marker): void
	{
		$this->isContactsWindowMarkerGiven = true;
		$this->contactsWindowMarker = $marker;
	}

	private function findBestCategoryAvailableForAdding(): ?Category
	{
		$permittedCategories = Container::getInstance()->getUserPermissions()->category()->filterAvailableForAddingCategories(
			$this->factory->getCategories(),
		);
		if (empty($permittedCategories))
		{
			return null;
		}

		foreach ($permittedCategories as $category)
		{
			if ($category->getIsDefault())
			{
				return $category;
			}
		}

		return current($permittedCategories);
	}

	public function setCategoryId(int $categoryId): void
	{
		$this->categoryId = $categoryId;
	}

	protected function getFileHandlerUrl()
	{
		return Container::getInstance()->getRouter()->getFileUrlTemplate($this->getEntityTypeID());
	}

	public function initializeEditorAdapter(): void
	{
		if ($this->editorAdapter->hasData())
		{
			return;
		}

		$this->editorAdapter->enableSearchHistory($this->isSearchHistoryEnabled);
		$this->editorAdapter->setContext($this->getEditorContext());
		$this->editorAdapter->processByItem(
			$this->item,
			$this->factory->getStages($this->categoryId),
			[
				'mode' => $this->mode,
				'componentName' => $this->getComponentName(),
				'isPageTitleEditable' => $this->isPageTitleEditable(),
				'fileHandlerUrl' => $this->getFileHandlerUrl(),
				'entitySelectorContext' => $this->getEntitySelectorContext(),
				'conversionWizard' => $this->getConversionWizard(),
				'richTextFileFormIdentity' => $this->getEditorGuid(),
				'richTextFileUserId' => $this->userID,
			]
		);
		if (
			CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId)
			&& $this->factory->isMultiFieldsEnabled()
			&& !$this->item->isNew()
			&& !$this->isCopyMode()
		)
		{
			$this->editorAdapter->addEntityData(
				'MULTIFIELD_DATA',
				(new ClientHeaderPreparer())->prepareSmartProcess($this->item),
			);
		}
	}

	protected function tryToDetectMode(): bool
	{
		if (!empty($this->mode))
		{
			return true;
		}
		//@codingStandardsIgnoreStart
		if (!empty($this->arParams['COMPONENT_MODE']))
		{
			$this->mode = $this->arParams['COMPONENT_MODE'];

			return true;
		}
		//@codingStandardsIgnoreEnd

		return parent::tryToDetectMode();
	}

	protected function getSelect(): array
	{
		$select = ['*'];

		if ($this->factory->isLinkWithProductsEnabled())
		{
			$select[] = Item::FIELD_NAME_PRODUCTS;
		}

		// in the mode of the window the entities of the contacts are not needed: the bindings are read anyway
		if ($this->factory->isClientEnabled() && !$this->isContactsWindowMode)
		{
			$select[] = Item::FIELD_NAME_CONTACTS;
		}

		if ($this->factory->isObserversEnabled())
		{
			$select[] = Item::FIELD_NAME_OBSERVERS;
		}

		return $select;
	}

	//@codingStandardsIgnoreStart
	protected function executeBaseLogic(): void
	{
		$this->getApplication()->SetTitle(htmlspecialcharsbx($this->getTitle()));

		$this->initializeEditorAdapter();

		$this->arResult['entityDetailsParams'] = $this->getEntityDetailsParams();
		$this->arResult['activityEditorParams'] = $this->getActivityEditorConfig();
		$this->arResult['jsParams'] = $this->getJsParams();

		if ($this->factory->isStagesEnabled())
		{
			$stageFlow = $this->getStageFlowJsParams();
			if (!empty($stageFlow['stages']))
			{
				$this->arResult['jsParams']['stages'] = $stageFlow['stages'];
			}
			$this->arResult['jsParams']['currentStageId'] = $stageFlow['currentStageId'];
		}

		$this->arResult['jsParams']['item'] = $this->getItemJsonWithoutUnavailableSystemFields();

		if (!$this->item->isNew())
		{
			if (\Bitrix\Crm\Settings\HistorySettings::getCurrent()->isViewEventEnabled())
			{
				$trackedObject = $this->factory->getTrackedObject($this->item);
				Container::getInstance()->getEventHistory()->registerView($trackedObject);
			}

			$this->arResult['jsParams']['pullTag'] = Container::getInstance()->getPullManager()->subscribeOnItemUpdate(
				$this->getEntityTypeID(),
				$this->item->getId()
			);
		}
	}
	//@codingStandardsIgnoreEnd

	protected function checkIfEntityExists(): bool
	{
		return $this->item->getId() === $this->entityID;
	}

	protected function getTitle(): string
	{
		if($this->item->isNew())
		{
			return Loc::getMessage('CRM_COMPONENT_FACTORYBASED_NEW_ITEM_TITLE', [
				'#ENTITY_NAME#' => $this->factory->getEntityDescription(),
			]);
		}

		return $this->item->getHeading() ?? '';
	}

	protected function isPageTitleEditable(): bool
	{
		return !$this->factory->isPersonEnabled() && $this->isEditMode();
	}

	protected function getEntityName(): string
	{
		return CCrmOwnerType::ResolveName($this->getEntityTypeID());
	}

	protected function getGuid(): string
	{
		$categoryId = 0;
		if ($this->categoryId > 0)
		{
			$categoryId = $this->categoryId;
		}
		elseif (
			isset($this->arParams['categoryId'])
			&& is_numeric($this->arParams['categoryId'])
			&& $this->arParams['categoryId'] > 0
		)
		{
			$categoryId = $this->arParams['categoryId'];
		}

		return (new EntityEditorOptionBuilder($this->entityTypeId))
			->setCategoryId($categoryId)
			->build();
	}

	protected function getJsParams(): array
	{
		$params = [
			'entityTypeId' => $this->getEntityTypeID(),
			'entityTypeName' => $this->factory->getEntityName(),
			'entityTypeCaption' => $this->factory->getEntityDescription(),
			'id' => $this->item->getId(),
			'messages' => $this->getJsMessages(),
			'signedParameters' => $this->getSignedParameters(),
			'editorContext' => $this->getEditorContext(),
			'serviceUrl' => $this->getServiceUrl(),
			'userFieldCreateUrl' => Container::getInstance()->getRouter()->getUserFieldDetailUrl(
				$this->getEntityTypeID(),
				0
			),
			'editorGuid' => $this->getEditorGuid(),
			'isStageFlowActive' => !$this->isReadOnly(),
			'analytics' => $this->getExtras()['ANALYTICS'] ?? [],
		];

		if ($this->factory->isCategoriesEnabled())
		{
			$params['categoryId'] = $this->categoryId;
			$params['categories'] = $this->getCategoriesJsParams();
			$params['categorySelectorTarget'] = '#' . self::CATEGORY_SELECTOR_CONTAINER_ID;
		}

		if (\Bitrix\Crm\Automation\Factory::isBizprocDesignerEnabled($this->item->getEntityTypeId()))
		{
			$starterConfig = $this->getBizprocStarterConfig();
			if ($starterConfig)
			{
				$params['bizprocStarterConfig'] = $starterConfig;
			}
		}

		if (\Bitrix\Crm\Automation\Factory::isAutomationAvailable($this->item->getEntityTypeId()))
		{
			$categoryId = $this->factory->isCategoriesEnabled() ? $this->item->getCategoryId() : 0;
			$checkAutomationTourGuideData = \CCrmBizProcHelper::getHowCheckAutomationTourGuideData(
				$this->item->getEntityTypeId(),
				$categoryId,
				$this->userID
			);
			if ($checkAutomationTourGuideData)
			{
				$params['automationCheckAutomationTourGuideData'] = [
					'options' => $checkAutomationTourGuideData,
				];
			}
		}

		if (!$this->item->isNew())
		{
			$params['receiversJSONString'] = \Bitrix\Main\Web\Json::encode(
				CCrmComponentHelper::filterClosedMultifieldReceivers(
					ChannelRepository::createWithPermissions(ItemIdentifier::createByItem($this->item))->getToList(),
				),
			);
		}

		return $params;
	}

	// the same stage flow and funnels the page gives ItemDetailsComponent
	public function getCardViewStagesData(): array
	{
		$stageFlow = $this->factory->isStagesEnabled()
			? $this->getStageFlowJsParams()
			: ['stages' => [], 'currentStageId' => null]
		;

		return [
			'kind' => 'stageflow',
			'categoryId' => $this->categoryId,
			'categories' => $this->factory->isCategoriesEnabled() ? $this->getCategoriesJsParams() : [],
			'stages' => $stageFlow['stages'],
			'currentStageId' => $stageFlow['currentStageId'],
			'isStageFlowActive' => !$this->isReadOnly(),
		];
	}

	private function getStageFlowJsParams(): array
	{
		$converter = Container::getInstance()->getStageConverter();
		$stages = $this->factory->getStages($this->categoryId);
		$stagePermissions = new StagePermissions(
			$this->getEntityTypeID(),
			$this->categoryId === 0 ? null : $this->categoryId,
		);

		$stageId = $this->item->getStageId();
		$currentStage = null;

		$allowMoveToAnyStage = Container::getInstance()->getUserPermissions()->item()
			->canChangeStageToAny($this->item->getEntityTypeId())
		;

		$jsParamStages = [];
		foreach($stages as $stage)
		{
			if(!$currentStage)
			{
				$currentStage = $stage;
			}
			if($stage->getStatusId() === $stageId)
			{
				$currentStage = $stage;
			}

			$jsParamStage = $converter->toJson($stage);
			$jsParamStage['stagesToMove'] = $stagePermissions->getPermissionsByStatusId($stage->getStatusId());
			$jsParamStage['allowMoveToAnyStage'] = $allowMoveToAnyStage;

			$jsParamStages[] = $jsParamStage;
		}

		return [
			'stages' => $jsParamStages,
			'currentStageId' => $currentStage ? $currentStage->getId() : null,
		];
	}

	private function getCategoriesJsParams(): array
	{
		$currentCategoryId = $this->categoryId;
		$isExistingItem = $this->item && $this->item->getId() > 0;
		$canChangeCategory = !$isExistingItem
			|| $this->userPermissionsService->item()->canUpdateItem($this->item)
		;

		if ($canChangeCategory)
		{
			$categories = $this->userPermissionsService->category()->filterAvailableForAddingCategoriesWithCurrent(
				$this->factory->getCategories(),
				$currentCategoryId,
			);
		}
		else
		{
			$currentCategory = $this->factory->getCategory($currentCategoryId);
			$categories = $currentCategory ? [$currentCategory] : [];
		}

		return array_map(fn(Category $category) => $category->jsonSerialize(), $categories);
	}

	protected function getJsMessages(): array
	{
		return [
			'deleteItemTitle' => Loc::getMessage('CRM_TYPE_ITEM_DELETE_CONFIRMATION_TITLE'),
			'deleteItemMessage' => Loc::getMessage('CRM_TYPE_ITEM_DELETE_CONFIRMATION_MESSAGE'),
			'crmTimelineHistoryStub' => $this->getTimelineHistoryStubMessage(),
			'partialEditorTitle' => Loc::getMessage('CRM_TYPE_ITEM_PARTIAL_EDITOR_TITLE'),
			'onCreateUserFieldAddMessage' => Loc::getMessage('CRM_TYPE_ITEM_SAVE_EDITOR_AND_RELOAD'),
			'stageLoadingMessage' => Loc::getMessage('CRM_STAGE_UPDATE_LOADING_NOTIFICATION_MESSAGE'),
		];
	}

	//@codingStandardsIgnoreStart
	protected function getTimelineHistoryStubMessage(): ?string
	{
		return $this->arParams['CRM_TIMELINE_HISTORY_STUB_MESSAGE']
			?? Loc::getMessage('CRM_COMPONENT_FACTORYBASED_TIMELINE_HISTORY_STUB');
	}
	//@codingStandardsIgnoreEnd

	protected function getEntityInfo(): array
	{
		$itemId = $this->item->getId();
		$entityTypeID = $this->getEntityTypeID();

		return [
			'ENTITY_ID' => $itemId,
			'ENTITY_TYPE_ID' => $entityTypeID,
			'ENTITY_TYPE_NAME' => $this->factory->getEntityName(),
			'TITLE' => $this->getTitle(),
			'SHOW_URL' => Container::getInstance()->getRouter()->getItemDetailUrl($entityTypeID, $itemId),
		];
	}

	protected function getExtras(): array
	{
		return [
			'CATEGORY_ID' => $this->categoryId,
		];
	}

	protected function setBizprocStarterConfig()
	{
		if (\Bitrix\Crm\Automation\Factory::isBizprocDesignerEnabled($this->item->getEntityTypeId()))
		{
			$this->arResult['bizprocStarterConfig'] = $this->getBizprocStarterConfig();
		}
	}

	protected function getEntityDetailsParams(): array
	{
		$entityId = $this->item->getId();
		if ($this->isCopyMode())
		{
			$entityId = 0;
		}

		return [
			'ENTITY_TYPE_ID' => $this->getEntityTypeID(),
			'ENTITY_ID' => $entityId,
			'GUID' => $this->getGuid(),
			'ENTITY_INFO' => $this->getEntityInfo(),
			'EXTRAS' => $this->getExtras(),
			'READ_ONLY' => $this->isReadOnly(),
			'TABS' => $this->getTabs(),
			'EDITOR' => $this->getEditorConfig(),
			'TIMELINE' => $this->getTimelineConfig(),
			'ACTIVITY_EDITOR_ID' => $this->getActivityEditorId(),
			'MESSAGES' => $this->getEntityEditorMessages(),
		];
	}

	/**
	 * @return string[]
	 */
	protected function getEntityEditorMessages(): array
	{
		return [
			'COPY_PAGE_URL' => Loc::getMessage('CRM_COMPONENT_FACTORYBASED_COPY_PAGE_URL'),
			'PAGE_URL_COPIED' => Loc::getMessage('CRM_COMPONENT_FACTORYBASED_PAGE_URL_COPIED'),
			'MANUAL_OPPORTUNITY_CHANGE_MODE_TITLE' => Loc::getMessage('CRM_COMPONENT_FACTORYBASED_MANUAL_OPPORTUNITY_CHANGE_MODE_TITLE'),
			'MANUAL_OPPORTUNITY_CHANGE_MODE_TEXT' => Loc::getMessage('CRM_COMPONENT_FACTORYBASED_MANUAL_OPPORTUNITY_CHANGE_MODE_TEXT'),
		];
	}

	protected function isReadOnly(): bool
	{
		if ($this->isReadOnly === null)
		{
			if ($this->item->isNew())
			{
				$this->isReadOnly = !Container::getInstance()->getUserPermissions()->item()->canAddItem($this->item);
			}
			else
			{
				$this->isReadOnly = !Container::getInstance()->getUserPermissions()->item()->canUpdateItem($this->item);
			}
		}

		return $this->isReadOnly;
	}

	public function isRecurringItem(): bool
	{
		return $this->factory->isRecurringEnabled() && $this->item->getIsRecurring();
	}

	protected function getDefaultTabInfoByCode(string $tabCode): ?array
	{
		$toolsManager = \Bitrix\Crm\Service\Container::getInstance()->getIntranetToolsManager();

		if($tabCode === static::TAB_NAME_EVENT)
		{
			$entityTypeId = $this->factory->getEntityTypeId();
			$userPermissions = Container::getInstance()->getUserPermissions();
			$automatedSolutionId = $this->getAutomatedSolutionIdByEntityTypeId($entityTypeId);

			if ($automatedSolutionId !== null)
			{
				if (!$userPermissions->automatedSolutionEvent()->canRead($automatedSolutionId))
				{
					return null;
				}
			}
			elseif (Event::isEntityTypeWithEventPermission($entityTypeId))
			{
				if (!$userPermissions->event()->canRead())
				{
					return null;
				}
			}

			$entityName = $this->factory->getEntityName();
			$entityId = $this->item->getId();

			$tabParams = [
				'id' => static::TAB_NAME_EVENT,
				'name' => Loc::getMessage('CRM_TYPE_ITEM_DETAILS_TAB_HISTORY'),
			];

			if ($this->item->isNew())
			{
				$tabParams['enabled'] = false;
			}
			else
			{
				if (!RestrictionManager::isHistoryViewPermitted())
				{
					$tabParams['tariffLock']  = RestrictionManager::getHistoryViewRestriction()->prepareInfoHelperScript();
				}
				else
				{
					$tabParams['loader'] = [
						'serviceUrl' =>
							'/bitrix/components/bitrix/crm.event.view/lazyload.ajax.php?&site='
							. SITE_ID . '&' . bitrix_sessid_get()
						,
						'componentData' => [
							'template' => '',
							'contextId' => $entityName."_{$entityId}_EVENT",
							'signedParameters' => \CCrmInstantEditorHelper::signComponentParams([
								'AJAX_OPTION_ADDITIONAL' => $entityName."_{$entityId}_EVENT",
								'ENTITY_TYPE' => $entityName,
								'ENTITY_ID' => $entityId,
								'TAB_ID' => static::TAB_NAME_EVENT,
								'INTERNAL' => 'Y',
								'SHOW_INTERNAL_FILTER' => 'Y',
								'PRESERVE_HISTORY' => true,
							], 'crm.event.view')
						],
					];
				}
			}

			return $tabParams;
		}
		if ($tabCode === static::TAB_NAME_PRODUCTS)
		{
			return [
				'id' => static::TAB_NAME_PRODUCTS,
				'name' => Loc::getMessage('CRM_COMMON_PRODUCTS'),
				'html' => $this->getProductsTabHtml(),
			];
		}
		if($tabCode === static::TAB_NAME_TREE)
		{
			return [
				'id' => static::TAB_NAME_TREE,
				'name' => Loc::getMessage('CRM_TYPE_ITEM_DETAILS_TAB_TREE'),
				'loader' => [
					'serviceUrl' => '/bitrix/components/bitrix/crm.entity.tree/lazyload.ajax.php?&site='.SITE_ID.'&'.bitrix_sessid_get(),
					'componentData' => [
						'template' => '.default',
						'signedParameters' => \CCrmInstantEditorHelper::signComponentParams([
							'ENTITY_ID' => $this->getEntityID(),
							'ENTITY_TYPE_NAME' => $this->getEntityName(),
						], 'crm.entity.tree')
					]
				],
				'enabled' => !$this->item->isNew(),
			];
		}
		if ($tabCode === static::TAB_NAME_BIZPROC)
		{
			if (!$toolsManager->checkBizprocAvailability())
			{
				return [
					'id' => static::TAB_NAME_BIZPROC,
					'name' => Loc::getMessage('CRM_TYPE_ITEM_DETAILS_TAB_BIZPROC'),
					'enabled' => !$this->item->isNew(),
					'availabilityLock' => \Bitrix\Crm\Restriction\AvailabilityManager::getInstance()
						->getBizprocAvailabilityLock()
					,
				];
			}

			return [
				'id' => static::TAB_NAME_BIZPROC,
				'name' => Loc::getMessage('CRM_TYPE_ITEM_DETAILS_TAB_BIZPROC'),
				'loader' => [
					'serviceUrl' => '/bitrix/components/bitrix/bizproc.document/lazyload.ajax.php?&site='.SITE_ID.'&'.bitrix_sessid_get(),
					'componentData' => [
						'template' => 'frame',
						'params' => [
							'MODULE_ID' => 'crm',
							'ENTITY' => \CCrmBizProcHelper::ResolveDocumentName($this->item->getEntityTypeId()),
							'DOCUMENT_TYPE' => $this->factory->getEntityName(),
							'DOCUMENT_ID' => $this->factory->getEntityName() . '_' . $this->item->getId(),
						]
					]
				],
				'enabled' => !$this->item->isNew(),
			];
		}
		if ($tabCode === static::TAB_NAME_AUTOMATION)
		{
			$availabilityLock = null;
			$robotsUrl = null;
			if (!$toolsManager->checkRobotsAvailability())
			{
				$availabilityLock = \Bitrix\Crm\Restriction\AvailabilityManager::getInstance()
					->getRobotsAvailabilityLock()
				;
			}
			else
			{
				$robotsUrl = Container::getInstance()->getRouter()
					->getAutomationUrl($this->factory->getEntityTypeId(), $this->item->getCategoryId())
					->addParams(['id' => $this->item->getId()]);
			}

			return [
				'id' => static::TAB_NAME_AUTOMATION,
				'name' => Loc::getMessage('CRM_TYPE_ITEM_DETAILS_TAB_AUTOMATION'),
				'url' => $robotsUrl,
				'enabled' => !$this->item->isNew(),
				'availabilityLock' => $availabilityLock,
			];
		}
		if ($tabCode === static::TAB_NAME_ORDERS)
		{
			return [
				'id' => static::TAB_NAME_ORDERS,
				'name' => CCrmOwnerType::GetCategoryCaption(CCrmOwnerType::Order),
				'loader' => [
					'serviceUrl' => '/bitrix/components/bitrix/crm.order.list/lazyload.ajax.php?&site='.SITE_ID.'&'.bitrix_sessid_get(),
					'componentData' => [
						'template' => '',
						'signedParameters' => \CCrmInstantEditorHelper::signComponentParams([
							'INTERNAL_FILTER' => [
								'ASSOCIATED_ENTITY_ID' => $this->item->getId(),
								'ASSOCIATED_ENTITY_TYPE_ID' => $this->factory->getEntityTypeId(),
							],
							'SUM_PAID_CURRENCY' => \Bitrix\Crm\Currency::getBaseCurrencyId(),
							'GRID_ID_SUFFIX' => $this->getGuid(),
							'TAB_ID' => static::TAB_NAME_ORDERS,
							'PRESERVE_HISTORY' => true,
							'BUILDER_CONTEXT' => ProductBuilder::TYPE_ID,
							'ANALYTICS' => [
								// we dont know where from this component was opened from - it could be anywhere on portal
								'c_section' => \Bitrix\Crm\Integration\Analytics\Dictionary::getAnalyticsEntityType($this->factory->getEntityTypeId()) . '_section',
								'c_sub_section' => Integration\Analytics\Dictionary::SUB_SECTION_DETAILS,
							],
						], 'crm.order.list')
					]
				],
				'enabled' => !$this->item->isNew(),
			];
		}

		return [];
	}

	/**
	 * Returns id of the automated solution the entity type belongs to, or null if it belongs to none.
	 *
	 * Type::getCustomSectionId() holds an automated solution id despite its legacy name, and "no automated solution"
	 * is stored both as NULL and as 0: portals kept the 0 written by crm.type.update before e18cdcd60158.
	 */
	protected function getAutomatedSolutionIdByEntityTypeId(int $entityTypeId): ?int
	{
		$type = Container::getInstance()->getTypeByEntityTypeId($entityTypeId);
		$automatedSolutionId = (int)($type?->getCustomSectionId() ?? 0);
		if ($automatedSolutionId <= 0)
		{
			return null;
		}

		$automatedSolution = Container::getInstance()
			->getAutomatedSolutionManager()
			->getAutomatedSolution($automatedSolutionId)
		;

		return $automatedSolution ? $automatedSolutionId : null;
	}

	protected function getTabs(): array
	{
		$tabs = [];

		$tabCodes = $this->getTabCodes();
		foreach($tabCodes as $code => $params)
		{
			$data = $this->getDefaultTabInfoByCode($code);
			if(is_array($data))
			{
				$tabs[] = array_merge($data, $params);
			}
		}

		if ($this->factory->isClientEnabled())
		{
			$clientTab = (new ClientTabBuilder())->build(
				$this->getEntityTypeID(),
				(int)$this->getEntityID(),
				$this->item->isNew() || $this->isCopyMode(),
			);
			if ($clientTab !== null)
			{
				$tabs = ClientTabBuilder::insert($tabs, $clientTab);
			}
		}

		$relationManager = Container::getInstance()->getRelationManager();
		$relationTabs = $relationManager->getRelationTabsForDynamicChildren(
			$this->getEntityTypeID(),
			$this->getEntityID(),
			$this->item->isNew()
		);

		return array_merge($tabs, $relationTabs, $this->getAttachedListTabs());
	}

	protected function getTabCodes(): array
	{
		$tabs = [];
		if ($this->factory->isLinkWithProductsEnabled())
		{
			$tabs[static::TAB_NAME_PRODUCTS] = [];
		}

		$tabs[static::TAB_NAME_EVENT] = [];

		if (
			\CCrmBizProcHelper::needShowBPTab()
			&& \Bitrix\Crm\Automation\Factory::isBizprocDesignerEnabled($this->factory->getEntityTypeId())
		)
		{
			$tabs[static::TAB_NAME_BIZPROC] = [];
		}
		if ($this->factory->isAutomationEnabled())
		{
			$tabs[static::TAB_NAME_AUTOMATION] = [];
		}

		$tabs[static::TAB_NAME_TREE] = [];

		$relation = Container::getInstance()->getRelationManager()->getRelation(new RelationIdentifier(
			$this->factory->getEntityTypeId(),
			CCrmOwnerType::Order
		));
		if ($relation && $relation->isChildrenListEnabled())
		{
			$tabs[static::TAB_NAME_ORDERS] = [];
		}

		return $tabs;
	}

	protected function getProductsTabHtml(): string
	{
		$router = Container::getInstance()->getRouter();
		$userPermissions = Container::getInstance()->getUserPermissions();

		ob_start();

		$locationId = $this->getLocationIdOfTheProducts();
		$personTypeId = $this->getPersonTypeIdOfTheProducts();

		$this->getApplication()->includeComponent(
			'bitrix:crm.entity.product.list',
			'.default',
			[
				'INTERNAL_FILTER' => [
					'OWNER_ID' => $this->getEntityID(),
					'OWNER_TYPE' => $this->getEntityTypeID(),
				],
				'PATH_TO_ENTITY_PRODUCT_LIST' => ProductList::getComponentUrl(
					['site' => $this->getSiteId()],
					bitrix_sessid_get()
				),
				'ACTION_URL' => ProductList::getLoaderUrl(
					['site' => $this->getSiteId()],
					bitrix_sessid_get()
				),
				'ENTITY_ID' => $this->getEntityID(),
				'ENTITY_TYPE_NAME' => $this->getEntityName(),
				'ENTITY_TITLE' =>
					$this->item->isNew()
						? $this->getTitle()
						: $this->item->getTitlePlaceholder()
				,
				'CUSTOM_SITE_ID' => $this->getSiteId(),
				'CUSTOM_LANGUAGE_ID' => $this->getLanguageId(),
				'ALLOW_EDIT' => $this->isReadOnly() ? 'N' : 'Y',
				'ALLOW_ADD_PRODUCT' => $this->isReadOnly() ? 'N' : 'Y',
				// 'ALLOW_CREATE_NEW_PRODUCT' => (!$this->arResult['READ_ONLY'] ? 'Y' : 'N'),
				'ID' => $this->getProductEditorId(),
				'PREFIX' => $this->getProductEditorId(),
				'FORM_ID' => '',
				'PERMISSION_TYPE' => $this->isReadOnly() ? 'READ' : 'WRITE',
				'PERMISSION_ENTITY_TYPE' => (new PermissionEntityTypeHelper($this->getEntityTypeID()))
					->getPermissionEntityTypeForCategory($this->categoryId),
				'PERSON_TYPE_ID' => $personTypeId,
				'CURRENCY_ID' => $this->item->getCurrencyId(),
				'ALLOW_LD_TAX' => Container::getInstance()->getAccounting()->isTaxMode() ? 'Y' : 'N',
				'LOCATION_ID' => $locationId,
				'CLIENT_SELECTOR_ID' => '', //TODO: Add Client Selector
				'PRODUCTS' => $this->getProductsData(),
				'PRODUCT_DATA_FIELD_NAME' => $this->getProductDataFieldName(),
				'BUILDER_CONTEXT' => ProductBuilder::TYPE_ID,
				'IS_COPY_MODE' => $this->isCopyMode(),
				/*
				'HIDE_MODE_BUTTON' => !$this->isEditMode ? 'Y' : 'N',
				'TOTAL_SUM' => isset($this->entityData['OPPORTUNITY']) ? $this->entityData['OPPORTUNITY'] : null,
				'TOTAL_TAX' => isset($this->entityData['TAX_VALUE']) ? $this->entityData['TAX_VALUE'] : null,
				'PATH_TO_PRODUCT_EDIT' => $this->arResult['PATH_TO_PRODUCT_EDIT'],
				'PATH_TO_PRODUCT_SHOW' => $this->arResult['PATH_TO_PRODUCT_SHOW'],
				'INIT_LAYOUT' => 'N',
				'INIT_EDITABLE' => $this->arResult['READ_ONLY'] ? 'N' : 'Y',
				'ENABLE_MODE_CHANGE' => 'N',
				'USE_ASYNC_ADD_PRODUCT' => 'Y',
				*/
			],
			false,
			[
				'HIDE_ICONS' => 'Y',
				'ACTIVE_COMPONENT' => 'Y',
			]
		);

		return ob_get_clean();
	}

	/**
	 * The location the list of the products taxes them by and hands to its script: none out of the mode of the taxes
	 * by the location, and none for a reader the location is closed to - the legacy card of a deal does the same.
	 */
	protected function getLocationIdOfTheProducts(): ?string
	{
		if (
			!$this->item->hasField(Item::FIELD_NAME_LOCATION_ID)
			|| !Container::getInstance()->getAccounting()->isTaxMode()
			|| $this->editorAdapter->isSystemFieldUnavailable(Item::FIELD_NAME_LOCATION_ID)
		)
		{
			return null;
		}

		return $this->item->getLocationId();
	}

	/**
	 * The type of the payer the list of the products taxes them by and keeps in the parameters it signs into the page:
	 * for a reader the client is closed to, the one of a record without a client, so the type tells nothing of a
	 * hidden company - the legacy card of a deal reads it from its cut data the same way.
	 */
	protected function getPersonTypeIdOfTheProducts(): int
	{
		if (
			!$this->editorAdapter->isSystemFieldUnavailable(EditorAdapter::FIELD_CLIENT)
			&& !$this->editorAdapter->isSystemFieldUnavailable(Item::FIELD_NAME_COMPANY_ID)
		)
		{
			return Container::getInstance()->getAccounting()->resolvePersonTypeId($this->item);
		}

		// The answer of Accounting::resolvePersonTypeId() for an item without a company.
		return (int)(\CCrmPaySystem::getPersonTypeIDs()['CONTACT'] ?? 0);
	}

	protected function getAttachedListTabs(): array
	{
		$tabs = [];

		if (!$this->item->isNew() && Loader::includeModule('lists'))
		{
			$attachedIblocks = CLists::getIblockAttachedCrm($this->getEntityName());
			foreach($attachedIblocks as $iblockId => $iblockName)
			{
				$tabId = static::TAB_LISTS_PREFIX . $iblockId;
				$tabs[] = [
					'id' => $tabId,
					'name' => $iblockName,
					'loader' => [
						'serviceUrl' => '/bitrix/components/bitrix/lists.element.attached.crm/lazyload.ajax.php?&site='.SITE_ID.'&'.bitrix_sessid_get().'',
						'componentData' => [
							'template' => '',
							'params' => [
								'ENTITY_ID' => $this->item->getId(),
								'ENTITY_TYPE' => $this->getEntityTypeID(),
								'TAB_ID' => $tabId,
								'IBLOCK_ID' => $iblockId,
							],
						],
					],
				];
			}
		}

		return $tabs;
	}

	protected function getProductEditorId(): string
	{
		return mb_strtolower($this->getGuid()).'_product_editor';
	}

	protected function getProductDataFieldName(): string
	{
		return $this->getEntityName().'_PRODUCT_DATA';
	}

	protected function getToolbarParameters(): array
	{
		$buttons = [];

		if(!$this->item->isNew())
		{
			if (Buttons\IntranetBindingMenu::isAvailable())
			{
				$buttons[ButtonLocation::RIGHT][] = Buttons\IntranetBindingMenu::createByComponentParameters(
					$this->getIntranetBindingMenuParameters()
				);
			}

			$settingsButton = $this->getSettingsToolbarButton();
			if ($settingsButton !== null)
			{
				$buttons[ButtonLocation::RIGHT][] = $settingsButton;
			}

			if($this->isDocumentButtonAvailable())
			{
				$buttons[ButtonLocation::RIGHT][] = $this->getDocumentToolbarButton();
			}

			if ($this->factory->isRecurringEnabled() && $this->item->getIsRecurring())
			{
				$buttons[ButtonLocation::RIGHT][] = $this->getRecurringExposeToolbarButton();
			}
		}

		$afterTitleHtml = null;
		if ($this->factory->isCategoriesEnabled())
		{
			$afterTitleHtml = '<div id="' . self::CATEGORY_SELECTOR_CONTAINER_ID . '" class="crm-details-pagetitle-container"></div>';
		}

		return array_merge(parent::getToolbarParameters(), [
			'buttons' => $buttons,
			'communications' => $this->getCommunicationToolbarParameters(),
			'hideBorder' => true,
			'afterTitleHtml' => $afterTitleHtml,
		]);
	}

	protected function getSettingsToolbarButton(): ?Buttons\SettingsButton
	{
		$items = [];

		$itemCopyUrl = Container::getInstance()->getRouter()->getItemCopyUrl(
			$this->getEntityTypeID(),
			$this->item->getId(),
		);
		$userPermissions = Container::getInstance()->getUserPermissions();
		if ($itemCopyUrl && $userPermissions->item()->canCopyItem($this->item))
		{
			$analyticsEventBuilder = \Bitrix\Crm\Integration\Analytics\Builder\Entity\CopyOpenEvent::createDefault($this->getEntityTypeID())
				->setSubSection(\Bitrix\Crm\Integration\Analytics\Dictionary::SUB_SECTION_DETAILS)
				->setElement(\Bitrix\Crm\Integration\Analytics\Dictionary::ELEMENT_SETTINGS_BUTTON)
			;
			if (!empty(\Bitrix\Crm\Integration\Analytics\Dictionary::getAnalyticsEntityType($this->getEntityTypeID())))
			{
				$analyticsEventBuilder
					->setSection(\Bitrix\Crm\Integration\Analytics\Dictionary::getAnalyticsEntityType($this->getEntityTypeID()).'_section');
			}

			$items[] = [
				'text' => Loc::getMessage('CRM_COMMON_ACTION_COPY'),
				'href' => $analyticsEventBuilder->buildUri($itemCopyUrl),
			];
		}
		if ($userPermissions->item()->canDeleteItem($this->item))
		{
			$items[] = [
				'text' => $this->getDeleteMessage(),
				'onclick' => new Buttons\JsEvent('BX.Crm.ItemDetailsComponent:onClickDelete'),
			];
		}

		if (empty($items))
		{
			return null;
		}

		return new Buttons\SettingsButton([
			'menu' => [
				'items' => $items,
			],
		]);
	}

	protected function getRecurringExposeToolbarButton(): ?Buttons\CreateButton
	{
		if (
			$this->isEmbedded()
			|| !Container::getInstance()->getUserPermissions()->entityType()->canAddItems($this->getEntityTypeID())
		)
		{
			return null;
		}

		$recurringRestriction = RestrictionManager::getInvoiceRecurringRestriction();
		if ($recurringRestriction?->hasPermission())
		{
			$eventName= 'BX.Crm.ItemDetailsComponent:onClickRecurringExpose';
			$scriptRecurring = new Buttons\JsEvent($eventName);
			$icon = 'btn-copy';
		}
		else
		{
			$scriptRecurring = new JsCode($recurringRestriction?->prepareInfoHelperScript() ?? '');
			$icon = 'grid-lock';
		}

		$basePhrase = 'CRM_COMPONENT_FACTORYBASED_EXPOSE';
		$entityTypeName = CCrmOwnerType::ResolveName($this->item->getEntityTypeId());
		$text = Loc::getMessage($basePhrase . '_' . $entityTypeName)
			?? Loc::getMessage($basePhrase)
		;

		$componentName = CUtil::JSEscape($this->getName());

		return Buttons\CreateButton::create([
			'text' => $text,
			'onclick' => $scriptRecurring,
			'icon' => $icon,
			'dataset' => [
				'component-name' => $componentName,
			],
		]);
	}

	protected function getDeleteMessage(): string
	{
		return (string)Loc::getMessage('CRM_COMMON_ACTION_DELETE');
	}

	protected function getBizprocStarterConfig(): array
	{
		$toolsManager = \Bitrix\Crm\Service\Container::getInstance()->getIntranetToolsManager();
		if (!$toolsManager->checkBizprocAvailability() && $this->item->getId() > 0)
		{
			return [
				'availabilityLock' => \Bitrix\Crm\Restriction\AvailabilityManager::getInstance()
					->getBizprocAvailabilityLock()
				,
			];
		}
		$documentType = \CCrmBizProcHelper::ResolveDocumentType($this->item->getEntityTypeId());
		$documentId = \CCrmBizProcHelper::ResolveDocumentId($this->item->getEntityTypeId(), $this->item->getId());

		$config = [];
		if (Loader::includeModule('bizproc') && $this->item->getId() > 0)
		{
			$config = [
				'moduleId' => 'crm',
				'entity' => $documentType[1],
				'documentType' => $documentType[2],
				'documentId' => $documentId[2],
				'categoryId' => $this->categoryId,
			];
		}

		return $config;
	}

	protected function getCommunicationToolbarParameters(): array
	{
		if (CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId) && $this->factory->isMultiFieldsEnabled())
		{
			if ($this->item->isNew() || $this->isCopyMode())
			{
				return [];
			}

			return [
				'ownerInfo' => $this->getEntityInfo(),
				'arrangedMultiFields' => $this->editorAdapter->getEntityData()['MULTIFIELD_DATA'] ?? [],
			];
		}

		if(!$this->factory->isClientEnabled() || $this->item->isNew() || $this->isCopyMode())
		{
			return [];
		}

		$clientData = $this->editorAdapter->getClientEntityData();
		$clientInfo = (array)($clientData[EditorAdapter::FIELD_CLIENT . '_INFO'] ?? []);
		if ($this->isContactsWindowMode)
		{
			$window = (array)($clientInfo['CONTACTS_WINDOW'] ?? []);
			unset($clientInfo['CONTACTS_WINDOW']);
			// the block has the data of the window only, the header keeps the addresses of all the contacts;
			// when all the contacts are in the window, the data of the block is enough, as without the window
			if (!isset($window['TOTAL']) || (int)$window['TOTAL'] > count((array)($window['IDS'] ?? [])))
			{
				return [
					'ownerInfo' => $this->getEntityInfo(),
					'multiFields' => (new ClientHeaderPreparer())->prepareFactory(
						$this->item,
						$this->getBoundContactIds(),
					),
				];
			}
		}

		$multiFields = [];
		if (!empty($clientInfo))
		{
			foreach ($clientInfo as $clientTypeData)
			{
				foreach ($clientTypeData as $client)
				{
					if (isset($client['advancedInfo']['multiFields']))
					{
						$multifieldsItem = $client['advancedInfo']['multiFields'];

						foreach ($multifieldsItem as &$multifieldItem)
						{
							if($multifieldItem['TYPE_ID'] === 'PHONE' || $multifieldItem['TYPE_ID'] === 'EMAIL')
							{
								$multifieldItem['OWNER'] = [
									'ID' => $client['id'],
									'TYPE_ID' => CCrmOwnerType::ResolveID($client['typeName']),
									'TITLE' => $client['title'],
								];
							}
						}
						unset($multifieldItem);

						$multiFields = array_merge($multiFields, $multifieldsItem);
					}
				}
			}
		}

		return [
			'ownerInfo' => $this->getEntityInfo(),
			'multiFields' => $multiFields,
		];
	}

	/**
	 * @return int[] the contacts of the item in the order of Item::getContacts(): by SORT of the binding, then by id
	 */
	private function getBoundContactIds(): array
	{
		$bindings = array_filter($this->item->getContactBindings(), 'is_array');
		$order = static fn(array $binding): array => [(int)($binding['SORT'] ?? 0), (int)($binding['CONTACT_ID'] ?? 0)];
		usort($bindings, static fn(array $a, array $b): int => $order($a) <=> $order($b));

		return array_map(static fn(array $binding): int => (int)($binding['CONTACT_ID'] ?? 0), $bindings);
	}

	protected function getActivityEditorConfig(): array
	{
		return [
			'EDITOR_ID' => $this->getActivityEditorId(),
			'PREFIX' => $this->getGuid(),
			'ENABLE_UI' => false,
			'ENABLE_TOOLBAR' => false,
			'OWNER_TYPE' => $this->factory->getEntityName(),
			'OWNER_ID' => $this->item->getId(),
			'MARK_AS_COMPLETED_ON_VIEW' => false,
			'SKIP_VISUAL_COMPONENTS' => 'Y',
		];
	}

	protected function getActivityEditorId(): string
	{
		return mb_strtolower($this->getGuid()).'_activity_editor';
	}

	//region editor
	public function getEditorConfig(): array
	{
		$userFieldEntityId = $this->getUserFieldEntityId();
		$isUserFieldCreationEnabled = Container::getInstance()
			->getUserPermissions($this->userID)
			->configuration()
			->canManageFields(
				ConfigurationCallSite::FactoryBasedFieldCreation,
				ConfigurationScope::ofEntityType($this->entityTypeId, $this->categoryId),
			)
		;

		$editorGuid = $this->getEditorGuid();

		$analyticsBuilder = $this->getAnalyticsBuilder();
		$postFormAnalytics =
			in_array($analyticsBuilder::class, $this->getBuildersWithPostAnalytics(), true)
				? $analyticsBuilder->buildData()
				: []
		;

		return [
			'ENTITY_TYPE_ID' => $this->getEntityTypeID(),
			'ENTITY_ID' => $this->isCopyMode() ? 0 : $this->getEntityID(),
			'IS_COPY_MODE' => $this->isCopyMode(),
			'EXTRAS' => $this->getExtras(),
			'READ_ONLY' => $this->isReadOnly(),
			'INITIAL_MODE' => $this->getInitialMode($this->isCopyMode()),
			'DETAIL_MANAGER_ID' => $editorGuid,
			'MODULE_ID' => 'crm',
			'SERVICE_URL' => $this->getServiceUrl(),
			'GUID' => $editorGuid,
			'CONFIG_ID' => $this->getEditorConfigId(),
			'ENTITY_CONFIG' => $this->getEditorEntityConfig(),
			'DUPLICATE_CONTROL' => $this->getDuplicateControlConfig(),
			'ENTITY_CONTROLLERS' => $this->getEntityControllers(),
			'ENTITY_FIELDS' => $this->editorAdapter->getEntityFields(),
			'ENTITY_DATA' => $this->editorAdapter->getEntityData(),
			'ADDITIONAL_FIELDS_DATA' => $this->getAdditionalFieldsData(),
			'ENABLE_SECTION_EDIT' => true,
			'ENABLE_SECTION_CREATION' => true,
			'ENABLE_PAGE_TITLE_CONTROLS' => true,
			'ENABLE_PAGE_TITLE_EDIT' => $this->isPageTitleEditable(),
			'ENABLE_USER_FIELD_CREATION' => $isUserFieldCreationEnabled,
			'OPEN_USER_FIELD_EDITOR_IN_SLIDER' => Feature::enabled(SettingsHub::class),
			'USER_FIELD_ENTITY_ID' => $userFieldEntityId,
			'EXTERNAL_CONTEXT_ID' => $this->arResult['EXTERNAL_CONTEXT_ID'],
			'USER_FIELD_CREATE_PAGE_URL' => Container::getInstance()->getRouter()->getUserFieldDetailUrl(
				$this->getEntityTypeID(),
				0
			),
			'USER_FIELD_CREATE_SIGNATURE' => ($isUserFieldCreationEnabled
				? $this->userFieldDispatcher->getCreateSignature(['ENTITY_ID' => $userFieldEntityId])
				: ''
			),
			'COMPONENT_AJAX_DATA' => [
				'COMPONENT_NAME' => $this->getName(),
				'ACTION_NAME' => 'save',
				'POST_FORM_ANALYTICS' => $postFormAnalytics,
				'SIGNED_PARAMETERS' => $this->getSignedParameters(),
				'RELOAD_ACTION_NAME' => 'load',
			] + $this->getContactsWindowReloadData(),
			'CONTEXT' => $this->getEditorContext(),
			'ATTRIBUTE_CONFIG' => $this->getEditorAttributeConfig(),
			'ENABLE_STAGEFLOW' => $this->factory->isStagesEnabled(),
			'USER_FIELD_PREFIX' => $this->factory->getUserFieldEntityId(),
			// this data is used to send analytics when user clicks 'save' button
			'ANALYTICS_CONFIG' => [
				'data' =>
					in_array($analyticsBuilder::class, $this->getBuildersWithPostAnalytics(), true)
						? []
						: $analyticsBuilder->buildData()
				,
				'appendParamsFromCurrentUrl' => true,
			],
		];
	}

	/**
	 * The reload of the field sends RELOAD_FORM_DATA as the data of the action load: the reload keeps the mode.
	 */
	private function getContactsWindowReloadData(): array
	{
		if (!$this->isContactsWindowMode)
		{
			return [];
		}

		return [
			'RELOAD_FORM_DATA' => ['data' => [ContactsWindow::MODE_KEY => 'Y']],
		];
	}

	private function getAnalyticsBuilder(): Builder\AbstractBuilder
	{
		if ($this->isCopyMode())
		{
			$analyticsBuilder = Builder\Entity\CopyEvent::createDefault($this->factory->getEntityTypeId());
		}
		elseif ($this->isEditMode())
		{
			$analyticsBuilder = Builder\Entity\UpdateEvent::createDefault($this->factory->getEntityTypeId());
		}
		elseif (isset($this->conversionWizard))
		{
			$analyticsBuilder = Builder\Entity\ConvertEvent::createDefault($this->factory->getEntityTypeId())
				->setSrcEntityTypeId($this->conversionWizard->getEntityTypeID())
			;
		}
		else
		{
			$analyticsBuilder = Builder\Entity\AddEvent::createDefault($this->factory->getEntityTypeId());
		}

		return $analyticsBuilder;
	}

	private function getBuildersWithPostAnalytics(): array
	{
		return [
			Builder\Entity\AddEvent::class,
			Builder\Entity\CopyEvent::class,
			Builder\Entity\ConvertEvent::class,
		];
	}

	public function initializeEditorData(): void
	{
		$this->init();
		$this->initializeEditorAdapter();
	}

	public function getEditorConfigId(): string
	{
		return $this->getGuid();
	}

	protected function getEditorGuid(): string
	{
		return $this->getGuid() . '_editor';
	}

	public function getInlineEditorEntityConfig(): array
	{
		$editorConfig = $this->getEditorEntityConfig();

		foreach ($editorConfig as &$section)
		{
			if (empty($section['elements']))
			{
				continue;
			}

			foreach ($section['elements'] as $index => $element)
			{
				if ($element['name'] === EditorAdapter::FIELD_PRODUCT_ROW_SUMMARY)
				{
					unset($section['elements'][$index]);
				}

				if ($element['name'] === RecurringFieldEditorAdapter::FIELD_RECURRING)
				{
					unset($section['elements'][$index]);
				}
			}
		}
		unset($section);

		return $editorConfig;
	}

	public function getEditorEntityConfig(): array
	{
		$userFieldNames = array_keys($this->prepareEntityUserFields());
		$skipFields = $this->arParams['skipFields'] ?? [];

		return (new DynamicDefaultEntityConfig($this->factory, $userFieldNames, $skipFields))->get();
	}

	protected function getEntityControllers(): array
	{
		$controllers = [];

		if($this->factory->isLinkWithProductsEnabled())
		{
			$controllers[] = $this->editorAdapter::getProductListController(
				$this->getProductEditorId(),
				$this->item->getCurrencyId()
			);
		}

		$analyticsBuilder = $this->getAnalyticsBuilder();
		$postFormAnalytics =
			in_array($analyticsBuilder::class, $this->getBuildersWithPostAnalytics(), true)
				? $analyticsBuilder->buildData()
				: []
		;

		$controllers[] = [
			'name' => 'ANALYTICS_CONTROLLER',
			'type' => 'analytics_controller',
			'config' => [
				'postFormAnalytics' => $postFormAnalytics,
				'appendParamsFromCurrentUrl' => true,
			],
		];

		return $controllers;
	}

	public function prepareFieldInfos(): array
	{
		if ($this->factory === null)
		{
			$this->entityTypeId = $this->getEntityTypeID();
			$this->factory = Container::getInstance()->getFactory($this->entityTypeId);
			$this->item = $this->factory->createItem();
			$this->editorAdapter = $this->factory->getEditorAdapter();
		}

		$this->initializeEditorAdapter();

		return $this->editorAdapter->getEntityFields();
	}
	//endregion

	protected function getTimelineConfig(): array
	{
		return [
			'GUID' => mb_strtolower($this->getGuid()).'_timeline',
		];
	}

	protected function getUserFieldEntityId(): string
	{
		return CCrmOwnerType::ResolveUserFieldEntityID($this->getEntityTypeID());
	}

	protected function listKeysSignedParameters(): array
	{
		return [
			'ENTITY_TYPE_ID',
			'ENTITY_ID',
		];
	}

	public function configureActions(): array
	{
		// the engine asks it before an action of the component: an action is not the opening of the page
		$this->isOpenedAsPage = false;

		return [];
	}

	public function saveAction(array $data): ?array
	{
		//@codingStandardsIgnoreStart
		$this->arParams['categoryId'] = $data['CATEGORY_ID'] ?? null;
		//@codingStandardsIgnoreEnd
		$this->mode = isset($data['MODE']) ? (int)$data['MODE'] : $this->mode;

		$sourceEntityTypeId = (int)($data['CONVERSION_SOURCE']['entityTypeId'] ?? 0);
		$sourceEntityId = (int)($data['CONVERSION_SOURCE']['entityId'] ?? 0);
		if (($sourceEntityId > 0) && CCrmOwnerType::IsDefined($sourceEntityTypeId))
		{
			$this->conversionSource = new ItemIdentifier($sourceEntityTypeId, $sourceEntityId);
		}

		$this->acceptContactsWindowMarker($data[ContactsWindow::MODE_KEY] ?? null);

		$this->init();
		if($this->getErrors())
		{
			return null;
		}

		if(empty($data))
		{
			$this->errorCollection[] = new Error('No data');
			return null;
		}

		$photoCopySource = null;
		if ($this->isCopyMode() && \CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId))
		{
			$pool = \Bitrix\Main\Application::getInstance()->getConnectionPool();
			$pool->useMasterOnly(true);
			try
			{
				$source = $this->getCopiedItemFrom();
				$source = $source ? $this->factory->getItem($source->getId()) : null;
				if ($source && !$this->userPermissionsService->item()->canReadItem($source))
				{
					$source = null;
				}
				$this->copiedItemFrom = $source;
			}
			finally
			{
				$pool->useMasterOnly(false);
			}
			if ($source === null)
			{
				$this->errorCollection->add([new Error('PHOTO_OWNER_CONFLICT', 'PHOTO_OWNER_CONFLICT')]);

				return null;
			}
			if ($this->item->hasField('PHOTO'))
			{
				$this->item->set('PHOTO', 0);
			}
			$hasExplicitPhoto = array_key_exists('photo', $data) || array_key_exists('PHOTO', $data);
			if (!$hasExplicitPhoto && $this->item->hasField('PHOTO') && $source->hasField('PHOTO')
				&& (int)$source->get('PHOTO') > 0
				&& \Bitrix\Crm\Feature\SmartProcessPerson::isEnabled()
				&& $this->factory->isPersonEnabled()
				&& isset($this->factory->getFieldsSettings()['PHOTO']))
			{
				if (isset($data['CATEGORY_ID']))
				{
					$this->item->setCategoryId((int)$data['CATEGORY_ID']);
				}
				$photoCopySource = ItemIdentifier::createByItem($source);
				$locator = ServiceLocator::getInstance();
				$photoService = $locator->has(\Bitrix\Crm\Service\PersonPhotoService::class)
					? $locator->get(\Bitrix\Crm\Service\PersonPhotoService::class)
					: new \Bitrix\Crm\Service\PersonPhotoService();
				$preflight = $photoService->preflightCopy($photoCopySource, $this->item, $this->userID);
				if (!$preflight->isSuccess())
				{
					$this->errorCollection->add($preflight->getErrors());

					return null;
				}
			}
		}
		$photoInput = $this->extractPersonPhotoInput($data);
		if (!$photoInput->isSuccess())
		{
			$this->errorCollection->add($photoInput->getErrors());

			return null;
		}

		if ($this->isCopyMode() && isset($photoInput->getData()['grant'])
			&& !\Bitrix\Crm\Service\Operation\TransactionWrapper::canRunPhotoRoot())
		{
			$this->errorCollection->add([new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED')]);

			return null;
		}

		// Save to the variable before all actions because after save the item won't be new anyway
		$isNew = $this->item->isNew();

		$activityViewModeStageId = null;
		if (
			$isNew
			&& ($data['PARAMS']['VIEW_MODE'] ?? null) === \Bitrix\Crm\Kanban\ViewMode::MODE_ACTIVITIES
		)
		{
			$activityStageId = (string)($data['PARAMS'][\Bitrix\Crm\Kanban\Entity\EntityActivities::ACTIVITY_STAGE_ID] ?? '');
			if ($activityStageId !== '')
			{
				$activityViewModeStageId = $activityStageId;
			}

			if ($this->factory->isStagesSupported())
			{
				$stageFieldName = $this->factory->getEntityFieldNameByMap(Item::FIELD_NAME_STAGE_ID);
				if (!empty($data[$stageFieldName]))
				{
					if ($activityViewModeStageId === null)
					{
						$activityViewModeStageId = (string)$data[$stageFieldName];
					}
					unset($data[$stageFieldName]);
				}
			}
		}

		$data = $this->withoutEditorsOfFieldsHiddenInTheCopy($data);
		$processedData = $this->processItemFieldValues($data);
		if ($this->getErrors())
		{
			return null;
		}

		$processedData += $this->getMissingConversionUserFieldValues($data);

		foreach($processedData as $name => $value)
		{
			try
			{
				$this->item->set($name, $value);
			}
			catch (ObjectException $exception)
			{
				$field = $this->factory->getFieldsCollection()->getField($name);
				if ($field)
				{
					$this->errorCollection[] = $field->getValueNotValidError();
				}
			}
		}

		if ($this->factory->isLinkWithProductsEnabled() && isset($data[$this->getProductDataFieldName()]))
		{
			$result = $this->editorAdapter->saveProductsData(
				$this->item,
				$data[$this->getProductDataFieldName()]
			);
			if (!$result->isSuccess())
			{
				$this->errorCollection->add($result->getErrors());
			}
		}

		if (
			$this->factory->isClientEnabled()
			&& isset($data[EditorAdapter::FIELD_CLIENT_DATA_NAME])
			&& $this->editorAdapter->hasNewClientInData($data[EditorAdapter::FIELD_CLIENT_DATA_NAME])
		)
		{
			// Validate non-client required fields before creating a new client, so an empty required
			// field does not leave an orphaned client behind (client creation has side effects).
			$guardResponse = $this->checkRequiredFieldsBeforeClientCreation();
			if ($guardResponse !== null)
			{
				return $guardResponse;
			}
		}

		$createdClientEntities = [];
		if ($this->factory->isClientEnabled() && isset($data[EditorAdapter::FIELD_CLIENT_DATA_NAME]))
		{
			// TODO: compare incoming category ID with actual category ID from store

			$result = $this->editorAdapter->saveClientData(
				$this->item,
				$data[EditorAdapter::FIELD_CLIENT_DATA_NAME]
			);

			if ($result->isSuccess())
			{
				/** @var ItemIdentifier[] $processedEntities */
				$processedEntities = $result->getData()['processedEntities'] ?? [];
				$this->addRecentlyUsedItems($processedEntities);
				/** @var array[] $createdClientEntities - clients created in this submit (CREATED_CLIENT_ENTITIES records) */
				$createdClientEntities = $result->getData()['createdEntities'] ?? [];
				$requisiteBinding = (array)($result->getData()['requisiteBinding'] ?? []);
				if (!empty($requisiteBinding))
				{
					$data = array_merge($data, $requisiteBinding);
				}
			}
			else
			{
				$this->errorCollection->add($result->getErrors());
			}
		}

		if ($this->factory->isMyCompanyEnabled() && isset($data[EditorAdapter::FIELD_MY_COMPANY_DATA_NAME]))
		{
			$result = $this->editorAdapter->saveMyCompanyDataFromEmbeddedEditor(
				$this->item,
				$data[EditorAdapter::FIELD_MY_COMPANY_DATA_NAME]
			);

			if ($result->isSuccess())
			{
				$data = array_merge($data, $result->getData());
			}
			else
			{
				$this->errorCollection->add($result->getErrors());
			}
		}

		if ($this->isCopyMode() && \CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId)
			&& $this->item->hasField('PHOTO'))
		{
			$this->item->set('PHOTO', 0);
		}

		$beforeSaveData = $this->item->getData();

		$operation = $this->getOperation();
		$photoIntent = $photoInput->getData();
		if ($operation instanceof \Bitrix\Crm\Service\Operation\Dynamic\PhotoOperationInterface
			&& isset($photoIntent['grant']))
		{
			$operation->setPhotoUploadGrant($photoIntent['grant']);
		}
		elseif ($operation instanceof \Bitrix\Crm\Service\Operation\Dynamic\PhotoOperationInterface
			&& array_key_exists('input', $photoIntent))
		{
			$operation->setPhotoWriteInput($photoIntent['input']);
		}
		$eventId = $data['EVENT_ID'] ?? null;
		if (!empty($eventId) && is_string($eventId))
		{
			$context = clone Container::getInstance()->getContext();
			$context->setEventId($eventId);

			$operation->setContext($context);
		}

		if ($activityViewModeStageId !== null)
		{
			$operation->getContext()
				->setItemOption('VIEW_MODE', \Bitrix\Crm\Kanban\ViewMode::MODE_ACTIVITIES)
				->setItemOption(\Bitrix\Crm\Kanban\Entity\EntityActivities::ACTIVITY_STAGE_ID, $activityViewModeStageId)
			;
		}

		$originParams = is_array($data['PARAMS'] ?? null) ? $data['PARAMS'] : [];
		$originViewMode = $originParams['VIEW_MODE'] ?? \Bitrix\Crm\Kanban\ViewMode::MODE_STAGES;
		$originViewMode = is_string($originViewMode) ? $originViewMode : '';
		if ($activityViewModeStageId !== null)
		{
			$originParams[\Bitrix\Crm\Kanban\Entity\EntityActivities::ACTIVITY_STAGE_ID] = $activityViewModeStageId;
		}
		$columnId = KanbanCreateOrigin::resolveColumnForSave(
			$originViewMode,
			$this->factory->isStagesEnabled() ? (string)$this->item->getStageId() : '',
			$originParams,
		);
		if (KanbanCreateOrigin::verifyForSave(
			$data['KANBAN_CREATE_ORIGIN'] ?? null,
			$this->userID,
			$this->entityTypeId,
			(int)$this->item->getCategoryId(),
			$columnId,
			$isNew,
			$this->isCopyMode(),
			$this->isConversionMode(),
			$originViewMode,
		))
		{
			$operation->getContext()->setItemOption('KANBAN_CREATE_ORIGIN', true);
		}

		$result = $photoCopySource !== null
			&& $operation instanceof \Bitrix\Crm\Service\Operation\Dynamic\PhotoOperationInterface
			? $operation->launchWithPhotoCopyFrom($photoCopySource)
			: $operation->launch();

		if(!$result->isSuccess())
		{
			$checkErrorsResponse = $this->buildCheckErrorsResponse($result, $createdClientEntities);
			if ($checkErrorsResponse !== null)
			{
				return $checkErrorsResponse;
			}
			$this->errorCollection->add($result->getErrors());

			return null;
		}

		$recurringItemId = null;
		$fieldRecurringName = RecurringFieldEditorAdapter::FIELD_RECURRING;
		if (isset($data[$fieldRecurringName]) && $this->factory->isRecurringEnabled())
		{
			$result = $this->editorAdapter->saveRecurringData(
				$this->item,
				$data[$fieldRecurringName],
			);

			if ($result->isSuccess())
			{
				$recurringItemId = $result->getData()['ITEM_ID'] ?? null;
			}
			else
			{
				$this->errorCollection->add($result->getErrors());

				return null;
			}
		}

		if(
			$this->factory->isClientEnabled()
			|| $this->factory->isMyCompanyEnabled()
		)
		{
			$this->saveRequisites($beforeSaveData, $data);
		}

		if ($this->factory->isCrmTrackingEnabled())
		{
			\Bitrix\Crm\Tracking\UI\Details::saveEntityData(
				$this->getEntityTypeID(),
				$this->item->getId(),
				$data,
				$isNew
			);
		}

		$this->initializeEditorAdapter();

		$result = [
			'ENTITY_ID' => $this->item->getId(),
			'ENTITY_DATA' => $this->editorAdapter->getEntityData(),
			'ADDITIONAL_FIELDS_DATA' => $this->getAdditionalFieldsData(),
			'RICH_TEXT_FILE_FIELD_INFOS_JSON' => RichTextFileFieldConfigurator::collectConfiguredFieldInfosJson(
				$this->editorAdapter->getEntityFields(),
			),
		];

		$redirectUrlItemId = $recurringItemId ?: $this->item->getId();
		if ($isNew || $recurringItemId)
		{
			$result['REDIRECT_URL'] = Container::getInstance()->getRouter()->getItemDetailUrl(
				$this->getEntityTypeID(),
				$redirectUrlItemId,
			);
		}

		$conversionWizard = $this->getConversionWizard();
		if ($conversionWizard !== null && $this->isConversionMode())
		{
			$conversionWizard->attachNewlyCreatedEntity($this->factory->getEntityName(), $this->item->getId());
			$conversionRedirectUrl = $conversionWizard->getRedirectUrl();
			if (!empty($conversionRedirectUrl))
			{
				// override redirect url
				$result['REDIRECT_URL'] = $conversionRedirectUrl;
				$result['OPEN_IN_NEW_SLIDE'] = true;
				$result['EVENT_PARAMS'] = $conversionWizard->getClientEventParams();
			}
		}

		return $result;
	}

	private function getMissingConversionUserFieldValues(array $data): array
	{
		if (
			!$this->item->isNew()
			|| $this->entityTypeId !== CCrmOwnerType::SmartInvoice
			|| !$this->isConversionMode()
		)
		{
			return [];
		}

		$wizard = $this->getConversionWizard();
		if ($wizard === null || $wizard->getEntityTypeID() !== CCrmOwnerType::Deal)
		{
			return [];
		}

		$sourceFactory = Container::getInstance()->getFactory(CCrmOwnerType::Deal);
		if ($sourceFactory === null)
		{
			return [];
		}

		$map = Container::getInstance()->getConversionMapper()->getMap(
			new RelationIdentifier(CCrmOwnerType::Deal, CCrmOwnerType::SmartInvoice),
		);
		$sourceFieldNames = [];
		$destinationFieldNames = [];
		foreach ($map->getItems() as $mapItem)
		{
			$sourceField = $sourceFactory->getFieldsCollection()->getField($mapItem->getSourceField());
			$destinationField = $this->factory->getFieldsCollection()->getField($mapItem->getDestinationField());
			if (
				$sourceField?->isUserField()
				&& $destinationField?->isUserField()
				&& !array_key_exists($destinationField->getName(), $data)
			)
			{
				$sourceFieldNames[] = $sourceField->getName();
				$destinationFieldNames[$destinationField->getName()] = true;
			}
		}

		if ($sourceFieldNames === [])
		{
			return [];
		}

		$convertedItem = clone $this->item;
		$wizard->converter->fillDestinationItemWithDataFromSourceItem($convertedItem, $sourceFieldNames);

		return array_intersect_key($convertedItem->getData(), $destinationFieldNames);
	}

	/**
	 * Runs required-fields validation before a new inline client is created.
	 * Client binding fields are excluded: their requiredness is verified by launch() after the
	 * client is bound. Returns a CHECK_ERRORS response on failure, null otherwise.
	 */
	private function checkRequiredFieldsBeforeClientCreation(): ?array
	{
		// Field::process() (fields processing) is intentionally NOT run here: it has side effects
		// (e.g. Field\Category emits OnBeforeDealMoveToCategory) and running it before the ACL check
		// in launch()->preSaveChecks() would fire those handlers pre-authorization and again on save.
		// Required-field defaults do not depend on it: user field defaults are filled at item creation.
		$result = $this->getOperation()->checkRequiredFieldsExcept($this->getClientBindingFieldNames());
		if ($result->isSuccess())
		{
			return null;
		}

		$response = $this->buildCheckErrorsResponse($result);
		if ($response === null && $this->hasHiddenRequiredFieldRefusal($result))
		{
			// An empty required field hidden from the user is reported by one refusal that names no field,
			// yet it refuses the save all the same: stop here, before the new client is created.
			$response = [
				'ERROR' => implode(', ', $result->getErrorMessages()),
			];
		}

		return $response;
	}

	private function hasHiddenRequiredFieldRefusal(Result $result): bool
	{
		foreach ($result->getErrors() as $error)
		{
			if ($error->getCode() === HiddenRequiredFieldGuard::ERROR_CODE)
			{
				return true;
			}
		}

		return false;
	}

	private function getClientBindingFieldNames(): array
	{
		return [
			EditorAdapter::FIELD_CLIENT,
			Item::FIELD_NAME_COMPANY_ID,
			Item::FIELD_NAME_CONTACT_ID,
			Item::FIELD_NAME_CONTACTS,
			Item::FIELD_NAME_CONTACT_IDS,
			Item::FIELD_NAME_CONTACT_BINDINGS,
		];
	}

	/**
	 * @param Result $result
	 * @param array[] $createdClientEntities - clients created in this submit as CREATED_CLIENT_ENTITIES
	 *        records ({ENTITY_TYPE_ID, ENTITY_ID, FIELD_NAME, INDEX}), empty for the pre-creation guard.
	 * @return array|null
	 */
	private function buildCheckErrorsResponse(Result $result, array $createdClientEntities = []): ?array
	{
		$checkErrors = [];
		foreach ($result->getErrors() as $error)
		{
			if (
				$error->getCode() === Field::ERROR_CODE_REQUIRED_FIELD_ATTRIBUTE
				&& !empty($error->getCustomData()['fieldName'])
			)
			{
				$checkErrors[$error->getCustomData()['fieldName']] = $error->getMessage();
			}
		}

		// Additive, error-path only: let the client control reuse the already created client on resubmit
		// instead of creating a duplicate. Only clients created in this submit are reported; each record
		// carries the source field name and original index so the front applies it to the exact control/box.
		if (empty($checkErrors) && empty($createdClientEntities))
		{
			return null;
		}

		$response = [
			'ERROR' => implode(', ', $result->getErrorMessages()),
		];
		if (!empty($checkErrors))
		{
			$response['CHECK_ERRORS'] = $checkErrors;
		}
		if (!empty($createdClientEntities))
		{
			$response['CREATED_CLIENT_ENTITIES'] = $createdClientEntities;
		}

		return $response;
	}

	public function exposeAction(int $entityId, int $entityTypeId): ?int
	{
		$this->errorCollection = new ErrorCollection();

		$userPermissions = Container::getInstance()->getUserPermissions();

		if (
			!$userPermissions->item()->canRead($entityTypeId, $entityId)
			|| !$userPermissions->entityType()->canAddItems($entityTypeId)
		)
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		$factory = Container::getInstance()->getFactory($entityTypeId);
		$item = $factory?->getItem($entityId);
		if (!$factory?->isRecurringEnabled() || !$item?->getIsRecurring())
		{
			$this->addError(ErrorCode::getEntityTypeNotSupportedError($entityTypeId));

			return null;
		}

		$filter = [
			'=ENTITY_TYPE_ID' => $entityTypeId,
			'=ITEM_ID' => $entityId,
		];
		$exposeSelectionLimit = 1;
		$result = Dynamic::getInstance()->expose($filter, $exposeSelectionLimit, false);

		return $result->getData()['ID'][0] ?? null;
	}

	public function loadAction(array $data = []): ?array
	{
		$this->acceptContactsWindowMarker($data[ContactsWindow::MODE_KEY] ?? null);

		$this->init();
		if ($this->getErrors())
		{
			return null;
		}

		$this->initializeEditorAdapter();

		$result = [
			'ENTITY_ID' => $this->item->getId(),
			'ENTITY_DATA' => $this->editorAdapter->getEntityData(),
			'ADDITIONAL_FIELDS_DATA' => $this->getAdditionalFieldsData(),
			'RICH_TEXT_FILE_FIELD_INFOS_JSON' => RichTextFileFieldConfigurator::collectConfiguredFieldInfosJson(
				$this->editorAdapter->getEntityFields(),
			),
		];

		return $result;
	}

	private function extractPersonPhotoInput(array &$data): Result
	{
		$result = new Result();
		if (!\CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId)
			|| (!array_key_exists('photo', $data) && !array_key_exists('PHOTO', $data)))
		{
			return $result;
		}
		$value = $data['photo'] ?? $data['PHOTO'] ?? null;
		unset($data['photo'], $data['PHOTO']);
		$field = $this->factory->getFieldsCollection()->getField('PHOTO');
		if (!$this->factory->isPersonEnabled() || !$field instanceof Field\Photo || !$field->isDiskManaged())
		{
			return $result;
		}
		if ($value === null || $value === 0 || $value === '0')
		{
			return $result->setData(['input' => 0]);
		}
		$current = (int)$this->item->get('PHOTO');
		if ($current > 0 && ($value === $current || $value === (string)$current))
		{
			return $result->setData(['input' => $current]);
		}
		if (!is_array($value) || !is_string($value['uploadToken'] ?? null)
			|| !is_array($value['context'] ?? null) || !array_key_exists('fileId', $value))
		{
			return $result->addError(new Error('PHOTO_FILE_NOT_ALLOWED', 'PHOTO_FILE_NOT_ALLOWED'));
		}
		return \Bitrix\Crm\Service\PhotoUploadGrant::verify(
			$value['uploadToken'], $value['context'], $value['fileId'], [
				'userId' => $this->userID, 'fieldName' => 'PHOTO', 'entityTypeId' => $this->entityTypeId,
				'entityId' => $this->item->getId(), 'categoryId' => (int)$this->item->getCategoryId(),
			],
		);
	}

	protected function processItemFieldValues(array $data): array
	{
		$setData = [];
		$unavailableFieldNames = $this->getUnavailableSystemFieldNames();

		unset($data[Item::FIELD_NAME_FM], $data['HAS_PHONE'], $data['HAS_EMAIL'], $data['HAS_IMOL']);
		if (
			CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId)
			&& $this->factory->isPersonEnabled()
		)
		{
			unset($data[Item::FIELD_NAME_TITLE]);
		}
		if (
			CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId)
			&& $this->factory->isMultiFieldsEnabled()
		)
		{
			$multifieldData = [];
			foreach (['PHONE', 'EMAIL', 'WEB', 'IM'] as $type)
			{
				if (isset($data[$type]) && is_array($data[$type]))
				{
					$multifieldData[$type] = $data[$type];
				}
			}
			if ($multifieldData !== [])
			{
				$multifields = $this->item->get(Item::FIELD_NAME_FM);
				Multifield\Assembler::updateCollectionByArray($multifields, $multifieldData);
				$setData[Item::FIELD_NAME_FM] = $multifields;
			}
		}

		global $USER_FIELD_MANAGER;
		\CCrmUserType::NormalizeMoneyFieldsForSave($data, $this->factory->getUserFieldsInfo());
		$USER_FIELD_MANAGER->EditFormAddFields($this->getUserFieldEntityId(), $data, ['FORM' => $data]);

		$parentTypeId = (int)($data['PARENT_TYPE_ID'] ?? 0);
		$parentId = (int)($data['PARENT_ID'] ?? 0);
		$parentFieldNameOfTheContext = null;
		if ($parentTypeId > 0 && $parentId > 0)
		{
			$parentFieldNameOfTheContext = ParentFieldManager::getParentFieldName($parentTypeId);
			// A visible field of the link sent by the form is the choice of the user, an empty one too:
			// the context fills the link only when the form has no say in it.
			if (
				!array_key_exists($parentFieldNameOfTheContext, $data)
				|| in_array($parentFieldNameOfTheContext, $unavailableFieldNames, true)
			)
			{
				$data[$parentFieldNameOfTheContext] = $parentId;
			}
		}
		foreach ($data as $name => $value)
		{
			if (
				in_array($name, $unavailableFieldNames, true)
				&& !(
					$name === $parentFieldNameOfTheContext
					&& $this->isParentOfTheContextAccepted($parentTypeId, $parentId)
				)
			)
			{
				// The field was not in the form of this user, so nothing sent under its key is their input.
				continue;
			}

			$field = $this->factory->getFieldsCollection()->getField($name);
			if (!$field)
			{
				continue;
			}
			if ($field->isItemValueEmpty($this->item) && $field->isValueEmpty($value))
			{
				continue;
			}
			if ($field->isUserField())
			{
				$userType = $field->getUserField()['USER_TYPE']['USER_TYPE_ID'];
				if ($field->isFileUserField())
				{
					$deletedFieldName = $name . '_del';
					if (isset($data[$deletedFieldName]))
					{
						if (is_array($data[$name]) && is_array($data[$deletedFieldName]))
						{
							$value = array_diff($data[$name], $data[$deletedFieldName]);
						}
						elseif (is_numeric($data[$name]) && (int)$data[$name] === (int)$data[$deletedFieldName])
						{
							$value = null;
						}
					}
					if ($this->isCopyMode())
					{
						// clone values used in copied item
						$previousValue = $this->getCopiedItemFrom()?->get($field->getName());
						if (is_array($previousValue) && is_array($value) && $field->isMultiple())
						{
							$clonedValue = [];
							foreach ($value as $singleValue)
							{
								if (in_array($singleValue, $previousValue, false))
								{
									$clonedPreviousValue = CopyFilesOnItemClone::getInstance()->cloneValue($field, $singleValue);
									if ($clonedPreviousValue)
									{
										$clonedValue[] = $clonedPreviousValue;
									}
								}
								else
								{
									$clonedValue[] = $singleValue;
								}
							}
							$value = $clonedValue;
						}
						if (!$field->isMultiple())
						{
							if ((int)$previousValue === (int)$value)
							{
								$value = CopyFilesOnItemClone::getInstance()->cloneValue($field, $previousValue);
							}
						}
					}
				}
				elseif (
					$userType === 'address'
					&& !$field->isMultiple()
					&& $this->item->isNew()
					&& $this->isCopyMode()
					&& $this->getCopiedItemFrom()
				)
				{
					$value = $this->prepareAddressValueForCopy($value, $field->getName());
				}
				elseif ($userType === DoubleType::USER_TYPE_ID)
				{
					$value = preg_replace('/(?<=[0-9]) +(?=[0-9])/', '', $value);
					$value = str_replace(',', '.', $value);
				}
				elseif (
					$userType === DateTimeType::USER_TYPE_ID
					/**
					 * @see \Bitrix\Main\UserField\Internal\PrototypeItemDataManager::convertSingleValueBeforeSave
					 * this case is already handled there
					 * @todo refactor and remove this crutch
					 */
					&& !CCrmOwnerType::isUseDynamicTypeBasedApproach($this->item->getEntityTypeId())
				)
				{
					$useTimezone = $field->getUserField()['SETTINGS']['USE_TIMEZONE'] ?? 'Y';
					if ($useTimezone !== 'N')
					{
						if (is_array($value) && $field->isMultiple())
						{
							foreach ($value as &$singleValue)
							{
								if (is_string($singleValue))
								{
									$singleValue = DateTime::createFromUserTime($singleValue);
								}
							}
							unset($singleValue);
						}
						elseif (is_string($value))
						{
							$value = DateTime::createFromUserTime($value);
						}
					}
				}
			}

			$setData[$name] = $value;
		}

		return $this->completeCopyFromSource($setData, $unavailableFieldNames);
	}

	/**
	 * Whether a new item takes the parent the card was opened in the context of, although the field of
	 * that link is hidden from the user. The link is not their input into the hidden field but the
	 * scenario "create from the card of the parent", so it is kept for a parent they may read. An existing
	 * item keeps the link it has.
	 */
	private function isParentOfTheContextAccepted(int $parentTypeId, int $parentId): bool
	{
		return
			$this->item->isNew()
			&& Container::getInstance()->getUserPermissions()->item()->canRead($parentTypeId, $parentId)
		;
	}

	/**
	 * System fields hidden from the user who is saving, in the names of the factory (API-08). Empty
	 * while the feature is off and for a portal that configured nothing.
	 *
	 * @return string[]
	 */
	private function getUnavailableSystemFieldNames(): array
	{
		if (!EntityType::isValid($this->getEntityTypeID()))
		{
			return [];
		}

		if ($this->unavailableSystemFieldNames === null)
		{
			$categoryId = $this->item->isCategoriesSupported() ? $this->item->getCategoryId() : null;

			$this->unavailableSystemFieldNames = ServiceLocator::getInstance()
				->get(SurfaceAvailability::class)
				->unavailableNames(
					EntityType::fromId($this->getEntityTypeID()),
					$categoryId === null ? null : [$categoryId],
					Container::getInstance()->getUserPermissions()->getUserId(),
					NameDictionary::Canonical,
				)
			;
		}

		return $this->unavailableSystemFieldNames;
	}

	/**
	 * The same question about the pipeline of the source of a copy.
	 *
	 * @return string[]
	 */
	private function getSystemFieldNamesUnavailableIn(Item $source): array
	{
		$categoryId = $source->isCategoriesSupported() ? $source->getCategoryId() : null;
		$categoryIdOfTheCopy = $this->item->isCategoriesSupported() ? $this->item->getCategoryId() : null;
		if ($categoryId === $categoryIdOfTheCopy)
		{
			return $this->getUnavailableSystemFieldNames();
		}

		return ServiceLocator::getInstance()
			->get(SurfaceAvailability::class)
			->unavailableNames(
				EntityType::fromId($this->getEntityTypeID()),
				$categoryId === null ? null : [$categoryId],
				Container::getInstance()->getUserPermissions()->getUserId(),
				NameDictionary::Canonical,
			)
		;
	}

	private function getItemJsonWithoutUnavailableSystemFields(): array
	{
		$json = $this->item->jsonSerialize();
		$unavailableFieldNames = $this->getUnavailableSystemFieldNames();
		if ($unavailableFieldNames === [])
		{
			// The search index carries the fields of the client as well, closed in the client itself.
			return EditorAdapter::closesAClientInTheSearchIndexToTheReader($this->getEntityTypeID())
				? array_diff_key($json, Container::getInstance()->getItemConverter()->convertKeysToCamelCase(
					[EditorAdapter::SEARCH_INDEX_FIELD_NAME => true],
				))
				: $json
			;
		}

		// The search index of the item is made of its fields and of its client, the closed ones among them.
		$unavailableKeys = Container::getInstance()->getItemConverter()->convertKeysToCamelCase(
			array_fill_keys([...$unavailableFieldNames, EditorAdapter::SEARCH_INDEX_FIELD_NAME], true),
		);

		return array_diff_key($json, $unavailableKeys);
	}

	/**
	 * In copy mode the values of the fields hidden from the saving user are taken from the source on
	 * the server: those fields never reached the form, so without this the copy would be poorer than
	 * the original it is made of. The copy does not show them to the user either.
	 *
	 * Only a field hidden both in the pipeline of the source and in the pipeline of the copy is taken:
	 * a field open in the pipeline of the copy would show the user a value the source does not show
	 * them.
	 *
	 * The client is the one composite field of the card that takes its visible parts out of the form
	 * along with a hidden one: with the company hidden the contacts do not reach the form either, and
	 * the other way round. Such a visible part is taken from the source as well - unless the pipeline
	 * of the source hides it.
	 *
	 * The right to read the source is already checked in {@see getCopiedItemFrom()}; with no source
	 * there is nothing to take, and the copy is assembled of the form alone.
	 *
	 * A value the factory generates is never taken, as on the mobile card
	 * ({@see \Bitrix\CrmMobile\Controller\EntityDetails}): the number is unique, and the copy is given one of its
	 * own after the save, the way a copy whose form sends no number is.
	 *
	 * @param string[] $unavailableFieldNames the fields hidden in the pipeline of the copy
	 */
	private function completeCopyFromSource(array $setData, array $unavailableFieldNames): array
	{
		if ($unavailableFieldNames === [] || !$this->isCopyMode())
		{
			return $setData;
		}

		$source = $this->getCopiedItemFrom();
		if ($source === null)
		{
			return $setData;
		}

		$unavailableInTheSource = $this->getSystemFieldNamesUnavailableIn($source);
		$partsOfTheHiddenClient = ServiceLocator::getInstance()
			->get(CompositeFieldRegistry::class)
			->partsOfTheHiddenClient(EntityType::fromId($this->getEntityTypeID()), $unavailableFieldNames)
		;
		$names = [
			...array_intersect($unavailableFieldNames, $unavailableInTheSource),
			...array_diff($partsOfTheHiddenClient, $unavailableFieldNames, $unavailableInTheSource),
		];

		foreach ($names as $name)
		{
			// A name of a layer of its own - a type of a multifield, say - is not a field of the
			// factory, and the block owning that layer completes a copy of it in its own place.
			$field = $this->factory->getFieldsCollection()->getField($name);
			if (
				array_key_exists($name, $setData)
				|| $field === null
				|| $field->isAutoGenerated()
				|| !$source->hasField($name)
			)
			{
				continue;
			}

			$setData[$name] = $source->get($name);
		}

		return $setData;
	}

	/**
	 * The editors of the client and of the company of ours send their value under a key of their own, not
	 * under the names of the fields. A field hidden from the one who copies takes its value from the
	 * source, so such a key of the request is dropped along with the field.
	 */
	private function withoutEditorsOfFieldsHiddenInTheCopy(array $data): array
	{
		if (!$this->isCopyMode())
		{
			return $data;
		}

		$unavailableFieldNames = $this->getUnavailableSystemFieldNames();
		if (in_array(EditorAdapter::FIELD_CLIENT, $unavailableFieldNames, true))
		{
			unset($data[EditorAdapter::FIELD_CLIENT_DATA_NAME]);
		}
		if (in_array(Item::FIELD_NAME_MYCOMPANY_ID, $unavailableFieldNames, true))
		{
			unset($data[EditorAdapter::FIELD_MY_COMPANY_DATA_NAME]);
		}

		return $data;
	}

	public function compatibleAction(int $entityTypeId, int $entityId): ?Json
	{
		$requestData = $this->request->toArray();
		$action = $requestData['ACTION'];
		if ($action === 'GET_FORMATTED_SUM')
		{
			$sum = (float)$requestData['SUM'];
			$currencyId = (string)$requestData['CURRENCY_ID'];

			return new Json([
				'FORMATTED_SUM' => Money::formatWithCustomTemplate($sum, $currencyId),
				'FORMATTED_SUM_WITH_CURRENCY' => Money::format($sum, $currencyId),
			]);
		}
		if($action === 'SAVE')
		{
			//@codingStandardsIgnoreStart
			// it would be better to use signedParameters, but processing is encapsulated in Engine\Controller
			$this->arParams['ENTITY_TYPE_ID'] = $entityTypeId;
			$this->arParams['ENTITY_ID'] = $entityId;
			//@codingStandardsIgnoreEnd

			$data = array_intersect_key($requestData, [
				Item::FIELD_NAME_TITLE => true,

				Item::FIELD_NAME_ASSIGNED => true,

				Item::FIELD_NAME_OBSERVERS => true,

				EditorAdapter::FIELD_REQUISITE_ID => true,
				EditorAdapter::FIELD_BANK_DETAIL_ID => true,
				Item::FIELD_NAME_MYCOMPANY_ID => true,
				EditorAdapter::FIELD_MY_COMPANY_REQUISITE_ID => true,
				EditorAdapter::FIELD_MY_COMPANY_BANK_DETAIL_ID => true,
			]);

			return new Json($this->saveAction($data));
		}
		if ($action === 'FIND_DUPLICATES')
		{
			$params = is_array($requestData['PARAMS'] ?? null) ? $requestData['PARAMS'] : [];
			if (($params['ENTITY_TYPE_NAME'] ?? '') !== CCrmOwnerType::ResolveName($entityTypeId))
			{
				return new Json(['ERROR' => 'The entity type is not supported in current context.']);
			}

			$search = new DynamicDuplicateSearch($entityTypeId, Container::getInstance()->getContext()->getUserId());

			return new Json($search->find(
				is_array($params['GROUPS'] ?? null) ? $params['GROUPS'] : [],
				is_array($params['IGNORED_ITEMS'] ?? null) ? $params['IGNORED_ITEMS'] : [],
			));
		}

		return null;
	}

	protected function saveRequisites(array $beforeSaveData, array $data): void
	{
		$requisiteInfo = EntityLink::determineRequisiteLinkBeforeSave(
			$this->factory->getEntityTypeId(),
			$this->item->getId(),
			EntityLink::ENTITY_OPERATION_UPDATE,
			$beforeSaveData,
			false,
			$data[EditorAdapter::FIELD_REQUISITE_ID] ?? null,
			$data[EditorAdapter::FIELD_BANK_DETAIL_ID] ?? null,
			$data[EditorAdapter::FIELD_MY_COMPANY_REQUISITE_ID] ?? null,
			$data[EditorAdapter::FIELD_MY_COMPANY_BANK_DETAIL_ID] ?? null
		);

		EntityLink::register(
			$this->factory->getEntityTypeId(),
			$this->item->getId(),
			$requisiteInfo[EditorAdapter::FIELD_REQUISITE_ID] ?? null,
			$requisiteInfo[EditorAdapter::FIELD_BANK_DETAIL_ID] ?? null,
			$requisiteInfo[EditorAdapter::FIELD_MY_COMPANY_REQUISITE_ID] ?? null,
			$requisiteInfo[EditorAdapter::FIELD_MY_COMPANY_BANK_DETAIL_ID] ?? null
		);
	}

	protected function addRecentlyUsedItem(int $entityTypeId, int $id): void
	{
		$identifier = ItemIdentifier::createByParams($entityTypeId, $id);
		if ($identifier === null)
		{
			return;
		}

		$this->addRecentlyUsedItems([$identifier]);
	}

	/**
	 * @param ItemIdentifier[] $identifiers
	 */
	protected function addRecentlyUsedItems(array $identifiers): void
	{
		if (empty($identifiers))
		{
			return;
		}

		// TODO: need to detect category ID when will implement real category params feature
		$categoryParams = CCrmComponentHelper::getEntityClientFieldCategoryParams($this->factory->getEntityTypeId());
		$category = ServiceLocator::getInstance()
			->get(ClientRecentCategoryResolver::class)
			->resolve($this->factory->getEntityTypeId(), $this->getComponentName())
		;

		foreach ($identifiers as $identifier)
		{
			$entityTypeId = $identifier->getEntityTypeId();

			Entity::addLastRecentlyUsedItems(
				$category,
				mb_strtolower(CCrmOwnerType::ResolveName($entityTypeId)),
				[
					[
						'ENTITY_TYPE_ID' => $entityTypeId,
						'ENTITY_ID' => $identifier->getEntityId(),
						'CATEGORY_ID' => $categoryParams[$entityTypeId]['categoryId'] ?? 0,
					]
				]
			);
		}
	}

	protected function getOperation(): Operation
	{
		if($this->operation === null)
		{
			if($this->item->getId() > 0)
			{
				$this->operation = $this->factory->getUpdateOperation($this->item);
			}
			else
			{
				$this->operation = $this->factory->getAddOperation($this->item);
			}
		}

		return $this->operation;
	}

	protected function isDocumentButtonAvailable(): bool
	{
		return (
			!$this->item->isNew()
			&& $this->factory->isDocumentGenerationEnabled()
			&& DocumentGeneratorManager::getInstance()->isDocumentButtonAvailableFor(
				DocumentGeneratorManager::getInstance()->getCrmOwnerTypeProvider($this->getEntityTypeID()),
				$this->getEntityId(),
			)
		);
	}

	protected function getBizprocToolbarButton(): Buttons\Button
	{
		return new Buttons\Button([
			'baseClassName' => 'ui-btn',
			'classList' => [
				'ui-btn-md',
				'ui-btn-light-border',
				'ui-btn-themes',
				'crm-bizproc-starter-icon'
			],
			'onclick' => new Buttons\JsEvent('BX.Crm.ItemDetailsComponent:onClickBizprocTemplates'),
		]);
	}

	protected function getDocumentToolbarButton(): Buttons\Button
	{
		$params = DocumentGeneratorManager::getInstance()->getDocumentButtonParameters(
			DocumentGeneratorManager::getInstance()->getCrmOwnerTypeProvider($this->getEntityTypeID()),
			$this->getEntityId(),
		);

		return Buttons\DocumentButton::create([
			'documentButtonConfig' => $params,
			'domId' => 'crm-document-button',
		]);
	}

	protected function getIntranetBindingMenuParameters(): ?array
	{
		return [
			'SECTION_CODE' => Integration\Intranet\BindingMenu\SectionCode::DETAIL,
			'MENU_CODE' => Integration\Intranet\BindingMenu\CodeBuilder::getMenuCode($this->factory->getEntityTypeId()),
			'CONTEXT' => [
				'ENTITY_ID' => $this->getEntityID(),
			],
		];
	}

	protected function getEditorAttributeConfig(): ?array
	{
		if(!$this->factory->isStagesEnabled())
		{
			return null;
		}

		$entityPhases = [];
		$stages = $this->factory->getStages($this->categoryId);
		foreach($stages as $stage)
		{
			$semantics = 'process';
			if ($stage->getSemantics() === PhaseSemantics::SUCCESS)
			{
				$semantics = 'success';
			}
			elseif ($stage->getSemantics() === PhaseSemantics::FAILURE)
			{
				$semantics = 'failure';
			}
			$entityPhases[] = [
				'id' => $stage->getStatusId(),
				'name' => $stage->getName(),
				'sort' => $stage->getSort(),
				'color' => $stage->getColor(),
				'semantics' => $semantics,
			];
		}

		return [
			'ENTITY_SCOPE' => FieldAttributeManager::getItemConfigScope($this->item),
			'CAPTIONS' => FieldAttributeManager::getCaptionsForEntityWithStages($this->entityTypeId),
			'ENTITY_PHASES' => $entityPhases,
		];
	}

	protected function getServiceUrl(): Uri
	{
		return UrlManager::getInstance()->createByBitrixComponent($this, 'compatible', [
			'entityTypeId' => $this->getEntityTypeID(),
			'entityId' => $this->getEntityID(),
			'sessid' => bitrix_sessid(),
		]);
	}

	private function getDuplicateControlConfig(): array
	{
		if (
			!CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId)
			|| !$this->factory->isMultiFieldsEnabled()
			|| !DuplicateControl::isControlEnabledFor($this->entityTypeId)
		)
		{
			return [];
		}

		Loc::loadMessages(dirname(__DIR__, 3) . '/classes/general/crm_component_helper.php');

		$ignoredItems = [];
		if ($this->entityID > 0)
		{
			$ignoredItems[] = [
				'ENTITY_TYPE_ID' => $this->entityTypeId,
				'ENTITY_ID' => $this->entityID,
			];
		}

		return [
			'enabled' => true,
			'isSingleMode' => $this->entityID > 0,
			'serviceUrl' => (string)$this->getServiceUrl(),
			'entityTypeName' => CCrmOwnerType::ResolveName($this->entityTypeId),
			'groups' => [
				'phone' => [
					'groupType' => 'communication',
					'communicationType' => 'PHONE',
					'groupSummaryTitle' => Loc::getMessage('CRM_COMPONENT_HELPER_DUP_CTRL_PHONE_SUMMARY_TITLE'),
				],
				'email' => [
					'groupType' => 'communication',
					'communicationType' => 'EMAIL',
					'groupSummaryTitle' => Loc::getMessage('CRM_COMPONENT_HELPER_DUP_CTRL_EMAIL_SUMMARY_TITLE'),
				],
			],
			'ignoredItems' => $ignoredItems,
		];
	}

	protected function getEditorContext(): array
	{
		if ($this->context)
		{
			return $this->context;
		}

		$context = [
			'MODE' => $this->mode,
		];
		if ($this->isCopyMode())
		{
			$context['COPY_MODE'] = [
				'SOURCE_ENTITY_ID' => $this->getEntityID(),
			];
		}

		if ($this->isConversionMode() && $this->getConversionWizard())
		{
			$context = array_merge(
				$context,
				$this->getConversionWizard()->prepareEditorContextParams($this->factory->getEntityTypeId())
			);
		}

		if($this->category)
		{
			$context['CATEGORY_ID'] = $this->category->getId();
		}
		//@codingStandardsIgnoreStart
		if(
			!empty($this->arParams['parentTypeId'])
			&& !empty($this->arParams['parentId'])
			&& $this->isRelationExist($this->arParams['parentTypeId'])
		)
		{
			$context[EditorAdapter::CONTEXT_PARENT_TYPE_ID] = (int)$this->arParams['parentTypeId'];
			$context[EditorAdapter::CONTEXT_PARENT_TYPE_NAME] = CCrmOwnerType::ResolveName($context['PARENT_TYPE_ID']);
			$context[EditorAdapter::CONTEXT_PARENT_ID] = (int)$this->arParams['parentId'];
		}
		//@codingStandardsIgnoreEnd

		foreach ($this->parseParentIdsFromRequest() as $fieldName => $parentIdentifier)
		{
			$context[$fieldName] = $parentIdentifier->getEntityId();
		}

		if ($this->isContactsWindowMode)
		{
			$context[ContactsWindow::MODE_KEY] = 'Y';
		}

		$this->context = $context;

		return $this->context;
	}

	protected function isRelationExist(int $parentTypeId): bool
	{
		$identifier = new RelationIdentifier($parentTypeId, $this->getEntityTypeID());

		return Container::getInstance()->getRelationManager()->areTypesBound($identifier);
	}

	/**
	 * @param Request|null $request
	 * @return ItemIdentifier[]
	 */
	public function parseParentIdsFromRequest(Request $request = null): array
	{
		if ($this->parentIdentifiers !== null)
		{
			return $this->parentIdentifiers;
		}
		if (!$request)
		{
			if ($this->request && $this->request instanceof Request)
			{
				$request = $this->request;
			}
		}
		if (!$request)
		{
			$request = Application::getInstance()->getContext()->getRequest();
		}
		$this->parentIdentifiers = [];
		$userPermissions = Container::getInstance()->getUserPermissions();
		$parentRelations = Container::getInstance()->getRelationManager()->getParentRelations($this->getEntityTypeID());
		foreach ($parentRelations as $relation)
		{
			$parentEntityTypeId = $relation->getParentEntityTypeId();
			$entityName = mb_strtolower(CCrmOwnerType::ResolveName($parentEntityTypeId)) . '_id';
			$entityId = (int)$request->get($entityName);
			if ($entityId > 0 && $userPermissions->item()->canRead($parentEntityTypeId, $entityId))
			{
				$fieldName = $this->getEditorFieldNameForParent($relation);
				if ($fieldName)
				{
					$this->parentIdentifiers[$fieldName] = new ItemIdentifier($relation->getParentEntityTypeId(), $entityId);
				}
			}
		}

		return $this->parentIdentifiers;
	}

	protected function getEditorFieldNameForParent(Relation $relation): ?string
	{
		if ($relation->isPredefined())
		{
			return CCrmOwnerType::ResolveName($relation->getParentEntityTypeId()) . '_ID';
		}

		return EditorAdapter::getParentFieldName($relation->getParentEntityTypeId());
	}

	protected function fillParentFields(): void
	{
		$parentItems = $this->parseParentIdsFromRequest();
		foreach ($parentItems as $fieldName => $itemIdentifier)
		{
			if ($this->item->hasField($fieldName))
			{
				$this->item->set($fieldName, $itemIdentifier->getEntityId());
			}
		}
	}

	protected function fillItemFromRequest(): void
	{
		$this->prepareEntityUserFields();
		$this->prepareEntityDataScheme();

		$fieldsValues = [];
		$userFieldsValues = [];
		foreach ($this->userFields as $userFieldName => $userFieldInfo)
		{
			$userFieldsValues[$userFieldName] = ['VALUE' => null];
		}
		\Bitrix\Crm\Entity\EntityEditor::mapRequestData(
			$this->entityDataScheme,
			$fieldsValues,
			$userFieldsValues
		);

		foreach ($fieldsValues as $fieldName => $fieldValue)
		{
			if ($this->item->hasField($fieldName))
			{
				$this->item->set($fieldName, $fieldValue);
			}
		}
		foreach ($userFieldsValues as $fieldName => $fieldValue)
		{
			if ($this->item->hasField($fieldName) && ($fieldValue['VALUE'] ?? null))
			{
				$this->item->set($fieldName, $fieldValue['VALUE']);
			}
		}
	}

	protected function getEntityFieldsInfo()
	{
		return $this->factory->getFieldsInfo();
	}

	protected function getProductsData(): ?array
	{
		return $this->editorAdapter->getSrcItemProductsEntityData();
	}

	protected function tryShowCustomErrors(): bool
	{
		if (empty($this->entityTypeId))
		{
			return false;
		}

		$userPermission = Container::getInstance()->getUserPermissions();

		if (!$this->item)
		{
			EntityDetails\Error::showError(EntityDetails\Error::EntityNotExist, $this->entityTypeId);

			return true;
		}

		if ($this->entityID <= 0)
		{
			if ($this->category)
			{
				if (!$userPermission->entityType()->canAddItemsInCategory($this->entityTypeId, $this->category->getId()))
				{
					EntityDetails\Error::showError(EntityDetails\Error::NoAddPermission, $this->entityTypeId);

					return true;
				}
				elseif (
					!$userPermission->entityType()->canReadItemsInCategory($this->entityTypeId, $this->category->getId())
					|| $this->isIframe()
				)
				{
					EntityDetails\Error::showError(EntityDetails\Error::NoAccessToEntityType, $this->entityTypeId);

					return true;
				}
			}
			else
			{
				if (!$userPermission->entityType()->canAddItems($this->entityTypeId))
				{
					EntityDetails\Error::showError(EntityDetails\Error::NoAddPermission, $this->entityTypeId);

					return true;
				}
				elseif (
					!$userPermission->entityType()->canReadItems($this->entityTypeId)
					|| $this->isIframe()
				)
				{
					EntityDetails\Error::showError(EntityDetails\Error::NoAccessToEntityType, $this->entityTypeId);

					return true;
				}
			}
		}
		else
		{
			if (!$this->checkIfEntityExists())
			{
				EntityDetails\Error::showError(EntityDetails\Error::EntityNotExist, $this->entityTypeId);

				return true;
			}

			if ($this->isCopyMode())
			{
				if (!$userPermission->item()->canReadItemIdentifier(new ItemIdentifier($this->entityTypeId, $this->entityID, $this->category?->getId())))
				{
					EntityDetails\Error::showError(EntityDetails\Error::NoReadPermission, $this->entityTypeId);

					return true;
				}
				elseif (!$userPermission->entityType()->canAddItemsInCategory($this->entityTypeId, $this->category?->getId()))
				{
					EntityDetails\Error::showError(EntityDetails\Error::NoAddPermission, $this->entityTypeId);

					return true;
				}
			}
			else
			{
				if (!$userPermission->entityType()->canReadItems($this->entityTypeId))
				{
					EntityDetails\Error::showError(EntityDetails\Error::NoAccessToEntityType, $this->entityTypeId);

					return true;
				}
				elseif (!$userPermission->item()->canReadItem($this->item))
				{
					EntityDetails\Error::showError(EntityDetails\Error::NoReadPermission, $this->entityTypeId);

					return true;
				}
			}
		}

		return false;
	}

	private function prepareAddressValueForCopy(mixed $value, string $fieldName): mixed
	{
		if (!is_string($value) || $value === '')
		{
			return $value;
		}

		if (preg_match('/^[0-9]+_del$/D', $value) === 1)
		{
			return '';
		}

		if (!Loader::includeModule('fileman') || !Loader::includeModule('location'))
		{
			return $value;
		}

		$addressFields = null;
		try
		{
			$addressFields = \Bitrix\Location\Entity\Address::fromJson($value)->toArray();
		}
		catch (\Exception|\TypeError $exception)
		{
			$valueParts = explode('|', $value);
			$addressId = (int)($valueParts[2] ?? 0);
			if ($addressId > 0)
			{
				$sourceValue = $this->getCopiedItemFrom()?->get($fieldName);
				$sourceValueParts = is_string($sourceValue) ? explode('|', $sourceValue) : [];
				$sourceAddressId = (int)($sourceValueParts[2] ?? 0);
				if ($addressId !== $sourceAddressId)
				{
					$value = $valueParts[0] . '|' . $valueParts[1] . '|0';
				}
			}
			$addressFields = AddressType::getAddressFieldsByValue($value);
		}
		if ($addressFields === null)
		{
			return $value;
		}

		$addressFields['id'] = 0;
		$addressFields['links'] = [];

		return \Bitrix\Main\Web\Json::encode($addressFields);
	}

	/**
	 * In copy mode returns original item being copied
	 */
	protected function getCopiedItemFrom(): ?Item
	{
		if ($this->copiedItemFrom)
		{
			return $this->copiedItemFrom;
		}

		if (
			$this->isCopyMode()
			&& is_array($this->request->get('data')['COPY_MODE'])
		)
		{
			$sourceEntityId = (int)($this->request->get('data')['COPY_MODE']['SOURCE_ENTITY_ID'] ?? 0);
			if ($sourceEntityId > 0)
			{
				if ($this->userPermissionsService->item()->canRead($this->getEntityTypeID(), $sourceEntityId))
				{
					$this->copiedItemFrom = $this->factory->getItem($sourceEntityId);
				}
			}
		}

		return $this->copiedItemFrom;
	}
}
