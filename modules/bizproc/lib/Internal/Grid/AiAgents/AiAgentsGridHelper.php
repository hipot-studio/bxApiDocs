<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Grid\AiAgents;

use Bitrix\Bizproc\Integration\HumanResources\Structure\StructureBranch;
use Bitrix\Bizproc\Integration\HumanResources\Structure\StructureDirectory;
use Bitrix\Bizproc\Internal\Feature\AiAgent\TemplateDigestFlag;
use Bitrix\Bizproc\Internal\Integration\Rag\DocumentFieldTypes\RagKnowledgeBaseType;
use Bitrix\Bizproc\Internal\Integration\Rag\Dto\KnowledgeBaseFileStatusDtoCollection;
use Bitrix\Bizproc\Internal\Integration\Rag\FileStatus;
use Bitrix\Bizproc\Internal\Integration\Rag\Result\KnowledgeBaseGetInfoResult;
use Bitrix\Bizproc\Internal\Integration\Rag\Service\KnowledgeBaseFileCacheService;
use Bitrix\Bizproc\Internal\Integration\Rag\Service\KnowledgeBaseFileService;
use Bitrix\Bizproc\Internal\Integration\Rag\Service\KnowledgeBaseService;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\DB\SqlException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\FileTable;
use Bitrix\Main\Engine\CurrentUser;
use CBPHelper;

use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\UserTable;
use Bitrix\Main\Web\Uri;
use Bitrix\Main\Engine\Response\Converter;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateSection;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Access\Permission\PermissionDictionary;
use Bitrix\Bizproc\Internal\AiAgent\Access\Dto\AccessState;
use Bitrix\Bizproc\Internal\AiAgent\Access\Service\AgentAudienceService;
use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Internal\Grid\AiAgents\Filter\AiAgentsFilter;
use Bitrix\Bizproc\Internal\Grid\AiAgents\Filter\AiAgentsFilterSettings;
use Bitrix\Bizproc\Internal\Grid\AiAgents\Row\Action\ViewAction;
use Bitrix\Bizproc\Internal\Grid\AiAgents\Service\TemplateBotUsageService;
use Bitrix\Bizproc\Internal\Grid\AiAgents\Service\TemplateProjectUsageService;
use Bitrix\Bizproc\Internal\Grid\AiAgents\Settings\AiAgentsSettings;
use Bitrix\Bizproc\Internal\Grid\AiAgents\Visibility\HiddenAiAgentsRegistry;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentAccessRequestRepository;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentAccessRequestRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentMembershipRepository;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentMembershipRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\Query\LaunchedCopyQuery;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\CopyLaunchAccessService;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\Upgrade\UpgradeFeatureToggle;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\Version\UpgradeAvailabilityService;
use Bitrix\Bizproc\Internal\Service\SetupTemplate\SetupTemplateService;
use Bitrix\Bizproc\Internal\Service\TemplateDigest\TemplateDigest;
use Bitrix\Bizproc\Internal\Service\TemplateDigest\TemplateDigestParser;
use Bitrix\Bizproc\Internal\Service\TemplateDigest\TemplateDigestProvider;
use Bitrix\Bizproc\Public\Provider\WorkflowTemplate\AiAgentProvider;
use Bitrix\Bizproc\Public\Service\AiAgent\SystemTemplateViewService;
use Bitrix\Bizproc\Public\Service\Analytics\EditorLink;
use Bitrix\Bizproc\Public\Service\Analytics\EntryPoint;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateSectionTable;
use CBPWorkflowTemplateUser;


/**
 * Helper class that encapsulates grid creation and data fetching logic.
 */
class AiAgentsGridHelper
{
	private const GRID_ID = 'BIZPROC_AI_AGENTS_GRID';
	private const DEFAULT_PAGE_SIZE = 20;
	public const INITIAL_LAUNCH_STATE_ALLOWED = 'allowed';
	public const INITIAL_LAUNCH_STATE_DENIED = 'denied';
	public const INITIAL_LAUNCH_STATE_NONE = 'none';

	/** How many users the page reads at a time: the list it builds is bounded by no maximum of its own. */
	private const USER_READ_CHUNK_SIZE = 300;
	private string $navParamName;
	private ?AiAgentsGrid $grid = null;
	private HiddenAiAgentsRegistry $hiddenAiAgents;
	private UpgradeAvailabilityService $upgradeAvailabilityService;
	private TemplateBotUsageService $templateBotUsageService;
	private SetupTemplateService $setupTemplateService;
	private AiAgentProvider $aiAgentProvider;
	private TemplateAccessService $templateAccessService;
	private TemplateProjectUsageService $templateProjectUsageService;
	private ?SystemTemplateViewService $systemTemplateViewService;
	private StructureDirectory $structureDirectory;
	private AgentAudienceService $agentAudienceService;
	private AgentMembershipRepositoryInterface $agentMembershipRepository;
	private AgentAccessRequestRepositoryInterface $agentAccessRequestRepository;
	private CopyLaunchAccessService $copyLaunchAccessService;
	private ?bool $isTemplateDigestEnabled = null;

	public function __construct(
		?HiddenAiAgentsRegistry $hiddenAiAgents = null,
		?UpgradeAvailabilityService $upgradeAvailabilityService = null,
		?TemplateBotUsageService $templateBotUsageService = null,
		?SetupTemplateService $setupTemplateService = null,
		?AiAgentProvider $aiAgentProvider = null,
		?TemplateAccessService $templateAccessService = null,
		?TemplateProjectUsageService $templateProjectUsageService = null,
		?SystemTemplateViewService $systemTemplateViewService = null,
		?StructureDirectory $structureDirectory = null,
		?AgentAudienceService $agentAudienceService = null,
		?AgentMembershipRepositoryInterface $agentMembershipRepository = null,
		?AgentAccessRequestRepositoryInterface $agentAccessRequestRepository = null,
		?CopyLaunchAccessService $copyLaunchAccessService = null,
	)
	{
		$this->navParamName = self::GRID_ID . '_nav';
		$this->hiddenAiAgents = $hiddenAiAgents ?? ServiceLocator::getInstance()->get(HiddenAiAgentsRegistry::class);
		$this->upgradeAvailabilityService = $upgradeAvailabilityService ?? new UpgradeAvailabilityService();
		$this->templateBotUsageService
			= $templateBotUsageService ?? ServiceLocator::getInstance()->get(TemplateBotUsageService::class);
		$this->setupTemplateService = $setupTemplateService ?? new SetupTemplateService();
		// The very instance the row actions ask for the transfer right, so the page warmup below reaches them.
		$this->aiAgentProvider = $aiAgentProvider ?? ServiceLocator::getInstance()->get(AiAgentProvider::class);
		$this->templateAccessService = $templateAccessService ?? new TemplateAccessService();
		$this->templateProjectUsageService = $templateProjectUsageService ?? new TemplateProjectUsageService();
		$this->systemTemplateViewService = $systemTemplateViewService;
		$this->structureDirectory = $structureDirectory ?? ServiceLocator::getInstance()->get(StructureDirectory::class);
		$this->agentAudienceService = $agentAudienceService ?? new AgentAudienceService();
		$this->agentMembershipRepository =
			$agentMembershipRepository
			?? Container::getAgentMembershipRepository()
			?? new AgentMembershipRepository()
		;
		$this->agentAccessRequestRepository =
			$agentAccessRequestRepository
			?? Container::getAgentAccessRequestRepository()
			?? new AgentAccessRequestRepository()
		;
		$this->copyLaunchAccessService =
			$copyLaunchAccessService
			?? ServiceLocator::getInstance()->get(CopyLaunchAccessService::class)
		;

		Loader::requireModule('humanresources');
	}

