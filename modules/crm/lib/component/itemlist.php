<?php

namespace Bitrix\Crm\Component;

use Bitrix\Crm\AutomatedSolution\CapabilityAccessChecker;
use Bitrix\Crm\Automation;
use Bitrix\Crm\Category\CategoryPullManager;
use Bitrix\Crm\Category\Entity\Category;
use Bitrix\Crm\Component\EntityList\Settings\PermissionItem;
use Bitrix\Crm\Counter\EntityCounterFactory;
use Bitrix\Crm\Counter\EntityCounterType;
use Bitrix\Crm\Filter\EntityDataProvider;
use Bitrix\Crm\Filter\Filter;
use Bitrix\Crm\Filter\HeaderSections;
use Bitrix\Crm\Filter\ItemDataProvider;
use Bitrix\Crm\Filter\ItemUfDataProvider;
use Bitrix\Crm\Integration;
use Bitrix\Crm\Integration\Analytics\Builder\AbstractBuilder;
use Bitrix\Crm\Integration\Analytics\Builder\Entity\AddOpenEvent;
use Bitrix\Crm\Kanban;
use Bitrix\Crm\Relation\EntityRelationTable;
use Bitrix\Crm\Restriction\AvailabilityManager;
use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Crm\Service;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\UserPermissions\ConfigurationCallSite;
use Bitrix\Crm\Service\UserPermissions\ConfigurationScope;
use Bitrix\Crm\Settings\InvoiceSettings;
use Bitrix\Crm\UI\Tools\NavigationBar;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacySurfaceGuard;
use Bitrix\Crm\V2\Internal\Service\SystemField\SurfaceAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Intranet\CustomSection\Entity\CustomSectionTable;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\UI\Extension;
use Bitrix\Main\Web\Uri;
use Bitrix\UI\Buttons;
use Bitrix\UI\Buttons\Button;
use Bitrix\UI\Buttons\Icon;
use Bitrix\UI\Toolbar;

abstract class ItemList extends Base
{
	protected $navParamName = 'page';
	/** @var ItemDataProvider */
	protected $provider;
	/** @var ItemUfDataProvider */
	protected $ufProvider;
	/** @var EntityDataProvider[] */
	protected array $additionalProviders = [];
	/** @var Filter */
	protected $filter;
	protected $users;
	/** @var Category */
	protected $category;
	/** @var Service\Factory */
	protected $factory;
	/** @var Kanban\Entity */
	protected $kanbanEntity;
	/** @var string */
	protected $intranetBindingMenuViewHtml;
	protected ?string $counterPanelViewHtml = null;

	protected function init(): void
	{
		parent::init();

		if($this->getErrors())
		{
			return;
		}

		//@codingStandardsIgnoreStart
		$entityTypeId = (int)$this->arParams['entityTypeId'];
		//@codingStandardsIgnoreEnd
		$type = Service\Container::getInstance()->getTypeByEntityTypeId($entityTypeId);
		if (!$type && \CCrmOwnerType::isDynamicTypeBasedStaticEntity($entityTypeId))
		{
			// force creating type
			if ($entityTypeId === \CCrmOwnerType::SmartInvoice)
			{
				Service\Factory\SmartInvoice::createTypeIfNotExists();
			}
			elseif ($entityTypeId === \CCrmOwnerType::SmartDocument)
			{
				Service\Factory\SmartDocument::createTypeIfNotExists();
			}
			elseif ($entityTypeId === \CCrmOwnerType::SmartB2eDocument)
			{
				Service\Factory\SmartB2eDocument::createTypeIfNotExists();
			}
			$type = Service\Container::getInstance()->getTypeByEntityTypeId($entityTypeId);
		}
		if (!$type)
		{
			$this->errorCollection[] = new Error(Loc::getMessage('CRM_TYPE_TYPE_NOT_FOUND'));
			return;
		}

		$this->entityTypeId = $type->getEntityTypeId();

		// a list embedded in a card tab is not the section, so it must not change the view the user chose there
		if (!$this->isEmbedded())
		{
			$this->router->setCurrentListView($this->entityTypeId, $this->getListViewType());
		}

		$this->factory = Service\Container::getInstance()->getFactory($this->entityTypeId);

		$this->kanbanEntity = Kanban\Entity::getInstance($this->factory->getEntityName());
		if ($this->isRecurring())
		{
			$this->kanbanEntity->setIsRecurring();
		}

		if($this->factory->isCategoriesSupported())
		{
			$category = $this->initCategory();
			if (!is_null($category))
			{
				$this->category = $category;
				$this->kanbanEntity->setCategoryId($this->category->getId());
			}
		}

		if ($this->category)
		{
			$canReadThisCategory = $this->userPermissions->entityType()->canReadItemsInCategory(
				$this->entityTypeId,
				$this->category->getId()
			);
		}
		else
		{
			$canReadThisCategory = $this->userPermissions->entityType()->canReadItems($this->entityTypeId);
		}
		if (!$canReadThisCategory)
		{
			if($this->factory->isCategoriesEnabled())
			{
				// if user can not read current category, but can read some another - make the redirect there.
				foreach ($this->factory->getCategories() as $category)
				{
					if ($this->userPermissions->entityType()->canReadItemsInCategory($this->entityTypeId, $category->getId()))
					{
						LocalRedirect(
							$this->router->getItemListUrlInCurrentView(
								$this->entityTypeId,
								$category->getId()
							)
						);
						return;
					}
				}
			}
			$this->errorCollection[] = new Error(Loc::getMessage('CRM_COMMON_ERROR_ACCESS_DENIED'));
			return;
		}

		$filterFactory = Container::getInstance()->getFilterFactory();
		$settings = $filterFactory->getSettings(
			$this->factory->getEntityTypeId(),
			$this->getGridId(),
			[
				'categoryId' => $this->getCategoryId(),
				'type' => $type,
				'isRecurring' => $this->isRecurring(),
			],
		);
		$this->provider = $filterFactory->getDataProvider($settings);

		$this->ufProvider = $filterFactory->getUserFieldDataProvider($settings);
		$this->additionalProviders = HeaderSections::getInstance()->additionalProviders($settings, $filterFactory);

		$this->filter = $filterFactory->createFilter($settings->getID(), $this->provider, $this->additionalProviders);

		EntityRelationTable::initiateClearingDuplicateSourceElementsWithInterval($this->factory->getEntityTypeId());
	}

