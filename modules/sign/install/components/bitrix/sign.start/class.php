<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory\SmartDocument;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Session\SessionInterface;
use Bitrix\Main\Web\Json;
use Bitrix\Main\Web\Uri;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Config\Feature;
use Bitrix\Sign\Integration\Bitrix24\B2eTariff;
use Bitrix\Sign\Item\B2e\KanbanCategory;
use Bitrix\Sign\Item\B2e\KanbanCategoryCollection;
use Bitrix\Sign\Service\Sign\UrlGeneratorService;
use Bitrix\Sign\Type\CounterType;
use Bitrix\UI\Buttons\Button;
use Bitrix\UI\Buttons\Color;
use Bitrix\UI\Buttons\Icon;
use Bitrix\UI\Toolbar\ButtonLocation;
use Bitrix\UI\Toolbar\Facade\Toolbar;
use Bitrix\Sign\Service;

\CBitrixComponent::includeComponentClass('bitrix:sign.base');
\Bitrix\Main\UI\Extension::load([
	'sign.v2.grid.b2e.templates',
	'sign.v2.grid.b2e.placeholders',
	'crm_common',

	// for sign.tour in menu items (see component_epilog.php)
	'ui.banner-dispatcher',
	'sign.tour',
]);

class SignStartComponent extends SignBaseComponent
{
	private const SIGN_B2E_SESSION_CATEGORY_ID_NAME = 'SIGN_B2E_SESSION_CATEGORY_ID_NAME';
	private const SIGN_B2E_SESSION_PATH_VALUE = 'SIGN_B2E_SESSION_PATH_VALUE';
	private const SIGN_B2E_EMPLOYEE_ITEM_CATEGORY_CODE = 'SIGN_B2E_EMPLOYEE_ITEM_CATEGORY';
	private const SIGN_B2E_CRM_DIRECTION_BUTTON_CSS_CLASS = 'ui-toolbar-btn-dropdown';
	private const SIGN_B2E_HIDDEN_BUTTON_CSS_CLASS = 'ui-btn-dropdown-hidden';
	private const SIGN_B2E_CLASS_FOR_ONBOARDING_ROUTE = 'sign-b2e-onboarding-route';
	private const SIGN_B2E_CLASS_FOR_ONBOARDING_CREATE_BUTTON = 'sign-b2e-onboarding-create';

	/**
	 * Section menu item index.
	 * @var string|null
	 */
	private static $menuIndex = null;

	/**
	 * Required params of component.
	 * If not specified, will be set to null.
	 * @var string[]
	 */
	protected static array $requiredParams = [
		'SEF_FOLDER'
	];

	/**
	 * Default sef urls.
	 * @var string[]
	 */
	private array $defaultUrlTemplates = [
		'main_page' => '',
		'kanban' => 'kanban/',
		'list' => 'list/',
		'mysafe' => 'mysafe/',
		'b2e_mysafe' => 'b2e/mysafe/',
		'b2e_employee_template_list' => 'b2e/employee/templates',
		'contact' => 'contact/',
		'b2e_kanban' => 'b2e/',
		'b2e_list' => 'b2e/list/',
		'b2e_my_documents' => 'b2e/my-documents/',
		'config_permissions' => 'config/permission/',
		'document' => 'doc/#doc_id#/',
		'b2e_document' => 'b2e/doc/#doc_id#/',
		'edit' => 'edit/#doc_id#/',
		'b2e_settings' => 'b2e/settings/',
		'b2e_member_dynamic_settings' => 'b2e/member_dynamic_settings/',
		'b2e_hcm_link_monitoring' => 'b2e/hcm-link-monitoring/',
		'b2e_preview' => 'b2e/preview/#doc_id#/',
		'b2e_template_folder_content_kanban' => 'b2e/employee/templates/folder/',
		'b2e_template_folder_content_list' => 'b2e/list/employee/templates/folder/',
		'b2e_signers_lists' => 'b2e/signers/',
		'b2e_signers_edit' => 'b2e/signers/#list_id#/',
		'b2e_signers_signer_edit' => 'b2e/signers/#list_id#/signer/#user_id#/',
		'b2e_process_catalog' => 'b2e/processes/catalog/',
		'b2e_processes' => 'b2e/processes/',
		'b2e_hand_out_result' => 'b2e/hand-out/#operation_id#/',
	];