	public function getGridId(): string
	{
		return self::GRID_ID;
	}

	public function getNavParamName(): string
	{
		return $this->navParamName;
	}

	/**
	 * @param array $arParams Component parameters (used for export mode/type).
	 */
	public function createGrid(array $arParams): AiAgentsGrid
	{
		if (isset($this->grid))
		{
			return $this->grid;
		}

		$settings = new AiAgentsSettings([
			'ID' => self::GRID_ID,
			'SHOW_ROW_CHECKBOXES' => false,
			'MODE' => $arParams['EXPORT_TYPE'] ?? 'html',
		]);

		$this->grid = new AiAgentsGrid($settings);

		// The lazy total counter runs in its own ajax request, so it must repeat the filter the
		// page fetch applied; otherwise the widget reports every agent of the section.
		$this->grid->setTotalCountCalculator(function ()
		{
			return $this->getTotalCount($this->getCurrentFilterData());
		});

		return $this->grid;
	}

	/**
	 * Build parameters array for ComponentParams::get used to render grid navigation and settings.
	 */
	public function buildGridParams(AiAgentsGrid $grid, int $currentPage): array
	{
		return [
			'SHOW_ROW_ACTIONS_MENU' => true,
			'SHOW_ROW_CHECKBOXES' => true,
			'SHOW_SELECTED_COUNTER' => true,
			'SHOW_ACTION_PANEL' => true,
			'NAV_COMPONENT_TEMPLATE' => 'modern',
			'TOTAL_ROWS_COUNT_HTML' => $grid->getTotalRowsCountHtml(),
			'SHOW_PAGINATION' => true,
			'SHOW_TOTAL_COUNTER' => true,
			'SHOW_PAGESIZE' => true,
			'SHOW_GRID_SETTINGS_MENU' => true,
			'SHOW_NAVIGATION_PANEL' => true,
			'SHOW_MORE_BUTTON' => true,
			'ENABLE_NEXT_PAGE' => $grid->hasNextPage(),
			'CURRENT_PAGE' => $currentPage,
			'NAV_PARAM_NAME' => $this->navParamName,
		];
	}

	/**
	 * @param array{limit?: int, offset?: int} $ormParams
	 */
	public function getGridDataWithOrmParams(array $ormParams): array
	{
		$limit = $ormParams['limit'] ?? self::DEFAULT_PAGE_SIZE;
		$offset = $ormParams['offset'] ?? 0;

		return $this->getGridData($limit, $offset, $this->getCurrentFilterData());
	}

	private function getCurrentFilterData(): array
	{
		return (new \Bitrix\Main\UI\Filter\Options($this->getGridId()))->getFilter();
	}

	public function getBaseBizprocDesignerUri(): Uri
	{
		return new Uri("/bizprocdesigner/editor/");
	}

	/**
	 * A link into the new editor from the section of agents.
	 *
	 * @param array<string, string|int> $params
	 */
	public function getBizprocDesignerUri(array $params = []): Uri
	{
		return new Uri(EditorLink::url(EntryPoint::Agents, $params));
	}

	public function prepareGridRowDataFromTemplateFields(array $templateFields): array
	{
		$result = [
			'id' => -1,
			'columns' => [],
			'actions' => [],
		];

		$templateId = $templateFields['ID'] ?? -1;
		$templateData = $this->enrichTemplatesWithRelatedData(
			[
				$templateId => $templateFields,
			],
		);

		$grid = $this->createGrid([]);
		$grid->setRawRows($templateData);
		$gridRows = $grid->prepareRows();
		if (empty($gridRows))
		{
			return $result;
		}

		$gridRowData = $gridRows[0];

		if (
			empty($gridRowData)
			|| !isset($gridRowData['columns'])
		)
		{
			return $result;
		}

		$columns = $gridRowData['columns'];
		$columns['ID'] = (string)$templateId;

		if (is_array($columns))
		{
			$converter = new Converter(Converter::OUTPUT_JSON_FORMAT);

			$result['id'] = $templateId;
			$result['columns'] = $columns;
			$result['actions'] = $converter->process($gridRowData['actions'] ?? []);
		}

		return $result;
	}

	public function getRowFieldsByTemplateId(int $templateId): array
	{
		$query = $this->getAiAgentsTemplatesQuery();
		if (!$this->isTemplateDigestEnabled())
		{
			$query->addSelect('TEMPLATE');
		}
		$query->where('ID', $templateId);
		$templateFields = $query->fetchAll();

		if (
			empty($templateFields)
			|| !is_array($templateFields[0] ?? null)
		)
		{
			return [];
		}

		return $this->prepareGridRowDataFromTemplateFields($templateFields[0]);
	}

	private function getGridData(int $limit, int $offset, array $filterData): array
	{
		$templates = $this->getAiAgentsTemplates($limit, $offset, $filterData);

		if (!$templates)
		{
			return [];
		}

		return $templates;
	}

	private function getTotalCount(array $filterData): int
	{
		$query = $this->getAiAgentsTemplatesQuery();
		$this->applyFilterToQuery($query, $filterData);

		// Counted by wrapping the query into a subselect: the AGENT_TEMPLATE filter adds a
		// GROUP BY, and an aggregated query can neither be fetched as objects nor counted with
		// a plain COUNT(*) over the joined rows.
		return (int)$query->queryCountTotal();
	}

