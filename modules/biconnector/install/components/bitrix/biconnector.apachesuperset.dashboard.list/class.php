<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Update\DashboardGroupRights\Converter;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Integration\Superset\Model\Dashboard;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardGroupTable;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardTable;
use Bitrix\BIConnector\Integration\Superset\Repository\DashboardGroupRepository;
use Bitrix\BIConnector\Integration\Superset\SupersetController;
use Bitrix\BIConnector\Integration\Superset\SupersetInitializer;
use Bitrix\BIConnector\Internal\Digest\Onboarding\DigestSetupOnboarding;
use Bitrix\BIConnector\Internal\Digest\Service\DigestSetupAvailability;
use Bitrix\BIConnector\Internal\Digest\Service\DigestSetupAvailabilityService;
use Bitrix\BIConnector\Internal\Grid\FilterPresetSynchronizer;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\AiAgentsEntrySource;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\AiAgentsSection;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\BitrixGptBiAnnouncement;
use Bitrix\BIConnector\Manager;
use Bitrix\BIConnector\Superset\Error\IntegrationErrorPresenter;
use Bitrix\BIConnector\Superset\Filter\StaleConditionResolver;
use Bitrix\BIConnector\Superset\Grid\DashboardGrid;
use Bitrix\BIConnector\Superset\Grid\Settings\DashboardSettings;
use Bitrix\BIConnector\Superset\Logger\MarketDashboardLogger;
use Bitrix\BIConnector\Superset\MarketDashboardManager;
use Bitrix\BIConnector\Superset\Selfhost\License\SelfHostedLicenseLock;
use Bitrix\BIConnector\Superset\Selfhost\License\SelfHostedLicenseView;
use Bitrix\BIConnector\Superset\SystemDashboardManager;
use Bitrix\BIConnector\Superset\UI\UIHelper;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\BIConnector\Public\Services\AhaMoment\AhaMomentSpotlightOptions;
use Bitrix\BIConnector\Public\Services\AhaMoment\AhaMomentSpotlightResolver;
use Bitrix\UI\Buttons;
use Bitrix\UI\Buttons\Button;
use Bitrix\UI\Buttons\Color;
use Bitrix\UI\Toolbar\ButtonLocation;
use Bitrix\UI\Toolbar\Facade\Toolbar;
use Bitrix\UI\Buttons\JsCode;
use Bitrix\Intranet\Settings\Tools\ToolsManager;

class ApacheSupersetDashboardListComponent extends CBitrixComponent
{
	private const AI_AGENTS_PROMO_OPTION = 'ai_agents_promo';
	private const AI_AGENTS_PROMO_CLOSED_KEY = 'closed';

	/**
	 * Terms of the license whose warning popup this user has already closed. Kept per term and not as a single
	 * flag: a renewed term is a new occasion to warn.
	 */
	private const SELFHOST_LICENSE_POPUP_OPTION = 'selfhost_license_expiry_popup';

	private const CONSTRUCTOR_BUTTON_ID = 'biconnector-open-constructor-button';
	private const CONSTRUCTOR_BUTTON_STATUSES = [
		SupersetInitializer::SUPERSET_STATUS_READY,
		SupersetInitializer::SUPERSET_STATUS_LOAD,
		SupersetInitializer::SUPERSET_STATUS_ERROR,
		SupersetInitializer::SUPERSET_STATUS_LIMIT_EXCEEDED,
	];

	private DashboardGrid $grid;
	private SupersetController $supersetController;
	private array $staleConditions = [];

	public function onPrepareComponentParams($arParams)
	{
		$arParams['ID'] = (int)($arParams['ID'] ?? 0);
		$arParams['CODE'] ??= '';
		$arParams['IS_MARKET_EXISTS'] = Loader::includeModule('market');
		$arParams['MARKET_URL'] = MarketDashboardManager::getMarketCollectionUrl();

		return parent::onPrepareComponentParams($arParams);
	}

