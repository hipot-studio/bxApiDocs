<?php

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Config\Restriction;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\Grid\McpToken\Provider\BoxMcpTokenRowSource;
use Bitrix\AiAssistant\Grid\McpToken\Provider\McpTokenGridProvider;
use Bitrix\AiAssistant\Grid\McpToken\Row\Action\McpTokenActionDataProvider;
use Bitrix\AiAssistant\Grid\McpToken\Service\McpTokenGrid;
use Bitrix\AiAssistant\RemoteMcp\Grid;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\AiAssistant\RemoteMcp\Service\PermissionService;
use Bitrix\AiAssistant\McpToken\Service\McpEntryPointAccess;
use Bitrix\AiAssistant\McpToken\Service\PortalAdmin;
use Bitrix\AiAssistant\McpToken\Service\PortalMcpEndpoint;
use Bitrix\Intranet\PortalSettings;
use Bitrix\Intranet\Util;
use Bitrix\Main\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Grid\Settings;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Uri;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * Component for displaying MCP servers list with authorization status
 */
class AiAssistantMcpServerListComponent extends CBitrixComponent
{
	private const GRID_ID = 'AIASSISTANT_MCP_SERVER_GRID';
	private const TOKEN_GRID_ID = 'AIASSISTANT_MCP_TOKEN_GRID';

	/** The same user option the removed box section wrote, so nobody sees the hint twice. */
	private const ONBOARDING_OPTION_NAME = 'mcp_token_onboarding';