	private function getAiAgentsTemplatesQuery(?int $limit = null, ?int $offset = null): Query
	{
		$query = WorkflowTemplateTable::query()
			->setSelect([
				'ID',
				'MODULE_ID',
				'ENTITY',
				'NAME',
				'DESCRIPTION',
				'DOCUMENT_TYPE',
				'CONSTANTS',
				'SYSTEM_CODE',
				'ACTIVATED_BY',
				'ACTIVATED_AT',
				'CREATE_SOURCE',
				'IS_MODIFIED',
				'MODIFIED',
			])
			// Section membership is a semi-join, not a relation: a template may own several
			// section rows, and joining them would multiply the template row in the grid.
			->whereIn(
				'ID',
				WorkflowTemplateSectionTable::query()
					->setSelect(['TEMPLATE_ID'])
					->where('SECTION_ID', WorkflowTemplateSection::AiAgent->value),
			)
			->setOrder([
				'ACTIVE' => 'DESC',
				'ACTIVATED_AT' => 'DESC',
				'ID' => 'DESC',
			])
		;

		// a copy the setup wizard has not confirmed yet is not shown: not in the page, the counter or a single row
		LaunchedCopyQuery::excludePendingLaunch($query);

		$hiddenSystemCodes = $this->hiddenAiAgents->getHiddenSystemCodes();
		if ($hiddenSystemCodes)
		{
			$query->where(
				Query::filter()
					->logic('or')
					->where('SYSTEM_CODE', null)
					->whereNotIn('SYSTEM_CODE', $hiddenSystemCodes),
			);
		}

		if (!is_null($limit))
		{
			$query->setLimit($limit);
		}

		if (!is_null($offset))
		{
			$query->setOffset($offset);
		}

		return $query;
	}

	private function getAiAgentsTemplates(int $limit, int $offset, array $filterData): array
	{
		$query = $this->getAiAgentsTemplatesQuery($limit, $offset);
		// Without the prepared data the TEMPLATE body is needed to detect "chatbot setup" activities; it is
		// added only to the page fetch (not to the shared query reused by the unbounded total-count calculator).
		if (!$this->isTemplateDigestEnabled())
		{
			$query->addSelect('TEMPLATE');
		}
		$this->applyFilterToQuery($query, $filterData);
		$templates = $query->fetchAll();

		if (empty($templates))
		{
			return [];
		}

		return $this->enrichTemplatesWithRelatedData($templates);
	}

	/**
	 * Orchestrates the process of enriching templates with related user and department data.
	 *
	 * @param array $templates Raw templates from the database.
	 * @return array Enriched templates.
	 */
	private function enrichTemplatesWithRelatedData(array $templates): array
	{
		$allUserIds = [];
		$allDepartmentIds = [];
		$allRecursiveDepartmentIds = [];
		$idMapByTemplate = [];
		$ragFileIds = [];
		$templateIds = [];
		$projectIdsByTemplate = [];
		$audienceByTemplate = [];

		$isUpgradeEnabled = UpgradeFeatureToggle::isEnabled();
		$digests = $this->isTemplateDigestEnabled() ? $this->loadTemplateDigests($templates, $isUpgradeEnabled) : null;

		foreach ($templates as $template)
		{
			$templateId = (int)$template['ID'];
			$templateIds[] = $templateId;
			if ($digests === null)
			{
				// The body and the constants of the copy answer whether it has an addressable audience, and the
				// body is dropped from the rows further down the pass - so it is kept aside while it is here.
				$audienceByTemplate[$templateId] = [
					'TEMPLATE' => $template['TEMPLATE'] ?? [],
					'CONSTANTS' => $template['CONSTANTS'] ?? [],
				];
				$extractedIds = $this->extractIdsFromConstants($template);
			}
			else
			{
				// The constants normalized by the setup of the body answer both the users and the audience.
				$audienceByTemplate[$templateId] = $this->setupTemplateService->normalizeConstantsByActiveSetupIds(
					($digests[$templateId] ?? TemplateDigest::empty())->activeSetupConstantIds,
					(array)($template['CONSTANTS'] ?? []),
				);
				$extractedIds = $this->extractIdsFromConstants($template, $audienceByTemplate[$templateId]);
			}

			$launchedById = $this->getUserIdFromString($template['ACTIVATED_BY']);
			if ($launchedById)
			{
				$allUserIds[] = $launchedById;
			}

			if ($extractedIds['projectIds'] !== [])
			{
				$projectIdsByTemplate[$templateId] = $extractedIds['projectIds'];
			}

			$allUserIds = [...$allUserIds, ...$extractedIds['userIds']];
			$allDepartmentIds = [...$allDepartmentIds, ...$extractedIds['departmentIds']];
			$allRecursiveDepartmentIds = [...$allRecursiveDepartmentIds, ...$extractedIds['recursiveDepartmentIdsFromConstant']];
			$ragFilesStatuses = $this->getRagFilesStatuses($template);
			$ragFileIds = [...$ragFileIds, ...(array)$ragFilesStatuses?->getFileIds()];

			$idMapByTemplate[$templateId] = [
				'launchedById' => $launchedById,
				'usedByUserIds' => $extractedIds['userIds'],
				'departmentIds' => $extractedIds['departmentIds'],
				'recursiveDepartmentIds' => $extractedIds['recursiveDepartmentIdsFromConstant'],
				'ragFilesStatuses' => $ragFilesStatuses,
			];
		}

		$projectUserIdsByTemplate = $this->templateProjectUsageService->getUserIdsByTemplate(
			$projectIdsByTemplate,
			(int)CurrentUser::get()->getId(),
			true,
		);
		foreach ($projectUserIdsByTemplate as $templateId => $userIds)
		{
			$idMapByTemplate[$templateId]['usedByUserIds'] = array_values(array_unique([
				...$idMapByTemplate[$templateId]['usedByUserIds'],
				...$userIds,
			]));
			$allUserIds = [...$allUserIds, ...$userIds];
		}

		// Members join the values of the constants instead of replacing them: the composition is the source
		// of truth of the feature, and a member whose value has not reached the audience yet still uses the
		// agent. One query for the whole page, as the state of the row below.
		$memberIdsByTemplate = $this->agentMembershipRepository->getMemberIdsByTemplates($templateIds);
		$reader = $this->describeReader();
		foreach ($memberIdsByTemplate as $templateId => $userIds)
		{
			if (!isset($idMapByTemplate[$templateId]))
			{
				continue;
			}

			$visibleIds = $this->filterVisibleMemberIds(
				$userIds,
				(int)($idMapByTemplate[$templateId]['launchedById'] ?? 0),
				$reader,
			);
			if ($visibleIds === [])
			{
				continue;
			}

			$idMapByTemplate[$templateId]['usedByUserIds'] = array_values(array_unique([
				...$idMapByTemplate[$templateId]['usedByUserIds'],
				...$visibleIds,
			]));
			$allUserIds = [...$allUserIds, ...$visibleIds];
		}

		$templateBotIdMap = $digests === null
			? $this->templateBotUsageService->getBotIdsByTemplate($templateIds, $templates)
			: $this->templateBotUsageService->getBotIdsByTemplateDigests($templateIds, $templates, $digests)
		;

		$allBotIds = array_merge(...array_values($templateBotIdMap));
		$allUserIds = [...$allUserIds, ...$allBotIds];

		$childDepartmentMap = [];
		if (!empty($allRecursiveDepartmentIds))
		{
			$uniqueRecursiveIds = array_unique($allRecursiveDepartmentIds);
			$childDepartmentMap = $this->fetchChildDepartmentMap($uniqueRecursiveIds);

			foreach ($childDepartmentMap as $child)
			{
				$allDepartmentIds = [...$allDepartmentIds, ...$child];
			}
		}

		$allDepartmentIds = [...$allDepartmentIds, ...$allRecursiveDepartmentIds];
		$users = $this->fetchUsersByIds(array_values(array_unique($allUserIds)));
		$departments = $this->fetchDepartmentsByIds(array_values(array_unique($allDepartmentIds)));

		$ragFileNames = $this->fetchRagFileNameByFileIds($ragFileIds);
		$this->fileRagFileNamesToIdMapByTemplate($idMapByTemplate, $ragFileNames);

		$templateChatsMap = $this->prepareTemplateChatsMap($templateBotIdMap, $users);

		$enriched = $this->attachRelatedDataToTemplates(
			$templates,
			$idMapByTemplate,
			$users,
			$departments,
			$childDepartmentMap,
			$templateChatsMap,
		);

		$this->warmupTemplateEditRights($templateIds);
		$this->warmupTransferRights($templateIds);
		$this->warmupViewRights($templateIds);

		return $this->attachVersionAvailabilityToTemplates(
			$this->attachCopyActionRightsToTemplates(
				$this->attachInitialLaunchRightsToTemplates(
					$this->attachMembershipStateToTemplates(
						$enriched,
						$audienceByTemplate,
						$digests !== null,
						$memberIdsByTemplate,
					),
				),
			),
			$digests !== null && $isUpgradeEnabled,
		);
	}