	public function executeComponent()
	{
		$dashboardsExist = SupersetDashboardTable::getList([
			'select' => ['ID'],
			'limit' => 1,
			'cache' => ['ttl' => 864000],
		])
			->fetch()
		;

		if (!$dashboardsExist)
		{
			MarketDashboardLogger::logInfo('ApacheSupersetDashboardListComponent: start actualizeSystemDashboards', [
				'group_option_status' => Feature::isCheckPermissionsByGroup() ? 'Y' : 'N',
				'count_system_groups' => SupersetDashboardGroupTable::getCount([
					'=TYPE' => SupersetDashboardGroupTable::GROUP_TYPE_SYSTEM,
				]),
			]);
			SystemDashboardManager::actualizeSystemDashboards();
		}

		if (!Feature::isCheckPermissionsByGroup())
		{
			Converter::updateToGroup(true);
		}

		$this->init();
		$this->grid->processRequest();

		$this->loadRows();

		// Loading the rows may be the request that receives the update signal. The grid page is then reopened,
		// and the section controller shows the update stub instead of the grid.
		if (SupersetInitializer::isSupersetUpdating() && !$this->request->isAjaxRequest())
		{
			global $APPLICATION;
			LocalRedirect($APPLICATION->GetCurPageParam());
		}

		if (SupersetInitializer::isSupersetExist())
		{
			$this->grid->setSupersetAvailability(!SupersetInitializer::isSupersetUnavailable());
		}

		$this->arResult['GRID'] = $this->grid;
		$this->arResult['STALE_CONDITIONS'] = $this->staleConditions;
		$this->arResult['STALE_CONDITION_NAMES'] = $this->getStaleConditionNames();

		$this->includeComponentTemplate();

		Application::getInstance()->addBackgroundJob(function() {
			MarketDashboardManager::getInstance()->updateApplications();
		});
	}

	private function init(): void
	{
		FilterPresetSynchronizer::sync(DashboardGrid::SUPERSET_DASHBOARD_GRID_ID, DashboardGrid::getFilterPresets());
		$this->initGrid();
		$this->initGridFilter();
		$this->initCreateButton();
		$this->initConstructorButton();
		$this->prepareSecondDbConnectWarning();
		$this->prepareDeleteInstanceWarning();
		$this->prepareSelfHostedLicenseNotice();
		$this->arResult['NEED_SHOW_DRAFT_GUIDE'] = $this->isNeedShowGuide('draft_guide');
		$this->preparePublishAhaMoment();
		$this->prepareConstructorButtonHint();
		$this->prepareBitrixGptAnnouncement();
		$this->prepareDigestSetupOnboarding();
		$this->prepareAiAgentsPromo();
		$this->arResult['SUPERSET_STATUS'] = SupersetInitializer::getSupersetStatus();
	}

	private function initGrid(): void
	{
		$settings = new DashboardSettings([
			'ID' => DashboardGrid::SUPERSET_DASHBOARD_GRID_ID,
			'SHOW_ROW_CHECKBOXES' => false,
			'SHOW_SELECTED_COUNTER' => false,
			'SHOW_TOTAL_COUNTER' => true,
			'EDITABLE' => false,
		]);

		$grid = new DashboardGrid($settings);
		$this->grid = $grid;
		if (empty($this->grid->getOptions()->getSorting()['sort']))
		{
			$this->grid->getOptions()->setSorting('ID', 'desc');
		}

		$superset = $this->getSupersetController();

		$grid->initPagination($superset->getUnionDashboardGroupRepository()->getCount($this->getOrmParams()));
	}

	private function canShowConstructorButton(): bool
	{
		if (
			!Feature::isBuilderEnabled()
			|| !in_array(SupersetInitializer::getSupersetStatus(), self::CONSTRUCTOR_BUTTON_STATUSES, true)
		)
		{
			return false;
		}

		if (
			Loader::includeModule('intranet')
			&& !ToolsManager::getInstance()->checkAvailabilityByToolId('crm_bi')
		)
		{
			return false;
		}

		$accessController = AccessController::getCurrent();

		return $accessController->check(ActionDictionary::ACTION_BIC_ACCESS)
			&& $accessController->check(ActionDictionary::ACTION_BIC_DASHBOARD_EDIT);
	}

	private function initGridFilter(): void
	{
		$filter = $this->grid->getFilter();
		if ($filter)
		{
			$options = \Bitrix\Main\Filter\Component\ComponentParams::get(
				$this->grid->getFilter(),
				[
					'GRID_ID' => $this->grid->getId(),
					'FILTER_PRESETS' => DashboardGrid::getFilterPresets(),
				],
			);
		}
		else
		{
			$options = [
				'FILTER_ID' => $this->grid->getId(),
			];
		}

		Toolbar::addFilter($options);
	}