	/**
	 * Map of url and their params.
	 * @var array
	 */
	private array $urlWithVariables = [
		'main_page' => [],
		'kanban' => [],
		'list' => [],
		'mysafe' => [],
		'b2e_kanban' => [],
		'b2e_list' => [],
		'b2e_mysafe' => [],
		'b2e_employee_template_list' => [],
		'b2e_my_documents' => [],
		'contact' => [],
		'config_permissions' => [],
		'document' => ['doc_id'],
		'b2e_document' => ['doc_id'],
		'edit' => ['doc_id'],
		'b2e_settings' => [],
		'b2e_member_dynamic_settings' => [],
		'b2e_hcm_link_monitoring' => [],
		'b2e_preview' => ['doc_id'],
		'b2e_template_folder_content_kanban' => [],
		'b2e_template_folder_content_list' => [],
		'b2e_signers_lists' => [],
		'b2e_signers_edit' => ['list_id'],
		'b2e_signers_signer_edit' => ['list_id', 'user_id'],
		'b2e_process_catalog' => [],
		'b2e_processes' => [],
		'b2e_hand_out_result' => ['operation_id'],
	];

	/**
	 * Map between crm and local urls.
	 * @var string[]
	 */
	private array $crmUrls = [
		'bitrix:crm.document.details' => 'PAGE_URL_DOCUMENT',
		'bitrix:crm.item.kanban' => 'PAGE_URL_KANBAN',
		'bitrix:crm.item.list' => 'PAGE_URL_LIST'
	];

	public function executeComponent(): void
	{
		if (!Loader::includeModule('sign'))
		{
			showError('Sign module is not installed');

			return;
		}

		if ($this->isB2eKanbanOrList())
		{
			if (
				!Feature::instance()->isSendDocumentByEmployeeEnabled()
				&& $this->getCategory()?->code === self::SIGN_B2E_EMPLOYEE_ITEM_CATEGORY_CODE
			)
			{
				showError('access denied');

				return;
			}

			if ($this->getCategoryIdFromRequest())
			{
				$this->getSession()->set(self::SIGN_B2E_SESSION_PATH_VALUE, $this->getUrlPath());
			}
		}

		parent::executeComponent();

		$isCreateButtonExists = $this->isCreateButtonExists();
		$classListForCreateButton = $this->getCreateButtonClassList();
		if ($this->isB2eKanbanOrList() && $this->removeButtons())
		{
			if ($isCreateButtonExists && Feature::instance()->isTemplateFolderGroupingAllowed())
			{
				$this->addCreateButton($classListForCreateButton);
			}

			$this->addCategorySelectButton();
		}

		$this->loadProcessesPill();
	}

	/**
	 * Pill "Processes" of the row of the views. The row itself belongs to crm and takes no item from
	 * outside, so the extension mounts an element of its own into it at load - nothing here but the flag
	 * decides whether the pill appears at all (AC-016).
	 */
	private function loadProcessesPill(): void
	{
		if (!$this->isB2eKanbanOrList() || !Feature::instance()->isKedoRunProcessEnabled())
		{
			return;
		}

		\Bitrix\Main\UI\Extension::load('sign.v2.b2e.process-pill');
	}

	private function isCreateButtonExists(): bool
	{
		return $this->getB2eCreateButton() !== null;
	}

	private function getCreateButtonClassList(): array
	{
		$button = $this->getB2eCreateButton();
		return $button ? $button->getClassList() : [];
	}

	private function getB2eCreateButton(): ?Button
	{
		$buttons = \Bitrix\UI\Toolbar\Facade\Toolbar::getButtons();
		foreach ($buttons as $button)
		{
			if ($this->shouldDisplaySignB2eSplitCreateButtonForRuRegion($button))
			{
				return $button;
			}
		}

		return null;
	}

	private function shouldDisplaySignB2eSplitCreateButtonForRuRegion(mixed $button): bool
	{
		return $button instanceof \Bitrix\UI\Buttons\Button
			&& $button->getLink() === $this->getCreateB2eSignDocumentUrl()
			&& Feature::instance()->isTemplateFolderGroupingAllowed()
			&& $this->getCategory()?->code !== self::SIGN_B2E_EMPLOYEE_ITEM_CATEGORY_CODE
			&& Feature::instance()->isDocumentTemplatesAvailable()
		;
	}

