<?php
namespace Bitrix\Crm\Service;

use Bitrix\Crm\Activity\Provider\Email;
use Bitrix\Crm\Decorator\JsonSerializable\ClearNullValues;
use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\SettingsHub;
use Bitrix\Crm\Integration\Im\Chat;
use Bitrix\Crm\Integration\Intranet\SystemPageProvider\ActivityPage;
use Bitrix\Crm\Integration\IntranetManager;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Security\PermissionToken;
use Bitrix\Crm\Security\Role\Manage\Manager\AllSelection;
use Bitrix\Crm\Security\Role\Manage\RoleManagerSelectionFactory;
use Bitrix\Crm\Service\Router\Component\Component;
use Bitrix\Crm\Service\Router\Contract\PageFactory;
use Bitrix\Crm\Service\Router\Contract\PageResolver;
use Bitrix\Crm\Service\Router\Dto\RouterAnchor;
use Bitrix\Crm\Service\Router\Enum\Scope;
use Bitrix\Crm\Service\Router\Page;
use Bitrix\Crm\Service\Router\ParseResult;
use Bitrix\Crm\Settings\EntityViewSettings;
use Bitrix\Intranet\Util;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\Response\DataType\ContentUri;
use Bitrix\Main\Event;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\IO\Directory;
use Bitrix\Main\IO\Path;
use Bitrix\Main\Loader;
use Bitrix\Main\Page\Asset;
use Bitrix\Main\SiteTable;
use Bitrix\Main\Type\Date;
use Bitrix\Main\UI\Extension;
use Bitrix\Main\Web\Json;
use Bitrix\Main\Web\Uri;
use CComponentEngine;

class Router
{
	public const LIST_VIEW_KANBAN = EntityViewSettings::KANBAN_VIEW_NAME;
	public const LIST_VIEW_ACTIVITY = EntityViewSettings::ACTIVITY_VIEW_NAME;
	public const LIST_VIEW_LIST = EntityViewSettings::LIST_VIEW_NAME;
	public const LIST_VIEW_CALENDAR = EntityViewSettings::CALENDAR_VIEW_NAME;
	public const LIST_VIEW_DEADLINES = EntityViewSettings::DEADLINES_VIEW_NAME;

	private const SYSTEM_PAGE_CODES = [
		\CCrmOwnerType::Activity => ActivityPage::CODE,
	];

	protected const GET_COMPONENT_NAME = 'c';
	protected const GET_COMPONENT_PARAMETERS = 'cp';
	protected const GET_COMPONENT_TEMPLATE = 'cpt';
	protected const OPTION_DEFAULT_ROOT = 'crm_default_root';
	protected const OPTION_NAME_TEMPLATES = 'crm_url_templates';

	protected const OPTION_CATALOG_PRODUCT_SHOW = 'path_to_product_show';
	protected const OPTION_CATALOG_PRODUCT_EDIT = 'path_to_product_edit';

	protected const MODULE_ID = 'crm';
	protected const DEFAULT_ROOT = '/' . self::MODULE_ID . '/';

	protected const TYPE_BITRIX24 = 'B24';
	protected const TYPE_CP = 'CP';

	protected $siteId;
	protected $root;
	protected $isSefMode;
	protected $siteData;
	protected $customRoots = [];
	protected array $customRootsWithoutPages = [];

	protected Router\Contract\Page $defaultPage;

	protected ?PageResolver $pageResolver = null;
	protected ?PageFactory $pageFactory = null;

	protected static bool $isBindAnchorsRendered = false;

	public function __construct()
	{
		$this->root = $this->getDefaultRoot();
		$this->isSefMode = true;
		$this->siteId = Application::getInstance()->getContext()->getSite();
		$this->defaultPage = new Page\ComponentPage(new Component('bitrix:crm.router.default.root'));

		$this->initCustomRoots();
	}

	/**
	 * Re-initialize router
	 *
	 * @return $this
	 */
	public function reInit(): self
	{
		$this->initCustomRoots();

		return $this;
	}

	public function getUserPersonalUrlTemplate(): ?string
	{
		return Option::get('intranet', 'path_user', SITE_DIR . 'company/personal/user/#USER_ID#/', $this->getSiteId());
	}

	public function getUserPersonalUrl(int $userId): Uri
	{
		$template = $this->getUserPersonalUrlTemplate();

		return new Uri(str_replace('#USER_ID#', $userId, $template));
	}

	public function setRoot(string $root): Router
	{
		$this->root = $root;

		return $this;
	}

	public function getRoot(): string
	{
		return $this->root;
	}

	public function setSefMode(bool $isSefMode): Router
	{
		$this->isSefMode = $isSefMode;

		return $this;
	}

	public function isSefMode(): bool
	{
		return $this->isSefMode;
	}

	public function setSiteId(string $siteId): Router
	{
		$this->siteId = $siteId;

		return $this;
	}

	public function getSiteId(): ?string
	{
		return $this->siteId;
	}

	public function getDefaultRoot(): string
	{
		return Option::get(static::MODULE_ID, static::OPTION_DEFAULT_ROOT, static::DEFAULT_ROOT);
	}

	public function getAutomationRoot(): string
	{
		return SITE_DIR . 'automation/';
	}

	protected function getSiteData(): ?array
	{
		if ($this->siteData === null || (is_array($this->siteData) && $this->siteData['LID'] !== $this->siteId))
		{
			$data = null;
			if ($this->siteId)
			{
				$data = SiteTable::getByPrimary($this->siteId, ['cache' => ['ttl' => 86400]])
					->fetch()
				;
			}

			if (!$data)
			{
				$data = null;
			}

			$this->siteData = $data;
		}

		return $this->siteData;
	}

	public function getSiteFolder(): string
	{
		$dir = '/';

		$data = $this->getSiteData();
		if (is_array($data) && isset($data['DIR']) && !empty($data['DIR']))
		{
			$dir = $data['DIR'];
		}

		return $dir;
	}

	public function getDefaultUrlTemplates(): array
	{
		return $this->getPageFactory()->getStaticPagesComponentUrlMap();
	}

	public function matchPage(HttpRequest $request): Router\Contract\Page
	{
		return $this->getPageResolver()->resolve($request)
			?? $this->getDefaultPage();
	}

	protected function getPageResolver(): PageResolver
	{
		if ($this->pageResolver === null)
		{
			$this->pageResolver = new Router\PageResolver($this, $this->getPageFactory());
		}

		return $this->pageResolver;
	}

	protected function getPageFactory(): PageFactory
	{
		if ($this->pageFactory === null)
		{
			$this->pageFactory = new Router\PageFactory($this);
		}

		return $this->pageFactory;
	}

	/**
	 * @return RouterAnchor[]
	 */
	public function getSidePanelAnchors(): array
	{
		$anchors = [];
		foreach ($this->getPageFactory()->getStaticPages() as $page)
		{
			foreach ($page::getSidePanelAnchorRules() as $rule)
			{
				$roots = array_map(static fn (Scope $scope) => $scope->roots(), $rule->getScopes());
				$roots = array_merge(...$roots);

				$anchors[] = new RouterAnchor($rule, $roots);
			}
		}

		return $anchors;
	}

	public function renderBindAnchors(): void
	{
		if (static::$isBindAnchorsRendered)
		{
			return;
		}

		Asset::getInstance()->addJs('/bitrix/components/bitrix/crm.router/templates/.default/script.js');

		Extension::load(['sidepanel']);
		$jsonAnchors = Json::encode(ClearNullValues::decorateList($this->getSidePanelAnchors()));

		echo <<<HTML
			<script>
				BX.ready(() => {
					const anchors = ({$jsonAnchors});
					anchors.forEach((anchor) => {
						BX.Crm.Component.Router.bindAnchor(anchor.roots, anchor.rule);
					});
				});
			</script>
		HTML;

		static::$isBindAnchorsRendered = true;
	}

	public function getEntityTypeByComponent(string $componentName, array $componentParams): int
	{
		static $map = null;

		if ($map === null)
		{
			$ignoredMapItems = [];
			$map = [];
			foreach ($this->getItemDetailComponentNamesMap() as $mapEntity => $mapComponentName)
			{
				if (!isset($map[$mapComponentName]) && !isset($ignoredMapItems[$mapComponentName]))
				{
					$map[$mapComponentName] = $mapEntity;
				}
				elseif (isset($map[$mapComponentName]))
				{
					unset($map[$mapComponentName]);
					$ignoredMapItems[$mapComponentName] = true;
				}
			}
		}

		$entityTypeId = isset($map[$componentName]) ? (int)$map[$componentName] : \CCrmOwnerType::Undefined;
		$entityTypeIdFromComponentParams = $componentParams['ENTITY_TYPE_ID'] ?? $componentParams['entityTypeId'] ?? null;

		if ($entityTypeIdFromComponentParams !== null && !\CCrmOwnerType::IsDefined($entityTypeId))
		{
			$entityTypeId = (int)$entityTypeIdFromComponentParams;
		}

		return $entityTypeId;
	}