	protected function isRecurring(): bool
	{
		return false;
	}

	protected function getGridId(): string
	{
		return $this->kanbanEntity->getGridId();
	}

	/**
	 * @return Category|null - returns null if no category is selected
	 */
	protected function initCategory(): ?Category
	{
		//@codingStandardsIgnoreStart
		$categoryId = (int) ($this->arParams['categoryId'] ?? null);
		//@codingStandardsIgnoreEnd
		$optionName = 'current_' . mb_strtolower($this->factory->getEntityName()) . '_category';

		if ($categoryId <= 0)
		{
			if (!$this->factory->isCategoriesEnabled())
			{
				return $this->factory->createDefaultCategoryIfNotExist();
			}

			\CUserOptions::DeleteOption('crm', $optionName);

			return null;
		}

		$category = $this->factory->getCategory($categoryId);

		if (!$category)
		{
			\CUserOptions::DeleteOption('crm', $optionName);

			$this->errorCollection[] = new Error(Loc::getMessage('CRM_TYPE_CATEGORY_NOT_FOUND_ERROR'));

			return null;
		}

		\CUserOptions::SetOption('crm', $optionName, $categoryId);

		return $category;
	}

	//@codingStandardsIgnoreStart
	public function onPrepareComponentParams($arParams): array
	{
		$this->fillParameterFromRequest('categoryId', $arParams);
		$this->fillParameterFromRequest('entityTypeId', $arParams);

		return parent::onPrepareComponentParams($arParams);
	}
	//@codingStandardsIgnoreEnd

	protected function getCategoryId(): ?int
	{
		return $this->category?->getId();
	}