	/**
	 * Resolves complex component's URLs.
	 * @return void
	 */
	private function resolveTemplate(): void
	{
		// if sef mode is ON
		if ($this->getParam('SEF_MODE') === 'Y')
		{
			// merge default paths with custom
			$urlTemplates = array_merge(
				$this->defaultUrlTemplates,
				$this->getArrayParam('SEF_URL_TEMPLATES')
			);

			// resolve template page
			$componentPage = \CComponentEngine::parseComponentPath(
				$this->getStringParam('SEF_FOLDER'),
				$urlTemplates,
				$variables
			);

			// init variables
			\CComponentEngine::initComponentVariables($componentPage, [], [], $variables);

			// build urls by rules
			foreach ($this->urlWithVariables as $code => $var)
			{
				$this->setParam(
					'PAGE_URL_' . mb_strtoupper($code),
					$this->getStringParam('SEF_FOLDER') . $urlTemplates[$code]
				);
			}
		}
		// if sef mode is OFF
		else
		{
			// collect all expected variables
			$defaultVariableAliases = [
				'page' => 'page'
			];
			foreach ($this->urlWithVariables as $vars)
			{
				foreach ($vars as $var)
				{
					$defaultVariableAliases[$var] = $var;
				}
			}

			// merge default variables with custom
			$variableAliases = array_merge(
				$defaultVariableAliases,
				$this->getArrayParam('VARIABLE_ALIASES')
			);

			// init variables
			\CComponentEngine::initComponentVariables(
				false,
				$defaultVariableAliases,
				$variableAliases,
				$variables
			);

			// resolve template page
			$varPage = $variableAliases['page'];
			$componentPage = $variables['page'] ?? '';
			if (!($this->urlWithVariables[$componentPage] ?? null))
			{
				$componentPage = '';
			}

			// build urls by rules
			foreach ($this->urlWithVariables as $code => $vars)
			{
				$paramCode = 'PAGE_URL_' . mb_strtoupper($code);
				$uri = new Uri($this->getRequestedPage());
				$uri->addParams([$varPage => $code]);

				foreach ($vars as $var)
				{
					if (isset($variableAliases[$var]))
					{
						$uri->addParams([$variableAliases[$var] => '#' . $var . '#']);
					}
				}

				$this->setParam($paramCode, urldecode($uri->getUri()));
			}
		}

		// set variables to params
		if ($componentPage)
		{
			foreach ($this->urlWithVariables[$componentPage] as $var)
			{
				$this->setParam('VAR_' . mb_strtoupper($var), null);
			}
		}
		foreach ($variables as $code => $var)
		{
			$this->setParam('VAR_' . mb_strtoupper($code), $var);
		}

		$this->setTemplate($componentPage ?: (array_keys($this->urlWithVariables)[0] ?? ''));
	}

	/**
	 * Sets new custom urls in some CRM's places.
	 * @return void
	 */
	private function subscribeOnEventsToReplaceCrmUrls(): void
	{
		$eventManager = \Bitrix\Main\EventManager::getInstance();
		$eventManager->addEventHandler(
			'crm',
			'onGetUrlForTemplateRouter',
			function(\Bitrix\Main\Event $event)
			{
				$componentName = $event->getParameter('componentName');
				$parameters = $event->getParameter('parameters');
				$entityId = $parameters['ENTITY_ID'] ?? null;

				if ($componentName === 'bitrix:crm.document.details' && ($entityId ?? 0) === 0)
				{
					return new \Bitrix\Main\Web\Uri(
						str_replace('#doc_id#', 0, $this->arParams[$this->crmUrls[$componentName]])
					);
				}
				else if ($componentName === 'bitrix:crm.document.details'
					&& ($entityId > 0)
					&& ($parameters['ENTITY_TYPE_ID'] === \CCrmOwnerType::SmartB2eDocument)
				)
				{
					return new \Bitrix\Main\Web\Uri(
						'/crm/type/' . \CCrmOwnerType::SmartB2eDocument . "/details/$entityId/"
					);
				}
				else if ($componentName === 'bitrix:crm.item.list' || $componentName === 'bitrix:crm.item.kanban')
				{
					return new \Bitrix\Main\Web\Uri($this->arParams[$this->crmUrls[$componentName]]);
				}
			}
		);
		$eventManager->addEventHandler(
			'crm',
			'onGetComponentItemListAddBtnParameters',
			Closure::fromCallable([$this, 'onCrmGetComponentItemListAddBtnParameters'])
		);
	}

	/**
	 * Sets section menu item index.
	 * @param string $code Menu item code.
	 * @return void
	 */
	public function setMenuIndex(string $code): void
	{
		$this::$menuIndex = $code;
	}

	/**
	 * Returns section menu item index.
	 * @return string|null
	 */
	public function getMenuIndex(): ?string
	{
		return $this::$menuIndex;
	}