	public function saveCustomUrlTemplates(array $templates): void
	{
		Option::set(static::MODULE_ID, static::OPTION_NAME_TEMPLATES, Json::encode($templates));
	}

	public function getCustomUrlTemplates(): array
	{
		$result = [];

		$optionTemplates = Option::get(static::MODULE_ID, static::OPTION_NAME_TEMPLATES);
		if (is_string($optionTemplates) && !empty($optionTemplates))
		{
			try
			{
				$result = Json::decode($optionTemplates);
			}
			catch (ArgumentException $e)
			{
				$result = [];
			}
		}

		return $result;
	}

	protected function getUrlTemplates(): array
	{
		return CComponentEngine::makeComponentUrlTemplates(
			$this->getDefaultUrlTemplates(),
			$this->getCustomUrlTemplates(),
		);
	}

	public function getPreparedTemplates(): array
	{
		return $this->prepareTemplatesForRoot();
	}

	/**
	 * Returns prepared templates with root that is associated with the provided entity type
	 *
	 * @param int|null $entityTypeId - if null, prepares templates for default root
	 *
	 * @return array
	 */
	protected function prepareTemplatesForRoot(int $entityTypeId = null): array
	{
		$result = [];

		$templates = $this->getUrlTemplates();
		foreach ($templates as $name => $template)
		{
			$result[$name] = $this->getFullPath($template, $entityTypeId);
		}

		return $result;
	}

	/**
	 * Returns templates for the frontend crm router
	 *
	 * @return array[]
	 */
	public function getTemplatesForJsRouter(): array
	{
		$customRootTemplates = [];
		foreach ($this->customRoots as $entityTypeId => $customRoot)
		{
			$customRootTemplates[$entityTypeId] = $this->prepareTemplatesForRoot($entityTypeId);
		}

		return [
			'defaultRootUrlTemplates' => $this->prepareTemplatesForRoot(),
			'customRootUrlTemplates' => $customRootTemplates,
		];
	}

	public function parseRequest(HttpRequest $httpRequest = null): ParseResult
	{
		if ($this->isSefMode())
		{
			return $this->parseRequestInSefMode($httpRequest);
		}

		return $this->parseRequestParameters($httpRequest);
	}

	protected function parseRequestInSefMode(HttpRequest $httpRequest = null): ParseResult
	{
		if ($httpRequest)
		{
			$requestUrl = $httpRequest->getRequestUri();
		}
		else
		{
			$requestUrl = false;
		}
		$componentParameters = [];

		$engine = new CComponentEngine();
		$engine->addGreedyPart('#ENTITY_TYPE_ID#');
		$engine->setResolveCallback([self::class, 'resolveComponentEngineCallback']);

		$componentName =  $engine->guessComponentPath(
			$this->getRoot(),
			$this->getUrlTemplates(),
			$componentParameters,
			$requestUrl
		);
		if (is_string($componentName))
		{
			$result = new ParseResult(
				$componentName,
				$componentParameters,
				null,
				$this->getEntityTypeByComponent(
					$componentName,
					$componentParameters
				)
			);
		}
		else
		{
			$result = new ParseResult();
		}

		return $result;
	}

	public function parseRequestParameters(HttpRequest $httpRequest = null): ParseResult
	{
		if (!$httpRequest)
		{
			$httpRequest = Application::getInstance()->getContext()->getRequest();
		}

		$componentName = $httpRequest->get(static::GET_COMPONENT_NAME);
		if (
			!array_key_exists($componentName, $this->getUrlTemplates())
			|| mb_strpos($httpRequest->getRequestUri(), $this->getFullPath()) !== 0
		)
		{
			$componentName = null;
		}

		$componentParameters = $httpRequest->get(static::GET_COMPONENT_PARAMETERS);

		$entityTypeId = \CCrmOwnerType::Undefined;
		if (is_string($componentName))
		{
			$entityTypeId = $this->getEntityTypeByComponent(
				$componentName,
				$componentParameters ?? [],
			);
		}

		return new ParseResult(
			$componentName,
			$componentParameters,
			$httpRequest->get(static::GET_COMPONENT_TEMPLATE),
			$entityTypeId
		);
	}

	protected function getUrlForTemplate(string $componentName, array $parameters = [], array $getParameters = []): ?Uri
	{
		$entityTypeId = $parameters['ENTITY_TYPE_ID'] ?? $parameters['entityTypeId'] ?? null;
		$entityTypeId = (int)$entityTypeId;

		if (
			in_array($entityTypeId, [\CCrmOwnerType::SmartDocument, \CCrmOwnerType::SmartB2eDocument])
			&& \Bitrix\Crm\Settings\Crm::isDocumentSigningEnabled()
			&& in_array($componentName, ['bitrix:crm.item.list', 'bitrix:crm.item.kanban'])
		)
		{
			$listUri = ($entityTypeId === \CCrmOwnerType::SmartB2eDocument ? SITE_DIR . 'sign/b2e/list/' : SITE_DIR . 'sign/list/');
			$gridUri = ($entityTypeId === \CCrmOwnerType::SmartB2eDocument ? SITE_DIR . 'sign/b2e/' : SITE_DIR . 'sign/');

			return new Uri(
				$componentName === 'bitrix:crm.item.list'
					? $listUri
					: $gridUri
			);
		}

		$event = new Event('crm', 'onGetUrlForTemplateRouter', [
			'componentName' => $componentName,
			'parameters' => $parameters,
			'getParameters' => $getParameters,
			'entityTypeId' => $entityTypeId
		]);
		$event->send();
		foreach ($event->getResults() as $result)
		{
			if ($result->getType() !== \Bitrix\Main\EventResult::ERROR)
			{
				$return = $result->getParameters();
				if ($return instanceof Uri)
				{
					return $return;
				}
			}
		}

		$template = $this->getUrlTemplates()[$componentName] ?? null;
		if ($template)
		{
			if ($this->isSefMode())
			{
				$path = CComponentEngine::makePathFromTemplate($template, $parameters);
				if ($path)
				{
					$url = new Uri($this->getFullPath($path, $entityTypeId));
					if (!empty($getParameters))
					{
						$url->addParams($getParameters);
					}

					return $url;
				}
			}
			else
			{
				$uri = new Uri($this->getFullPath('type', $entityTypeId));
				$params = [
					static::GET_COMPONENT_NAME => $componentName,
					static::GET_COMPONENT_PARAMETERS => $parameters,
				];
				$params = array_merge($getParameters, $params);

				return $uri->addParams($params);
			}
		}

		return null;
	}

	protected function getFullPath(string $folder = '', ?int $entityTypeId = null): string
	{
		$root = $this->getRoot();
		if ($entityTypeId > 0 && isset($this->customRoots[$entityTypeId]))
		{
			$root = $this->customRoots[$entityTypeId];
		}
		return Path::combine($this->getSiteFolder(), $root, $folder) . '/';
	}

	public function getMeasureDetailUrl(?int $measureId = null): Uri
	{
		return $this->getUrlForTemplate(
			'bitrix:crm.config.measure.form',
			['measureId' => $measureId ?? 0],
		);
	}

	public function getMeasureDetailUrlTemplate(): string
	{
		$url = $this->getUrlForTemplate(
			'bitrix:crm.config.measure.form',
			['measureId' => '#measure_id#'],
		)->getUri();

		return str_replace('%23measure_id%23', '#measure_id#', $url);
	}

	public function getMeasureGridUrl(): Uri
	{
		return $this->getUrlForTemplate('bitrix:crm.config.measure.list');
	}

	public function getSettingsHubUrl(): ?Uri
	{
		return $this->getUrlForTemplate('bitrix:crm.settings-hub');
	}

	public function getLocationsListUrl(): Uri
	{
		return new Uri($this->getFullPath('locations'));
	}

	public function getLocationImportUrl(): ?Uri
	{
		return $this->getUrlForTemplate('bitrix:crm.location.import');
	}

	public function getLocationAddUrl(): Uri
	{
		return new Uri($this->getFullPath('locations/add'));
	}

	public function getLocationEditUrl(int $id): Uri
	{
		return new Uri($this->getFullPath('locations/edit/' . $id));
	}

	public function getLocationEditUrlTemplate(): Uri
	{
		return new Uri($this->getFullPath('locations/edit/#loc_id#'));
	}

	public function getLegacyLocationsImportUrl(): Uri
	{
		return new Uri($this->getFullPath('configs/locations/import'));
	}