	private function initConstructorButton(): void
	{
		if (!$this->canShowConstructorButton())
		{
			return;
		}

		$button = new Button([
			'id' => self::CONSTRUCTOR_BUTTON_ID,
			'text' => Loc::getMessage('BICONNECTOR_APACHE_SUPERSET_DASHBOARD_LIST_OPEN_CONSTRUCTOR'),
			'color' => Color::LIGHT_BORDER,
			'click' => new JsCode('BX.BIConnector.SupersetDashboardGridManager.Instance.openConstructorWorkspace();'),
		]);
		$button->setUniqId(self::CONSTRUCTOR_BUTTON_ID);

		$unavailableReasons = $this->getConstructorUnavailableReasons();
		if (isset($unavailableReasons[SupersetInitializer::getSupersetStatus()]))
		{
			// Not setDisabled(): the native attribute swallows the click that explains the reason.
			$button->addClass(Buttons\State::DISABLED);
			$button->addAttribute('aria-disabled', 'true');
		}

		Toolbar::addButton($button);

		$this->arResult['CONSTRUCTOR_BUTTON'] = [
			'id' => self::CONSTRUCTOR_BUTTON_ID,
			'unavailableReasons' => $unavailableReasons,
		];
	}

	// Includes statuses the page can switch to by pull.
	private function getConstructorUnavailableReasons(): array
	{
		$errorReason = Loc::getMessage('BICONNECTOR_APACHE_SUPERSET_DASHBOARD_LIST_CONSTRUCTOR_UNAVAILABLE_ERROR');

		return [
			SupersetInitializer::SUPERSET_STATUS_ERROR => $errorReason,
			SupersetInitializer::SUPERSET_STATUS_DOESNT_EXISTS => $errorReason,
			SupersetInitializer::SUPERSET_STATUS_LIMIT_EXCEEDED => IntegrationErrorPresenter::getLimitExceededMessage(),
		];
	}

	private function getOrmParams(): array
	{
		$ormParams = $this->grid->getOrmParams();
		$ormParams['runtime'] ??= [];

		if (
			Feature::isDashboardFilterPresetsEnabled()
			&& !empty($ormParams['filter'])
			&& is_array($ormParams['filter'])
		)
		{
			// The same resolver runs on the mobile path, so one preset yields one result on both.
			$resolved = (new StaleConditionResolver())->resolve($ormParams['filter']);
			$ormParams['filter'] = $resolved->fields;
			$this->staleConditions = $resolved->stale;
		}

		if (empty($ormParams['filter']) || !is_array($ormParams['filter']))
		{
			$ormParams['filter'] = [
				[
					'LOGIC' => 'OR',
					'GROUPS.ID' => null,
					'=ENTITY_TYPE' => DashboardGroupRepository::TYPE_GROUP,
				],
			];
		}

		$ormParams['filter'] = array_merge($this->getAccessFilter($ormParams['filter']), $ormParams['filter']);

		$pinnedDashboardIds = CUserOptions::GetOption('biconnector', 'grid_pinned_dashboards', []);
		Bitrix\Main\Type\Collection::normalizeArrayValuesByInt($pinnedDashboardIds);
		if (!empty($pinnedDashboardIds))
		{
			$ormParams['runtime'][] = new ExpressionField(
				'IS_PINNED',
				'CASE WHEN %s IN (' . implode(',', $pinnedDashboardIds) . ') THEN 1 ELSE 0 END',
				['ID'],
				['data_type' => 'integer'],
			);
			$ormParams['order'] = ['IS_PINNED' => 'DESC'] + $ormParams['order'];
			$ormParams['select'][] = 'IS_PINNED';
		}

		return $ormParams;
	}

	private function getStaleConditionNames(): array
	{
		$filter = $this->grid->getFilter();
		if ($filter === null)
		{
			return [];
		}

		// Fields are keyed by a short name ('GROUPS'), while the preset addresses them
		// by the field id ('GROUPS.ID'), so Filter::getField() misses four of the six.
		$namesByFieldId = [];
		foreach ($filter->getFields() as $field)
		{
			$namesByFieldId[$field->getId()] = $field->getName();
		}

		$names = [];
		foreach ($this->staleConditions as $condition)
		{
			$name = $namesByFieldId[$condition['fieldId']] ?? null;
			if ($name !== null)
			{
				$names[] = $name;
			}
		}

		return array_values(array_unique($names));
	}

