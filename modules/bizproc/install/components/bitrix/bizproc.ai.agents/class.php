<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Uri;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateSection;
use Bitrix\Bizproc\Integration\Intranet\ToolsManager;
use Bitrix\Bizproc\Internal\Config\ConsultationFormFeature;
use Bitrix\Bizproc\Internal\Config\DesignerV2Feature;
use Bitrix\Bizproc\Internal\Config\Storage;
use Bitrix\Bizproc\Internal\Service\Feature\AiAgentsFeature;
use Bitrix\Bizproc\Internal\Grid\AiAgents\AiAgentsGrid;
use Bitrix\Bizproc\Internal\Grid\AiAgents\AiAgentsGridHelper;
use Bitrix\Bizproc\Internal\Service\AiAgentHeader\LoadGraphConfigProvider;
use Bitrix\Bizproc\Internal\Service\Consultation\ConsultationFormConfigProvider;
use Bitrix\Bizproc\Internal\Service\Consultation\ConsultationSource;
use Bitrix\Bizproc\Public\Service\AiAgent\RegionAvailabilityServiceInterface;
use Bitrix\Bizproc\Public\Service\Analytics\Agents\AgentAnalyticsReporter;
use Bitrix\Main\Engine\CurrentUser;

Loc::loadMessages(__FILE__);

class BizprocAiAgentsComponent extends \Bitrix\Bizproc\Automation\Component\Base
{
	protected const BIZPROC_AI_AGENTS_TOTAL_COUNTER_ID = 'bizproc-ai-agents-total-counter';
	private const GRID_ACTION_MORE = 'more';
	private const GRID_ACTION_PAGINATION = 'pagination';

	/**
	 * The copy whose wizard of settings opens right after the list is rendered (API C4). The link of a
	 * notification about a request for access brings the owner here, so the agent the request is about is
	 * named in the address and not kept anywhere on the server.
	 */
	private const SETUP_TEMPLATE_PARAMETER = 'agentSetupId';

	private ?AiAgentsGrid $grid = null;
	private AiAgentsGridHelper $gridHelper;
	private AiAgentsFeature $aiAgentFeature;
	private Storage $storage;
	private LoadGraphConfigProvider $loadGraphConfigProvider;
	private ConsultationFormConfigProvider $consultationFormConfigProvider;

	public function __construct(
		$component = null,
		?AiAgentsGridHelper $gridHelper = null,
		?AiAgentsFeature $aiAgentFeature = null,
		?Storage $storage = null,
		?LoadGraphConfigProvider $loadGraphConfigProvider = null,
		?ConsultationFormConfigProvider $consultationFormConfigProvider = null,
	)
	{
		parent::__construct($component);
		$this->gridHelper = $gridHelper ?? ServiceLocator::getInstance()->get(AiAgentsGridHelper::class);
		$this->aiAgentFeature = $aiAgentFeature ?? ServiceLocator::getInstance()->get(AiAgentsFeature::class);
		$this->storage = $storage ?? ServiceLocator::getInstance()->get(Storage::class);
		$this->loadGraphConfigProvider = $loadGraphConfigProvider
			?? ServiceLocator::getInstance()->get(LoadGraphConfigProvider::class)
		;
		$this->consultationFormConfigProvider = $consultationFormConfigProvider
			?? ServiceLocator::getInstance()->get(ConsultationFormConfigProvider::class)
		;
	}

	private function loadModules(): bool
	{
		if (!Loader::includeModule('intranet'))
		{
			return false;
		}

		if (!Loader::includeModule('bizprocdesigner'))
		{
			return false;
		}

		if (!Loader::includeModule('bizproc'))
		{
			return false;
		}

		return true;
	}