	protected function getToolbarParameters(): array
	{
		$buttons = [];

		$container = Service\Container::getInstance();
		$dynamicTypesLimit = RestrictionManager::getDynamicTypesLimitRestriction();
		$isTypeSettingsRestricted = $dynamicTypesLimit->isTypeSettingsRestricted($this->entityTypeId);

		$isDefaultCategory = false;
		$category = $this->category;
		if (!$category && $this->factory->isCategoriesSupported())
		{
			$category = $this->factory->getDefaultCategory();
			$isDefaultCategory = true;
		}

		$isEnabled = $container->getUserPermissions()->entityType()->canAddItemsInCategory(
			$this->entityTypeId,
			$category?->getId()
		);

		$addButtonParameters = $this->getAddButtonParameters(!$isEnabled);
		if (!$isEnabled && $isDefaultCategory)
		{
			$availableCategory = $this->getFirstAvailableForAddCategory();
			if ($availableCategory !== null)
			{
				$addButtonParameters = $this->getAddButtonParameters(false, $availableCategory->getId());
			}
		}

		if ($isTypeSettingsRestricted)
		{
			$addButtonParameters['onclick'] = $isEnabled ? $dynamicTypesLimit->getShowFeatureJsHandler() : null;
			unset($addButtonParameters['link']);
		}
		$buttons[Toolbar\ButtonLocation::AFTER_TITLE][] = new Buttons\Button($addButtonParameters);

		if (!$this->isRecurring() && $this->factory->isCategoriesEnabled())
		{
			$categories = $this->userPermissions->category()->filterAvailableForReadingCategories(
				$this->factory->getCategories()
			);
			if (count($categories) > 1 || $this->canOpenSalesTunnels())
			{
				$buttonConfig = [
					'icon' => defined('Bitrix\UI\Buttons\Icon::FUNNEL') ? Icon::FUNNEL : '',
					'color' => Buttons\Color::LIGHT_BORDER,
					'className' => 'ui-btn ui-btn-themes ui-btn-light-border ui-btn-dropdown ui-toolbar-btn-dropdown',
					'text' => $this->category ? $this->category->getName() : Loc::getMessage('CRM_TYPE_TOOLBAR_ALL_ITEMS'),
					'menu' => [
						'items' => $this->getToolbarCategories($categories), //Tools\ToolBar::mapItems(),
					],
					'maxWidth' => '400px',
					'dataset' => [
						'role' => 'bx-crm-toolbar-categories-button',
						'entity-type-id' => $this->factory->getEntityTypeId(),
						'category-id' => $this->category?->getId(),
						'toolbar-collapsed-icon' => defined('Bitrix\UI\Buttons\Icon::FUNNEL') ? Icon::FUNNEL : '',
					],
				];

				if ($this->factory->isCountersEnabled())
				{
					$counterValue = $this->getCounterValue(null);
					if ($counterValue > 0)
					{
						$buttonConfig['counter'] = $counterValue;
					}
				}

				CategoryPullManager::getInstance()->subscribe(
					Container::getInstance()->getUserPermissions()->getUserId(),
					CategoryPullManager::EVENT_CATEGORIES_UPDATED,
				);

				$buttons[Toolbar\ButtonLocation::AFTER_TITLE][] = new Buttons\Button($buttonConfig);
			}
		}

		$settingsItems = $this->getToolbarSettingsItems();
		// a bit of hardcode to avoid components copying
		if (
			$this->entityTypeId === \CCrmOwnerType::SmartInvoice
			&& Container::getInstance()->getUserPermissions()->entityType()->canReadItems(\CCrmOwnerType::Invoice)
		)
		{
			if (!$this->isRecurring() && !InvoiceSettings::getCurrent()->isOldInvoicesEnabled())
			{
				$settingsItems[] = [
					'text' => \CCrmOwnerType::GetCategoryCaption(\CCrmOwnerType::Invoice),
					'href' => $this->router->getItemListUrlInCurrentView(\CCrmOwnerType::Invoice),
					'onclick' => new Buttons\JsHandler('BX.Crm.Router.Instance.closeSettingsMenu'),
				];
			}

			$currentListView = Container::getInstance()->getRouter()->getCurrentListView(\CCrmOwnerType::SmartInvoice);
			$availableViews = [\Bitrix\Crm\Service\Router::LIST_VIEW_LIST, \Bitrix\Crm\Service\Router::LIST_VIEW_KANBAN];
			if (in_array($currentListView, $availableViews, true))
			{
				$einvoiceToolbarSettings = new Integration\Rest\EInvoiceApp\ToolbarSettings();
				$settingsItems = array_merge(
					$settingsItems,
					$einvoiceToolbarSettings->getItems(),
				);
			}
		}

		$type = Service\Container::getInstance()->getTypeByEntityTypeId($this->entityTypeId);
		$customSectionId = $type ? $type->getCustomSectionId() : 0;
		if (
			$customSectionId > 0
			&& Container::getInstance()->getUserPermissions()->automatedSolution()->canEdit()
			&& Loader::includeModule('rest')
			&& is_callable('\Bitrix\Rest\Marketplace\Url::getConfigurationPlacementUrl')
			&& RestrictionManager::getAutomatedSolutionExportImportRestriction()->hasPermission()
		)
		{
			$customSectionCode = $this->getCustomSectionCodeById($customSectionId) ?? '';
			if ($customSectionCode !== '')
			{
				$settingsItems[] = [
					'text' => Loc::getMessage('CRM_COMPONENT_ITEM_LIST_AUTOMATED_SOLUTION_EXPORT_IMPORT_ITEM'),
					'href' =>
						(
							new Uri(
								\Bitrix\Rest\Marketplace\Url::getConfigurationPlacementUrl(
									'automated_solution_one',
									'dynamic_type_list'
								)
							)
						)->addParams(['additional' => ['automatedSolutionCode' => $customSectionCode]])
					,
					'onclick' => new Buttons\JsHandler('BX.Crm.Router.Instance.closeSettingsMenu'),
				];
			}
		}

		if ($this->factory->isRecurringEnabled())
		{
			if (($this->arParams['isRecurring'] ?? false) === true)
			{
				$text = (
				$this->entityTypeId === \CCrmOwnerType::SmartInvoice
					? Loc::getMessage('CRM_COMPONENT_ITEM_LIST_SMART_INVOICE')
					: Loc::getMessage('CRM_COMPONENT_ITEM_LIST')
				);
				$link = $this->router->getItemListUrl($this->entityTypeId, $this->getCategoryId());
			}
			else
			{
				$text = (
				$this->entityTypeId === \CCrmOwnerType::SmartInvoice
					? Loc::getMessage('CRM_COMPONENT_ITEM_RECURRING_LIST_SMART_INVOICE')
					: Loc::getMessage('CRM_COMPONENT_ITEM_RECURRING_LIST')
				);

				$link = $this->router->getItemRecurringListUrl($this->entityTypeId, $this->getCategoryId());
			}

			if ($link)
			{
				$settingsItems[] = [
					'text' => $text,
					'href' => $link,
					'onclick' => new Buttons\JsCode(
						'BX.Crm.Router.Instance.closeToolbarSettingsMenuRecursively(...arguments);'
						. 'BX.Crm.Page.openSlider("' . $link . '");'
					),
				];
			}
		}

		if (
			$this->entityTypeId === \CCrmOwnerType::SmartB2eDocument
			&& Loader::includeModule('sign')
			&& class_exists(\Bitrix\Sign\Access\AccessController::class)
			&& class_exists(\Bitrix\Sign\Access\ActionDictionary::class)
			&& class_exists(\Bitrix\Sign\FeatureResolver::class)
			&& \Bitrix\Sign\FeatureResolver::instance()->released('repeatTestSigning')
			&& \Bitrix\Main\UI\Extension::register('sign.onboarding')
			&& Application::getInstance()->getLicense()->getRegion() === 'ru'
		)
		{
			\Bitrix\Main\UI\Extension::load(['sign.onboarding']);
			$accessController = (new \Bitrix\Sign\Access\AccessController(CurrentUser::get()->getId()));
			$hasSigningPermissions = $accessController->check(\Bitrix\Sign\Access\ActionDictionary::ACTION_B2E_DOCUMENT_ADD)
				&& $accessController->check(\Bitrix\Sign\Access\ActionDictionary::ACTION_B2E_DOCUMENT_EDIT);

			if ($hasSigningPermissions)
			{
				$settingsItems[] = [
					'text' => Loc::getMessage('CRM_COMPONENT_ITEM_LIST_TEST_SIGNING'),
					'onclick' => new Buttons\JsHandler('BX.Sign.Onboarding.closeSettingsMenuAndOpenTestSigningSlider'),
				];
			}
		}

		$permissionItem = PermissionItem::createByEntity($this->entityTypeId, $this->getCategoryId());
		$permissionItem->setAnalytics($this->getAnalytics());
		if ($permissionItem->canShow())
		{
			$settingsItems[] = $permissionItem->delimiter();
			$settingsItems[] = $permissionItem->toArray();
		}

		if (count($settingsItems) > 0)
		{
			$settingsButton = new Buttons\SettingsButton([
				'menu' => [
					'id' => 'crm-toolbar-settings-menu',
					'items' => $settingsItems,
					'offsetLeft' => 20,
					'closeByEsc' => true,
					'angle' => true,
				],
			]);
			$settingsButton->addAttribute('id', static::TOOLBAR_SETTINGS_BUTTON_ID);
			$buttons[Toolbar\ButtonLocation::RIGHT][] = $settingsButton;
		}

		//@codingStandardsIgnoreStart
		$parameters = [
			'buttons' => $buttons,
			'filter' => $this->prepareFilter(),
			'views' => $this->getToolbarViews(),
			'isWithFavoriteStar' => true,
			// shrink title for dynamic types, they can have very long names
			'isTitleNoShrink' => !\CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId),
			'entityTypeName' => \CCrmOwnerType::ResolveName($this->entityTypeId),
			'categoryId' => $this->arResult['categoryId'],
			'pathToEntityList' => '/crm/type/' . $this->entityTypeId,
		];
		//@codingStandardsIgnoreEnd