	private function loadRows(): void
	{
		$rows = $this->getSupersetRows($this->getOrmParams());
		$this->grid->setRawRows($rows);
	}

	/**
	 * Script of the restriction that replaces the creation of a dashboard, or null when there is nothing to
	 * restrict. A finished term of the extension takes creation away the same way an unsuitable tariff does:
	 * a dashboard created now would have nowhere to work.
	 */
	private function getCreationRestrictionScript(): ?string
	{
		if (!Feature::isBuilderEnabled())
		{
			return "top.BX.UI.InfoHelper.show('limit_crm_BI_constructor')";
		}

		if (SelfHostedLicenseLock::isDashboardLocked())
		{
			return SelfHostedLicenseLock::getOpenSliderScript();
		}

		return null;
	}

	private function initCreateButton(): void
	{
		$restrictionScript = $this->getCreationRestrictionScript();
		if ($restrictionScript !== null)
		{
			$createButton = new Buttons\CreateButton([
				'dataset' => [
					'toolbar-collapsed-icon' => Buttons\Icon::LOCK,
				],
			]);
			$createButton->getAttributeCollection()['onclick'] = $restrictionScript;
			$createButton->setId('biconnector-creation-entity-button');
			$createButton->setIcon(Buttons\Icon::LOCK);
			Toolbar::addButton($createButton, ButtonLocation::AFTER_TITLE);

			return;
		}

		$this->arResult['IS_AVAILABLE_DASHBOARD_CREATION'] = AccessController::getCurrent()->check(ActionDictionary::ACTION_BIC_DASHBOARD_EDIT);
		$this->arResult['IS_AVAILABLE_GROUP_CREATION'] = AccessController::getCurrent()->check(ActionDictionary::ACTION_BIC_SECTION_EDIT_DASHBOARD_RIGHTS);

		$splitButton = new Buttons\Split\CreateButton([
			'dataset' => [
				'toolbar-collapsed-icon' => Buttons\Icon::ADD,
			],
		]);

		$mainButton = $splitButton->getMainButton();
		if ($this->arResult['IS_AVAILABLE_DASHBOARD_CREATION'])
		{
			$mainButton->getAttributeCollection()['onclick'] = "BX.BIConnector.SupersetDashboardGridManager.Instance.openCreationSlider()";
		}
		else
		{
			$markerUrl = CUtil::JSEscape($this->arParams['MARKET_URL']);
			$isMarketExists = $this->arParams['IS_MARKET_EXISTS'] ? 'true' : 'false';;
			$mainButton->getAttributeCollection()['onclick'] = "BX.BIConnector.SupersetDashboardGridManager.Instance.showMarketSlider($isMarketExists, '$markerUrl')";
		}

		$menuButton = $splitButton->getMenuButton();
		$showMenuScript = "BX.BIConnector.SupersetDashboardGridManager.Instance.showCreationMenu(event)";
		$menuButton->getAttributeCollection()['onclick'] = $showMenuScript;
		$menuButton->setId('biconnector-creation-entity-button');
		$menuButton->addAttribute('aria-label', Loc::getMessage('BICONNECTOR_SUPERSET_DASHBOARD_LIST_CREATE_MENU_ARIA'));
		$menuButton->addAttribute('aria-haspopup', 'menu');
		$menuButton->addAttribute('aria-expanded', 'false');

		$splitButton->getAttributeCollection()->addJsonOption(
			'menuTarget',
			\Bitrix\UI\Buttons\Split\Type::MENU,
		);

		Toolbar::addButton($splitButton, ButtonLocation::AFTER_TITLE);
	}

	/**
	 * @param array $ormParams
	 * @return Dashboard[]
	 */
	private function getSupersetRows(array $ormParams): array
	{
		$superset = $this->getSupersetController();
		$needLoadProxyData = SupersetInitializer::isSupersetExist();
		$dashboardList = $superset->getUnionDashboardGroupRepository()->getList($ormParams, $needLoadProxyData);
		if (!$dashboardList)
		{
			if ($ormParams['offset'] !== 0)
			{
				$ormParams['offset'] = 0;
				$this->grid->getPagination()?->setCurrentPage(1);
				$dashboardList = $superset->getUnionDashboardGroupRepository()->getList($ormParams, $needLoadProxyData);
			}
			else
			{
				return [];
			}
		}

		return $dashboardList;
	}