	private function prepareMenuItems(): void
	{
		$page = $this->getRequestedPage();
		$storage = \Bitrix\Sign\Config\Storage::instance();
		$isB2eActive = str_starts_with($page, '/sign/b2e/') && $storage->isB2eAvailable();
		$items = match (true)
		{
			// im not sure about this condition
			$isB2eActive => $this->getB2eMenuItems(),
			default => $this->getB2bMenuItems(),
		};

		if (
			$isB2eActive
			&& !$this->hasB2eKanbanMenuItem($items)
			&& $page === '/sign/b2e/'
		)
		{
			LocalRedirect("/sign/b2e/my-documents/");
		}

		$categoryIdFromRequest = $this->getCategoryIdFromRequest();
		if (
			$this->isB2eKanbanOrList()
			&& !$categoryIdFromRequest
			&& $this->getKanbanCategoryCollection()->isManyCategoriesAvailable()
			&& Feature::instance()->isSendDocumentByEmployeeEnabled()
		)
		{
			$categoryIdFromSession = (int)$this->getSession()->get(self::SIGN_B2E_SESSION_CATEGORY_ID_NAME);

			$path = $this->getUrlPath();
			if (!$this->isB2ePath($this->getRefererPath()))
			{
				$path = (string)$this->getSession()->get(self::SIGN_B2E_SESSION_PATH_VALUE);
			}

			$this->getSession()->set(self::SIGN_B2E_SESSION_PATH_VALUE, '');
			$category = $this->getKanbanCategoryCollection()->findById($categoryIdFromSession);
			if (!$category)
			{
				$category = $this->getKanbanCategoryCollection()->getDefaultCategory();
			}

			$categoryId = $category?->id ?? 0;
			if ($categoryId)
			{
				$redirectUrl = $this->getB2eUrl($path, $categoryId);
				LocalRedirect($redirectUrl);
			}
		}

		$this->arParams['MENU_ITEMS'] = $items;
	}

	private function isB2eKanbanOrList(): bool
	{
		return $this->isB2ePath($this->getUrlPath());
	}

	private function isB2ePath(string $path): bool
	{
		return in_array($path, [UrlGeneratorService::B2E_KANBAN_URL, UrlGeneratorService::B2E_LIST_URL], true);
	}

	private function getB2eUrl(string $path, int $categoryId): string
	{
		$urlGeneratorService = Service\Container::instance()->getUrlGeneratorService();

		return match ($path)
		{
			UrlGeneratorService::B2E_LIST_URL => $urlGeneratorService->makeB2eListCategoryUrl($categoryId),
			default => $urlGeneratorService->makeB2eKanbanCategoryUrl($categoryId),
		};
	}

	private function getUrlPath(): string
	{
		$context = Application::getInstance()->getContext();
		$request = $context->getRequest();
		$page = $request->getRequestUri();

		return (string)parse_url($page, PHP_URL_PATH);
	}

	private function getRefererPath(): string
	{
		$context = Application::getInstance()->getContext();
		$referer = (string)$context->getServer()->getRaw('HTTP_REFERER');

		return (string)parse_url($referer, PHP_URL_PATH);
	}

	/**
	 * Executes component.
	 * @return void
	 */
	public function exec(): void
	{
		$this->resolveTemplate();
		$this->subscribeOnEventsToReplaceCrmUrls();
		$this->prepareMenuItems();
		$this->installPresetSignersList();
		$this->setParam('ENTITY_ID', \Bitrix\Sign\Document\Entity\Smart::getEntityTypeId());
		$this->setParam('URL_LIST_FOR_RELOAD_TEMPLATE_GRID', $this->getUrlListForReloadTemplateGrid());
	}

	/**
	 * @return list<string>
	 */
	private function getUrlListForReloadTemplateGrid(): array
	{
		$urlListForReloadKeys = [
			'b2e_document',
			'b2e_template_folder_content_kanban',
			'b2e_template_folder_content_list'
		];

		$urls = [];
		foreach ($this->defaultUrlTemplates as $key => $value)
		{
			if (in_array($key, $urlListForReloadKeys))
			{
				$url = CComponentEngine::makePathFromTemplate(
					$this->getStringParam('SEF_FOLDER') . $value,
					($key === 'b2e_document') ? ['doc_id' => 0] : []
				);
				$urls[] = $url;
			}
		}

		return $urls;
	}

	private function onCrmGetComponentItemListAddBtnParameters(\Bitrix\Main\Event $event): ?\Bitrix\Main\EventResult
	{
		$entityTypeId = $event->getParameter('entityTypeId');
		$btnParameters = $event->getParameter('btnParameters');
		if (
			!is_int($entityTypeId)
			|| !is_array($btnParameters)
			|| !array_key_exists('link', $btnParameters)
			|| !is_string($btnParameters['link'])
		)
		{
			return null;
		}
		if (\Bitrix\Sign\Document\Entity\SmartB2e::getEntityTypeId() !== $entityTypeId)
		{
			return null;
		}

		$btnParameters['link'] = $this->getCreateB2eSignDocumentUrl();

		return new \Bitrix\Main\EventResult(\Bitrix\Main\EventResult::SUCCESS, $btnParameters, 'sign');
	}

	private function getCreateB2eSignDocumentUrl(): string
	{
		return CComponentEngine::makePathFromTemplate(
			$this->getStringParam('SEF_FOLDER') . $this->defaultUrlTemplates['b2e_document'],
			['doc_id' => 0],
		);
	}