	public function getRequisitePresetListUrl(): ?Uri
	{
		return $this->getUrlForTemplate('bitrix:crm.requisite.preset.list');
	}

	public function getRequisitePresetFieldsUrl(int $presetId): ?Uri
	{
		if ($presetId <= 0)
		{
			return null;
		}

		$parameters = $this->isSefMode() ? ['presetId' => $presetId] : ['PRESET_ID' => $presetId];

		return $this->getUrlForTemplate('bitrix:crm.requisite.preset.fields', $parameters);
	}

	public function getRequisitePresetUnusedFieldsUrl(): ?Uri
	{
		return $this->getUrlForTemplate('bitrix:crm.requisite.preset.unused.fields');
	}

	public function getTaxGridUrl(): ?Uri
	{
		return $this->getUrlForTemplate('bitrix:crm.settings.tax.grid');
	}

	public function getDuplicateSearchExclusionsUrl(int $entityTypeId): ?Uri
	{
		$url = new Uri($this->getFullPath('duplicate-search/exclusions', $entityTypeId));

		return $url->addParams(['entityTypeId' => $entityTypeId]);
	}

	public function getTaxEditUrl(): ?Uri
	{
		return $this->getUrlForTemplate('bitrix:crm.config.tax.edit');
	}

	public function getTaxShowUrl(): ?Uri
	{
		return $this->getUrlForTemplate('bitrix:crm.config.tax.show');
	}

	public function getProductPropertyListUrl(): ?Uri
	{
		return $this->getUrlForTemplate('bitrix:crm.product.props.grid');
	}

	public function getProductPropertyEditUrl(): ?Uri
	{
		return $this->getUrlForTemplate('bitrix:crm.product.props.edit');
	}

	public function getSettingsHubNavigationUrl(
		string $navigationId,
		array $queryParameters = [],
	): Uri
	{
		if (preg_match('/^[a-z0-9-]+$/D', $navigationId) !== 1)
		{
			throw new ArgumentException('Navigation id is invalid.', 'navigationId');
		}

		$uri = new Uri(SITE_DIR . "crm/settings-hub/slider/{$navigationId}/");
		$uri->addParams($queryParameters);

		return $uri;
	}

	public function getExternalTypeListUrl(): Uri
	{
		return new Uri(SITE_DIR . 'automation/type/');
	}

	public function getTypeListUrl(): ?Uri
	{
		return $this->getUrlForTemplate('bitrix:crm.type.list');
	}

	public function getTypeDetailUrl(int $entityTypeId): ?Uri
	{
		return $this->getUrlForTemplate(
			'bitrix:crm.type.detail',
			[
				'entityTypeId' => $entityTypeId,
			]
		);
	}

	public function getAutomatedSolutionListUrl(): ?Uri
	{
		return new Uri('/automation/type/automated_solution/list/');
	}

	public function getAutomatedSolutionDetailUrl(int $automatedSolutionId): ?Uri
	{
		return new Uri("/automation/type/automated_solution/details/{$automatedSolutionId}/");
	}

	public function getItemRecurringListUrl(int $entityTypeId, int $categoryId = null): ?Uri
	{
		return $this->getUrlForTemplate(
			'bitrix:crm.item.recurlist',
			[
				'entityTypeId' => $entityTypeId,
				'categoryId' => $categoryId ?? 0,
			],
		);
	}

	public function getItemListUrl(int $entityTypeId, int $categoryId = null): ?Uri
	{
		if ($this->isNewRoutingForListEnabled($entityTypeId))
		{
			return $this->getItemListUrlWithNewRouting($entityTypeId, $categoryId);
		}

		return $this->getItemListUrlWithOldRouting($entityTypeId, $categoryId);
	}