	private function attachInitialLaunchRightsToTemplates(array $templates): array
	{
		$originalIds = [];
		foreach ($templates as $template)
		{
			$templateId = (int)($template['ID'] ?? 0);
			if ($templateId > 0 && ($template['ACTIVATED_AT'] ?? null) === null)
			{
				$originalIds[$templateId] = $templateId;
			}
		}

		$rights = $this->templateAccessService->canLaunchAiAgentBatch($this->selectAiAgentOriginalIds($originalIds));
		foreach ($templates as &$template)
		{
			$templateId = (int)($template['ID'] ?? 0);
			$state = self::INITIAL_LAUNCH_STATE_NONE;
			if (($template['ACTIVATED_AT'] ?? null) === null && array_key_exists($templateId, $rights))
			{
				$state = $rights[$templateId] ? self::INITIAL_LAUNCH_STATE_ALLOWED : self::INITIAL_LAUNCH_STATE_DENIED;
			}
			$template['INITIAL_LAUNCH_STATE'] = $state;
			$template['CAN_LAUNCH_INITIAL'] = $state === self::INITIAL_LAUNCH_STATE_ALLOWED;
		}
		unset($template);

		return $templates;
	}

	private function attachCopyActionRightsToTemplates(array $templates): array
	{
		$copyIds = [];
		$deletableIds = [];
		foreach ($templates as $template)
		{
			$templateId = (int)($template['ID'] ?? 0);
			if ($templateId <= 0 || !empty($template['SYSTEM_CODE']))
			{
				continue;
			}

			$deletableIds[$templateId] = $templateId;
			if (($template['ACTIVATED_AT'] ?? null) !== null)
			{
				$copyIds[$templateId] = $templateId;
			}
		}

		$restartRights = $this->copyLaunchAccessService->canRestartBatch(array_values($copyIds));
		$deleteRights = $this->templateAccessService->canDeleteBatch(array_values($deletableIds));

		foreach ($templates as &$template)
		{
			$templateId = (int)($template['ID'] ?? 0);
			$template['CAN_RESTART'] = $restartRights[$templateId] ?? false;
			$template['CAN_DELETE'] = $deleteRights[$templateId] ?? false;
		}
		unset($template);

		return $templates;
	}

	private function selectAiAgentOriginalIds(array $templateIds): array
	{
		if (!$templateIds)
		{
			return [];
		}

		$query = WorkflowTemplateTable::query()
			->setSelect(['ID'])
			->whereIn('ID', array_values($templateIds))
		;
		LaunchedCopyQuery::applyAiAgentOriginal($query, $this->hiddenAiAgents->getHiddenSystemCodes());
		$originalIds = array_flip(array_map(intval(...), array_column($query->fetchAll(), 'ID')));

		return array_values(array_intersect_key($templateIds, $originalIds));
	}

	/**
	 * One read of the prepared data for a hit: the rows of the page and, with the upgrade toggle on, the
	 * references of their origin codes, whose revisions the version cell compares. A row that brings its body
	 * along (the copy response) is parsed in memory and not asked of the database.
	 *
	 * @return array<int, TemplateDigest> templateId => digest of its body
	 */
	private function loadTemplateDigests(array $templates, bool $isUpgradeEnabled): array
	{
		$digests = [];
		$modifiedById = [];
		foreach ($templates as $template)
		{
			$templateId = (int)($template['ID'] ?? 0);
			$digest = is_array($template['TEMPLATE'] ?? null) ? $this->parseTemplateBody($template['TEMPLATE']) : null;
			if ($digest !== null)
			{
				$digests[$templateId] = $digest;
			}
			elseif ($templateId > 0)
			{
				$modifiedById[$templateId] = $template['MODIFIED'] ?? null;
			}
		}

		if ($isUpgradeEnabled)
		{
			$this->upgradeAvailabilityService->preloadOriginSettings($templates);
			$modifiedById += array_diff_key($this->upgradeAvailabilityService->preloadReferenceRows(), $digests);
		}

		if ($modifiedById !== [])
		{
			$provider = ServiceLocator::getInstance()->get(TemplateDigestProvider::class);
			$digests += $provider->getByTemplates($modifiedById);
		}

		if ($isUpgradeEnabled)
		{
			$this->upgradeAvailabilityService->seedRevisions(array_map(
				static fn(TemplateDigest $digest): ?string => $digest->revision,
				$digests,
			));
		}

		return $digests;
	}