	public function onPrepareComponentParams($arParams): array
	{
		// The ordinary page passes no parameters of its own, so the query carries them.
		$query = Context::getCurrent()->getRequest()->getQueryList();
		foreach (['DIRECTION' => 'direction', 'CONTEXT' => 'context', 'CONNECTION_ID' => 'connectionId'] as $param => $key)
		{
			if (!isset($arParams[$param]) && $query->get($key) !== null)
			{
				$arParams[$param] = $query->get($key);
			}
		}

		$direction = $arParams['DIRECTION'] ?? '';
		$arParams['DIRECTION'] = in_array($direction, ['', 'external', 'bitrix'], true) ? $direction : 'external';
		$arParams['CONTEXT'] = is_string($arParams['CONTEXT'] ?? null) ? $arParams['CONTEXT'] : '';
		$connectionId = $arParams['CONNECTION_ID'] ?? null;
		if ($connectionId !== null)
		{
			$isInteger = (is_int($connectionId) || is_string($connectionId))
				&& preg_match('/^[0-9]+$/D', (string)$connectionId) === 1
			;
			$connectionId = $isInteger
				? filter_var($connectionId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
				: false
			;
		}
		$arParams['CONNECTION_ID'] = $connectionId === false ? 0 : $connectionId;

		return $arParams;
	}

	/**
	 * Execute component
	 */
	public function executeComponent(): void
	{
		if (!$this->checkModules())
		{
			return;
		}

		$this->prepareDirection();
		$this->arResult['isMcpTokenScopesEnabled'] = Feature::getInstance()->isMcpTokenScopesEnabled();
		$this->setTitle();
		$this->prepareContext();
		if (!($this->arResult['isConnectionsPage'] && $this->arResult['accessDenied']))
		{
			if ($this->arResult['direction'] === 'bitrix')
			{
				$this->prepareTokenGrid();
			}
			else
			{
				$this->prepareGrid();
			}
		}

		$this->includeComponentTemplate();
	}

	private function prepareDirection(): void
	{
		$isBox = PortalDetails::isBox();
		$isManagementEnabled = Feature::getInstance()->isMcpTokenManagementEnabled();
		$canViewExternal = $this->checkPermissions();
		$userId = (int)CurrentUser::get()->getId();
		// ALG-04: the box section depends on the admission alone, never on the server switch or the issue flag.
		$canManageTokens = $isBox
			? (new McpEntryPointAccess())->canUseLocalTokens($userId)
			: (
				$isManagementEnabled
				&& $userId > 0
				&& Restriction::getInstance()->isAvailable()
				&& Loader::includeModule('intranet')
				&& Util::isIntranetUser($userId)
			)
		;
		$isConnectionsPage = Feature::getInstance()->isMcpConnectionsPageEnabled();
		$direction = $this->arParams['DIRECTION'];
		if (!$isConnectionsPage)
		{
			$direction = 'external';
		}
		elseif ($isBox && !$canViewExternal)
		{
			// While remote MCP is off a box has no external servers tab at all: the section opens
			// on the connections to Bitrix24 even when the query asks for direction=external.
			$direction = 'bitrix';
		}
		elseif ($direction === '')
		{
			$direction = $this->getDefaultDirection($canViewExternal, $canManageTokens);
		}

		$this->arResult['isBox'] = $isBox;
		$this->arResult['isMcpTokenManagementEnabled'] = $isManagementEnabled;
		$this->arResult['isConnectionsPage'] = $isConnectionsPage;
		$this->arResult['direction'] = $direction;
		$this->arResult['accessDenied'] = !($direction === 'bitrix' ? $canManageTokens : $canViewExternal);
		$this->arResult['directionUris'] = [];
		if ($canViewExternal && $canManageTokens)
		{
			foreach (['external', 'bitrix'] as $availableDirection)
			{
				$this->arResult['directionUris'][$availableDirection] = $this->getDirectionUri($availableDirection);
			}
		}
	}

	private function getDefaultDirection(bool $canViewExternal, bool $canManageTokens): string
	{
		$isBitrixOnly = Feature::getInstance()->isBitrixMCPEnabled()
			&& !Feature::getInstance()->isRemoteMCPEnabled();

		return $canManageTokens && (!$canViewExternal || $isBitrixOnly) ? 'bitrix' : 'external';
	}

	private function getDirectionUri(string $direction): string
	{
		$isSlider = Context::getCurrent()->getRequest()->get('IFRAME') === 'Y';
		$uri = (new Uri($isSlider
			? '/bitrix/components/bitrix/aiassistant.remote.mcp.server.list/slider.php'
			: '/mcp/'
		))
			->addParams(array_filter([
				'direction' => $direction,
				'context' => $this->arParams['CONTEXT'],
			], static fn(string $value): bool => $value !== ''))
		;

		// Preserve the slider context when a link navigates the frame directly.
		if ($isSlider)
		{
			$uri->addParams(['IFRAME' => 'Y', 'IFRAME_TYPE' => 'SIDE_SLIDER']);
		}

		return $uri->getUri();
	}

	private function prepareTokenGrid(): void
	{
		$grid = new McpTokenGrid(new Settings(['ID' => self::TOKEN_GRID_ID]));
		$grid->processRequest();
		$filter = $grid->getOrmFilter() ?? [];
		$connectionId = $this->arParams['CONNECTION_ID'];
		$provider = $this->arResult['isBox']
			? new BoxMcpTokenRowSource($filter, $connectionId)
			: new McpTokenGridProvider($filter, $connectionId)
		;
		$grid->initPagination($provider->getCount());
		$pagination = $grid->getPagination();
		$grid->setRawRows($provider->getList($grid->getOrmOrder(), $pagination));

		$this->arResult['grid'] = $grid;
		$this->arResult['gridId'] = self::TOKEN_GRID_ID;
		$this->arResult['pagination'] = $pagination;
		$this->arResult['isCloudAdmin'] = $this->isCloudAdmin();
		$this->arResult['uris'] = $this->getUris();
		$this->arResult['canIssueToken'] = McpTokenActionDataProvider::canIssueToken();
		$this->arResult['canOpenTokenIssue'] = $this->arResult['isBox']
			? $this->arResult['canIssueToken']
			: McpTokenActionDataProvider::canOpenTokenIssue()
		;
		$this->arResult['connectionId'] = $this->arParams['CONNECTION_ID'];
		$this->arResult['connectionAvailable'] = $provider->isConnectionAvailable();
		$this->arResult['tokenListUri'] = $this->getDirectionUri('bitrix');
		$this->prepareBoxHelp();
	}

	/**
	 * The local endpoint and the one-time administrator hint have no cloud counterpart: they are
	 * prepared here alone, and the template only renders what this decided.
	 */
	private function prepareBoxHelp(): void
	{
		$this->arResult['endpointUrl'] = '';
		$this->arResult['endpointHints'] = [];
		$this->arResult['needOnboarding'] = false;

		if (!$this->arResult['isBox'])
		{
			return;
		}

		$userId = (int)CurrentUser::get()->getId();

		$this->arResult['endpointUrl'] = PortalMcpEndpoint::getUrl();
		if (PortalAdmin::isAdmin($userId))
		{
			// The hints disclose portal paths and routing advice, so they stay an admin readout.
			$this->arResult['endpointHints'] = PortalMcpEndpoint::getSetupHints(
				Context::getCurrent()->getRequest()->isHttps(),
			);
		}
		// The hint is anchored to the issue point, so it is not due while that point is hidden.
		$this->arResult['needOnboarding'] = $this->arResult['canIssueToken']
			&& PortalAdmin::isAdmin($userId)
			&& \CUserOptions::GetOption('aiassistant', self::ONBOARDING_OPTION_NAME, 'N') !== 'Y'
		;
	}

	/**
	 * Check required modules
	 */
	private function checkModules(): bool
	{
		if (!Loader::includeModule('aiassistant'))
		{
			$this->showError(Loc::getMessage('AIASSISTANT_MCP_SERVER_LIST_MODULE_NOT_INSTALLED'));

			return false;
		}

		if (!Loader::includeModule('ui'))
		{
			$this->showError('UI module is not installed');

			return false;
		}

		return true;
	}

	/**
	 * Check user permissions
	 */
	private function checkPermissions(): bool
	{
		global $USER;

		// A box has no external servers while the remote MCP feature is off, whatever the
		// rights and the region would answer.
		if (PortalDetails::isBox() && !RemoteMcpFeature::getInstance()->isFeatureOn())
		{
			return false;
		}

		if (!$USER->IsAuthorized())
		{
			return false;
		}

		// A region without the feature is refused the same way a user without the right is.
		if (RemoteMcpFeature::getInstance()->isFeatureMissingInRegion())
		{
			return false;
		}

		$userId = (int)$USER->GetID();
		$isAdmin = $this->isCloudAdmin();

		$permissionService = ServiceLocator::getInstance()
			->get(PermissionService::class)
		;

		return $permissionService->canViewGrid($userId, $isAdmin);
	}

	/**
	 * Set page title
	 */
	private function setTitle(): void
	{
		global $APPLICATION;
		
		$title = $this->arParams['TITLE'] ?? Loc::getMessage('AIASSISTANT_MCP_SERVER_LIST_TITLE');
		$APPLICATION->SetTitle($title);
	}

	private function prepareContext(): void
	{
		$this->arResult['context'] = $this->arParams['CONTEXT'] ?? '';
	}

	private function prepareGrid(): void
	{
		$user = \Bitrix\AI\Facade\User::getInstance();
		if (!$user)
		{
			return;
		}

		$userId = (int)$user->getId();

		// Create grid instance
		$grid = new Grid\Service\McpServerGrid(new Settings([
			'ID' => self::GRID_ID,
			'USER_ID' => $userId,
		]));

		// Process grid request (sorting, filtering, etc.)
		$grid->processRequest();

		// Get parameters for data provider
		$params = $grid->getMcpServerParams();

		// Get provider and load data
		$provider = ServiceLocator::getInstance()->get(Grid\Provider\McpGridProvider::class);

		// Set raw rows data
		$grid->setRawRows($provider->getList($params));

		// Set pagination
		$pagination = $grid->getPagination();
		$pagination?->setRecordCount($provider->getCount($params));

		// Pass grid to template
		$this->arResult['grid'] = $grid;
		$this->arResult['gridId'] = self::GRID_ID;
		$this->arResult['pagination'] = $pagination;
		$this->arResult['isCloudAdmin'] = $this->isCloudAdmin();
		$this->arResult['uris'] = $this->getUris();
	}

	/**
	 * Show error message
	 */
	private function showError(string $message): void
	{
		ShowError($message);
	}

	private function getUris(): array
	{
		return [
			'settings' => $this->getSettingsUri(),
			'network' => $this->getNetworkUri() . '/passport/view/',
		];
	}

	private function getSettingsUri(): ?string
	{
		$isCP = Loader::includeModule('intranet');

		return $isCP ? PortalSettings::getInstance()->getSettingsUrl() . '?page=aiassistant_mcp' : '/settings/configs/?page=aiassistant_mcp';
	}

	private function getNetworkUri(): ?string
	{
		if (Loader::includeModule('socialservices')) {
			return CSocServBitrix24Net::NETWORK_URL;
		}

		return null;
	}

	private function isCloudAdmin(): bool
	{
		if (!Loader::includeModule('bitrix24'))
		{
			return false;
		}

		return \CBitrix24::isPortalAdmin(\Bitrix\AI\Facade\User::getInstance()->getId());
	}
}