	public function getEntityMergeUrl(int $entityTypeId): ?Uri
	{
		$url = match($entityTypeId){
			\CCrmOwnerType::Deal => new Uri('/crm/deal/merge/'),
			\CCrmOwnerType::Lead => new Uri('/crm/lead/merge/'),
			\CCrmOwnerType::Contact => new Uri('/crm/contact/merge/'),
			\CCrmOwnerType::Company => new Uri('/crm/company/merge/'),
			\CCrmOwnerType::SmartInvoice,
			\CCrmOwnerType::Quote => new Uri("/crm/type/{$entityTypeId}/merge/"),
			default => null,
		};

		if ($url !== null)
		{
			return $url;
		}

		if (\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
		{
			return new Uri(SITE_DIR . "crm/type/{$entityTypeId}/merge/");
		}

		return null;
	}

	/**
	 * Returns Uri to all CRM permissions
	 */
	public function getPermissionsUrl(): ?Uri
	{
		return (new AllSelection())->getUrl();
	}

	/**
	 * Returns Uri to permissions filtered by specific entity
	 */
	public function getEntityPermissionsUrl(int $entityTypeId, ?int $categoryId = null): ?Uri
	{
		return (new RoleManagerSelectionFactory())
			->createByEntity($entityTypeId, $categoryId)
			?->getUrl()
		;
	}

	public function getCustomSectionPermissionsUrl(string $customSection): ?Uri
	{
		return (new RoleManagerSelectionFactory())
			->setCustomSectionCode($customSection)
			->create(null)
			?->getUrl()
		;
	}

	public function getFirstItemListUrlInAutomatedSolution(int $automatedSolutionId): ?Uri
	{
		$typeIds = Container::getInstance()->getAutomatedSolutionManager()->getBoundTypeIds($automatedSolutionId);

		$type = null;
		foreach ($typeIds as $typeId)
		{
			$type = Container::getInstance()->getType($typeId);
			if ($type)
			{
				break;
			}
		}

		if ($type === null)
		{
			return null;
		}

		return $this->getItemListUrlInCurrentView($type->getEntityTypeId());
	}

	public function getItemListUrlIntoCustomSection(string $customSectionCode, int $entityTypeId, ?int $categoryId = null): ?Uri
	{
		$pageCode = $this->getSystemPageCode($entityTypeId);
		if (is_null($pageCode))
		{
			return null;
		}

		return match($entityTypeId)
		{
			\CCrmOwnerType::Activity => IntranetManager::getUrlForCustomSectionPage($customSectionCode, $pageCode),
			default => null,
		};
	}

	protected function getItemListUrlWithNewRouting(int $entityTypeId, int $categoryId = null): ?Uri
	{
		return $this->getUrlForTemplate(
			'bitrix:crm.item.list',
			[
				'entityTypeId' => $entityTypeId,
				'categoryId' => $categoryId ?? 0,
			]
		);
	}

	protected function getItemListUrlWithOldRouting(int $entityTypeId, int $categoryId = null): ?Uri
	{
		if ($entityTypeId === \CCrmOwnerType::Deal && !is_null($categoryId))
		{
			$template = Option::get(self::MODULE_ID, 'path_to_deal_category');

			return new Uri(CComponentEngine::makePathFromTemplate($template, ['category_id' => $categoryId]));
		}

		$entityName = mb_strtolower(\CCrmOwnerType::ResolveName($entityTypeId));

		if (
			($entityTypeId === \CCrmOwnerType::Contact || $entityTypeId === \CCrmOwnerType::Company)
			&& $categoryId > 0
		)
		{
			$template = Option::get(self::MODULE_ID, "path_to_{$entityName}_category");

			return new Uri(CComponentEngine::makePathFromTemplate($template, ['category_id' => $categoryId]));
		}

		$template = Option::get(static::MODULE_ID, "path_to_{$entityName}_list");
		if (empty($template))
		{
			return null;
		}

		return new Uri(CComponentEngine::makePathFromTemplate($template));
	}

	public function getKanbanUrl(int $entityTypeId, int $categoryId = null): ?Uri
	{
		if ($this->isNewRoutingForListEnabled($entityTypeId))
		{
			return $this->getKanbanUrlWithNewRouting($entityTypeId, $categoryId);
		}

		return $this->getKanbanUrlWithOldRouting($entityTypeId, $categoryId);
	}

	public function getKanbanUrlIntoCustomSection(string $customSectionCode, int $entityTypeId, ?int $categoryId = null): ?Uri
	{
		$pageCode = $this->getSystemPageCode($entityTypeId);
		if (is_null($pageCode))
		{
			return null;
		}

		return match($entityTypeId)
		{
			\CCrmOwnerType::Activity =>
				new Uri(IntranetManager::getUrlForCustomSectionPage($customSectionCode, $pageCode) . 'kanban/')
			,
			default => null,
		};
	}

	public function getSystemPageCode(int $entityTypeId): ?string
	{
		return static::SYSTEM_PAGE_CODES[$entityTypeId] ?? null;
	}

	protected function getKanbanUrlWithNewRouting(int $entityTypeId, int $categoryId = null): ?Uri
	{
		return $this->getKanbanUrlViaViewModeWithNewRouting($entityTypeId, $categoryId);
	}

	protected function getKanbanUrlWithOldRouting(int $entityTypeId, int $categoryId = null): ?Uri
	{
		if ($entityTypeId === \CCrmOwnerType::DealCategory)
		{
			return null;
		}

		if ($entityTypeId === \CCrmOwnerType::Deal)
		{
			$template = Option::get(self::MODULE_ID, 'path_to_deal_category_kanban');

			return new Uri(CComponentEngine::makePathFromTemplate($template, ['category_id' => $categoryId ?? 0]));
		}

		$entityName = mb_strtolower(\CCrmOwnerType::ResolveName($entityTypeId));
		$template = Option::get(static::MODULE_ID, "path_to_{$entityName}_kanban");
		if (empty($template))
		{
			return null;
		}

		return new Uri(CComponentEngine::makePathFromTemplate($template));
	}

	public function getActivityUrl(int $entityTypeId, int $categoryId = null): ?Uri
	{
		if ($this->isNewRoutingForListEnabled($entityTypeId))
		{
			if (\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
			{
				return $this->getActivityUrlViaActivitiesPageWithNewRouting($entityTypeId, $categoryId);
			}

			return $this->getKanbanActivityUrlWithNewRouting($entityTypeId, $categoryId);
		}

		return $this->getKanbanActivityUrlWithOldRouting($entityTypeId, $categoryId);
	}

	public function getActivityDetailsShareableUrl(int $activityId, int $chatId): ?Uri
	{
		$userId = (int)CurrentUser::get()->getId();

		// Shares the read-permission check and base URL resolution with getActivityDetailsUrl().
		if ($this->getActivityDetailsUrl($activityId, $userId) === null)
		{
			return null;
		}

		if (!Loader::includeModule('im') || Chat::getUserRelationToChat($chatId, $userId) === null)
		{
			return null;
		}

		$token = PermissionToken::createViewActivityToken($activityId, $chatId);

		return new Uri('/crm/activity/details/' . $activityId . '/?act=' . urlencode($token));
	}

	/**
	 * Returns the details Uri of an email activity signed with a task-scoped read token.
	 *
	 * Intentionally does not check CRM permissions of the current user: the token grants read access
	 * by task access instead. Only the email provider is accepted, so no other activity kind can be
	 * opened this way. The binding between the activity and the task must be proven by the caller:
	 * the source table belongs to the mail module and must not be read from crm.
	 *
	 * @internal Written for the CRM email source of a task; the only caller is
	 *   {@see \Bitrix\Mail\Integration\Crm\Activity::getTaskScopedDetailsUrl()}.
	 */
	public function getActivityDetailsUrlWithTaskAccess(int $activityId, int $taskId): ?Uri
	{
		if ($activityId <= 0 || $taskId <= 0)
		{
			return null;
		}

		$activity = Container::getInstance()->getActivityBroker()->getById($activityId);
		if (!$activity)
		{
			return null;
		}

		if (($activity['PROVIDER_ID'] ?? null) !== Email::getId())
		{
			return null;
		}

		$token = PermissionToken::createViewActivityTokenForTask($activityId, $taskId);

		return new Uri('/crm/activity/details/' . $activityId . '/?act=' . urlencode($token));
	}

	public function getActivityDetailsUrl(int $activityId, int $userId): ?Uri
	{
		if ($userId <= 0)
		{
			return null;
		}

		$activity = Container::getInstance()->getActivityBroker()->getById($activityId);
		if (!$activity)
		{
			return null;
		}

		$provider = \CCrmActivity::GetActivityProvider($activity);
		if (!$provider || !$provider::checkReadPermission($activity, $userId))
		{
			return null;
		}

		return new Uri('/crm/activity/details/' . $activityId . '/');
	}

	public function getDeadlinesUrl(int $entityTypeId, int $categoryId = null): ?Uri
	{
		if ($this->isNewRoutingForListEnabled($entityTypeId))
		{
			return $this->getDeadlinesUrlViaViewModeWithNewRouting($entityTypeId, $categoryId);
		}
		// old routind support. like getKanbanActivityUrlWithOldRouting
		if ($entityTypeId === \CCrmOwnerType::Quote)
		{
			$template = Option::get(self::MODULE_ID, 'path_to_quote_deadlines');
			return new Uri(CComponentEngine::makePathFromTemplate($template));
		}

		return null;
	}

	public function getReportsUrl(int $entityTypeId, int $categoryId = null): ?Uri
	{
		if ($entityTypeId === \CCrmOwnerType::Activity)
		{
			$template = Option::get(self::MODULE_ID, 'path_to_activity_report');

			return new Uri(CComponentEngine::makePathFromTemplate($template));
		}

		return null;
	}

	protected function getKanbanActivityUrlWithNewRouting(int $entityTypeId, int $categoryId = null): ?Uri
	{
		return $this->getKanbanUrlViaViewModeWithNewRouting($entityTypeId, $categoryId, \Bitrix\Crm\Kanban\ViewMode::MODE_ACTIVITIES);
	}

	// @todo remove code duplication with getKanbanUrlWithOldRouting
	protected function getKanbanActivityUrlWithOldRouting(int $entityTypeId, int $categoryId = null): ?Uri
	{
		if ($entityTypeId === \CCrmOwnerType::DealCategory)
		{
			return null;
		}

		if ($entityTypeId === \CCrmOwnerType::Deal && !is_null($categoryId))
		{
			$template = Option::get(self::MODULE_ID, 'path_to_deal_category_activity');

			return new Uri(CComponentEngine::makePathFromTemplate($template, ['category_id' => $categoryId ?? 0]));
		}

		$entityName = mb_strtolower(\CCrmOwnerType::ResolveName($entityTypeId));
		$template = Option::get(static::MODULE_ID, "path_to_{$entityName}_activity");
		if (empty($template))
		{
			return null;
		}

		return new Uri(CComponentEngine::makePathFromTemplate($template));
	}

	protected function getKanbanUrlViaViewModeWithNewRouting(
		int $entityTypeId,
		int $categoryId = null,
		string $viewMode = \Bitrix\Crm\Kanban\ViewMode::MODE_STAGES
	): ?Uri
	{
		return $this->getUrlForTemplate(
			'bitrix:crm.item.kanban',
			[
				'entityTypeId' => $entityTypeId,
				'categoryId' => $categoryId ?? 0,
				'viewMode' => $viewMode,
			]
		);
	}

	protected function getDeadlinesUrlViaViewModeWithNewRouting(
		int $entityTypeId,
		int $categoryId = null,
		string $viewMode = \Bitrix\Crm\Kanban\ViewMode::MODE_DEADLINES
	): ?Uri
	{
		return $this->getUrlForTemplate(
			'bitrix:crm.item.deadlines',
			[
				'entityTypeId' => $entityTypeId,
				'categoryId' => $categoryId ?? 0,
				'viewMode' => $viewMode,
			]
		);
	}

	protected function getActivityUrlViaActivitiesPageWithNewRouting(
		int $entityTypeId,
		int $categoryId = null
	): ?Uri
	{
		return $this->getUrlForTemplate(
			'bitrix:crm.item.activities',
			[
				'entityTypeId' => $entityTypeId,
				'categoryId' => $categoryId ?? 0,
			]
		);
	}

	public function getCalendarUrl(int $entityTypeId, int $categoryId = null): ?Uri
	{
		// TODO: implement new routing if needed

		return $this->getCalendarUrlWithOldRouting($entityTypeId, $categoryId);
	}

	protected function getCalendarUrlWithOldRouting(int $entityTypeId, int $categoryId = null): ?Uri
	{
		if ($entityTypeId === \CCrmOwnerType::Deal && !is_null($categoryId))
		{
			$template = Option::get(self::MODULE_ID, 'path_to_deal_category_calendar');

			return new Uri(CComponentEngine::makePathFromTemplate($template, ['category_id' => $categoryId]));
		}

		// to Deal/Lead
		$entityName = mb_strtolower(\CCrmOwnerType::ResolveName($entityTypeId));
		$template = Option::get(static::MODULE_ID, "path_to_{$entityName}_calendar");
		if (empty($template))
		{
			return null;
		}

		return new Uri(CComponentEngine::makePathFromTemplate($template));
	}

	public function getItemDetailUrlCompatibleTemplate(int $entityTypeId): ?string
	{
		if ($this->isNewRoutingForDetailEnabled($entityTypeId))
		{
			$uri = $this->getUrlForTemplate(
				'bitrix:crm.item.details',
				[
					'ENTITY_TYPE_ID' => $entityTypeId,
					'ENTITY_ID' => '#' . $this->getCompatiblePlaceholder($entityTypeId) . '#',
				]
			);

			return $uri ? $uri->getUri() : null;
		}

		return $this->getCompatibleItemDetailsTemplate($entityTypeId);
	}

	public function getItemDetailUrl(
		int $entityTypeId,
		int $id = 0,
		int $categoryId = null,
		?ItemIdentifier $parentItemIdentifier = null
	): ?Uri
	{
		if ($this->isNewRoutingForDetailEnabled($entityTypeId))
		{
			$url = $this->getItemDetailUrlWithNewRouting($entityTypeId, $id, $categoryId);
		}
		else
		{
			$url = $this->getItemDetailUrlWithOldRouting($entityTypeId, $id, $categoryId);
		}

		if ($url && $parentItemIdentifier)
		{
			ParentFieldManager::addParentItemToUrl($entityTypeId, $parentItemIdentifier, $url);
		}

		return $url;
	}

	/**
	 * Returns true if this entity uses new routing in item lists or kanban urls generation
	 *
	 * @param int $entityTypeId
	 *
	 * @return bool
	 */
	public function isNewRoutingForListEnabled(int $entityTypeId): bool
	{
		if ($entityTypeId === \CCrmOwnerType::SmartInvoice)
		{
			return true;
		}
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if (!$factory)
		{
			return false;
		}

		return $factory->isNewRoutingForListEnabled();
	}

	/**
	 * Returns true is this entity uses new routing in item detail urls generation
	 *
	 * @param int $entityTypeId
	 *
	 * @return bool
	 */
	public function isNewRoutingForDetailEnabled(int $entityTypeId): bool
	{
		if ($entityTypeId === \CCrmOwnerType::SmartInvoice)
		{
			return true;
		}
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if (!$factory)
		{
			return false;
		}

		return $factory->isNewRoutingForDetailEnabled();
	}

	public function isNewRoutingForAutomationEnabled(int $entityTypeId): bool
	{
		if ($entityTypeId === \CCrmOwnerType::SmartInvoice)
		{
			return true;
		}
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if (!$factory)
		{
			return false;
		}

		return $factory->isNewRoutingForAutomationEnabled();
	}

	/**
	 * @param int $entityTypeId
	 * @param int $id
	 * @param int|null $categoryId
	 * @param ItemIdentifier $parentItemIdentifier
	 *
	 * @return Uri|null
	 */
	protected function getItemDetailUrlWithNewRouting(
		int $entityTypeId,
		int $id = 0,
		int $categoryId = null
	): ?Uri
	{
		$componentName = $this->getItemDetailComponentName($entityTypeId) ?? 'bitrix:crm.item.details';

		$url = $this->getUrlForTemplate(
			$componentName,
			[
				'ENTITY_TYPE_ID' => $entityTypeId,
				'ENTITY_ID' => $id,
			]
		);
		if ($url)
		{
			if ($categoryId > 0)
			{
				$url->addParams([
					'categoryId' => $categoryId,
				]);
			}
		}

		return $url;
	}

	protected function getItemDetailUrlWithOldRouting(
		int $entityTypeId,
		int $id = 0,
		int $categoryId = null
	): ?Uri
	{
		$isEdit = ($id <= 0);
		$template = $this->getCompatibleItemDetailsTemplate($entityTypeId, $isEdit);

		if (empty($template))
		{
			return null;
		}

		$url = new Uri(CComponentEngine::makePathFromTemplate(
			$template,
			[
				$this->getCompatiblePlaceholder($entityTypeId) => $id,
			]
		));

		if ($categoryId > 0)
		{
			$url->addParams(['category_id' => $categoryId]);
		}

		return $url;
	}

	protected function getCompatibleItemDetailsTemplate(int $entityTypeId, bool $isEdit = false): ?string
	{
		$entityName = mb_strtolower(\CCrmOwnerType::ResolveName($entityTypeId));
		if (\CCrmOwnerType::IsSliderEnabled($entityTypeId))
		{
			$optionName = "path_to_{$entityName}_details";
		}
		elseif ($isEdit)
		{
			$optionName = "path_to_{$entityName}_edit";
		}
		else
		{
			$optionName = "path_to_{$entityName}_show";
		}

		return Option::get(static::MODULE_ID, $optionName, null);
	}

	protected function getCompatiblePlaceholder(int $entityTypeId): string
	{
		if ($entityTypeId === \CCrmOwnerType::DealCategory)
		{
			return 'category_id';
		}

		$entityName = mb_strtolower(\CCrmOwnerType::ResolveName($entityTypeId));
		$paramName = "{$entityName}_id";
		if (mb_strpos($entityName, 'order_') !== false)
		{
			$orderSubEntityName = str_replace('order_', '', $entityName);
			$paramName = "{$orderSubEntityName}_id";
		}

		return $paramName;
	}

	public function getMobileItemDetailUrl(int $entityTypeId, int $id = 0): ?Uri
	{
		$entityTypeName = mb_strtolower(\CCrmOwnerType::ResolveName($entityTypeId));

		$uri = new Uri(SITE_DIR . "mobile/crm/{$entityTypeName}/");

		if ($id > 0)
		{
			$uri->addParams([
				'page' => 'view',
				"{$entityTypeName}_id" => $id,
			]);
		}
		else
		{
			$uri->addParams([
				'page' => 'edit',
			]);
		}

		return $uri;
	}

	public function getItemCopyUrl(int $entityTypeId, int $id = 0, int $categoryId = null): ?Uri
	{
		$url = $this->getItemDetailUrl($entityTypeId, $id, $categoryId);
		if ($url)
		{
			$url->addParams(['copy' => 1]);
		}

		return $url;
	}

	public function getUserFieldListUrl(int $entityTypeId, ?Uri $legacyUrl = null): ?Uri
	{
		if (
			Feature::enabled(SettingsHub::class)
			&& Page\UserField\Context::resolveEntityId($entityTypeId) !== null
		)
		{
			return new Uri($this->getFullPath('type/' . $entityTypeId . '/userfield/list/', $entityTypeId));
		}

		if ($legacyUrl !== null)
		{
			return $legacyUrl;
		}

		$userFieldEntityId = \CCrmOwnerType::ResolveUserFieldEntityID($entityTypeId);
		if ($userFieldEntityId && Loader::includeModule('intranet'))
		{
			return Util::getUserFieldListConfigUrl('crm', $userFieldEntityId);
		}

		return null;
	}

	public function getUserFieldDetailUrl(
		int $entityTypeId,
		int $fieldId,
		?Uri $legacyUrl = null,
		?int $categoryId = null,
	): ?Uri
	{
		if (Feature::enabled(SettingsHub::class))
		{
			$newUrl = $this->getUserFieldEditUrl($entityTypeId, $fieldId, $categoryId);
			if ($newUrl !== null)
			{
				return $newUrl;
			}
		}

		if ($legacyUrl !== null)
		{
			return $legacyUrl;
		}

		$userFieldEntityId = \CCrmOwnerType::ResolveUserFieldEntityID($entityTypeId);
		if ($userFieldEntityId && Loader::includeModule('intranet'))
		{
			return Util::getUserFieldDetailConfigUrl('crm', $userFieldEntityId, $fieldId);
		}

		return null;
	}

	public function getUserFieldEditUrl(int $entityTypeId, int $fieldId, ?int $categoryId = null): ?Uri
	{
		$entityId = Page\UserField\Context::resolveEntityId($entityTypeId);
		if ($entityId === null || $fieldId < 0 || ($categoryId !== null && $categoryId < 0))
		{
			return null;
		}

		$url = new Uri($this->getFullPath('type/' . $entityTypeId . '/userfield/edit/', $entityTypeId));
		if ($fieldId > 0)
		{
			$url->addParams(['fieldId' => $fieldId]);
		}
		if ($categoryId !== null)
		{
			$url->addParams(['categoryId' => $categoryId]);
		}

		return $url;
	}

	public function getUserFieldOverviewUrl(): Uri
	{
		return new Uri($this->getUserFieldPagePath('userfield/overview/'));
	}

	private function getUserFieldPagePath(string $relativePath): string
	{
		return Path::combine($this->getSiteFolder(), $this->getDefaultRoot(), $relativePath) . '/';
	}

	public function getCategoryListUrl(int $entityTypeId): ?Uri
	{
		return $this->getUrlForTemplate(
			'bitrix:crm.sales.tunnels',
			[
				'entityTypeId' => $entityTypeId,
			]
		);
	}

	public function getProductDetailUrl(int $productId = 0): Uri
	{
		$template = $this->getProductDetailUrlTemplate();

		return new Uri(str_replace('#product_id#', $productId, $template));
	}

	public function getProductDetailUrlTemplate(): string
	{
		if (Loader::includeModule('catalog') && \Bitrix\Crm\Settings\LayoutSettings::getCurrent()->isFullCatalogEnabled())
		{
			$catalogId = \CCrmCatalog::ensureDefaultExists();

			return SITE_DIR . "crm/catalog/{$catalogId}/product/#product_id#/";
		}

		$pathFromOption = Option::get(static::MODULE_ID, static::OPTION_CATALOG_PRODUCT_SHOW);
		if (!empty($pathFromOption))
		{
			return $pathFromOption;
		}

		$requestedPage = Application::getInstance()->getContext()->getRequest()->getRequestedPage();

		return ($requestedPage . '?product_id=#product_id#&show');
	}

	public function getProductEditUrl(int $productId): Uri
	{
		$template = $this->getProductEditUrlTemplate();

		return new Uri(str_replace('#product_id#', $productId, $template));
	}

	public function getProductEditUrlTemplate(): string
	{
		$pathFromOption = Option::get(static::MODULE_ID, static::OPTION_CATALOG_PRODUCT_EDIT);
		if (!empty($pathFromOption))
		{
			return $pathFromOption;
		}

		$requestedPage = Application::getInstance()->getContext()->getRequest()->getRequestedPage();

		return ($requestedPage . '?product_id=#product_id#&edit');
	}

	public function getQuotePrintUrl(int $quoteId, bool $isBlank): Uri
	{
		$baseUrl = $this->getQuotePaymentUrl($quoteId);

		$isBlankValue = $isBlank ? 'Y' : 'N';
		$baseUrl->addParams(['PRINT' => 'Y', 'BLANK' => $isBlankValue]);

		return $baseUrl;
	}

	public function getQuotePdfUrl(int $quoteId, bool $isBlank): Uri
	{
		$baseUrl = $this->getQuotePaymentUrl($quoteId);

		$isBlankValue = $isBlank ? 'Y' : 'N';
		$baseUrl->addParams(['pdf' => 1, 'DOWNLOAD' => 'Y', 'BLANK' => $isBlankValue]);

		return $baseUrl;
	}

	protected function getQuotePaymentUrl(int $quoteId): Uri
	{
		return new Uri(SITE_DIR  ."crm/quote/payment/$quoteId/?ncc=1");
	}

	public function checkAndUpdateCurrentListView(
		string $desiredListView,
		int $entityTypeId,
		int $categoryId = null
	): void
	{
		if (!in_array($desiredListView, $this->getAllListViews(), true))
		{
			return;
		}

		$currentListView = $this->getCurrentListView($entityTypeId);

		if ($desiredListView !== $currentListView)
		{
			$this->setCurrentListView($entityTypeId, $desiredListView);
		}
	}

	protected function getAllListViews(): array
	{
		return [
			static::LIST_VIEW_KANBAN,
			static::LIST_VIEW_LIST,
			static::LIST_VIEW_CALENDAR,
			static::LIST_VIEW_ACTIVITY,
			static::LIST_VIEW_DEADLINES,
		];
	}

	public function getItemListUrlInCurrentView(int $entityTypeId, int $categoryId = null): ?Uri
	{
		$methodMap = $this->getListViewUrlMethodMap();

		$currentView = $this->getCurrentListView($entityTypeId);

		if (!isset($methodMap[$currentView]) || !$this->isListViewSupportedForType($entityTypeId, $currentView))
		{
			$currentView = $this->getDefaultListView($entityTypeId);
		}

		if (!isset($methodMap[$currentView]) || !$this->isListViewSupportedForType($entityTypeId, $currentView))
		{
			$currentView = $this->getInitialDefaultListView($entityTypeId);
		}

		$url = $this->{$methodMap[$currentView]}($entityTypeId, $categoryId);
		if ($url === null || $url->getUri() === '')
		{
			// e.g. CALENDAR is stored for a dynamic type: the view is supported, its url builder is not
			$currentView = $this->getInitialDefaultListView($entityTypeId);
			$url = $this->{$methodMap[$currentView]}($entityTypeId, $categoryId);
		}

		return $url;
	}

	/**
	 * Returns the url of the view to move the user to when the requested one cannot be shown.
	 *
	 * Unlike getItemListUrlInCurrentView(), skips the views whose real availability the type
	 * predicate does not cover - otherwise moving off deadlines could land on the activities gate.
	 */
	public function getFallbackItemListUrl(int $entityTypeId, ?int $categoryId = null): ?Uri
	{
		$methodMap = $this->getListViewUrlMethodMap();

		$view = $this->getCurrentListView($entityTypeId);
		if (!$this->isOpenableListView($entityTypeId, $view))
		{
			$view = $this->getInitialDefaultListView($entityTypeId);
		}

		$url = $this->{$methodMap[$view]}($entityTypeId, $categoryId);
		if ($url === null || $url->getUri() === '')
		{
			$view = $this->getInitialDefaultListView($entityTypeId);
			$url = $this->{$methodMap[$view]}($entityTypeId, $categoryId);
		}

		return $url;
	}

	protected function getListViewUrlMethodMap(): array
	{
		return [
			static::LIST_VIEW_KANBAN => 'getKanbanUrl',
			static::LIST_VIEW_LIST => 'getItemListUrl',
			static::LIST_VIEW_CALENDAR => 'getCalendarUrl',
			static::LIST_VIEW_ACTIVITY => 'getActivityUrl',
			static::LIST_VIEW_DEADLINES => 'getDeadlinesUrl',
		];
	}

	private function isListViewSupportedForType(int $entityTypeId, string $listView): bool
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);

		return $factory === null || $factory->isListViewSupported($listView);
	}