	/**
	 * A body that cannot be parsed in memory leaves the row to the provider, like a row without a body.
	 */
	private function parseTemplateBody(array $body): ?TemplateDigest
	{
		try
		{
			return ServiceLocator::getInstance()->get(TemplateDigestParser::class)->parse($body);
		}
		catch (SqlException $exception)
		{
			throw $exception;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/**
	 * The rollback flag of the prepared data is read once for the hit, so the page never mixes both paths.
	 */
	private function isTemplateDigestEnabled(): bool
	{
		return $this->isTemplateDigestEnabled ??= Feature::isEnabled(TemplateDigestFlag::class);
	}

	/**
	 * Who is looking at the page, asked once for the whole pass: the answer costs the groups of the user
	 * and the portal-administrator check, and the filter of the composition needs it for every row.
	 *
	 * @return array{id: int, isAdmin: bool}
	 */
	private function describeReader(): array
	{
		$currentUser = new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);

		return ['id' => (int)$currentUser->getId(), 'isAdmin' => (bool)$currentUser->isAdmin()];
	}

	/**
	 * The members of the copy the reader is allowed to see in the column of users. The same invariant the
	 * composition of the wizard stands on - listAction() of the membership controller - whoever disposes of
	 * the copy sees the whole composition, and everybody else sees himself alone.
	 *
	 * The row is not asked for a right of its own: disposal of a launched copy is the owner and the
	 * administrator, both already answered by the page, so the filter costs no query.
	 *
	 * @param list<int> $memberIds
	 * @param array{id: int, isAdmin: bool} $reader
	 * @return list<int>
	 */
	private function filterVisibleMemberIds(array $memberIds, int $ownerId, array $reader): array
	{
		if ($reader['isAdmin'] || ($ownerId > 0 && $ownerId === $reader['id']))
		{
			return array_values($memberIds);
		}

		return in_array($reader['id'], $memberIds, true) ? [$reader['id']] : [];
	}

	/**
	 * Writes the state of access into every row of the page in one batch pass, beside
	 * {@see self::attachVersionAvailabilityToTemplates()} and for the same reason: the cell of the column
	 * and the action of the row read the answer, and neither may ask a query of its own.
	 *
	 * Three sources answer for the whole page: the audience of the copy, the composition and the requests
	 * of the current user. The first two arrive from the pass of the page - the audience is read from the
	 * bodies it kept or from the constants it has normalized by the prepared data, and the composition from
	 * the query it has already made for the column of users - so this pass itself asks one query, the one for
	 * the requests.
	 *
	 * @param array<int, array> $audienceByTemplate templateId => {TEMPLATE, CONSTANTS} or normalized constants
	 * @param array<int, list<int>> $memberIdsByTemplate
	 */
	private function attachMembershipStateToTemplates(
		array $templates,
		array $audienceByTemplate,
		bool $isAudienceNormalized,
		array $memberIdsByTemplate,
	): array
	{
		$currentUser = new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);
		$currentUserId = (int)$currentUser->getId();

		$foreignAudience = [];
		foreach ($templates as $template)
		{
			$templateId = (int)($template['ID'] ?? 0);
			if ($templateId <= 0 || !$this->isForeignLaunchedCopy($template, $currentUserId))
			{
				continue;
			}

			$foreignAudience[$templateId] = $audienceByTemplate[$templateId] ?? [];
		}

		$acceptsMembers = $isAudienceNormalized
			? $this->agentAudienceService->acceptsMembersByNormalizedConstants($foreignAudience)
			: $this->agentAudienceService->acceptsMembersByRows($foreignAudience)
		;
		$addressableIds = array_keys(array_filter($acceptsMembers));

		// A page of own copies asks nothing: the repository answers an empty list of ids without a query.
		$requestsByTemplate = $this->agentAccessRequestRepository->listByUserAndTemplates(
			$currentUserId,
			$addressableIds,
		);

		foreach ($templates as &$template)
		{
			$templateId = (int)($template['ID'] ?? 0);
			$template['ACCESS_STATE'] = $this->resolveAccessState(
				isset($foreignAudience[$templateId]),
				$acceptsMembers[$templateId] ?? false,
				in_array($currentUserId, $memberIdsByTemplate[$templateId] ?? [], true),
				$requestsByTemplate[$templateId] ?? null,
			);
		}
		unset($template);

		return $templates;
	}

	/**
	 * The two conditions arrive apart on purpose: a member keeps his state - and with it his leave - at an
	 * agent whose audience is gone, while a stranger at the same agent gets no state at all.
	 *
	 * @param array{STATUS: string}|null $request
	 */
	private function resolveAccessState(
		bool $isForeignLaunchedCopy,
		bool $hasAudience,
		bool $isMember,
		?array $request,
	): string
	{
		return AccessState::resolve(
			$isForeignLaunchedCopy,
			$hasAudience,
			$isMember,
			$request['STATUS'] ?? null,
		)->value;
	}

	/**
	 * A row somebody else is using the agent of: a started launched copy (TYPE=Nodes is the whole list,
	 * SYSTEM_CODE IS NULL and ACTIVATED_AT set) owned by another employee. Everything else carries no state
	 * to ask about - an own copy included, because its owner uses the agent by owning it.
	 *
	 * The definition is the one of {@see LaunchedCopyQuery::applyActive()}, which the service behind the
	 * request asks the database for. Its third condition, ACTIVE = 'Y', separates copies from system rows
	 * and is already answered by SYSTEM_CODE here: no path of the product switches a copy off.
	 */
	private function isForeignLaunchedCopy(array $template, int $currentUserId): bool
	{
		if (!empty($template['SYSTEM_CODE']) || empty($template['ACTIVATED_AT']))
		{
			return false;
		}

		$ownerId = $this->getUserIdFromString($template['ACTIVATED_BY'] ?? null);

		return $ownerId !== null && $ownerId > 0 && $ownerId !== $currentUserId;
	}

	/**
	 * @param list<int> $templateIds
	 */
	private function warmupTemplateEditRights(array $templateIds): void
	{
		$currentUser = new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);