	protected function prepareData(): array
	{
		$result = [];

		$gridId = $this->gridHelper->getGridId();
		$result['GRID_ID'] = $gridId;
		$result['FILTER_ID'] = $gridId;

		$grid = $this->getGrid();
		$grid->processRequest();

		$currentPage = $this->getCurrentPage();
		$grid->getPagination()?->setCurrentPage($currentPage);

		$grid->setRawRowsWithLazyLoadPagination(function (array $ormParams)
		{
			return $this->gridHelper->getGridDataWithOrmParams($ormParams);
		});

		$result['GET_TOTAL_COUNTER_ID'] = self::BIZPROC_AI_AGENTS_TOTAL_COUNTER_ID;

		$result['GRID_PARAMS'] = \Bitrix\Main\Grid\Component\ComponentParams::get(
			$grid,
			$this->gridHelper->buildGridParams($grid, $currentPage),
		);

		$result['GRID_FILTER'] = $grid->getFilter();

		// TODO: REPLACE WITH LOGIC
		$result['AVAILABLE_AI_AGENTS_COUNT'] = 0;
		$result['MENU_ITEMS'] = $this->getMenuItems();

		$result['SHOW_AVAILABLE_AGENTS_COUNT'] = false;

		$result['BASE_BIZPROC_DESIGNER_URI'] = $this->getBaseBizprocDesignerUri();
		$result['AI_AGENTS_HEADER_ADD_BUTTON_UNIQUE_ID'] = 'BIZPROC_AI_AGENTS_HEADER_ADD_BUTTON';

		$result['IS_AI_AGENTS_AVAILABLE_BY_TARIFF'] = $this->aiAgentFeature->isAvailable();
		$result['AI_AGENTS_TARIFF_SLIDER_CODE'] = $this->aiAgentFeature->getTariffSliderCode();

		// One-off display flag of the current user, read at render time - that is, before anything
		// on this page can be shown. It only lets the client skip the pre-flight request; the
		// decision itself always stays on the server, so a stale snapshot in another tab is
		// harmless.
		$result['IS_EXISTING_RUNS_WARNING_SPENT'] = $this->storage->isExistingRunsWarningSpent();

		$result['IS_BP_EDITOR_OPEN'] = DesignerV2Feature::isEnabled();

		$result['LOAD_GRAPH_CONFIG'] = $this->loadGraphConfigProvider->getClientConfig();

		if (ConsultationFormFeature::isEnabled())
		{
			$result['CONSULTATION_FORM_CONFIG'] = $this->consultationFormConfigProvider->getConfig(
				ConsultationSource::AiAgents,
			);
		}

		$result['SETUP_TEMPLATE_ID'] = $this->normalizeSetupTemplateId(
			$this->request->get(self::SETUP_TEMPLATE_PARAMETER),
		);

		return $result;
	}

	/**
	 * The copy the parameter of the address names, or null when it names none. Anything that is no positive
	 * id is no name of a copy: the list is rendered without the wizard instead of carrying a broken value
	 * into it, and whether the reader may open that wizard at all is answered by the server afterwards.
	 */
	private function normalizeSetupTemplateId(mixed $value): ?int
	{
		if (is_bool($value) || !is_scalar($value))
		{
			return null;
		}

		$templateId = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

		return $templateId === false ? null : (int)$templateId;
	}

	private function getGrid(): AiAgentsGrid
	{
		if (!isset($this->grid))
		{
			$this->grid = $this->gridHelper->createGrid($this->arParams);
		}

		return $this->grid;
	}

	public function executeComponent(): void
	{
		$toolsManager = ToolsManager::getInstance();
		if (!$toolsManager->isAiAgentsAvailable())
		{
			echo $toolsManager->getAiAgentsUnavailableContent();

			return;
		}

		$reportOpening = function (?string $reason = null): void {
			if (!$this->request->isAjaxRequest())
			{
				AgentAnalyticsReporter::get()->sectionOpened((int)CurrentUser::get()->getId(), $reason);
			}
		};

		if (!ServiceLocator::getInstance()->get(RegionAvailabilityServiceInterface::class)->isAvailable())
		{
			$reportOpening('region');

			return;
		}

		if ($this->loadModules())
		{
			(new \Bitrix\Bizproc\Public\Service\Template\NodesInstallerService())
				->trySyncSection(WorkflowTemplateSection::AiAgent->value)
			;

			$this->arResult = $this->prepareData();
			$reportOpening();
		}
		else
		{
			$reportOpening('module');
		}

		$this->includeComponentTemplate();
	}

	private function getCurrentPage(): int
	{
		if (!$this->request->isAjaxRequest())
		{
			return 1;
		}

		$action = (string)$this->request->get('grid_action', '');

		return match ($action)
		{
			self::GRID_ACTION_MORE => $this->normalizePage($this->request->get($this->gridHelper->getNavParamName())),
			self::GRID_ACTION_PAGINATION => $this->grid->getPagination()?->getCurrentPage() ?? 1,
			default => 1,
		};
	}

	/**
	 * Normalize and validate the page number input.
	 *
	 * @param mixed $value
	 * @return int
	 */
	private function normalizePage(mixed $value): int
	{
		$page = filter_var(
			$value,
			FILTER_VALIDATE_INT,
			[
				'options' => [
					'min_range' => 1,
					'default' => 1,
				],
			],
		);

		return (int)$page;
	}

	private function getMenuItems(): array
	{
		$items = [];

		$items[] = [
			'TEXT' => Loc::getMessage('BIZPROC_AI_AGENTS_MENU_MY_AGENTS'),
			'URL' => '/bizproc/ai/agents/',
			'ID' => 'bizproc_ai_agents',
		];

		return $items;
	}

	private function getBaseBizprocDesignerUri(): Uri
	{
		// an empty string and not null: the page script appends the trigger to the value of the parameter
		return (new AiAgentsGridHelper())->getBizprocDesignerUri(['START_TRIGGER' => '']);
	}
}