	private function getB2bMenuItems(): array
	{
		$userPermissions = \Bitrix\Crm\Service\Container::getInstance()->getUserPermissions();
		$contactCategoryId = Container::getInstance()
			->getFactory(CCrmOwnerType::Contact)
			?->getCategoryByCode(SmartDocument::CONTACT_CATEGORY_CODE)
			?->getId()
		;

		$canReadSmartDocumentContact = $userPermissions->entityType()->canReadItemsInCategory(
			CCrmOwnerType::Contact,
			$contactCategoryId
		);
		$items = [];

		$items[] = [
			'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_INDEX_1'),
			'URL' => $this->arParams['PAGE_URL_MAIN_PAGE'],
			'ID' => 'sign_index',
			'URL_CONSTANT' => true,
		];
		if ($this->accessController->check(ActionDictionary::ACTION_MY_SAFE))
		{
			$items[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_MYSAFE'),
				'URL' => $this->arParams['PAGE_URL_MYSAFE'],
				'ID' => 'sign_mysafe',
				'COUNTER' => 0,
				'COUNTER_ID' => 'sign_mysafe',
			];
		}

		if (
			$contactCategoryId
			&& $canReadSmartDocumentContact
		)
		{
			$items[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_CONTACTS'),
				'URL' => $this->arParams['PAGE_URL_CONTACT'],
				'ID' => 'sign_contacts',
				'COUNTER' => 0,
				'COUNTER_ID' => 'sign_contacts',
			];
		}
		if ($this->accessController->check(ActionDictionary::ACTION_ACCESS_RIGHTS))
		{
			$items[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_CONFIG_PERMISSIONS'),
				'URL' => $this->arParams['PAGE_URL_CONFIG_PERMISSIONS'],
				'ID' => 'sign_config_permission',
				'COUNTER' => 0,
				'COUNTER_ID' => 'sign_config_permission',
			];
		}