		$this->templateAccessService->warmupAuthorshipForPermission(
			$templateIds,
			PermissionDictionary::BIZPROC_TEMPLATE_EDIT,
			(int)$currentUser->getId(),
		);
	}

	/**
	 * Batch-warms the transfer-ownership predicate for the whole page up front, so the per-row
	 * ChangeOwnerAction reads it from the provider instead of asking the database one to three times per
	 * launched copy (grid hot-path N+1, NFR P95). Same reason and same place as preloadOriginSettings()
	 * below; the acting user comes from server-side state, exactly as the row action resolves it.
	 *
	 * @param list<int> $templateIds
	 */
	private function warmupTransferRights(array $templateIds): void
	{
		$currentUser = new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);

		$this->aiAgentProvider->warmupTransferRights($templateIds, (int)$currentUser->getId());
	}

	/**
	 * Warms the view item of every row at once, the same way as the transfer right above.
	 *
	 * @param list<int> $templateIds
	 */
	private function warmupViewRights(array $templateIds): void
	{
		if (!ViewAction::isBpEditorOpen())
		{
			return;
		}

		// The very instance the view item asks, so the warmup reaches it.
		$this->systemTemplateViewService ??= ServiceLocator::getInstance()->get(SystemTemplateViewService::class);
		$currentUser = new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);

		$this->systemTemplateViewService->warmupViewRights($templateIds, (int)$currentUser->getId());
	}

	/**
	 * Enriches launched copies with the DTO-01 fields the version cell reads off the row -
	 * hasNewVersion, isCustomized, isComparable, hasSystemOrigin, currentVersionLabel,
	 * newVersionLabel - plus canUpgrade, the predicate that makes the version status clickable.
	 *
	 * Every reader of those fields is closed by the same flag, so a disabled feature skips the
	 * whole enrichment here rather than at the call sites: the decision stays in one place, and a
	 * future caller cannot walk around it. Every reader takes the fields as optional, so a row
	 * left without canUpgrade is not clickable - which is exactly the answer for a disabled feature.
	 *
	 * @param array $templates
	 * @param bool $isPreloaded The pass of the prepared data has already preloaded the settings and references.
	 * @return array
	 */
	private function attachVersionAvailabilityToTemplates(array $templates, bool $isPreloaded = false): array
	{
		if (!UpgradeFeatureToggle::isEnabled())
		{
			return $templates;
		}

		// Batch-load ORIGIN_SYSTEM_CODE/VERSION for the whole page in a single query up front, so
		// the per-row getAvailabilityForRow() below reads them from the service cache instead of
		// issuing two settings lookups per launched copy (grid hot-path N+1, NFR P95).
		if (!$isPreloaded)
		{
			$this->upgradeAvailabilityService->preloadOriginSettings($templates);
		}

		// The upgrade is admin-only and the controller enforces the same guard; the answer holds for
		// the whole page, so the rights are read once here and not per row or per cell.
		$isCurrentUserAdmin = (new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser))->isAdmin();

		foreach ($templates as &$template)
		{
			$template += $this->upgradeAvailabilityService->getAvailabilityForRow($template)->toArray();

			// DTO-10: whether a new version exists is not part of the predicate - the cell state says it.
			$template['canUpgrade'] = $isCurrentUserAdmin && empty($template['SYSTEM_CODE']);
		}
		unset($template);

		return $templates;
	}

	/**
	 * Extracts user, department and project IDs from a template's constants.
	 *
	 * @param array $template A single template data array.
	 * @param array|null $normalizedConstants Constants already normalized by the setup of the body; null - the
	 *   constants are normalized by the TEMPLATE body of the row.
	 * @return array{
	 *     userIds: list<int>,
	 *     departmentIds: list<int>,
	 *     recursiveDepartmentIdsFromConstant: list<int>,
	 *     projectIds: list<int>
	 * }
	 */
	private function extractIdsFromConstants(array $template, ?array $normalizedConstants = null): array
	{
		if (!is_null($template['SYSTEM_CODE']) || empty($template['CONSTANTS']))
		{
			return [
				'userIds' => [],
				'departmentIds' => [],
				'recursiveDepartmentIdsFromConstant' => [],
				'projectIds' => [],
			];
		}

		$userIds = [];
		$departmentIds = [];
		$recursiveDepartmentIds = [];
		$projectIds = [];

		$documentType = $this->getTemplateDocumentType($template);

		$constants = $normalizedConstants ?? $this->setupTemplateService->normalizeConstantsByTemplate(
			is_array($template['TEMPLATE'] ?? null) ? $template['TEMPLATE'] : [],
			(array)($template['CONSTANTS'] ?? []),
		);

		foreach ($constants as $constantInfo)
		{
			if (
				($constantInfo['Type'] ?? '') === 'project'
				&& !empty($template['ACTIVATED_BY'])
				&& !empty($template['ACTIVATED_AT'])
			)
			{
				foreach ((array)($constantInfo['Default'] ?? []) as $value)
				{
					if (!is_int($value) && !is_string($value))
					{
						continue;
					}

					$projectId = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
					if ($projectId !== false)
					{
						$projectIds[] = $projectId;
					}
				}
			}

			if (($constantInfo['Type'] ?? '') !== FieldType::USER)
			{
				continue;
			}

			foreach ((array)($constantInfo['Default'] ?? []) as $value)
			{
				$this->parseConstantValue(
					(string)$value,
					$documentType,
					$userIds,
					$departmentIds,
					$recursiveDepartmentIds,
				);
			}
		}

		return [
			'userIds' => array_unique($userIds),
			'departmentIds' => array_unique($departmentIds),
			'recursiveDepartmentIdsFromConstant' => array_unique($recursiveDepartmentIds),
			'projectIds' => array_values(array_unique($projectIds)),
		];
	}

	/**
	 * Parses a single constant value string and populates the ID arrays by reference.
	 *
	 * @param string $value The value to parse (e.g., 'user_1', 'group_hrr123', '[123]', '[HR456]').
	 * @param array $documentType
	 * @param list<int> &$userIds Passed by reference.
	 * @param list<int> &$departmentIds Passed by reference.
	 * @param list<int> &$recursiveDepartmentIds Passed by reference.
	 */
	private function parseConstantValue(
		string $value,
		array $documentType,
		array &$userIds,
		array &$departmentIds,
		array &$recursiveDepartmentIds,
	): void
	{
		if (str_starts_with($value, 'user'))
		{
			$extractedIds = CBPHelper::extractUsers($value, $documentType);
			if (!empty($extractedIds))
			{
				$userIds = [...$userIds, ...$extractedIds];
			}
		}

		if (str_starts_with($value, 'group'))
		{
			if (preg_match('#^group_hr(r?)(\d+)$#', $value, $matches))
			{
				$id = (int)$matches[2];
				$isRecursive = !empty($matches[1]);

				$departmentIds[] = $id;
				if ($isRecursive)
				{
					$recursiveDepartmentIds[] = $id;
				}
			}
		}

		if (preg_match_all('/\[(\d+)]/', $value, $matches))
		{
			$extractedIds = array_map('intval', $matches[1]);
			if (!empty($extractedIds))
			{
				$userIds = [...$userIds, ...$extractedIds];
			}
		}

		if (preg_match_all('/\[HR(R?)(\d+)]/i', $value, $matches, PREG_SET_ORDER))
		{
			foreach ($matches as $match)
			{
				$id = (int)$match[2];
				$isRecursive = !empty($match[1]);

				$departmentIds[] = $id;
				if ($isRecursive)
				{
					$recursiveDepartmentIds[] = $id;
				}
			}
		}
	}

	/**
	 * Returns the workflow document type triple [MODULE_ID, ENTITY, DOCUMENT_TYPE] for a template row.
	 *
	 * DOCUMENT_TYPE arrives in two shapes depending on the source: a scalar code from the grid ORM
	 * query, or an already-expanded triple array from the copy-and-start raw fields. Both are
	 * normalized to a flat triple; otherwise a nested array is passed as the third element and
	 * CBPHelper::parseDocumentId() rejects it as an empty documentId.
	 *
	 * @param array $template
	 * @return array{0: mixed, 1: mixed, 2: mixed}
	 */
	private function getTemplateDocumentType(array $template): array
	{
		$documentType = $template['DOCUMENT_TYPE'] ?? null;

		if (is_array($documentType))
		{
			return array_values($documentType);
		}

		return [$template['MODULE_ID'] ?? null, $template['ENTITY'] ?? null, $documentType];
	}

	/**
	 * Fetches user data for a given list of user IDs.
	 *
	 * @param list<int> $userIds
	 * @return array<int, array> A map of [userId => userData].
	 */
	private function fetchUsersByIds(array $userIds): array
	{
		if (empty($userIds))
		{
			return [];
		}

		// The list joins the values of the constants, the owners and the compositions of the whole page, and
		// no maximum bounds what it adds up to, so it is read in portions instead of one IN of any length.
		$userMap = [];
		foreach (array_chunk($userIds, self::USER_READ_CHUNK_SIZE) as $chunk)
		{
			$usersList = UserTable::query()
				->setSelect([
					'ID',
					'PERSONAL_PHOTO',
					'NAME',
					'SECOND_NAME',
					'LAST_NAME',
				])
				->whereIn('ID', $chunk)
				->fetchAll()
			;

			foreach ($usersList as $user)
			{
				$userMap[$user['ID']] = $user;
			}
		}

		return $userMap;
	}

	/**
	 * Fetches department names by their IDs.
	 *
	 * @param list<int> $departmentIds
	 * @return array<int, string> Map of [departmentId => departmentName].
	 */
	private function fetchDepartmentsByIds(array $departmentIds): array
	{
		return $this->structureDirectory->getNodeNames($departmentIds, StructureBranch::Department);
	}

	/**
	 * Fetches all child department IDs and returns them as a map.
	 *
	 * @param list<int> $parentDepartmentIds
	 * @return array<int, list<int>> A map of [parentId => [childId1, childId2, ...]].
	 */
	private function fetchChildDepartmentMap(array $parentDepartmentIds): array
	{
		return $this->structureDirectory->getDescendantNodeIds($parentDepartmentIds, StructureBranch::Department);
	}

	/**
	 * @param array $templates The original templates array.
	 * @param array $idMapByTemplate A map of IDs separated by type for each template.
	 * @param array $users A map of [userId => userData].
	 * @param array $departments A map of [departmentId => departmentName].
	 * @param array $childDepartmentMap A map of [parentId => [childIds...]].
	 * @param array $templateChatsMap A map of [templateId => [[chatId, chatName], ...]].
	 * @return array The final, enriched templates array.
	 */
	private function attachRelatedDataToTemplates(
		array $templates,
		array $idMapByTemplate,
		array $users,
		array $departments,
		array $childDepartmentMap,
		array $templateChatsMap,
	): array
	{
		$result = [];
		foreach ($templates as $template)
		{
			// the TEMPLATE body was only needed to detect create-bot activities; drop it so the
			// (potentially large) workflow tree is not carried into every grid row.
			unset($template['TEMPLATE']);

			$templateId = (int)$template['ID'];
			$idMap = $idMapByTemplate[$templateId] ?? null;

			if (!$idMap || empty($template['ACTIVATED_BY']))
			{
				$result[] = $template;

				continue;
			}

			if (!empty($idMap['usedByUserIds']))
			{
				$template['USED_BY_USERS_DATA'] = [];
				foreach ($idMap['usedByUserIds'] as $userId)
				{
					if (isset($users[$userId]))
					{
						$template['USED_BY_USERS_DATA'][] = $users[$userId];
					}
				}
			}

			$finalDepartmentIds = $idMap['departmentIds'];
			if (!empty($idMap['recursiveDepartmentIds']))
			{
				$finalDepartmentIds = [...$finalDepartmentIds, ...$idMap['recursiveDepartmentIds']];
				foreach ($idMap['recursiveDepartmentIds'] as $parentId)
				{
					if (isset($childDepartmentMap[$parentId]))
					{
						$finalDepartmentIds = [...$finalDepartmentIds, ...$childDepartmentMap[$parentId]];
					}
				}
			}

			$uniqueDepartmentIds = array_values(array_unique($finalDepartmentIds));
			if (!empty($uniqueDepartmentIds))
			{
				$template['DEPARTMENTS'] = [];
				foreach ($uniqueDepartmentIds as $departmentId)
				{
					if (isset($departments[$departmentId]))
					{
						$template['DEPARTMENTS'][$departmentId] = $departments[$departmentId];
					}
				}
			}

			if (isset($idMap['launchedById'], $users[$idMap['launchedById']]))
			{
				$template['LAUNCHED_BY_USER_DATA'] = $users[$idMap['launchedById']];
			}

			if (isset($idMap['ragFilesStatuses']) && !empty($idMap['ragFilesStatuses']))
			{
				$template['RAG_FILES_STATUS'] = $idMap['ragFilesStatuses'];
			}

			if (!empty($templateChatsMap[$templateId]))
			{
				$template['CHATS'] = $templateChatsMap[$templateId];
			}

			$result[] = $template;
		}

		return $result;
	}

	private function getUserIdFromString(string|int|null $value): ?int
	{
		if (empty($value))
		{
			return null;
		}

		$userId = filter_var($value, FILTER_VALIDATE_INT, [
			'options' => [
				'min_range' => 0,
			],
		]);

		return $userId === false ? null : $userId;
	}

	private function getRagFilesStatuses(array $template): ?KnowledgeBaseFileStatusDtoCollection
	{
		if (
			!is_null($template['SYSTEM_CODE'])
			|| empty($template['CONSTANTS'])
			|| !Loader::includeModule('rag')
		)
		{
			return null;
		}

		$cache = ServiceLocator::getInstance()->get(KnowledgeBaseFileCacheService::class);
		$user = new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);
		$knowledgeBaseService = ServiceLocator::getInstance()->get(KnowledgeBaseService::class);
		foreach ((array)$template['CONSTANTS'] as $constantInfo)
		{
			if (
				$constantInfo['Type'] !== RagKnowledgeBaseType::getType()
				|| empty($constantInfo['Default'])
			)
			{
				continue;
			}

			foreach ((array)($constantInfo['Default'] ?? []) as $value)
			{
				$result = $knowledgeBaseService->getInfoForUser(
					(string)$value,
					(int)$template['ID'],
					$user->getId(),
					$user->isAdmin(),
				);
				if (!$result instanceof KnowledgeBaseGetInfoResult)
				{
					continue;
				}

				if ($cacheItem = $cache->getCacheInfoUploadFiles($value))
				{
					if ($cacheItem->getStatus() == FileStatus::Success)
					{
						continue;
					}

					return $cacheItem;
				}

				$info = ServiceLocator::getInstance()
					->get(KnowledgeBaseFileService::class)
					->getInfoUploadFiles($result->info->id)
				;

				if ($status = $info->getStatus())
				{
					if (!in_array($status, [FileStatus::Uploading, FileStatus::Processing]))
					{
						$cache->setCacheInfoUploadFiles($value, $info);
					}

					if ($status != FileStatus::Success)
					{
						return $info;
					}
				}
			}
		}

		return null;
	}

	private function fetchRagFileNameByFileIds(array $ids): array
	{
		if (empty($ids))
		{
			return [];
		}

		$fileList = FileTable::getList([
			'select' => [
				'ID',
				'ORIGINAL_NAME',
			],
			'filter' => [
				'ID' => $ids,
			],
		])->fetchAll();

		$list = [];
		foreach ($fileList as $file)
		{
			if (empty($file['ID']))
			{
				continue;
			}

			$list[$file['ID']] = $file['ORIGINAL_NAME'] ?? null;
		}

		return $list;
	}

	private function fileRagFileNamesToIdMapByTemplate(array &$dMapByTemplate, array $fileNameList): void
	{
		foreach ($dMapByTemplate as $templateId => $item)
		{
			$ragFilesStatuses = $item['ragFilesStatuses'] ?? null;
			if (!$ragFilesStatuses instanceof KnowledgeBaseFileStatusDtoCollection)
			{
				continue;
			}

			foreach ($ragFilesStatuses->getAll() as $file)
			{
				$file->fileName = $fileNameList[$file->fileId] ?? null;
			}
			$dMapByTemplate[$templateId]['ragFilesStatuses'] = $ragFilesStatuses;
		}
	}

	/**
	 * Builds the chatbots list for each template. Only direct chat bots are exposed,
	 * group chats the bot merely participates in are intentionally excluded.
	 *
	 * @param array<int, list<int>> $templateBotIdMap [templateId => [botUserId, ...]]
	 * @param array $users [userId => userData]
	 * @return array<int, list<array{chatId: int, chatName: string}>>
	 */
	private function prepareTemplateChatsMap(array $templateBotIdMap, array $users): array
	{
		$chatsMap = [];

		foreach ($templateBotIdMap as $templateId => $botIds)
		{
			foreach ($botIds as $botId)
			{
				$bot = $users[$botId] ?? null;
				$botName = $bot['NAME'] ?? null;

				if (empty($botName))
				{
					continue;
				}

				$chatsMap[$templateId][] = [
					'chatId' => $botId,
					'chatName' => $botName,
				];
			}
		}

		return $chatsMap;
	}

	private function applyFilterToQuery(Query $query, array $filterData): void
	{
		if (empty($filterData))
		{
			return;
		}

		$filter = $this->grid?->getFilter();
		if (!$filter instanceof AiAgentsFilter)
		{
			return;
		}

		// Whitelist is the set of declared filter fields, not the visible grid columns:
		// a filter-only field (AGENT_TEMPLATE) is filterable without being a grid column.
		$fieldsWhiteList = $filter->getFilterSettings()?->getWhiteList() ?? [];

		foreach ($filterData as $filterId => $filterValue)
		{
			if (!in_array($filterId, $fieldsWhiteList, true))
			{
				continue;
			}

			$this->addWhereToQuery($query, $filterId, $filterValue);
		}
	}

	private function addWhereToQuery(Query $query, int|string $filterId, mixed $filterValue): void
	{
		match ($filterId)
		{
			AiAgentsFilterSettings::LAUNCHED_BY_FIELD => $this->addLaunchedByQueryFilter($query, $filterValue),
			AiAgentsFilterSettings::AGENT_TEMPLATE_FIELD => $this->addAgentTemplateQueryFilter($query, $filterValue),
			AiAgentsFilterSettings::IS_ACTIVE_FIELD => $this->addIsActiveQueryFilter($query, $filterValue),
			default => null,
		};
	}

	private function addLaunchedByQueryFilter(Query $query, mixed $filterValue): void
	{
		if (!is_array($filterValue))
		{
			return;
		}

		$userIds = [];

		foreach ($filterValue as $rawUserId)
		{
			$userId = $this->getUserIdFromString($rawUserId);

			if ($userId)
			{
				$userIds[] = $userId;
			}
		}


		if (empty($userIds))
		{
			return;
		}

		$query->where(
			Query::filter()
				->logic('or')
				->whereIn('ACTIVATED_BY', $userIds)
				->where('ACTIVATED_AT', null),
		);
	}

	private function addAgentTemplateQueryFilter(Query $query, mixed $filterValue): void
	{
		if (!is_array($filterValue))
		{
			return;
		}

		$systemCodes = [];
		foreach ($filterValue as $rawSystemCode)
		{
			if (is_string($rawSystemCode) && $rawSystemCode !== '')
			{
				$systemCodes[] = $rawSystemCode;
			}
		}

		if (empty($systemCodes))
		{
			return;
		}

		// The link "system template -> its launched copies" lives in LaunchedCopyQuery; only the
		// SYSTEM_CODE branch (match the system row itself) is the filter's own business.
		$originLink = LaunchedCopyQuery::joinOriginLink($query, $systemCodes);

		$query->where(
			Query::filter()
				->logic('or')
				->whereIn('SYSTEM_CODE', $systemCodes)
				->where($originLink),
		);

		// The LEFT JOIN to the one-to-many origin settings can duplicate a template row;
		// collapse duplicates by grouping on the PK. Applied only here, so the base grid
		// query keeps no GROUP BY. ID is the PK, so other selected columns stay valid under
		// GROUP BY on both MySQL and PostgreSQL.
		$query->setGroup(['ID']);
	}

	/**
	 * What counts as an active agent is defined once, in LaunchedCopyQuery: the same definition
	 * serves the existing-runs warning, so the warning and this filter can never disagree.
	 */
	private function addIsActiveQueryFilter(Query $query, mixed $filterValue): void
	{
		match ($filterValue)
		{
			'Y' => LaunchedCopyQuery::applyActive($query),
			'N' => LaunchedCopyQuery::applyInactive($query),
			default => null,
		};
	}
}