	private function isOpenableListView(int $entityTypeId, string $listView): bool
	{
		$methodMap = $this->getListViewUrlMethodMap();
		if (!isset($methodMap[$listView]))
		{
			return false;
		}

		if (!$this->isListViewSupportedForType($entityTypeId, $listView))
		{
			return false;
		}

		// a view the predicate calls supported can still send the user further on its own
		$factory = Container::getInstance()->getFactory($entityTypeId);

		if ($listView === static::LIST_VIEW_KANBAN)
		{
			// must stay identical to the redirect of CrmItemKanbanComponent::executeComponent()
			if ($factory !== null && !$factory->isStagesEnabled())
			{
				return false;
			}
		}

		if ($listView === static::LIST_VIEW_ACTIVITY)
		{
			// must stay identical to the gate of CrmItemActivitiesComponent::executeComponent()
			if ($factory instanceof Factory\Dynamic && !$factory->isCountersEnabled())
			{
				return false;
			}
		}

		return true;
	}

	public function setCurrentListView(int $entityTypeId, string $view): Router
	{
		if (!$this->isListViewSupportedForType($entityTypeId, $view))
		{
			return $this;
		}

		$entityName = mb_strtolower(\CCrmOwnerType::ResolveName($entityTypeId));

		// for example, 20190603
		$date = (new Date())->format('Ymd');

		$currentViews = $this->loadCurrentViews();
		$currentViews[$entityName] = "$view:$date";
		$this->saveCurrentViews($currentViews);

		return $this;
	}