	private function getAccessFilter(array $currentFilter): ?array
	{
		$result = [];

		$dashboardFilter = AccessController::getCurrent()->getEntityFilter(
			ActionDictionary::ACTION_BIC_DASHBOARD_VIEW,
			SupersetDashboardTable::class,
		);

		if (!empty($dashboardFilter))
		{
			$result = ['DASHBOARD_ID' => $dashboardFilter['=ID']];
		}

		$groupFilter = AccessController::getCurrent()->getEntityFilter(
			ActionDictionary::ACTION_BIC_DASHBOARD_VIEW,
			SupersetDashboardGroupTable::class,
		);

		if (empty($groupFilter))
		{
			return $result;
		}

		$groupIdFilter = $groupFilter['=ID'] ?? [];

		$result['GROUP_ID'] = $groupIdFilter;

		return $result;
	}

	private function getSupersetController(): SupersetController
	{
		if (!isset($this->supersetController))
		{
			$this->supersetController = new SupersetController();
		}

		return $this->supersetController;
	}

	private function isNeedShowGuide(string $guideName): bool
	{
		if (!SupersetInitializer::isSupersetReady())
		{
			return false;
		}

		if ((int)$this->grid->getPagination()?->getRecordCount() <= 0)
		{
			return false;
		}

		$guideOption = CUserOptions::GetOption('biconnector', $guideName);
		if (!is_array($guideOption))
		{
			return true;
		}

		return !$guideOption['is_over'];
	}

	private function prepareSecondDbConnectWarning(): void
	{
		$this->arResult['SHOW_SECOND_DB_KEY_UPDATE'] = false;
		$this->arResult['SECOND_DB_LINK_HELP'] = \Bitrix\Main\Application::getInstance()->getLicense()->isCis()
			? "https://dev.1c-bitrix.ru/learning/course/index.php?COURSE_ID=48&LESSON_ID=2884#additional_connection"
			: "https://training.bitrix24.com/support/training/course/index.php?COURSE_ID=178&LESSON_ID=25230#additional_connection"
		;

		if (IsModuleInstalled('bitrix24'))
		{
			return;
		}

		$manager = Manager::getInstance();
		if ($manager->isExistBiConnection() && !$manager->isSupersetKeyUseBiConnection())
		{
			$this->arResult['SHOW_SECOND_DB_KEY_UPDATE'] = true;
		}
	}

	private function prepareSelfHostedLicenseNotice(): void
	{
		$licenseView = SelfHostedLicenseView::createForCurrentUser();
		$this->arResult['SELFHOST_LICENSE_NOTICE'] = $licenseView->getNoticeParams();
		$this->arResult['SELFHOST_LICENSE_POPUP'] = $this->resolveSelfHostedLicensePopup($licenseView);
	}

	/**
	 * The popup that meets an administrator with the term running out. Shown once per term: the key of the shown
	 * term is remembered per user, so a renewal brings the popup back while a reload of the grid does not.
	 */
	private function resolveSelfHostedLicensePopup(SelfHostedLicenseView $licenseView): ?array
	{
		$popup = $licenseView->getExpiryPopupParams();
		if ($popup === null)
		{
			return null;
		}

		$shownTerms = CUserOptions::GetOption('biconnector', self::SELFHOST_LICENSE_POPUP_OPTION, []);

		return is_array($shownTerms) && isset($shownTerms[$popup['termKey']]) ? null : $popup;
	}

	private function prepareDeleteInstanceWarning(): void
	{
		$this->arResult['SHOW_DELETE_INSTANCE_WARNING'] = UIHelper::needShowDeleteInstanceWarning();
		$this->arResult['OPEN_SETTINGS_LINK'] = Loader::includeModule('intranet')
			? \Bitrix\Intranet\Portal::getInstance()->getSettings()->getSettingsUrl()
			: '/settings/configs/'
		;
	}