		if ($this->isEmbedded())
		{
			$this->arResult['filter'] = $parameters['filter'];
		}

		return array_merge(parent::getToolbarParameters(), $parameters);
	}

	private function getFirstAvailableForAddCategory(): ?Category
	{
		$availableCategories = $this->getAvailableForAddCategories();

		return $availableCategories[0] ?? null;
	}

	private function getAvailableForAddCategories(): array
	{
		$categories = $this->factory->getCategories();

		return $this->userPermissions->category()->filterAvailableForAddingCategories($categories);
	}

	protected function getToolbarSettingsItems(): array
	{
		$settingsItems = [];

		$userPermissions = $this->userPermissions;
		if ($userPermissions->dynamicType()->canUpdate((int)$this->entityTypeId))
		{
			$typeDetailUrl = $this->router->getTypeDetailUrl($this->entityTypeId)->addParams([
				'c_sub_section' => Integration\Analytics\Dictionary::ELEMENT_SETTINGS_BUTTON,
			]);
			$typeDetailListUrl = $this->getTypeDetailSliderFallbackUrl();
			if ($typeDetailListUrl)
			{
				$typeDetailListUrl->addParams([
					'openTypeDetailSlider' => 'Y',
					'c_sub_section' => Integration\Analytics\Dictionary::ELEMENT_SETTINGS_BUTTON,
				]);
			}
			$typeDetailOnClick = new Buttons\JsCode(
				'arguments[0].preventDefault();'
				. 'BX.Crm.Router.Instance.closeSettingsMenu(arguments[0], arguments[1]);'
				. 'BX.Crm.Router.Instance.openTypeDetail(' . (int)$this->entityTypeId . ', null, {'
				. 'c_sub_section: \''
				. \CUtil::JSEscape(Integration\Analytics\Dictionary::ELEMENT_SETTINGS_BUTTON)
				. '\'});'
			);

			$settingsItems[] = [
				'text' => Loc::getMessage('CRM_TYPE_TYPE_SETTINGS'),
				'href' => $typeDetailListUrl ?? $typeDetailUrl,
				'onclick' => $typeDetailOnClick,
				'dataset' => [
					'testid' => 'crm-item-list-settings-type-settings',
				],
			];
		}
		$type = Container::getInstance()->getTypeByEntityTypeId($this->entityTypeId);
		$automatedSolutionId = (int)$type?->getCustomSectionId();
		if ($automatedSolutionId > 0 && $userPermissions->automatedSolution()->canEdit($automatedSolutionId))
		{
			$automatedSolutionUrl = $this->router->getAutomatedSolutionDetailUrl($automatedSolutionId);
			if ($automatedSolutionUrl)
			{
				$settingsItems[] = [
					'text' => Loc::getMessage('CRM_COMPONENT_ITEM_LIST_WORKSPACE_SETTINGS_ITEM'),
					'href' => $automatedSolutionUrl,
					'onclick' => new Buttons\JsHandler('BX.Crm.Router.Instance.closeSettingsMenu'),
					'dataset' => [
						'testid' => 'crm-item-list-settings-automated-solution',
					],
				];
			}
		}
		$configuration = $userPermissions->configuration();
		$scope = ConfigurationScope::ofEntityType((int)$this->entityTypeId);
		if (
			$configuration->canManageFields(ConfigurationCallSite::FieldsSettingsMenu, $scope)
			|| $configuration->canDeleteFields(ConfigurationCallSite::FieldsSettingsMenu, $scope)
		)
		{
			$dynamicTypesLimit = RestrictionManager::getDynamicTypesLimitRestriction();
			$isTypeSettingsRestricted = $dynamicTypesLimit->isTypeSettingsRestricted($this->entityTypeId);
			if ($isTypeSettingsRestricted)
			{
				$settingsItems[] = [
					'text' => Loc::getMessage('CRM_TYPE_TYPE_FIELDS_SETTINGS'),
					'onclick' => $dynamicTypesLimit->getShowFeatureJsHandler(),
					'dataset' => [
						'testid' => 'crm-item-list-settings-fields',
					],
				];
			}
			else
			{
				$settingsItems[] = [
					'text' => Loc::getMessage('CRM_TYPE_TYPE_FIELDS_SETTINGS'),
					'href' => $this->router->getUserFieldListUrl($this->entityTypeId),
					'onclick' => new Buttons\JsHandler('BX.Crm.Router.Instance.closeSettingsMenu'),
					'dataset' => [
						'testid' => 'crm-item-list-settings-fields',
					],
				];
			}
		}

		return $settingsItems;
	}

	private function getTypeDetailSliderFallbackUrl(): ?Uri
	{
		if (
			$this->router->getCurrentListView($this->entityTypeId) === Service\Router::LIST_VIEW_KANBAN
			&& $this->factory->isStagesEnabled()
		)
		{
			$url = $this->router->getKanbanUrl($this->entityTypeId, $this->getCategoryId());
			if ($url !== null && $url->getUri() !== '')
			{
				return $url;
			}
		}

		return $this->router->getItemListUrl($this->entityTypeId, $this->getCategoryId());
	}

	//@codingStandardsIgnoreStart
	protected function prepareFilter(): array
	{
		$limits = null;
		$searchRestriction = RestrictionManager::getSearchLimitRestriction();
		if($searchRestriction->isExceeded($this->entityTypeId))
		{
			$limits = $searchRestriction->prepareStubInfo([
				'ENTITY_TYPE_ID' => $this->entityTypeId,
			]);
		}

		return [
			'FILTER_ID' => $this->getGridId(),
			'GRID_ID' => $this->getGridId(),
			'FILTER' => $this->getDefaultFilterFields(),
			'FILTER_PRESETS' => $this->getDefaultFilterPresets(),
			'ENABLE_LABEL' => true,
			'RESET_TO_DEFAULT_MODE' => true,
			'DISABLE_SEARCH' => false,
			'ENABLE_LIVE_SEARCH' => true,
			'LIMITS' => $limits,
			'ENABLE_ADDITIONAL_FILTERS' => true,
			'ENABLE_FIELDS_SEARCH' => 'Y',
			'HEADERS_SECTIONS' => $this->getHeaderSections(),
			'CONFIG' => [
				'popupColumnsCount' => 4,
				'popupWidth' => 800,
				'showPopupInCenter' => true,
			],
			'USE_CHECKBOX_LIST_FOR_SETTINGS_POPUP' => (
				$this->arParams['useCheckboxListForSettingsPopup'] ?? ModuleManager::isModuleInstalled('ui')
			),
			'RESTRICTED_FIELDS' => $this->arResult['restrictedFields'] ?? [],
		];
	}
	//@codingStandardsIgnoreEnd

	protected function getDefaultFilterFields(): array
	{
		return $this->filter->getFieldArrays();
	}

	protected function getDefaultFilterPresets(): array
	{
		return $this->kanbanEntity->getFilterPresets();
	}

	protected function getHeaderSections(): array
	{
		$sections = HeaderSections::getInstance()->sections($this->factory);
		if (!EntityType::isValid((int)$this->entityTypeId))
		{
			return $sections;
		}

		// The groups of a client whose binding is closed to the reader have neither columns nor fields left.
		// The availability is read from the locator, as the columns and the client providers of the list read it.
		$categoryId = $this->getCategoryId();
		$closedNames = ServiceLocator::getInstance()->get(SurfaceAvailability::class)->unavailableNames(
			EntityType::fromId((int)$this->entityTypeId),
			$categoryId === null ? null : [$categoryId],
			$this->userPermissions->getUserId(),
			NameDictionary::Legacy,
		);

		return LegacySurfaceGuard::withoutSectionsOfClosedClients($sections, $closedNames);
	}

	protected function getToolbarViews(): array
	{
		$views = [];

		if ($this->isRecurring())
		{
			return $views;
		}

		if ($this->factory->isCountersEnabled())
		{
			$views['COUNTER_PANEL'] = $this->getCounterPanelView();
		}

		if ($this->isIntranetBindingMenuViewAvailable())
		{
			$views[] = $this->getIntranetBindingMenuView();
		}

		$isStagesEnabled = $this->factory->isStagesEnabled();
		$isActivitiesAvailable = $this->factory->isCountersEnabled() && $this->isActivitiesModeSupported();

		if ($isStagesEnabled)
		{
			$views[Service\Router::LIST_VIEW_KANBAN] = [
				'title' => Loc::getMessage('CRM_COMMON_KANBAN'),
				'url' => $this->router->getKanbanUrl($this->entityTypeId, $this->getCategoryId()),
				'isActive' => false,
			];
		}

		if ($isStagesEnabled || $isActivitiesAvailable)
		{
			$views[Service\Router::LIST_VIEW_LIST] = [
				'title' => Loc::getMessage('CRM_COMMON_LIST'),
				'url' => $this->router->getItemListUrl($this->entityTypeId, $this->getCategoryId()),
				'isActive' => true,
			];
		}

		if ($isStagesEnabled && $this->isDeadlinesModeSupported())
		{
			$views[Service\Router::LIST_VIEW_DEADLINES] = [
				'title' => Loc::getMessage('CRM_COMMON_DEADLINES'),
				'url' => $this->router->getDeadlinesUrl($this->entityTypeId, $this->getCategoryId()),
				'isActive' => false,
			];
		}

		if ($isActivitiesAvailable)
		{
			$views[Service\Router::LIST_VIEW_ACTIVITY] = [
				'title'    => Loc::getMessage('CRM_COMMON_ACTIVITY'),
				'url'      => $this->router->getActivityUrl($this->entityTypeId, $this->getCategoryId()),
				'isActive' => false,
			];
		}

		if (
			$this->isAutomationButtonAvailable()
			&& Automation\Factory::isAutomationAvailable($this->entityTypeId)
			&& Loader::includeModule('ui')
		)
		{
			$dynamicTypesLimit = RestrictionManager::getDynamicTypesLimitRestriction();
			$isTypeSettingsRestricted = $dynamicTypesLimit->isTypeSettingsRestricted($this->entityTypeId);
			if ($isTypeSettingsRestricted)
			{
				$onClick = (new Buttons\JsCode($dynamicTypesLimit->getShowFeatureJsFunctionString()))->getCode();
				$buttonHtml = (new NavigationBar([]))->getRobotButtonHtml($this->factory->getEntityName(), '', $onClick);
			}
			elseif (!Container::getInstance()->getIntranetToolsManager()->checkRobotsAvailability())
			{
				$onClick = (new Buttons\JsCode(AvailabilityManager::getInstance()->getRobotsAvailabilityLock()))->getCode();
				$buttonHtml = (new NavigationBar([]))->getRobotButtonHtml($this->factory->getEntityName(), '', $onClick);
			}
			else
			{
				$categoryId = $this->getCategoryId();
				if (is_null($categoryId) && $this->factory->isCategoriesSupported())
				{
					$categoryId = $this->factory->createDefaultCategoryIfNotExist()->getId();
				}
				$url = $this->router->getAutomationUrl(
					$this->entityTypeId,
					$categoryId
				);

				$buttonHtml = (new NavigationBar([]))->getRobotButtonHtml($this->factory->getEntityName(), $url);
			}

			if ($buttonHtml)
			{
				$views[] = [
					'html' => $buttonHtml,
					'isActive' => false,
					'position' => Toolbar\ButtonLocation::RIGHT,
				];
			}
		}

		return $views;
	}

	protected function isIntranetBindingMenuViewAvailable(): bool
	{
		return !empty($this->getIntranetBindingMenuViewHtml());
	}

	protected function getIntranetBindingMenuView(): array
	{
		return [
			'html' => $this->getIntranetBindingMenuViewHtml(),
			'position' => Toolbar\ButtonLocation::RIGHT,
			'isActive' => false,
		];
	}

	protected function getIntranetBindingMenuViewHtml(): ?string
	{
		if (!is_string($this->intranetBindingMenuViewHtml))
		{
			ob_start();

			\Bitrix\Main\UI\Extension::load('bizproc.script');
			$this->getApplication()->IncludeComponent(
				'bitrix:intranet.binding.menu',
				'',
				[
					'SECTION_CODE' => Integration\Intranet\BindingMenu\SectionCode::SWITCHER,
					'MENU_CODE' => Integration\Intranet\BindingMenu\CodeBuilder::getMenuCode(
						$this->factory->getEntityTypeId(),
					),
				]
			);

			$this->intranetBindingMenuViewHtml = ob_get_clean();
		}

		return $this->intranetBindingMenuViewHtml;
	}

	protected function getCounterPanelView(): array
	{
		// remove this after UI release
		$position = defined('\Bitrix\UI\Toolbar\ButtonLocation::AFTER_NAVIGATION')
			? Toolbar\ButtonLocation::AFTER_NAVIGATION
			: 'after_navigation';

		return [
			'html' => $this->getCounterPanelViewHtml(),
			'position' => $position,
			'isActive' => false,
		];
	}

	protected function getCounterPanelViewHtml(): ?string
	{
		if ($this->counterPanelViewHtml === null)
		{
			ob_start();
			//@codingStandardsIgnoreStart
			$this->getApplication()->IncludeComponent(
				'bitrix:crm.entity.counter.panel',
				'',
				[
					'ENTITY_TYPE_NAME' => $this->arResult['entityTypeName'],
					'EXTRAS' => $this->arResult['categoryId'] > 0 ? ['CATEGORY_ID' => $this->arResult['categoryId']] : [],
					'PATH_TO_ENTITY_LIST' => '/crm/type/' . $this->entityTypeId,
					'RETURN_AS_HTML_MODE' => true,
				]
			);
			//@codingStandardsIgnoreEnd
			$this->counterPanelViewHtml = ob_get_clean();
		}
		return $this->counterPanelViewHtml;
	}

	protected function getToolbarCategories(array $categories): array
	{
		$menu = parent::getToolbarCategories($categories);

		foreach ($menu as &$item)
		{
			$counterValue = 0;
			if ($this->factory->isCountersEnabled())
			{
				$counterValue = $this->getCounterValue($item['categoryId']);
			}

			$item = $this->formatToolbarCategory($item, $counterValue);
		}
		unset($item);

		if ($this->canOpenSalesTunnels())
		{
			$menu[] = [
				'delimiter' => true,
			];
			$dynamicTypesLimit = RestrictionManager::getDynamicTypesLimitRestriction();
			$isTypeSettingsRestricted = $dynamicTypesLimit->isTypeSettingsRestricted($this->entityTypeId);
			if ($isTypeSettingsRestricted)
			{
				$menu[] = [
					'text' => Loc::getMessage('CRM_TYPE_CATEGORY_SETTINGS'),
					'onclick' => $dynamicTypesLimit->getShowFeatureJsHandler(),
				];
			}
			else
			{
				$menu[] = [
					'text' => Loc::getMessage('CRM_TYPE_CATEGORY_SETTINGS'),
					'href' => $this->router->getCategoryListUrl($this->entityTypeId),
				];
			}
		}

		return $menu;
	}

	/**
	 * Whether the funnel settings entry of the funnel menu is offered. The screen behind it,
	 * `crm.sales.tunnels`, admits whoever may manage funnels, stages or tunnels; the entry is offered on
	 * the first two, as the deal toolbar does - a full CRM administrator is not required.
	 */
	protected function canOpenSalesTunnels(): bool
	{
		$configuration = $this->userPermissions->configuration();
		$scope = ConfigurationScope::ofEntityType((int)$this->entityTypeId);

		return
			$configuration->canManageFunnels(ConfigurationCallSite::SalesTunnelsComponent, $scope)
			|| $configuration->canManageStages(ConfigurationCallSite::SalesTunnelsComponent, $scope)
		;
	}

	protected function formatToolbarCategory(array $item, int $counterValue): array
	{
		if (!isset($item['name']))
		{
			return $item;
		}

		$item['title'] = $item['name'];
		$item['html'] = sprintf(
			'<span class="crm-toolbar-category-menu-item-name">%s</span>',
			htmlspecialcharsbx($item['name']),
		);
		if ($counterValue > 0)
		{
			$item['html'] .= sprintf(
				'<span class="crm-toolbar-category-menu-item-counter main-buttons-item-counter">%d</span>',
				$counterValue,
			);
		}

		unset($item['name'], $item['text']);
		$item['className'] = trim(
			'menu-popup-no-icon crm-toolbar-category-menu-item ' . ($item['className'] ?? '')
		);

		return $item;
	}

	abstract protected function getListViewType(): string;

	protected function getAddButtonParameters(bool $isDisabled = false, int $forcedCategoryId = null): array
	{
		$rawLink = $this->router->getItemDetailUrl(
			$this->entityTypeId,
			0,
			$forcedCategoryId ?? $this->getCategoryId(),
		);

		$analyticsEventBuilder = AddOpenEvent::createDefault($this->entityTypeId);
		$this->configureAnalyticsEventBuilder($analyticsEventBuilder);
		$analyticsEventBuilder->setElement(\Bitrix\Crm\Integration\Analytics\Dictionary::ELEMENT_CREATE_BUTTON);

		$link = $analyticsEventBuilder
			->buildUri($rawLink)
			->getUri()
		;

		// disabled button configuration
		$disabledButtonDataset = [];
		$disabledButtonClass = '';

		if ($isDisabled)
		{
			$link = null;

			if ($this->entityTypeId === \CCrmOwnerType::SmartInvoice)
			{
				$hintMsg = 'CRM_SMART_INVOICE_ADD_HINT';
			}
			else
			{
				$isLocked = CapabilityAccessChecker::getInstance()->isLockedEntityType($this->entityTypeId);
				$hintMsg = $isLocked ? 'CRM_TYPE_AUTOMATED_SOLUTION_LOCKED_ITEM_ADD_HINT' : 'CRM_TYPE_ITEM_ADD_HINT';
			}

			$disabledButtonDataset = [
				'hint' => Loc::getMessage($hintMsg),
				'hint-no-icon' => '',
			];
			$disabledButtonClass = 'ui-btn-disabled-ex'; // to correct display hint
		}

		$buttonTitle = Loc::getMessage('CRM_COMMON_ACTION_CREATE_' . $this->entityTypeId);
		if (!$buttonTitle)
		{
			$buttonTitle = Loc::getMessage('CRM_COMMON_ACTION_CREATE');
		}

		$btnParameters = [
			'color' => Buttons\Color::SUCCESS,
			'text' => $buttonTitle,
			'link' => $link,
			'dataset' => $disabledButtonDataset,
			'className' => $disabledButtonClass,
		];

		$createByForm = new Service\StartCatalog\CreateByForm();
		if (!$isDisabled && $createByForm->isEnabled($this->entityTypeId))
		{
			// the address of the card stays on the button: it is what a new tab and a browser without
			// javascript fall back to
			$btnParameters['dataset'] = array_merge(
				$btnParameters['dataset'],
				$createByForm->getOpenDataset(
					$this->entityTypeId,
					['categoryId' => $forcedCategoryId ?? $this->getCategoryId()],
				),
			);

			Extension::load([Service\StartCatalog\CreateByForm::JS_EXTENSION]);
		}

		$event = new \Bitrix\Main\Event(
			'crm',
			'onGetComponentItemListAddBtnParameters',
			[
				'btnParameters' => $btnParameters,
				'entityTypeId' => $this->entityTypeId,
			]
		);
		$event->send();
		$eventResults = $event->getResults();
		foreach ($eventResults as $eventResult)
		{
			$parameters = $eventResult->getParameters();
			if ($eventResult->getType() !== $eventResult::SUCCESS)
			{
				continue;
			}
			if (!is_array($parameters) || !is_string($parameters['link'] ?? null))
			{
				continue;
			}
			$btnParameters['link'] = $parameters['link'];

			return $btnParameters;
		}

		return $btnParameters;
	}

	//@codingStandardsIgnoreStart
	protected function configureAnalyticsEventBuilder(AbstractBuilder $builder): void
	{
		if ($this->isEmbedded())
		{
			if (!empty($this->arParams['ANALYTICS']['c_section']) && is_string($this->arParams['ANALYTICS']['c_section']))
			{
				$builder->setSection($this->arParams['ANALYTICS']['c_section']);
			}
			if (
				!empty($this->arParams['ANALYTICS']['c_sub_section'])
				&& is_string($this->arParams['ANALYTICS']['c_sub_section'])
			)
			{
				$builder->setSubSection($this->arParams['ANALYTICS']['c_sub_section']);
			}
		}
		elseif (Integration\IntranetManager::isEntityTypeInCustomSection($this->entityTypeId))
		{
			$builder->setSection(\Bitrix\Crm\Integration\Analytics\Dictionary::SECTION_CUSTOM);
		}
		else
		{
			/**
			 * @see Integration\Analytics\Dictionary::SECTION_SMART_INVOICE
			 * @see Integration\Analytics\Dictionary::SECTION_DYNAMIC
			 */
			$builder->setSection(Integration\Analytics\Dictionary::getAnalyticsEntityType($this->entityTypeId) . '_section');
		}

		if ($this->category && $this->category->getCode())
		{
			$builder->setP3WithValueNormalization('category', $this->category->getCode());
		}
	}
	//@codingStandardsIgnoreEnd

	final protected function getAnalytics(): array
	{
		$dummyEvent = new AddOpenEvent();
		$this->configureAnalyticsEventBuilder($dummyEvent);

		return [
			'c_section' => $dummyEvent->getSection(),
			'c_sub_section' => $dummyEvent->getSubSection(),
		];
	}

	protected function isDeadlinesModeSupported(): bool
	{
		return $this->factory->isListViewSupported(Service\Router::LIST_VIEW_DEADLINES);
	}

	protected function isActivitiesModeSupported(): bool
	{
		return \CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId);
	}

	protected function isAutomationButtonAvailable(): bool
	{
		return true;
	}

	private function getCounterValue(?int $categoryId = null): int
	{
		$extras = [];
		if ($categoryId !== null)
		{
			$extras['CATEGORY_ID'] = $categoryId;
		}

		$totalCounter = EntityCounterFactory::create(
			$this->factory->getEntityTypeId(),
			EntityCounterType::ALL,
			Container::getInstance()->getUserPermissions()->getUserId(),
			$extras
		);
		return (int)$totalCounter->getValue();
	}

	protected function getTopPanelParameters(): array
	{
		$params = parent::getTopPanelParameters();

		$params['ANALYTICS'] = $this->getAnalytics();

		return $params;
	}

	protected function getCustomSectionCodeById(int $customSectionId): string | null
	{
		$result = CustomSectionTable::query()
			->setSelect(['CODE'])
			->where('ID', $customSectionId)
			->exec()
			->fetch()
		;

		return $result['CODE'] ?? null;
	}
}
