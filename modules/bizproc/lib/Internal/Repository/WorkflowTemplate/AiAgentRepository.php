<?php

namespace Bitrix\Bizproc\Internal\Repository\WorkflowTemplate;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\ORM\Data\UpdateResult;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\UserTable;

use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeAttribution;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeRequestSource;
use Bitrix\Bizproc\Api\Enum\Template\CreateSource;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateSection;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Access\Permission\PermissionDictionary;
use Bitrix\Bizproc\Internal\Grid\AiAgents\Visibility\HiddenAiAgentsRegistry;
use Bitrix\Bizproc\Internal\Helper\RowLockHelper;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\Query\LaunchedCopyQuery;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateSectionTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateSettingsTable;
use Bitrix\Bizproc\WorkflowTemplateTable;

class AiAgentRepository
{
	/**
	 * Prefix of the value of a launch marker taken for a deletion ({@see self::markLaunchPending()}). A letter:
	 * every digit of a waiting marker sorts before it, so each state is a range of the index on (NAME, VALUE).
	 */
	public const LAUNCH_DISCARDING_PREFIX = 'D';

	private const MANAGED_ACTIVATION_PREFIX = 'managed:';

	/**
	 * Ids per warmup query, so a caller holding an unusually long selection does not turn into a single
	 * unbounded `IN`. Mirrors {@see \Bitrix\Bizproc\Internal\Access\Service\TemplateAuthorshipProvider}.
	 */
	private const TRANSFER_WARMUP_CHUNK_SIZE = 500;

	private const TRANSFER_COPY_FIELDS = [
		'ID',
		'TYPE',
		'SYSTEM_CODE',
		'ACTIVATED_AT',
		'ACTIVATED_BY',
		'ACTIVE',
		'CREATE_SOURCE',
		'CREATED_BY',
	];

	/**
	 * Warm state of {@see self::warmupTransferRights()}: the started launched copy condition of
	 * canTransferOwnership(), read for a whole page of ids at once.
	 *
	 * @var array<int, bool> templateId => is a started launched copy; a key means the warmup covered the id
	 */
	private array $startedLaunchedCopies = [];

	/**
	 * @var array<int, int> templateId => ACTIVATED_BY of a started launched copy; absent when the copy
	 *  carries no owner, which is why it is a map of its own and not a null in the one above
	 */
	private array $startedLaunchedCopyOwners = [];

	public function __construct(
		private readonly TemplateAccessService $templateAccessService = new TemplateAccessService(),
		private readonly HiddenAiAgentsRegistry $hiddenAiAgents = new HiddenAiAgentsRegistry(),
	) {}

	/**
	 * @param list<int> $ids
	 *
	 * @return list<int>
	 */
	public function getOnlyExistAndAllowedToDeleteTemplateIds(
		array $ids,
		bool $isUserAdmin,
		int $userIdDeleteBy,
		bool $ignoreOwner = false,
	): array
	{
		$ids = array_filter(array_map(static fn($id) => (int)$id, $ids));
		if (empty($ids))
		{
			return [];
		}

		$query = WorkflowTemplateTable::query()
			->whereIn('ID', $ids)
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->whereNull('SYSTEM_CODE')
			->setSelect(['ID'])
		;

		if (!$isUserAdmin && !$ignoreOwner)
		{
			$query
				->where('ACTIVATED_BY', $userIdDeleteBy)
			;
		}

		$rows = $query->fetchAll();

		return array_map(
			static fn($id) => (int)$id,
			array_column($rows, 'ID'),
		);
	}

	/**
	 * Single source of truth ownership predicate for launched AI-agent templates.
	 * Mirrors the grid/delete criterion: launched copy (TYPE=Nodes, SYSTEM_CODE IS NULL),
	 * current user is the owner (ACTIVATED_BY) or an admin, optionally already started.
	 */
	public function canManageLaunchedTemplate(
		int $templateId,
		int $userId,
		bool $isUserAdmin,
		bool $requireStarted = false,
	): bool
	{
		if ($templateId <= 0)
		{
			return false;
		}

		$query = WorkflowTemplateTable::query()
			->where('ID', $templateId)
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->whereNull('SYSTEM_CODE')
			->setSelect(['ID'])
			->setLimit(1)
		;

		if (!$isUserAdmin)
		{
			$query->where('ACTIVATED_BY', $userId);
		}

		if ($requireStarted)
		{
			$query->whereNotNull('ACTIVATED_AT');
		}

		return !empty($query->fetch());
	}

	/**
	 * Whether $userId may hand a launched AI-agent copy over to somebody else.
	 *
	 * The grid offers the action to the owner, an administrator or a holder of the edit right on this copy.
	 * The transfer itself repeats admission against fresh rows rather than trusting this page optimization.
	 *
	 * The recipient takes no part here. Whether the new owner may receive the agent is a separate check
	 * of the transfer operation.
	 */
	public function canTransferOwnership(int $templateId, int $userId, bool $isUserAdmin): bool
	{
		// Only a positive id is ever warmed, so a non-positive one falls through to the cold path below.
		if (array_key_exists($templateId, $this->startedLaunchedCopies))
		{
			return $this->canTransferWarmedUpOwnership($templateId, $userId, $isUserAdmin);
		}

		$copy = $this->findStartedLaunchedCopy($templateId);

		return $copy !== null && (
			$isUserAdmin
			|| (int)$copy['ACTIVATED_BY'] === $userId
			|| $this->templateAccessService->canEdit($templateId, $userId)
		);
	}