		return $items;
	}

	private function getB2eMenuItems(): array
	{
		$items = [];
		if ($this->getAccessController()->check(ActionDictionary::ACTION_B2E_DOCUMENT_READ))
		{
			$items[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_B2E_KANBAN_MSGVER_1'),
				'ID' => 'sign_b2e_kanban',
				'URL' => '/sign/b2e/',
				'COUNTER' => 0,
				'COUNTER_ID' => 'sign_b2e_kanban',
			];
		}

		$userId = (int)CurrentUser::get()->getId();
		$counter = Service\Container::instance()
			->getCounterService()
			->get(CounterType::SIGN_B2E_MY_DOCUMENTS, $userId)
		;

		$items[] = [
			'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_B2E_MY_DOCUMENTS'),
			'URL' => $this->arParams['PAGE_URL_B2E_MY_DOCUMENTS'],
			'ID' => 'sign_b2e_my_documents',
			'COUNTER' => $counter,
			'COUNTER_ID' => CounterType::SIGN_B2E_MY_DOCUMENTS->value,
		];

		if ($this->accessController->check(ActionDictionary::ACTION_B2E_MY_SAFE))
		{
			$items[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_B2E_SAFE'),
				'URL' => $this->arParams['PAGE_URL_B2E_MYSAFE'],
				'ID' => 'sign_b2e_mysafe',
				'COUNTER' => 0,
				'COUNTER_ID' => 'sign_b2e_mysafe',
			];
		}

		if (
			Service\Container::instance()->getHcmLinkService()->isAvailable()
			&& $this->accessController->check(ActionDictionary::ACTION_B2E_DOCUMENT_ADD)
		)
		{
			$companyCounterService = \Bitrix\HumanResources\Service\Container::getHcmLinkCompanyCounterService();

			$items[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_B2E_HCMLINK_INTEGRATION'),
				'URL' => '/hr/hcmlink/companies/',
				'ID' => 'hr_hcmlink_companies',
				'COUNTER' => $companyCounterService->get(),
				'COUNTER_ID' => $companyCounterService->getCounterId(),
				'TOUR' => [
					'id' => 'sign-tour-guide-menu-hcmlink',
					'targetId' => '#sign_hr_hcmlink_companies',
					'title' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_B2E_HCMLINK_INTEGRATION_TOUR_TITLE'),
					'description' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_B2E_HCMLINK_INTEGRATION_TOUR_DESCRIPTION'),
					'articleCode' => '23264608',
				],
			];
		}

		if (
			Feature::instance()->isDocumentTemplatesAvailable()
			&& $this->accessController->check(ActionDictionary::ACTION_B2E_TEMPLATE_READ)
		)
		{
			$items[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_EMPLOYEE_TEMPLATE_LIST'),
				'URL' => $this->arParams['PAGE_URL_B2E_EMPLOYEE_TEMPLATE_LIST'] ?? '',
				'ID' => 'sign_b2e_employee_template_list'
			];
		}

		if ($settingsSubitems = $this->getB2eSettingsItems())
		{
			$items[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_B2E_SETTINGS_MSGVER_1'),
				'ID' => 'sign_b2e_settings_sub',
				'ITEMS' => $settingsSubitems,
			];
		}


		$urlGeneratorService = Service\Container::instance()->getUrlGeneratorService();
		$signersInnerItems = [];

		if ($this->accessController->check(ActionDictionary::ACTION_B2E_SIGNERS_LIST_READ))
		{
			$signersInnerItems[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_B2E_SIGNERS_LISTS'),
				'ID' => 'sign_b2e_signers_lists',
				'URL' => $urlGeneratorService->makeSignersListsUrl(),
			];
		}

		if ($this->isRejectedListMenuAvailable())
		{
			$signersInnerItems[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_B2E_SIGNERS_REJECTED'),
				'ID' => 'sign_b2e_signers_edit_rejected',
				'URL' => $urlGeneratorService->makeSignersListRejectedUrl(),
			];
		}

		if (!empty($signersInnerItems))
		{
			$items[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_B2E_SIGNERS'),
				'ID' => 'sign_b2e_signers',
				'ITEMS' => $signersInnerItems,
			];
		}

		if ($this->accessController->check(ActionDictionary::ACTION_ACCESS_RIGHTS))
		{
			$items[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_CONFIG_PERMISSIONS'),
				'URL' => $this->arParams['PAGE_URL_CONFIG_PERMISSIONS'],
				'ID' => 'sign_config_permission',
				'COUNTER' => 0,
				'COUNTER_ID' => 'sign_config_permission',
			];
		}

		// the state of the exchange closes the menu: few people are given it and it is opened rarely,
		// while everything above is opened daily. The feature flag is asked first and the read of the
		// connected companies last - a portal the feature is closed on, a portal without the integration
		// and a person without the permission of the monitoring never reach that table
		if (
			Feature::instance()->isHcmLinkMonitoringEnabled()
			&& Service\Container::instance()->getHcmLinkService()->isAvailable()
			&& $this->accessController->check(ActionDictionary::ACTION_B2E_HCM_LINK_MONITORING_READ)
			&& \Bitrix\HumanResources\Public\Service\Container::getHcmLinkMonitoringService()->isAvailable()
		)
		{
			$items[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_B2E_HCM_LINK_MONITORING'),
				'URL' => $this->arParams['PAGE_URL_B2E_HCM_LINK_MONITORING'] ?? '',
				'ID' => 'sign_b2e_hcm_link_monitoring',
			];
		}

		return $items;
	}

	private function isRejectedListMenuAvailable(): bool
	{
		$rejectedListId = \Bitrix\Sign\Config\Storage::instance()->getSignersListRejectedId();

		if (!$rejectedListId)
		{
			return false;
		}

		return $this->accessController->check(ActionDictionary::ACTION_B2E_SIGNERS_LIST_REFUSED_EDIT);
	}

	private function hasB2eKanbanMenuItem(array $items): bool
	{
		return !empty(array_filter($items, static fn (array $item): bool => $item['ID'] === 'sign_b2e_kanban'));
	}

	private function getB2eSettingsItems(): array
	{
		$items = [];

		if ($this->accessController->check(ActionDictionary::ACTION_B2E_PROFILE_FIELDS_DELETE))
		{
			$items[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_B2E_LEGAL_SETTINGS'),
				'URL' => $this->arParams['PAGE_URL_B2E_SETTINGS'],
				'ID' => 'sign_b2e_settings',
				'COUNTER' => 0,
				'COUNTER_ID' => 'sign_b2e_settings',
			];
		}

		if (
			Feature::instance()->isDocumentTemplatesAvailable()
			&& $this->accessController->check(ActionDictionary::ACTION_B2E_MEMBER_DYNAMIC_FIELDS_DELETE)
		)
		{
			$items[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_B2E_MEMBER_DYNAMIC_SETTINGS'),
				'URL' => $this->arParams['PAGE_URL_B2E_MEMBER_DYNAMIC_SETTINGS'] ?? '',
				'ID' => 'sign_b2e_member_dynamic_settings',
			];
		}

		if ($this->canEditB2eDocument())
		{
			$items[] = [
				'TEXT' => Loc::getMessage('SIGN_CMP_START_TPL_MENU_B2E_PLACEHOLDERS_SETTINGS'),
				'ON_CLICK' => 'new BX.Sign.V2.Grid.B2e.Placeholders().show();',
			];
		}

		return $items;
	}

	private function canEditB2eDocument(): bool
	{
		return $this->accessController->check(ActionDictionary::ACTION_B2E_DOCUMENT_EDIT)
			|| $this->accessController->check(ActionDictionary::ACTION_B2E_TEMPLATE_EDIT);
	}

	private function removeButtons(): bool
	{
		$category = $this->getCategory();
		$isNeedToRemove = ($category && !$category->isDefault());

		Toolbar::deleteButtons(
			fn(Button $button, string $location): bool => $location === ButtonLocation::AFTER_TITLE
				&& (
					$button->hasClass(self::SIGN_B2E_CRM_DIRECTION_BUTTON_CSS_CLASS)
					|| $this->shouldDisplaySignB2eSplitCreateButtonForRuRegion($button)
					|| $isNeedToRemove
				)
		);

		foreach (Toolbar::getButtons() as $button)
		{
			if ($button->hasClass(self::SIGN_B2E_CRM_DIRECTION_BUTTON_CSS_CLASS))
			{
				$button->addClass(self::SIGN_B2E_HIDDEN_BUTTON_CSS_CLASS);

				return false;
			}
		}

		return true;
	}

	private function addCategorySelectButton(): void
	{
		if (!Feature::instance()->isSendDocumentByEmployeeEnabled())
		{
			return;
		}

		if (!$this->getKanbanCategoryCollection()->isManyCategoriesAvailable())
		{
			return;
		}

		$category = $this->getCategory();
		$code = $category?->code ?? '';
		$title = $this->getCategoryButtonTranslationByCode($code);
		$button = new Button();
		$button->setText($title);
		$button->addClass(self::SIGN_B2E_CLASS_FOR_ONBOARDING_ROUTE);
		$button->setColor(Color::LIGHT_BORDER);
		$button->setIcon($this->getCategoryButtonIconByCode($code));
		$button->setDropdown();
		$button->setMenu($this->getB2eKanbanButtonMenuItems());

		Toolbar::addButton($button, ButtonLocation::AFTER_TITLE);
	}


	private function addCreateButton(array $classList): void
	{
		$btnLink = $this->getCreateB2eSignDocumentUrl();

		$menuItems = [
			[
				'text' => Loc::getMessage('SIGN_TOOLBAR_CREATE_BUTTON_TITLE_DOCUMENT'),
				'href' => $btnLink,
				'onclick' => new \Bitrix\UI\Buttons\JsCode('this.close()'),
			],
			[
				'text' => Loc::getMessage('SIGN_TOOLBAR_CREATE_BUTTON_TITLE_ON_TEMPLATE'),
				'onclick' => new \Bitrix\UI\Buttons\JsCode('this.close(); new BX.Sign.V2.Grid.B2e.Templates().openSliderTemplateFolderContent();'),
			],
		];

		$buttonParams = [
			'text' => Loc::getMessage('SIGN_TOOLBAR_CREATE_BUTTON_TITLE'),
		];

		$showTariffSlider = B2eTariff::instance()->isB2eRestrictedInCurrentTariff();
		if (!$showTariffSlider)
		{
			$runProcessItem = $this->getRunProcessMenuItem();
			if ($runProcessItem !== null)
			{
				$menuItems[] = $runProcessItem;
			}

			$buttonParams['mainButton'] = ['link' => $btnLink];
			$buttonParams['menu'] = ['items' => $menuItems];
		}

		$splitButton = new \Bitrix\UI\Buttons\Split\CreateButton($buttonParams);
		if ($showTariffSlider)
		{
			$splitButton
				->setIcon(\Bitrix\UI\Buttons\Icon::LOCK)
				->addClass('sign-b2e-js-tarriff-slider-trigger')
				->setTag('button');
		}

		if (in_array(self::SIGN_B2E_CLASS_FOR_ONBOARDING_CREATE_BUTTON, $classList, true))
		{
			$splitButton->addClass(self::SIGN_B2E_CLASS_FOR_ONBOARDING_CREATE_BUTTON);
		}

		Toolbar::addButton($splitButton, ButtonLocation::AFTER_TITLE);
	}

	/**
	 * Third item of the create button - the processes of the KEDO section. Whether it exists at all is
	 * decided here, at the render of the toolbar: by the time the submenu is expanded the answer is
	 * needed already. The composition of the submenu is another question and belongs to the client -
	 * it asks the catalog on the first expand.
	 */
	private function getRunProcessMenuItem(): ?array
	{
		if (!Feature::instance()->isKedoRunProcessEnabled())
		{
			return null;
		}

		$container = Service\Container::instance();

		// an absent smart process is not an empty list: the item is hidden altogether
		if (!$container->getCrmProcessTypeService()->isAvailable())
		{
			return null;
		}

		$userId = (int)CurrentUser::get()->getId();
		if (!$container->getBizprocProcessCatalogService()->hasAny($userId))
		{
			return null;
		}

		\Bitrix\Main\UI\Extension::load('sign.v2.grid.b2e.processes');

		$options = [
			'createProcessUrl' => $this->getCreateProcessUrl(),
			'allProcessesUrl' => $this->getStringParam('PAGE_URL_B2E_PROCESS_CATALOG'),
		];

		return [
			'text' => Loc::getMessage('SIGN_TOOLBAR_CREATE_BUTTON_TITLE_RUN_PROCESS'),
			// main.popup builds no submenu for an item without items, so the placeholder holds the
			// submenu until the client replaces its contents. It stays focusable on purpose: an
			// unfocusable item is put behind aria-hidden and the wait is then announced by nothing
			'items' => [
				[
					'html' => '<span class="sign-b2e-run-process-menu__loader"></span>',
					'attrs' => [
						'aria-label' => (string)Loc::getMessage('SIGN_TOOLBAR_CREATE_BUTTON_RUN_PROCESS_LOADING'),
						'aria-busy' => 'true',
					],
				],
			],
			'events' => [
				// the alias of main.popup, not the plain name of the event: only through it the handler
				// is called on the menu item itself
				'onSubMenuShow' => new \Bitrix\UI\Buttons\JsCode(
					'BX.Sign.V2.Grid.B2e.RunProcessMenu.fill(this, ' . Json::encode($options) . ')',
				),
			],
		];
	}

	/**
	 * Constructor of the business processes, opened with no preselected scheme: the node of the manual
	 * start is put into it by the tuner. An empty string means there is nothing to open.
	 *
	 * Public because the page of the process catalog offers the same action and must not resolve the
	 * address of the constructor a second time.
	 */
	public function getCreateProcessUrl(): string
	{
		$entityTypeId = Service\Container::instance()->getCrmProcessTypeService()->getEntityTypeId();
		if ($entityTypeId === null || !Loader::includeModule('crm'))
		{
			return '';
		}

		$documentType = \CCrmBizProcHelper::ResolveDocumentType($entityTypeId);
		$editorUrl = $documentType === null ? null : \CCrmDocument::getBizprocEditorUrl($documentType);

		return $editorUrl === null ? '' : str_replace('#ID#', '0', $editorUrl);
	}

	private function getCategoryButtonIconByCode(string $code): string
	{
		return $code === self::SIGN_B2E_EMPLOYEE_ITEM_CATEGORY_CODE
			? Icon::TWO_PERSONS
			: Icon::CITY
		;
	}

	private function getB2eKanbanButtonMenuItems(): array
	{
		$categories = $this->getKanbanCategoryCollection();
		$items = [];
		$categoryCodesForMenu = Service\Container::instance()
			->getB2eKanbanCategoryService()
			->getSmartB2eDocumentCategoryCodesForMenu()
		;

		foreach ($categories as $category)
		{
			$categoryId = $category->id ?? 0;

			if ($categoryId < 1)
			{
				continue;
			}

			$categoryCode = $category?->code ?? null;
			if ($categoryCode === null)
			{
				continue;
			}

			if (!in_array($categoryCode, $categoryCodesForMenu, true))
			{
				continue;
			}

			$items[] = [
				'text' => $this->getCategoryButtonTranslationByCode($categoryCode),
				'href' => $this->getB2eUrl($this->getUrlPath(), $categoryId),
				'id' => 'sign_b2e_kanban_' . $categoryId,
			];
		}

		return ['items' => $items];
	}

	private function getCategoryButtonTranslationByCode(string $code): string
	{
		return Loc::getMessage('SIGN_KANBAN_BUTTON_TITLE_' . $code) ?? '';
	}

	private function getCategory(): ?KanbanCategory
	{
		$categoryIdFromRequest = $this->getCategoryIdFromRequest();
		$categoryIdFromSession = (int)$this->getSession()->get(self::SIGN_B2E_SESSION_CATEGORY_ID_NAME);
		$category = $this->getKanbanCategoryCollection()->findById($categoryIdFromRequest);
		if (!$category)
		{
			$category = $this->getKanbanCategoryCollection()->getDefaultCategory();
		}

		if ($category && $categoryIdFromRequest && $category->id !== $categoryIdFromSession)
		{
			$this->getSession()->set(self::SIGN_B2E_SESSION_CATEGORY_ID_NAME, $category->id);
		}

		return $category;
	}

	private function getSession(): SessionInterface
	{
		return Application::getInstance()->getSession();
	}

	private function getCategoryIdFromRequest(): int
	{
		$context = Application::getInstance()->getContext();
		$request = $context->getRequest();
		$result = $request->get('categoryId');

		return is_array($result) ? 0 : (int)$result;
	}

	private function getKanbanCategoryCollection(): KanbanCategoryCollection
	{
		return Service\Container::instance()
			->getB2eKanbanCategoryService()
			->getSmartB2eDocumentCategories()
		;
	}

	private function installPresetSignersList(): void
	{
		if (\Bitrix\Sign\Config\Storage::instance()->getSignersListRejectedId() === null)
		{
			(new \Bitrix\Sign\Operation\Signers\InstallRejectedList())->launch();
		}
	}
}