	public function getCurrentListView(int $entityTypeId): string
	{
		$currentView = $this->loadCurrentViews();

		$entityName = mb_strtolower(\CCrmOwnerType::ResolveName($entityTypeId));

		$entityCurrentView = $currentView[$entityName] ?? null;
		if (!$entityCurrentView)
		{
			return $this->getDefaultListView($entityTypeId);
		}

		$view = mb_split(':', $entityCurrentView)[0];

		// For compatibility
		return mb_strtoupper($view);
	}

	public function getDefaultListView(int $entityTypeId): string
	{
		$view = Option::get('crm',
			\CCrmOwnerType::ResolveName($entityTypeId),
			$this->getInitialDefaultListView($entityTypeId)
		);

		// For compatibility. Old API writes int in option, new - string
		if (is_numeric($view))
		{
			$view = EntityViewSettings::resolveName((int)$view);
		}

		return $view;
	}

	public function setDefaultListView(int $entityTypeId, string $view): void
	{
		if ($view === $this->getInitialDefaultListView($entityTypeId))
		{
			Option::delete('crm', ['name' => $this->getDefaultListViewOptionName($entityTypeId)]);
		}
		else
		{
			Option::set('crm', $this->getDefaultListViewOptionName($entityTypeId), $view);
		}
	}