	/**
	 * Batch warmup of canTransferOwnership() for a caller that already holds the whole list of ids (a page
	 * of the AI-agents grid). One query answers the started launched copy condition and the owner of every
	 * id at once, one more warms the authorship of those ids the ACL branch can actually reach, and the
	 * per-row predicate then costs no query at all instead of the one to three it makes on its own (grid
	 * hot path, NFR P95).
	 *
	 * An optimization, never a gate: every check stays correct without the warmup, only more expensive.
	 *
	 * The started launched copy condition and the owner of an id do not depend on who asks, so they are read
	 * once per id; the ACL branch does, so its warmup is asked for every id of the page on every call. Two
	 * users asking about the same page in one request each get their own authorship warmed.
	 *
	 * @param array<int, int|string> $templateIds
	 * @param int $userId Acting user whose authorship is warmed - the same one the checks are asked about.
	 */
	public function warmupTransferRights(array $templateIds, int $userId): void
	{
		$ids = [];
		foreach ($templateIds as $templateId)
		{
			$templateId = (int)$templateId;
			if ($templateId > 0)
			{
				$ids[$templateId] = $templateId;
			}
		}

		if (!$ids)
		{
			return;
		}

		$missing = array_diff_key($ids, $this->startedLaunchedCopies);

		foreach (array_chunk(array_values($missing), self::TRANSFER_WARMUP_CHUNK_SIZE) as $chunk)
		{
			// A refusal is warmed as well: an id that is not a started launched copy is asked about exactly
			// as often as one that is, and it is the refusal that would otherwise go to the database.
			foreach ($chunk as $templateId)
			{
				$this->startedLaunchedCopies[$templateId] = false;
			}

			$rows = WorkflowTemplateTable::query()
				->setSelect(['ID', 'ACTIVATED_BY'])
				->whereIn('ID', $chunk)
				->where(self::startedLaunchedCopyFilter())
				->fetchAll()
			;

			foreach ($rows as $row)
			{
				$templateId = (int)$row['ID'];
				$this->startedLaunchedCopies[$templateId] = true;

				if ($row['ACTIVATED_BY'] !== null)
				{
					$this->startedLaunchedCopyOwners[$templateId] = (int)$row['ACTIVATED_BY'];
				}
			}
		}

		$aclIds = $this->idsLeftToTheAcl($ids, $userId);
		if ($aclIds)
		{
			// The ACL branch of the predicate asks the edit right, so that is the right whose authorship is
			// warmed: the facade skips the batch by itself whenever a check of it cannot reach authorship.
			$this->templateAccessService->warmupAuthorshipForPermission(
				$aclIds,
				PermissionDictionary::BIZPROC_TEMPLATE_EDIT,
				$userId,
			);
		}
	}

	/**
	 * Ids of the page whose right this user cannot have answered before the ACL branch: a warm refusal and
	 * a copy this user owns are decided by the two branches ahead of it
	 * {@see self::canTransferWarmedUpOwnership()}, so warming their authorship would be a query nobody
	 * reads. The administrator, whose every row answers on the flag, is left to the facade - the flag is
	 * not part of the warm state.
	 *
	 * @param array<int, int> $templateIds
	 *
	 * @return list<int>
	 */
	private function idsLeftToTheAcl(array $templateIds, int $userId): array
	{
		$ids = [];
		foreach ($templateIds as $templateId)
		{
			if (
				$this->startedLaunchedCopies[$templateId]
				&& ($this->startedLaunchedCopyOwners[$templateId] ?? null) !== $userId
			)
			{
				$ids[] = $templateId;
			}
		}

		return $ids;
	}

	/**
	 * The same three branches as canTransferOwnership(), decided against the page the warmup read instead
	 * of two queries per row: an id that is not a started launched copy is refused by both branches, the
	 * owner and an admin pass by the first one, and everybody else is left to the ACL, whose authorship
	 * the warmup covered too.
	 */
	private function canTransferWarmedUpOwnership(int $templateId, int $userId, bool $isUserAdmin): bool
	{
		if (!$this->startedLaunchedCopies[$templateId])
		{
			return false;
		}

		return $isUserAdmin
			|| ($this->startedLaunchedCopyOwners[$templateId] ?? null) === $userId
			|| $this->templateAccessService->canEdit($templateId, $userId)
		;
	}

	/**
	 * Owner (ACTIVATED_BY) of a launched AI-agent copy (TYPE=Nodes, SYSTEM_CODE IS NULL);
	 * null when $templateId is not such a copy or carries no owner. Used to re-launch a
	 * freshly upgraded copy from its owner instead of the administrator who triggered the
	 * upgrade, so the onboarding start branch is attributed to the owner.
	 */
	public function getActivatedBy(int $templateId): ?int
	{
		if ($templateId <= 0)
		{
			return null;
		}

		$value = WorkflowTemplateTable::query()
			->setSelect(['ACTIVATED_BY'])
			->where('ID', $templateId)
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->whereNull('SYSTEM_CODE')
			->setLimit(1)
			->fetch()['ACTIVATED_BY'] ?? null
		;

		$value = (int)$value;

		return $value > 0 ? $value : null;
	}

	/**
	 * AI-agent template that may be used as a copyAndStart source: a Nodes template
	 * from the AI_AGENT section that is not a launched copy (ACTIVATED_AT IS NULL).
	 * Covers both a system AI-agent template (SYSTEM_CODE set) and a user-created one
	 * (SYSTEM_CODE IS NULL) added via the designer, and rejects launched copies, so the
	 * settings of an agent already activated by another user cannot be cloned by id.
	 *
	 * @return array{SYSTEM_CODE: ?string}|null null when $templateId is not a valid copy
	 *  source: a launched copy, a template of another type/section, a hidden template
	 *  or a missing template.
	 */
	public function findCopyableAiAgentTemplate(int $templateId): ?array
	{
		if ($templateId <= 0)
		{
			return null;
		}

		$query = WorkflowTemplateTable::query()
			->where('ID', $templateId)
			->setSelect(['SYSTEM_CODE'])
			->setLimit(1)
		;
		LaunchedCopyQuery::applyAiAgentOriginal($query, $this->hiddenAiAgents->getHiddenSystemCodes());

		$row = $query->fetch();
		if (empty($row))
		{
			return null;
		}

		return ['SYSTEM_CODE' => $row['SYSTEM_CODE'] ?? null];
	}