	private function preparePublishAhaMoment(): void
	{
		$spotlightConfig = $this->getAhaMomentSpotlightResolver()->resolve(
			new AhaMomentSpotlightOptions(
				baseId: 'biconnector-apachesuperset-dashboard-list-publish',
				maxShows: 1,
			),
		);

		$this->arResult['PUBLISH_AHA_MOMENT'] = [
			'canShow' => $spotlightConfig->canShow(),
			'id' => $spotlightConfig->getSpotlightId(),
			'showDelaySeconds' => $spotlightConfig->getShowDelaySeconds(),
			'title' => Loc::getMessage('BICONNECTOR_SUPERSET_DASHBOARD_GRID_PUBLISH_AHA_MOMENT_TITLE'),
			'description' => Loc::getMessage('BICONNECTOR_SUPERSET_DASHBOARD_GRID_PUBLISH_AHA_MOMENT_DESCRIPTION'),
			'laterButtonText' => Loc::getMessage('BICONNECTOR_SUPERSET_DASHBOARD_GRID_PUBLISH_AHA_MOMENT_LATER_BUTTON'),
			'addButtonText' => Loc::getMessage('BICONNECTOR_SUPERSET_DASHBOARD_GRID_PUBLISH_AHA_MOMENT_ADD_BUTTON'),
		];
	}

	private function prepareConstructorButtonHint(): void
	{
		$spotlightConfig = $this->getAhaMomentSpotlightResolver()->resolve(
			new AhaMomentSpotlightOptions(
				baseId: 'biconnector-apachesuperset-dashboard-list-constructor-button',
				maxShows: 1,
			),
		);

		$this->arResult['CONSTRUCTOR_BUTTON_HINT'] = [
			'canShow' => $spotlightConfig->canShow(),
			'id' => $spotlightConfig->getSpotlightId(),
			'showDelaySeconds' => 0,
			'compact' => true,
			'title' => Loc::getMessage('BICONNECTOR_SUPERSET_DASHBOARD_GRID_CONSTRUCTOR_HINT_TITLE'),
			'description' => Loc::getMessage('BICONNECTOR_SUPERSET_DASHBOARD_GRID_CONSTRUCTOR_HINT_TEXT'),
		];
	}

	/**
	 * The list surface gets the informing variant only: there is no launcher to open here.
	 */
	private function prepareBitrixGptAnnouncement(): void
	{
		$this->arResult['BITRIXGPT_BI_ANNOUNCEMENT'] = [
			'canShow' => BitrixGptBiAnnouncement::canShowForCurrentUser(),
			'surface' => 'list',
		];
	}

	private function prepareDigestSetupOnboarding(): void
	{
		$userId = (int)CurrentUser::get()->getId();
		$locator = ServiceLocator::getInstance();
		if ($locator->get(DigestSetupOnboarding::class)->isShown(DigestSetupOnboarding::CURRENT_VERSION, $userId))
		{
			$this->arResult['DIGEST_SETUP_ONBOARDING'] = ['canShow' => false];

			return;
		}

		$availability = $locator->get(DigestSetupAvailabilityService::class)->check(null, $userId);

		$this->arResult['DIGEST_SETUP_ONBOARDING'] = [
			'canShow' => in_array(
				$availability->state,
				[DigestSetupAvailability::READY, DigestSetupAvailability::SUBSCRIPTION_REQUIRED],
				true,
			),
			'availability' => $availability->toArray(),
		];
	}

	private function prepareAiAgentsPromo(): void
	{
		if (!AiAgentsSection::isAvailable() || $this->isAiAgentsPromoClosed())
		{
			return;
		}

		$this->arResult['AI_AGENTS_PROMO'] = [
			'url' => AiAgentsSection::getUrl(AiAgentsEntrySource::SOURCE_PROMO),
			'closeOption' => [
				'category' => 'biconnector',
				'name' => self::AI_AGENTS_PROMO_OPTION,
				'key' => self::AI_AGENTS_PROMO_CLOSED_KEY,
			],
		];
	}

	/** The user closed the plate with its cross; the section stays in the BI menu. */
	private function isAiAgentsPromoClosed(): bool
	{
		$option = CUserOptions::GetOption('biconnector', self::AI_AGENTS_PROMO_OPTION, []);

		return is_array($option) && ($option[self::AI_AGENTS_PROMO_CLOSED_KEY] ?? 'N') === 'Y';
	}

	private function getAhaMomentSpotlightResolver(): AhaMomentSpotlightResolver
	{
		return ServiceLocator::getInstance()->get('biconnector.service.ahaMomentSpotlightResolver');
	}
}