	/**
	 * Returns list view that used when the corresponding option is not set
	 *
	 * @return string
	 */
	protected function getInitialDefaultListView(int $entityTypeId): string
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory && $factory->isStagesEnabled())
		{
			return Router::LIST_VIEW_KANBAN;
		}

		return Router::LIST_VIEW_LIST;
	}

	protected function getDefaultListViewOptionName(int $entityTypeId): string
	{
		return mb_strtolower(\CCrmOwnerType::ResolveName($entityTypeId) . '_default_list_view');
	}

	protected function loadCurrentViews(): array
	{
		return (array)\CUserOptions::GetOption('crm.navigation', 'index', []);
	}

	protected function saveCurrentViews(array $currentViews): void
	{
		\CUserOptions::SetOption('crm.navigation', 'index', $currentViews);
	}

	public function getCurrentListViewInCustomSection(int $entityTypeId, string $customSectionCode): string
	{
		$viewName = $this->getEntityViewNameInCustomSection($entityTypeId, $customSectionCode);
		$currentViews = $this->loadCurrentViews();

		$currentView = $currentViews[$viewName] ?? null;
		if (is_null($currentView))
		{
			return $this->getDefaultListView($entityTypeId);
		}

		$view = mb_split(':', $currentView)[0];

		// For compatibility
		return mb_strtoupper($view);
	}

	public function setCurrentListViewInCustomSection(int $entityTypeId, string $customSectionCode, string $view): self
	{
		$viewName = $this->getEntityViewNameInCustomSection($entityTypeId, $customSectionCode);

		$date = (new Date())->format('Ymd');

		$currentViews = $this->loadCurrentViews();
		$currentViews[$viewName] = "$view:$date";
		$this->saveCurrentViews($currentViews);

		return $this;
	}

	public function getEntityViewNameInCustomSection(int $entityTypeId, string $customSectionCode): string
	{
		$entityName = \CCrmOwnerType::ResolveName($entityTypeId);
		$viewName = $entityName . '_' . $customSectionCode;

		return mb_strtolower($viewName);
	}

	public function getAutomationUrlTemplate(int $entityTypeId): ?string
	{
		if ($entityTypeId === \CCrmOwnerType::Order)
		{
			return SITE_DIR . 'shop/orders/automation/0/';
		}
		if ($this->isNewRoutingForAutomationEnabled($entityTypeId))
		{
			return $this->getPreparedTemplates()['bitrix:crm.item.automation'] ?? null;
		}
		$entityName = mb_strtolower(\CCrmOwnerType::ResolveName($entityTypeId));

		return SITE_DIR . 'crm/' . $entityName . '/automation/#categoryId#/';
	}

	public function getAutomationUrl(int $entityTypeId, int $categoryId = null): ?Uri
	{
		if ($this->isNewRoutingForAutomationEnabled($entityTypeId))
		{
			return $this->getUrlForTemplate(
				'bitrix:crm.item.automation',
				[
					'entityTypeId' => $entityTypeId,
					'categoryId' => $categoryId ?? 0,
				]
			);
		}

		$template = $this->getAutomationUrlTemplate($entityTypeId);
		if ($template)
		{
			return new Uri(str_replace('#categoryId#', $categoryId ?? 0, $template));
		}

		return null;
	}

	public function getFileUrlTemplate(int $entityTypeId): string
	{
		$url = \Bitrix\Main\Engine\UrlManager::getInstance()->create('crm.controller.item.getFile', [
			'entityTypeId' => $entityTypeId,
		]);
		// we have to use concatenation because object encodes the # symbol.
		$locator = $url->getLocator();
		$locator .= '&id=#owner_id#&fieldName=#field_name#&fileId=#file_id#';

		return $locator;
	}

	public function getFileUrl(int $entityTypeId, int $id, string $fieldName, int $fileId, bool $isAbsolute = true): Uri
	{
		return new ContentUri(\Bitrix\Main\Engine\UrlManager::getInstance()->create('crm.controller.item.getFile', [
			'entityTypeId' => $entityTypeId,
			'id' => $id,
			'fieldName' => $fieldName,
			'fileId' => $fileId,
		], $isAbsolute));
	}

	/**
	 * @param array{typeId:int,itemId:int,categoryId:int} $owner Expected owner context, resolved again for this request.
	 * @return Result Success data contains only an application URL; its endpoint repeats authorization.
	 */
	public function getPersonPhotoUrl(int $userId, array $owner, int $attachedObjectId, string $variant): Result
	{
		$result = new Result();
		if ($userId <= 0 || $attachedObjectId <= 0 || !in_array($variant, ['original', 'preview'], true)
			|| !isset($owner['typeId'], $owner['itemId'], $owner['categoryId'])
			|| !is_int($owner['typeId']) || !is_int($owner['itemId']) || !is_int($owner['categoryId'])
			|| $owner['itemId'] <= 0 || $owner['categoryId'] < 0
			|| !\CCrmOwnerType::isPossibleDynamicTypeId($owner['typeId']))
		{
			return $result->addError(new Error('PHOTO_FILE_NOT_ALLOWED', 'PHOTO_FILE_NOT_ALLOWED'));
		}
		$result = $this->resolvePersonPhotoUrls($userId, [$owner], $variant, [
			'attachedObjectId' => $attachedObjectId, 'categoryId' => $owner['categoryId'],
		]);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return (new Result())->setData(['url' => $result->getData()[$owner['itemId']]['url']]);
	}

	/** Batch descriptors use current owners; only display callers may omit missing or unreadable owners. */
	public function getPersonPhotoUrls(
		int $userId,
		array $owners,
		string $variant = 'preview',
		bool $skipInaccessible = false,
	): Result
	{
		return $this->resolvePersonPhotoUrls($userId, $owners, $variant, null, $skipInaccessible);
	}

	private function resolvePersonPhotoUrls(
		int $userId,
		array $owners,
		string $variant,
		?array $expected = null,
		bool $skipInaccessible = false,
	): Result
	{
		$result = new Result();
		if ($userId <= 0 || !in_array($variant, ['original', 'preview'], true))
		{
			return $result->addError(new Error('PHOTO_FILE_NOT_ALLOWED', 'PHOTO_FILE_NOT_ALLOWED'));
		}
		if ($owners === [])
		{
			return $result;
		}
		try
		{
			$itemTypes = [];
			foreach ($owners as $owner)
			{
				if (!is_array($owner) || !isset($owner['typeId'], $owner['itemId'])
					|| !is_int($owner['typeId']) || !is_int($owner['itemId'])
					|| (isset($itemTypes[$owner['itemId']]) && $itemTypes[$owner['itemId']] !== $owner['typeId']))
				{
					return $result->addError(new Error('PHOTO_OWNER_CONFLICT', 'PHOTO_OWNER_CONFLICT'));
				}
				$itemTypes[$owner['itemId']] = $owner['typeId'];
			}
			$proofResult = (new PersonPhotoService())->readablePhotos($userId, $owners, $skipInaccessible);
			if (!$proofResult->isSuccess())
			{
				return $proofResult;
			}
			$data = [];
			foreach ($proofResult->getData() as $photo)
			{
				$owner = $photo['owner'];
				$proof = $photo['proof'];
				if (($proof === null && $photo['photoId'] !== 0)
					|| ($expected !== null && ($proof === null
						|| $photo['photoId'] !== $expected['attachedObjectId']
						|| $owner['categoryId'] !== $expected['categoryId'])))
				{
					return $result->addError(new Error('PHOTO_OWNER_CONFLICT', 'PHOTO_OWNER_CONFLICT'));
				}
				$itemId = $owner['itemId'];
				$data[$itemId] = $proof === null ? null : [
					'id' => $proof['attachedObjectId'],
					'name' => $proof['name'],
					'type' => $proof['type'],
					'url' => (string)\Bitrix\Main\Engine\UrlManager::getInstance()->create(
						'crm.controller.item.getPersonPhoto',
						[
							'entityTypeId' => $owner['typeId'], 'id' => $itemId,
							'attachedObjectId' => $proof['attachedObjectId'], 'format' => 'attached-v2', 'variant' => $variant,
						],
					),
				];
			}

			return $result->setData($data);
		}
		catch (\Throwable)
		{
			return $result->addError(new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'));
		}
	}

	public function setCustomRoots(array $customRoots): self
	{
		$this->customRoots = $customRoots;

		return $this;
	}

	public function getCustomRoots(): array
	{
		return $this->customRoots;
	}

	public function getCustomRootsWithoutPages(): array
	{
		return $this->customRootsWithoutPages;
	}

	public function setCustomRootsWithoutPages(array $roots): self
	{
		$this->customRootsWithoutPages = $roots;

		return $this;
	}

	public function setDefaultPage(Router\Contract\Page $page): self
	{
		$this->defaultPage = $page;

		return $this;
	}

	public function getDefaultPage(): Router\Contract\Page
	{
		return $this->defaultPage;
	}

	protected function initCustomRoots(): void
	{
		$customSections = IntranetManager::getCustomSections();
		if (empty($customSections))
		{
			return;
		}

		$customRoots = [];
		$customRootsWithoutPages = [];

		foreach ($customSections as $section)
		{
			$url = IntranetManager::getUrlForCustomSection($section);
			if ($url !== null)
			{
				$customRootsWithoutPages[] = $url;
			}

			foreach ($section->getPages() as $page)
			{
				$entityTypeId = IntranetManager::getEntityTypeIdByPageSettings($page->getSettings());
				$url = IntranetManager::getUrlForCustomSectionPage($section->getCode(), $page->getCode());
				if ($entityTypeId > 0 && !is_null($url))
				{
					$customRoots[$entityTypeId] = $url->getPath();
				}
			}
		}

		$this
			->setCustomRoots($customRoots)
			->setCustomRootsWithoutPages($customRootsWithoutPages)
		;
	}

	public function getConsistentUrlFromPartlyDefined(string $currentUrl): ?Uri
	{
		if (!$this->isSefMode())
		{
			return null;
		}

		$url = new Uri($currentUrl);
		$path = $url->getPath();
		if (preg_match('#type/(\d+)/(list|kanban|activities|deadlines)?(?:/category/(\d+))?#', $path, $matches))
		{
			$entityTypeId = (int)$matches[1];
			if (!\CCrmOwnerType::isCorrectEntityTypeId($entityTypeId))
			{
				return null;
			}

			$categoryId = !empty($matches[3]) ? (int)$matches[3] : null;
			$viewSlug = $matches[2] ?? '';

			if ($viewSlug !== '')
			{
				$viewType = mb_strtoupper($viewSlug);
				if ($viewType === 'ACTIVITIES')
				{
					$viewType = static::LIST_VIEW_ACTIVITY;
				}
			}
			else
			{
				$viewType = $this->getCurrentListView($entityTypeId);
			}

			if ($viewType === static::LIST_VIEW_LIST)
			{
				return $this->getItemListUrl($entityTypeId, $categoryId);
			}

			if ($viewType === static::LIST_VIEW_ACTIVITY)
			{
				return $this->getActivityUrl($entityTypeId, $categoryId);
			}

			if ($viewType === static::LIST_VIEW_DEADLINES)
			{
				if (!$this->isListViewSupportedForType($entityTypeId, static::LIST_VIEW_DEADLINES))
				{
					return $this->getFallbackItemListUrl($entityTypeId, $categoryId);
				}

				return $this->getDeadlinesUrl($entityTypeId, $categoryId);
			}

			return $this->getKanbanUrl($entityTypeId, $categoryId);
		}

		return null;
	}

	public function getChildrenItemsListUrl(int $entityTypeId, int $parentEntityTypeId, int $parentEntityId): ?Uri
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if (!$factory)
		{
			return null;
		}

		$componentName = $this->getItemListComponentName($entityTypeId);
		if (!$componentName)
		{
			return null;
		}
		$componentPath = CComponentEngine::makeComponentPath($componentName);
		$componentPath = getLocalPath('components'.$componentPath.'/lazyload.ajax.php');
		$url = new Uri($componentPath);
		$url->addParams([
			'entityTypeId' => $entityTypeId,
			'parentEntityTypeId' => $parentEntityTypeId,
			'parentEntityId' => $parentEntityId,
			'sessid' => bitrix_sessid(),
			'site' => SITE_ID,
		]);

		return $url;
	}

	public function getItemListSliderUrl(int $entityTypeId): ?Uri
	{
		$componentName = $this->getItemListComponentName($entityTypeId);
		if (!$componentName)
		{
			return null;
		}

		$componentPath = CComponentEngine::makeComponentPath($componentName);
		$sliderPath = getLocalPath('components' . $componentPath . '/slider.php');
		if (!$sliderPath)
		{
			return null;
		}

		return new Uri($sliderPath);
	}

	public function signChildrenItemsComponentParams(int $entityTypeId, array $componentParams): string
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if (!$factory)
		{
			return '';
		}

		$componentName = $this->getItemListComponentName($entityTypeId);
		if (!$componentName)
		{
			return '';
		}
		$componentName = str_replace('bitrix:', '', $componentName);

		return \CCrmInstantEditorHelper::signComponentParams($componentParams, $componentName);
	}

	public function unsignChildrenItemsComponentParams(int $entityTypeId, string $signedComponentParams): ?array
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if (!$factory)
		{
			return null;
		}

		$componentName = $this->getItemListComponentName($entityTypeId);
		if (!$componentName)
		{
			return null;
		}
		$componentName = str_replace('bitrix:', '', $componentName);

		return \CCrmInstantEditorHelper::unsignComponentParams($signedComponentParams, $componentName);
	}

	/**
	 * Return name of detail component by $entityTypeId.
	 *
	 * @param int $entityTypeId
	 * @return string|null
	 */
	public function getItemDetailComponentName(int $entityTypeId): ?string
	{
		$map = $this->getItemDetailComponentNamesMap();
		if (isset($map[$entityTypeId]))
		{
			return $map[$entityTypeId];
		}
		if (\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
		{
			return $map[\CCrmOwnerType::CommonDynamicName] ?? null;
		}

		return null;
	}

	public function getItemDetailComponentNamesMap(): array
	{
		return [
			\CCrmOwnerType::Lead => 'bitrix:crm.lead.details',
			\CCrmOwnerType::Deal => 'bitrix:crm.deal.details',
			\CCrmOwnerType::Contact => 'bitrix:crm.contact.details',
			\CCrmOwnerType::Company => 'bitrix:crm.company.details',
			\CCrmOwnerType::Quote => 'bitrix:crm.quote.details',
			\CCrmOwnerType::SmartInvoice => 'bitrix:crm.invoice.details',
			\CCrmOwnerType::SmartDocument => 'bitrix:crm.document.details',
			\CCrmOwnerType::CommonDynamicName => 'bitrix:crm.item.details',
			\CCrmOwnerType::SmartB2eDocument => 'bitrix:crm.document.details',
		];
	}

	/**
	 * Return name of list component by $entityTypeId.
	 *
	 * @param int $entityTypeId
	 * @return string|null
	 */
	public function getItemListComponentName(int $entityTypeId): ?string
	{
		if (\CCrmOwnerType::isUseDynamicTypeBasedApproach($entityTypeId))
		{
			return 'bitrix:crm.item.list';
		}

		$entityName = mb_strtolower(\CCrmOwnerType::ResolveName($entityTypeId));
		if ($entityName)
		{
			return 'bitrix:crm.' . $entityName . '.list';
		}

		return null;
	}

	public function getNumeratorSettingsUrl(int $numeratorId, string $numeratorType): ?Uri
	{
		$componentPath = CComponentEngine::makeComponentPath('bitrix:main.numerator.edit');
		$componentPath = getLocalPath('components'.$componentPath.'/slider.php');
		if (!$componentPath)
		{
			return null;
		}

		$url = new Uri($componentPath);
		$url->addParams([
			'ID' => $numeratorId,
			'NUMERATOR_TYPE' => $numeratorType,
		]);

		return $url;
	}

	public function getContactCenterUrl(): ?Uri
	{
		$contactCenter = '/contact_center/';

		if (
			$this->getPortalType() === self::TYPE_BITRIX24
			|| Directory::isDirectoryExists(Path::combine(Application::getDocumentRoot(), $contactCenter))
		)
		{
			return new Uri($contactCenter);
		}

		return new Uri(SITE_DIR . 'services' . $contactCenter);
	}

	public function getMessageSenderConnectionsUrl(): ?Uri
	{
		return new Uri('/crm/messagesender/connections/');
	}

	/**
	 * @return false|string
	 */
	public static function resolveComponentEngineCallback(CComponentEngine $engine, array $pageCandidates, array &$pageVariables)
	{
		$candidatesCount = count($pageCandidates);

		if ($candidatesCount === 0)
		{
			return false;
		}

		if ($candidatesCount === 1)
		{
			$componentName = array_key_first($pageCandidates);
			$pageVariables = $pageCandidates[$componentName];

			return $componentName;
		}

		$router = Container::getInstance()->getRouter();
		foreach ($pageCandidates as $componentName => $componentParams)
		{
			$entityTypeId = (int)($componentParams['ENTITY_TYPE_ID'] ?? \CCrmOwnerType::Undefined);
			if ($componentName === $router->getItemDetailComponentName($entityTypeId))
			{
				$pageVariables = $componentParams;

				return $componentName;
			}
		}
		$componentName = array_key_first($pageCandidates);
		$pageVariables = $pageCandidates[$componentName];

		return $componentName;
	}

	private function getPortalType(): string
	{
		$type = self::TYPE_CP;
		if (defined('BX24_HOST_NAME'))
		{
			$type = self::TYPE_BITRIX24;
		}

		return $type;
	}

	public function getImportUrl(int $entityTypeId): Uri
	{
		$root = $this->customRoots[$entityTypeId] ?? $this->getDefaultRoot();

		return new Uri("{$root}type/{$entityTypeId}/import/");
	}
}