	/**
	 * Whether the system template $systemCode already has at least one active launched copy in the
	 * AI_AGENT section. Existence only: the caller needs a yes/no answer, never a count, an owner
	 * or a name.
	 *
	 * The link and the definition of an active copy both come from LaunchedCopyQuery, so this
	 * predicate cannot drift away from the grid filter that the user opens right after.
	 *
	 * Who launched the copy is deliberately not part of the predicate: any active copy visible in
	 * the grid counts, including one created by a trusted scenario. Hidden system codes are not
	 * excluded here either - hiding works by SYSTEM_CODE, and a launched copy always has none, so
	 * it cannot change the set of copies; it is a property of the source template instead
	 * (LaunchableTemplateResolver).
	 */
	public function hasActiveLaunchedCopy(string $systemCode): bool
	{
		if ($systemCode === '')
		{
			return false;
		}

		$query = WorkflowTemplateTable::query()
			->setSelect(['ID'])
			->registerRuntimeField(
				'SECTION',
				new Reference(
					'SECTION',
					WorkflowTemplateSectionTable::class,
					Join::on('this.ID', 'ref.TEMPLATE_ID'),
				),
			)
			->where('SECTION.SECTION_ID', WorkflowTemplateSection::AiAgent->value)
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->setLimit(1)
		;

		$query->where(LaunchedCopyQuery::joinOriginLink($query, [$systemCode]));
		LaunchedCopyQuery::applyActive($query);
		LaunchedCopyQuery::excludePendingLaunch($query);

		return !empty($query->fetch());
	}

	/**
	 * SYSTEM_CODE of a system AI-agent template (TYPE=Nodes, SYSTEM_CODE set),
	 * or null when it is not a system AI-agent template: a launched copy
	 * (SYSTEM_CODE IS NULL), a system template of another type (e.g.
	 * bitrix_bizproc_automation with TYPE robots) or a missing template.
	 * Mirror of canManageLaunchedTemplate on the SYSTEM_CODE side.
	 */
	public function getSystemAiAgentCode(int $templateId): ?string
	{
		if ($templateId <= 0)
		{
			return null;
		}

		return WorkflowTemplateTable::query()
			->where('ID', $templateId)
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->whereNotNull('SYSTEM_CODE')
			->setSelect(['SYSTEM_CODE'])
			->setLimit(1)
			->fetch()['SYSTEM_CODE'] ?? null
		;
	}

	/**
	 * Id of the system AI-agent template published under $systemCode: a Nodes template of the AI_AGENT
	 * section carrying that SYSTEM_CODE. Null when the catalogue holds no such template - the agent was
	 * never synchronized, or it is gone while a launched copy still names it in ORIGIN_SYSTEM_CODE.
	 *
	 * Mirror of getSystemAiAgentCode() on the id side, and stricter than it by the section: the code is
	 * what a launched copy remembers, so the section is the only thing left to tell a system AI agent
	 * from a system template of another catalogue.
	 */
	public function findSystemTemplateIdByCode(string $systemCode): ?int
	{
		if ($systemCode === '')
		{
			return null;
		}

		$templateId = (int)(WorkflowTemplateSectionTable::query()
			->where('SECTION_ID', WorkflowTemplateSection::AiAgent->value)
			->where('TEMPLATE.TYPE', WorkflowTemplateType::Nodes->value)
			->where('TEMPLATE.SYSTEM_CODE', $systemCode)
			->setSelect(['TEMPLATE_ID'])
			->setOrder(['TEMPLATE_ID' => 'ASC'])
			->setLimit(1)
			->fetch()['TEMPLATE_ID'] ?? 0)
		;

		return $templateId > 0 ? $templateId : null;
	}

	/**
	 * Batch form of getSystemAiAgentCode() for a page of the grid.
	 *
	 * @param array<int, int> $templateIds
	 *
	 * @return array<int, string> templateId => SYSTEM_CODE, only for the system AI-agent templates among the ids
	 */
	public function getSystemAiAgentCodes(array $templateIds): array
	{
		$templateIds = $this->positiveIds($templateIds);
		if (!$templateIds)
		{
			return [];
		}

		$rows = WorkflowTemplateTable::query()
			->whereIn('ID', $templateIds)
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->whereNotNull('SYSTEM_CODE')
			->setSelect(['ID', 'SYSTEM_CODE'])
			->fetchAll()
		;

		return array_column($rows, 'SYSTEM_CODE', 'ID');
	}

	/**
	 * Batch form of findSystemTemplateIdByCode(), the oldest template winning for a duplicated code as there.
	 *
	 * @param array<int, string> $systemCodes
	 *
	 * @return array<string, int> SYSTEM_CODE => id, only for the codes the catalogue holds
	 */
	public function findSystemTemplateIdsByCodes(array $systemCodes): array
	{
		$systemCodes = array_values(array_unique(array_filter($systemCodes, static fn($code) => $code !== '')));
		if (!$systemCodes)
		{
			return [];
		}

		$rows = WorkflowTemplateSectionTable::query()
			->where('SECTION_ID', WorkflowTemplateSection::AiAgent->value)
			->where('TEMPLATE.TYPE', WorkflowTemplateType::Nodes->value)
			->whereIn('TEMPLATE.SYSTEM_CODE', $systemCodes)
			->setSelect(['TEMPLATE_ID', 'CODE' => 'TEMPLATE.SYSTEM_CODE'])
			->setOrder(['TEMPLATE_ID' => 'ASC'])
			->fetchAll()
		;

		$templateIds = [];
		foreach ($rows as $row)
		{
			$templateIds[(string)$row['CODE']] ??= (int)$row['TEMPLATE_ID'];
		}

		return $templateIds;
	}

	/**
	 * Batch form of canManageLaunchedTemplate() without requireStarted.
	 *
	 * @param array<int, int> $templateIds
	 *
	 * @return list<int> The ids the user may manage
	 */
	public function filterManageableLaunchedTemplateIds(array $templateIds, int $userId, bool $isUserAdmin): array
	{
		$templateIds = $this->positiveIds($templateIds);
		if (!$templateIds)
		{
			return [];
		}

		$query = WorkflowTemplateTable::query()
			->whereIn('ID', $templateIds)
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->whereNull('SYSTEM_CODE')
			->setSelect(['ID'])
		;

		if (!$isUserAdmin)
		{
			$query->where('ACTIVATED_BY', $userId);
		}

		return array_map('intval', array_column($query->fetchAll(), 'ID'));
	}

	/**
	 * @return list<int>
	 */
	private function positiveIds(array $templateIds): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $templateIds),
			static fn(int $id) => $id > 0,
		)));
	}

	public function saveOriginSystemCode(int $templateId, string $systemCode): void
	{
		WorkflowTemplateSettingsTable::add([
			'TEMPLATE_ID' => $templateId,
			'NAME' => WorkflowTemplateSettingsTable::ORIGIN_SYSTEM_CODE,
			'VALUE' => $systemCode,
		]);
	}

	public function saveOriginTemplateId(int $copyId, int $originTemplateId): void
	{
		WorkflowTemplateSettingsTable::add([
			'TEMPLATE_ID' => $copyId,
			'NAME' => WorkflowTemplateSettingsTable::ORIGIN_TEMPLATE_ID,
			'VALUE' => (string)$originTemplateId,
		]);
	}

	public function isActivatedTemplate(int $templateId): bool
	{
		if ($templateId <= 0)
		{
			return false;
		}

		$row = WorkflowTemplateTable::query()
			->setSelect(['ID'])
			->where('ID', $templateId)
			->whereNotNull('ACTIVATED_AT')
			->setLimit(1)
			->fetch()
		;

		return !empty($row);
	}

	public function isScenarioTemplate(int $templateId): bool
	{
		if ($templateId <= 0)
		{
			return false;
		}

		$row = WorkflowTemplateTable::query()
			->setSelect(['ID'])
			->where('ID', $templateId)
			->where('CREATE_SOURCE', CreateSource::Scenario->value)
			->setLimit(1)
			->fetch()
		;

		return !empty($row);
	}

	public function filterAiAgentOriginalIds(array $templateIds): array
	{
		$templateIds = $this->positiveIds($templateIds);
		if (!$templateIds)
		{
			return [];
		}

		$query = WorkflowTemplateTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $templateIds)
		;
		LaunchedCopyQuery::applyAiAgentOriginal($query, $this->hiddenAiAgents->getHiddenSystemCodes());

		return array_map('intval', array_column($query->fetchAll(), 'ID'));
	}

	public function getOriginSystemCode(int $templateId): ?string
	{
		if ($templateId <= 0)
		{
			return null;
		}

		$value = WorkflowTemplateSettingsTable::query()
			->setSelect(['VALUE'])
			->where('TEMPLATE_ID', $templateId)
			->where('NAME', WorkflowTemplateSettingsTable::ORIGIN_SYSTEM_CODE)
			->setLimit(1)
			->fetch()['VALUE'] ?? null
		;

		return is_string($value) && $value !== '' ? $value : null;
	}

	/**
	 * Installed reference version of a launched copy: the revision of the
	 * reference logic at the moment the copy was created or last upgraded.
	 * Stored alongside ORIGIN_SYSTEM_CODE as a single-valued setting.
	 */
	public function saveOriginSystemVersion(int $templateId, string $version): void
	{
		WorkflowTemplateSettingsTable::deleteSettingsByFilter([
			'=TEMPLATE_ID' => $templateId,
			'=NAME' => WorkflowTemplateSettingsTable::ORIGIN_SYSTEM_VERSION,
		]);

		WorkflowTemplateSettingsTable::add([
			'TEMPLATE_ID' => $templateId,
			'NAME' => WorkflowTemplateSettingsTable::ORIGIN_SYSTEM_VERSION,
			'VALUE' => $version,
		]);
	}

	public function getOriginSystemVersion(int $templateId): ?string
	{
		if ($templateId <= 0)
		{
			return null;
		}

		$value = WorkflowTemplateSettingsTable::query()
			->setSelect(['VALUE'])
			->where('TEMPLATE_ID', $templateId)
			->where('NAME', WorkflowTemplateSettingsTable::ORIGIN_SYSTEM_VERSION)
			->setLimit(1)
			->fetch()['VALUE'] ?? null
		;

		return is_string($value) && $value !== '' ? $value : null;
	}

	/**
	 * Batch-reads ORIGIN_SYSTEM_CODE and ORIGIN_SYSTEM_VERSION for many templates in a single
	 * query, so the grid hot path does not issue the per-row lookups that getOriginSystemCode()
	 * and getOriginSystemVersion() would otherwise perform for every launched copy (NFR P95).
	 * Empty values are normalized to null, mirroring the single-row getters.
	 *
	 * @param list<int> $templateIds
	 * @return array<int, array{code?: ?string, version?: ?string, originTemplateId?: ?int}> Keyed by
	 *   TEMPLATE_ID; only templates that carry at least one of the settings are present.
	 */
	public function getOriginSettings(array $templateIds): array
	{
		$templateIds = array_values(array_unique(array_filter(
			array_map(static fn($id) => (int)$id, $templateIds),
		)));
		if (empty($templateIds))
		{
			return [];
		}

		$rows = WorkflowTemplateSettingsTable::query()
			->setSelect(['TEMPLATE_ID', 'NAME', 'VALUE'])
			->whereIn('TEMPLATE_ID', $templateIds)
			->whereIn('NAME', [
				WorkflowTemplateSettingsTable::ORIGIN_SYSTEM_CODE,
				WorkflowTemplateSettingsTable::ORIGIN_SYSTEM_VERSION,
				WorkflowTemplateSettingsTable::ORIGIN_TEMPLATE_ID,
			])
			->fetchAll()
		;

		$settings = [];
		foreach ($rows as $row)
		{
			$templateId = (int)$row['TEMPLATE_ID'];
			$value = is_string($row['VALUE']) && $row['VALUE'] !== '' ? $row['VALUE'] : null;

			if ($row['NAME'] === WorkflowTemplateSettingsTable::ORIGIN_SYSTEM_CODE)
			{
				$settings[$templateId]['code'] = $value;
			}
			elseif ($row['NAME'] === WorkflowTemplateSettingsTable::ORIGIN_SYSTEM_VERSION)
			{
				$settings[$templateId]['version'] = $value;
			}
			elseif ($row['NAME'] === WorkflowTemplateSettingsTable::ORIGIN_TEMPLATE_ID)
			{
				$originTemplateId = (int)$value;
				$settings[$templateId]['originTemplateId'] = $originTemplateId > 0 ? $originTemplateId : null;
			}
		}

		return $settings;
	}

	/** Stores the initial setup instance and its section for a one-shot activation event. */
	public function markLegacyActivationPending(
		int $templateId,
		string $instanceId,
		string $section = 'agents',
	): void
	{
		if ($templateId <= 0 || $instanceId === '')
		{
			return;
		}

		try
		{
			$result = WorkflowTemplateSettingsTable::add([
				'TEMPLATE_ID' => $templateId,
				'NAME' => WorkflowTemplateSettingsTable::AI_AGENT_ANALYTICS_ACTIVATION_PENDING,
				'VALUE' => $section === 'managed' ? self::MANAGED_ACTIVATION_PREFIX . $instanceId : $instanceId,
			]);
			if (!$result->isSuccess())
			{
				throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
			}
		}
		catch (\Throwable $error)
		{
			$this->logActivationMarkerFailure($templateId, $error);
		}
	}

	/** Claims only the original setup instance of an enabled copy, in one conditional ORM deletion. */
	public function claimLegacyActivationOnFill(
		int $templateId,
		string $instanceId,
		string $section = 'agents',
	): bool
	{
		if ($templateId <= 0 || $instanceId === '')
		{
			return false;
		}

		try
		{
			$deletedCount = WorkflowTemplateSettingsTable::deleteByFilterAndCount(
				\Bitrix\Main\ORM\Query\Query::filter()
					->where('TEMPLATE_ID', $templateId)
					->where('NAME', WorkflowTemplateSettingsTable::AI_AGENT_ANALYTICS_ACTIVATION_PENDING)
					->where('VALUE', $section === 'managed' ? self::MANAGED_ACTIVATION_PREFIX . $instanceId : $instanceId)
					->whereIn('TEMPLATE_ID', WorkflowTemplateTable::query()->setSelect(['ID'])->where('ACTIVE', 'Y')),
			);
			// cleaned after the count: some cache engines write to the database while cleaning
			WorkflowTemplateSettingsTable::cleanCache();

			return $deletedCount > 0;
		}
		catch (\Throwable $error)
		{
			$this->logActivationMarkerFailure($templateId, $error);

			return false;
		}
	}

	private function logActivationMarkerFailure(int $templateId, \Throwable $error): void
	{
		try
		{
			\CEventLog::Log('WARNING', 'bizproc_ai_agent_activation_analytics', 'bizproc', (string)$templateId,
				$error->getMessage());
		}
		catch (\Throwable)
		{
		}
	}

	/**
	 * Marks a copy whose launch is not confirmed yet. Written straight into the store, past
	 * \CBPWorkflowTemplateLoader, which drops the reserved name from every save. A template keeps a single
	 * row, whatever state it is in: a repeated mark replaces it.
	 *
	 * The row has two states, told apart by its value. A waiting marker holds the unix time of the mark padded
	 * to ten digits, so the string order of VALUE is the order of time. A marker taken by a transition that
	 * deletes the copy - the abandonment, the user limit, the cleanup - holds
	 * {@see self::LAUNCH_DISCARDING_PREFIX} and the time of the take: the copy is still unconfirmed, hidden and
	 * waited for, but nothing may confirm it any longer. The row goes together with the template, or comes back
	 * to the waiting state when the deletion fails.
	 */
	public function markLaunchPending(int $templateId, DateTime $since): void
	{
		$this->deleteLaunchMarker($templateId, null);

		WorkflowTemplateSettingsTable::add([
			'TEMPLATE_ID' => $templateId,
			'NAME' => WorkflowTemplateSettingsTable::AI_AGENT_LAUNCH_PENDING,
			'VALUE' => self::formatLaunchPendingTime($since),
		]);
	}

	/**
	 * The claim of a confirmation: takes a waiting marker away in one statement. The confirmation, the
	 * abandonment and the cleanup each try to change the waiting row, and only the one that changed it goes on.
	 * There is no lock, so there is nothing to wait for and nothing to release. A marker taken for a deletion is
	 * not waiting and is not confirmed. A failure of the store is not a lost claim and is thrown to the caller.
	 *
	 * @return bool whether this very call removed the marker
	 */
	public function claimLaunchPending(int $templateId): bool
	{
		return $templateId > 0 && $this->deleteLaunchMarker($templateId, self::whereWaiting()) === 1;
	}

	/**
	 * Drops a waiting marker still older than $before, and nothing else: an orphan marker of the cleanup.
	 */
	public function claimExpiredLaunchPending(int $templateId, DateTime $before): bool
	{
		return $templateId > 0 && $this->deleteLaunchMarker($templateId, self::whereWaitingBefore($before)) === 1;
	}

	/**
	 * The claim of a deletion (the abandonment, the user limit): moves a waiting marker to the discarding state
	 * in one statement. From then on the copy can be confirmed by nobody, and a fill that reads the marker learns
	 * the copy is going.
	 *
	 * @return bool whether this very call took the marker
	 */
	public function claimLaunchDiscard(int $templateId): bool
	{
		return $templateId > 0 && $this->takeForDiscard($templateId, self::whereWaiting()) === 1;
	}

	/**
	 * The claim of the cleanup: a waiting marker is taken only while it is still older than $before, so a copy
	 * marked anew since the selection is not taken.
	 */
	public function claimExpiredLaunchDiscard(int $templateId, DateTime $before): bool
	{
		return $templateId > 0 && $this->takeForDiscard($templateId, self::whereWaitingBefore($before)) === 1;
	}

	/**
	 * The claim of the cleanup over a deletion that never ended - its request died before the copy went or the
	 * marker came back: the marker taken earlier than $before is taken anew, exactly once.
	 */
	public function claimStuckLaunchDiscard(int $templateId, DateTime $before): bool
	{
		return $templateId > 0 && $this->takeForDiscard($templateId, self::whereDiscardingBefore($before)) === 1;
	}

	/**
	 * Returns a marker taken for a deletion that failed to the waiting state, marked at $since.
	 */
	public function restoreLaunchPending(int $templateId, DateTime $since): bool
	{
		if ($templateId <= 0)
		{
			return false;
		}

		return $this->updateLaunchMarker(
			$templateId,
			self::formatLaunchPendingTime($since),
			self::whereDiscarding(),
		) === 1;
	}

	/**
	 * Removes a marker taken for a deletion and nothing else: the orphan marker of the cleanup, whose template is
	 * gone or is no copy of an AI agent.
	 */
	public function releaseLaunchDiscard(int $templateId): bool
	{
		return $templateId > 0 && $this->deleteLaunchMarker($templateId, self::whereDiscarding()) === 1;
	}

	/**
	 * The marker together with the owner and the activation of its template, read in one query. The template is
	 * joined, not required: a marker that outlived its template comes back with nulls and is an orphan.
	 *
	 * @return null|array{since: int, activatedBy: ?int, activatedAt: ?int, discarding: bool} null when the
	 *   template is not marked; since is the time of the take for a marker taken for a deletion
	 */
	public function findLaunchPending(int $templateId): ?array
	{
		if ($templateId <= 0)
		{
			return null;
		}

		$row = WorkflowTemplateSettingsTable::query()
			->setSelect(['VALUE', 'ACTIVATED_BY' => 'TEMPLATE.ACTIVATED_BY', 'ACTIVATED_AT' => 'TEMPLATE.ACTIVATED_AT'])
			->where('TEMPLATE_ID', $templateId)
			->where('NAME', WorkflowTemplateSettingsTable::AI_AGENT_LAUNCH_PENDING)
			->setLimit(1)
			->fetch()
		;
		if (!is_array($row))
		{
			return null;
		}

		$activatedBy = (int)($row['ACTIVATED_BY'] ?? 0);
		$activatedAt = $row['ACTIVATED_AT'] ?? null;
		$value = (string)$row['VALUE'];
		$discarding = str_starts_with($value, self::LAUNCH_DISCARDING_PREFIX);

		return [
			'since' => (int)($discarding ? substr($value, strlen(self::LAUNCH_DISCARDING_PREFIX)) : $value),
			'activatedBy' => $activatedBy > 0 ? $activatedBy : null,
			'activatedAt' => $activatedAt instanceof DateTime ? $activatedAt->getTimestamp() : null,
			'discarding' => $discarding,
		];
	}

	/**
	 * The waiting launches of $userId, the newest first. A copy already taken for a deletion is not counted.
	 *
	 * The read starts from the markers - the waiting range of the index ix_bp_wf_template_settings_name_value
	 * (NAME, VALUE) - and reaches the template of each by its primary key to learn its launcher. The markers of the
	 * portal are few by construction: a user keeps at most a few unconfirmed launches, and the cleanup takes the
	 * expired ones away. The templates, on the contrary, may count millions of rows and carry no index over
	 * ACTIVATED_BY. The few rows are ordered here: VALUE is TEXT, and an ORDER BY over it is a sort in the base
	 * whatever the index holds.
	 *
	 * @return list<array{templateId: int, since: int}>
	 */
	public function findPendingLaunchesOfUser(int $userId): array
	{
		if ($userId <= 0)
		{
			return [];
		}

		$rows = WorkflowTemplateSettingsTable::query()
			->setSelect(['ID', 'TEMPLATE_ID', 'VALUE'])
			->where('NAME', WorkflowTemplateSettingsTable::AI_AGENT_LAUNCH_PENDING)
			->where('VALUE', '<', self::LAUNCH_DISCARDING_PREFIX)
			->where('TEMPLATE.ACTIVATED_BY', $userId)
			->fetchAll()
		;

		usort(
			$rows,
			static fn(array $a, array $b): int => [(string)$b['VALUE'], (int)$b['ID']]
				<=> [(string)$a['VALUE'], (int)$a['ID']],
		);

		return array_map(
			static fn(array $row): array => ['templateId' => (int)$row['TEMPLATE_ID'], 'since' => (int)$row['VALUE']],
			$rows,
		);
	}

	/**
	 * Whether the launch of the copy is unconfirmed: its marker waits or is taken for a deletion.
	 */
	public function isLaunchPending(int $templateId): bool
	{
		if ($templateId <= 0)
		{
			return false;
		}

		$row = WorkflowTemplateSettingsTable::query()
			->setSelect(['ID'])
			->where('TEMPLATE_ID', $templateId)
			->where('NAME', WorkflowTemplateSettingsTable::AI_AGENT_LAUNCH_PENDING)
			->setLimit(1)
			->fetch()
		;

		return !empty($row);
	}

	/**
	 * Ids of up to $limit templates whose waiting marker is earlier than $before, in no promised order.
	 * Served by the index ix_bp_wf_template_settings_name_value (NAME, VALUE) as a range read that stops at the
	 * limit ({@see self::findMarkedBefore()}).
	 *
	 * @return list<int>
	 */
	public function findExpiredPendingLaunches(DateTime $before, int $limit): array
	{
		return $this->findMarkedBefore(self::formatLaunchPendingTime($before), '', $limit);
	}

	/**
	 * Ids of up to $limit templates whose marker was taken for a deletion earlier than $before, in no promised
	 * order. Served by the same index the same way.
	 *
	 * @return list<int>
	 */
	public function findStuckDiscardedLaunches(DateTime $before, int $limit): array
	{
		return $this->findMarkedBefore(
			self::LAUNCH_DISCARDING_PREFIX . self::formatLaunchPendingTime($before),
			self::LAUNCH_DISCARDING_PREFIX,
			$limit,
		);
	}

	/**
	 * Remembers the greatest user id of the portal when a copy awaiting the confirmation of its launch is made,
	 * before its process starts. A chatbot is a user, so a bot the launch registered has a greater id, and
	 * a bot the code of the copy merely names - the bot of another agent - has not
	 * ({@see \Bitrix\Bizproc\Internal\Service\AiAgentGrid\TemplateDeleteService::deleteAbandonedLaunch()}).
	 */
	public function markLaunchBotFloor(int $templateId): void
	{
		$row = UserTable::query()
			->addSelect(new ExpressionField('MAX_ID', 'MAX(%s)', ['ID']))
			->fetch()
		;

		WorkflowTemplateSettingsTable::deleteSettingsByFilter([
			'=TEMPLATE_ID' => $templateId,
			'=NAME' => WorkflowTemplateSettingsTable::AI_AGENT_LAUNCH_BOT_FLOOR,
		]);
		WorkflowTemplateSettingsTable::add([
			'TEMPLATE_ID' => $templateId,
			'NAME' => WorkflowTemplateSettingsTable::AI_AGENT_LAUNCH_BOT_FLOOR,
			'VALUE' => (string)(int)($row['MAX_ID'] ?? 0),
		]);
	}

	/**
	 * @return int|null the greatest user id at the moment the copy was made; null when it is not known
	 */
	public function findLaunchBotFloor(int $templateId): ?int
	{
		if ($templateId <= 0)
		{
			return null;
		}

		$value = WorkflowTemplateSettingsTable::query()
			->setSelect(['VALUE'])
			->where('TEMPLATE_ID', $templateId)
			->where('NAME', WorkflowTemplateSettingsTable::AI_AGENT_LAUNCH_BOT_FLOOR)
			->setLimit(1)
			->fetch()['VALUE'] ?? null
		;

		return is_string($value) && preg_match('/^\d+$/D', $value) === 1 ? (int)$value : null;
	}

	/**
	 * No ORDER BY: the index holds a prefix of VALUE only, so an order over VALUE would sort every matching row
	 * before the limit, and an order over ID would either sort them too or walk the whole table by its primary key.
	 * The cleanup needs no order: a copy it takes leaves the range at once - it goes, or gets a marker of a later
	 * moment - so no row heads every pass.
	 *
	 * @return list<int>
	 */
	private function findMarkedBefore(string $before, string $prefix, int $limit): array
	{
		if ($limit <= 0)
		{
			return [];
		}

		$query = WorkflowTemplateSettingsTable::query()
			->setSelect(['TEMPLATE_ID'])
			->where('NAME', WorkflowTemplateSettingsTable::AI_AGENT_LAUNCH_PENDING)
			->where('VALUE', '<', $before)
			->setLimit($limit)
		;
		if ($prefix !== '')
		{
			$query->where('VALUE', '>=', $prefix);
		}

		return array_values(array_unique(array_map(
			static fn(array $row): int => (int)$row['TEMPLATE_ID'],
			$query->fetchAll(),
		)));
	}

	/**
	 * @return int the number of taken marker rows
	 */
	private function takeForDiscard(int $templateId, ConditionTree $condition): int
	{
		return $this->updateLaunchMarker(
			$templateId,
			self::LAUNCH_DISCARDING_PREFIX . self::formatLaunchPendingTime(new DateTime()),
			$condition,
		);
	}

	/**
	 * @return int the number of changed marker rows
	 */
	private function updateLaunchMarker(int $templateId, string $value, ?ConditionTree $condition): int
	{
		return WorkflowTemplateSettingsTable::updateByFilter(
			self::launchMarkerFilter($templateId, $condition),
			['VALUE' => $value],
		);
	}

	/**
	 * @return int the number of deleted marker rows
	 */
	private function deleteLaunchMarker(int $templateId, ?ConditionTree $condition): int
	{
		return WorkflowTemplateSettingsTable::deleteByFilterAndCount(self::launchMarkerFilter($templateId, $condition));
	}

	/**
	 * The launch marker of the template, narrowed by the state the caller expects it in.
	 */
	private static function launchMarkerFilter(int $templateId, ?ConditionTree $condition): ConditionTree
	{
		$filter = Query::filter()
			->where('TEMPLATE_ID', $templateId)
			->where('NAME', WorkflowTemplateSettingsTable::AI_AGENT_LAUNCH_PENDING)
		;
		if ($condition !== null)
		{
			$filter->where($condition);
		}

		return $filter;
	}

	/**
	 * A waiting marker is digits only, and every digit sorts before the prefix of a taken one.
	 */
	private static function whereWaiting(): ConditionTree
	{
		return Query::filter()->where('VALUE', '<', self::LAUNCH_DISCARDING_PREFIX);
	}

	private static function whereWaitingBefore(DateTime $before): ConditionTree
	{
		return Query::filter()->where('VALUE', '<', self::formatLaunchPendingTime($before));
	}

	private static function whereDiscarding(): ConditionTree
	{
		return Query::filter()->where('VALUE', '>=', self::LAUNCH_DISCARDING_PREFIX);
	}

	private static function whereDiscardingBefore(DateTime $before): ConditionTree
	{
		return self::whereDiscarding()
			->where('VALUE', '<', self::LAUNCH_DISCARDING_PREFIX . self::formatLaunchPendingTime($before))
		;
	}

	private static function formatLaunchPendingTime(DateTime $time): string
	{
		return sprintf('%010d', $time->getTimestamp());
	}

	/**
	 * Switches a copy on or off the way any template is switched: through the loader, whose update resynchronizes
	 * the trigger rows, the schedules and the day plan bots of the template. An inactive template keeps neither
	 * a trigger nor a schedule row, so nothing starts it automatically. A copy already in the state is not written.
	 *
	 * @throws \Throwable when the template cannot be read or written; the state of the copy is then unknown
	 */
	public function setCopyActive(int $templateId, bool $active): void
	{
		$row = WorkflowTemplateTable::query()
			->setSelect(['ACTIVE'])
			->where('ID', $templateId)
			->setLimit(1)
			->fetch()
		;
		if (!is_array($row))
		{
			throw new PersistenceException("Workflow template {$templateId} was not found");
		}

		$value = $active ? 'Y' : 'N';
		if ($row['ACTIVE'] === $value)
		{
			return;
		}

		\CBPWorkflowTemplateLoader::update(
			$templateId,
			['ACTIVE' => $value],
			systemImport: true,
			changeAttribution: TemplateChangeAttribution::forUser(
				(int)CurrentUser::get()->getId(),
				TemplateChangeRequestSource::AiAgentLaunch,
			),
		);
	}

	public function updateActivationTimestamp(int $templateId, DateTime $dateTime): UpdateResult
	{
		$fieldsToUpdate = [
			'ACTIVATED_AT' => $dateTime,
		];

		$result = WorkflowTemplateTable::update($templateId, $fieldsToUpdate);

		// ACTIVATED_AT is part of the started launched copy condition the warm state holds, so this write
		// invalidates it exactly as a change of the owner does.
		$this->forgetWarmedTransferRights($templateId);

		return $result;
	}

	/**
	 * Current transfer scope and authorship fields, independent of the state warmed for the grid.
	 */
	public function findStartedLaunchedCopy(int $templateId): ?array
	{
		if ($templateId <= 0)
		{
			return null;
		}

		$row = WorkflowTemplateTable::query()
			->setSelect(self::TRANSFER_COPY_FIELDS)
			->where(self::startedLaunchedCopyFilter($templateId))
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? $row : null;
	}

	/**
	 * Fresh copy fields for admission, held under the caller's transaction row lock.
	 * Drops the grid snapshot before reading, so it cannot authorize a later transfer check.
	 */
	public function lockStartedLaunchedCopy(int $templateId): ?array
	{
		$this->forgetWarmedTransferRights($templateId);
		if ($templateId <= 0)
		{
			return null;
		}

		$row = RowLockHelper::lockRows(
			WorkflowTemplateTable::class,
			self::startedLaunchedCopyFilter($templateId),
			self::TRANSFER_COPY_FIELDS,
		)[0] ?? null;

		return is_array($row) ? $row : null;
	}

	/**
	 * Owner of the fresh locked copy; null when the copy is no longer eligible for transfer.
	 */
	public function lockStartedLaunchedCopyOwner(int $templateId): ?int
	{
		$owner = (int)($this->lockStartedLaunchedCopy($templateId)['ACTIVATED_BY'] ?? 0);

		return $owner > 0 ? $owner : null;
	}

	/**
	 * Hands a launched copy over to $newOwnerId while its owner is still $expectedOwnerId.
	 *
	 * The condition is the actuality check of the whole transfer, which is why it is a condition of the
	 * write itself and not a read before it: a copy whose owner changed meanwhile, or which stopped
	 * being a started launched copy, keeps everything it has and is reported as not updated.
	 *
	 * ACTIVATED_BY is the only field written. Authorship (CREATED_BY), the user of the copy (USER_ID),
	 * ACTIVATED_AT, SYSTEM_CODE, CREATE_SOURCE and the logic of the template stay as they are, so a
	 * transfer changes who owns the agent and nothing about what the agent is.
	 *
	 * @return bool false when no row matched the condition and nothing was written
	 */
	public function changeOwnerIfCurrent(int $templateId, int $expectedOwnerId, int $newOwnerId): bool
	{
		if ($templateId <= 0 || $expectedOwnerId <= 0 || $newOwnerId <= 0 || $expectedOwnerId === $newOwnerId)
		{
			return false;
		}

		$changed = WorkflowTemplateTable::updateByFilter(
			self::startedLaunchedCopyFilter($templateId)->where('ACTIVATED_BY', $expectedOwnerId),
			['ACTIVATED_BY' => $newOwnerId],
		);

		// Warm state of the transfer predicate describes who owns the copy, and this is the write that
		// moves it: whatever was read for the page before is no longer an answer about this id.
		$this->forgetWarmedTransferRights($templateId);

		// The new owner always differs from the expected one, so a matched row is always a changed row
		// and the count MySQL reports for changed rows only stays a faithful answer.
		return $changed > 0;
	}

	/**
	 * A confirmed, previously launched AI_AGENT copy, including a stopped one.
	 */
	private static function startedLaunchedCopyFilter(?int $templateId = null): ConditionTree
	{
		$filter = Query::filter()
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->whereNull('SYSTEM_CODE')
			->whereNotNull('ACTIVATED_AT')
			->where('ACTIVATED_BY', '>', 0)
			->whereIn(
				'ID',
				WorkflowTemplateSectionTable::query()
					->setSelect(['TEMPLATE_ID'])
					->where('SECTION_ID', WorkflowTemplateSection::AiAgent->value),
			)
			->whereNotIn(
				'ID',
				WorkflowTemplateSettingsTable::query()
					->setSelect(['TEMPLATE_ID'])
					->where('NAME', WorkflowTemplateSettingsTable::AI_AGENT_LAUNCH_PENDING),
			)
		;

		if ($templateId !== null)
		{
			$filter->where('ID', $templateId);
		}

		return $filter;
	}

	/**
	 * Drops the warm state of one id, so the next check reads the row again. Called by every writer of the
	 * fields the state holds (ACTIVATED_BY, ACTIVATED_AT) and called whether the write matched a row or not:
	 * dropping a still valid answer costs one query, keeping a stale one costs a wrong answer.
	 */
	private function forgetWarmedTransferRights(int $templateId): void
	{
		unset($this->startedLaunchedCopies[$templateId], $this->startedLaunchedCopyOwners[$templateId]);
	}
}
