<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Controller\Duplicate;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Access\Duplicate\DuplicateSearchAccess;
use Bitrix\Crm\V2\Internal\Access\Duplicate\SearchAccess;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\ExclusionQuery;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\SearchRule;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchGroupRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchRunRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchTemplateRepository;
use Bitrix\Crm\V2\Internal\Service\Duplicate\FieldCatalog;
use Bitrix\Crm\V2\Internal\Service\Duplicate\ExclusionReader;
use Bitrix\Crm\V2\Internal\Service\Duplicate\ExclusionRestorer;
use Bitrix\Crm\V2\Internal\Service\Duplicate\GroupFieldsReader;
use Bitrix\Crm\V2\Internal\Service\Duplicate\CompareLimitExceededException;
use Bitrix\Crm\V2\Internal\Service\Duplicate\ResultRefreshLimitExceededException;
use Bitrix\Crm\V2\Internal\Service\Duplicate\ResultFreshener;
use Bitrix\Crm\V2\Internal\Service\Duplicate\ResultReader;
use Bitrix\Crm\V2\Internal\Service\Duplicate\RuleMemory;
use Bitrix\Crm\V2\Internal\Service\Duplicate\RunQueue;
use Bitrix\Crm\V2\Internal\Service\Duplicate\RunStateView;
use Bitrix\Crm\V2\Internal\Service\Duplicate\SearchStorageSchema;
use Bitrix\Crm\V2\Internal\Service\Duplicate\SearchStorageSchemaInterface;
use Bitrix\Crm\V2\Internal\Service\Duplicate\TemplateService;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\AutoWire\BinderArgumentException;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Request;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

/**
 * The tool's single entry point: all actions live under `crm.v2.Duplicate.Search.*`. The
 * segments after the `v2` alias repeat this namespace as written: Resolver appends them to the
 * aliased namespace verbatim and the V2 tree is PSR-4, so lower-cased segments resolve nowhere.
 * Parses parameters, does the technical checks named below and calls a V2\Internal service — no
 * comparison, normalization or table access happens here, per the CRM V2 rule that Infrastructure
 * carries no business logic (crm-v2-development.md).
 *
 * Every action answers only about the current user: the initiator is always read from the
 * request context, never accepted as a parameter — accepting it would turn any action into a
 * back door to somebody else's runs, templates or exclusions.
 */
final class Search extends Controller
{
	private const RESULT_DEFAULT_LIMIT = 20;
	private const RESULT_MAX_LIMIT = 50;
	private const GROUP_ITEMS_DEFAULT_LIMIT = 50;
	private const GROUP_ITEMS_MAX_LIMIT = 100;

	// A record's full field set is expensive (a deal or a company carries dozens of fields), and
	// a group has no size cap (decision 28 of the ADR). Bounded by ResultReader::MERGE_LIMIT, not a
	// number of its own: nothing past what one merge call can take is useful to compare side by
	// side, and reusing the constant keeps the two ceilings from drifting apart.
	private const GROUP_FIELDS_MAX_ENTITIES = ResultReader::MERGE_LIMIT;

	// One lang phrase per error code. Spelled out rather than derived from the code by stripping
	// its prefix: a derived key is invisible to a search for the phrase it loads, so none of these
	// phrases could be found from the lang file, and renaming the prefix on either side would have
	// left every message empty without a single failing lookup to show for it.
	private const ERROR_MESSAGES = [
		'DUPLICATE_SEARCH_RESTRICTED' => 'CRM_DUPLICATE_SEARCH_ERROR_RESTRICTED',
		'DUPLICATE_SEARCH_TYPE_UNKNOWN' => 'CRM_DUPLICATE_SEARCH_ERROR_TYPE_UNKNOWN',
		'DUPLICATE_SEARCH_ACCESS_DENIED' => 'CRM_DUPLICATE_SEARCH_ERROR_ACCESS_DENIED',
		'DUPLICATE_SEARCH_RULE_EMPTY' => 'CRM_DUPLICATE_SEARCH_ERROR_RULE_EMPTY',
		'DUPLICATE_SEARCH_RULE_LIMIT_EXCEEDED' => 'CRM_DUPLICATE_SEARCH_ERROR_RULE_LIMIT_EXCEEDED',
		'DUPLICATE_SEARCH_RULE_FIELD_UNKNOWN' => 'CRM_DUPLICATE_SEARCH_ERROR_RULE_FIELD_UNKNOWN',
		'DUPLICATE_SEARCH_STRICTNESS_NOT_ALLOWED' => 'CRM_DUPLICATE_SEARCH_ERROR_STRICTNESS_NOT_ALLOWED',
		'DUPLICATE_SEARCH_RUN_ALREADY_ACTIVE' => 'CRM_DUPLICATE_SEARCH_ERROR_RUN_ALREADY_ACTIVE',
		'DUPLICATE_SEARCH_QUEUE_BUSY' => 'CRM_DUPLICATE_SEARCH_ERROR_QUEUE_BUSY',
		'DUPLICATE_SEARCH_RUN_NOT_FOUND' => 'CRM_DUPLICATE_SEARCH_ERROR_RUN_NOT_FOUND',
		'DUPLICATE_SEARCH_RUN_ALREADY_FINISHED' => 'CRM_DUPLICATE_SEARCH_ERROR_RUN_ALREADY_FINISHED',
		'DUPLICATE_SEARCH_TEMPLATE_NOT_FOUND' => 'CRM_DUPLICATE_SEARCH_ERROR_TEMPLATE_NOT_FOUND',
		'DUPLICATE_SEARCH_ITEMS_LIMIT_EXCEEDED' => 'CRM_DUPLICATE_SEARCH_ERROR_ITEMS_LIMIT_EXCEEDED',
		'DUPLICATE_SEARCH_COMPARE_LIMIT_EXCEEDED' => 'CRM_DUPLICATE_SEARCH_ERROR_COMPARE_LIMIT_EXCEEDED',
		'DUPLICATE_SEARCH_RESULT_REFRESH_LIMIT_EXCEEDED' => 'CRM_DUPLICATE_SEARCH_ERROR_REFRESH_LIMIT_EXCEEDED',
		'INVALID_ARGUMENT' => 'CRM_DUPLICATE_SEARCH_ERROR_INVALID_ARGUMENT',
		'EXCLUSION_OPERATION_FAILED' => 'CRM_DUPLICATE_SEARCH_ERROR_EXCLUSION_OPERATION_FAILED',
		'EXCLUSION_CHANGED' => 'CRM_DUPLICATE_SEARCH_ERROR_EXCLUSION_CHANGED',
	];

	public function __construct(
		?Request $request = null,
		private readonly DuplicateSearchAccess $duplicateSearchAccess = new DuplicateSearchAccess(),
		private readonly SearchAccess $access = new SearchAccess(),
		private readonly RunQueue $queue = new RunQueue(),
		private readonly SearchRunRepository $runs = new SearchRunRepository(),
		private readonly SearchGroupRepository $groups = new SearchGroupRepository(),
		private readonly SearchTemplateRepository $templateRepository = new SearchTemplateRepository(),
		private readonly RunStateView $stateView = new RunStateView(),
		private readonly ResultReader $reader = new ResultReader(),
		private readonly ResultFreshener $freshener = new ResultFreshener(),
		private readonly GroupFieldsReader $groupFields = new GroupFieldsReader(),
		private readonly FieldCatalog $fields = new FieldCatalog(),
		private readonly TemplateService $templates = new TemplateService(),
		private readonly RuleMemory $ruleMemory = new RuleMemory(),
		private readonly SearchStorageSchemaInterface $schema = new SearchStorageSchema(),
		private readonly ExclusionReader $exclusions = new ExclusionReader(),
		private readonly ExclusionRestorer $exclusionRestorer = new ExclusionRestorer(),
	)
	{
		parent::__construct($request);
		Loc::loadMessages(__FILE__);
	}

	public function configureActions(): array
	{
		$writeFilters = [
			'prefilters' => [
				new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
				new ActionFilter\Csrf(),
			],
		];
		$exclusionFilters = [
			'prefilters' => [
				new ActionFilter\Authentication(),
				new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
				new ActionFilter\Csrf(),
			],
		];

		return [
			'startRun' => $writeFilters,
			'stopRun' => $writeFilters,
			'dismissItem' => $writeFilters,
			'refreshGroup' => $writeFilters,
			'saveTemplate' => $writeFilters,
			'deleteTemplate' => $writeFilters,
			'getExclusions' => $exclusionFilters,
			'getExclusionGridUrl' => $exclusionFilters,
			'getExclusionCount' => $exclusionFilters,
			'restoreExclusion' => $exclusionFilters,
			'getRunState' => [
				'prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
				],
			],
			'getResult' => [
				'prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
				],
			],
		];
	}

	public function getExclusionGridUrlAction(int $entityTypeId): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();
		if (!$this->guardExclusionEntityType($entityTypeId, $userId))
		{
			return null;
		}

		$url = Container::getInstance()->getRouter()->getDuplicateSearchExclusionsUrl($entityTypeId);

		return $url === null ? $this->refuse('EXCLUSION_OPERATION_FAILED') : ['url' => $url->getUri()];
	}

	protected function processBeforeAction(Action $action): bool
	{
		if (!parent::processBeforeAction($action))
		{
			return false;
		}

		if ($action->getName() === 'startRun')
		{
			$arguments = $action->getArguments();
			$autoMerge = $arguments['autoMerge'];
			$arguments['autoMerge'] = (is_scalar($autoMerge) || $autoMerge instanceof \Stringable)
				&& in_array(strtolower(trim((string)$autoMerge, " \t\n\r\v")), ['1', 'true', 'on', 'yes'], true);
			$action->setArguments($arguments);
		}

		return true;
	}

	protected function getActionResponse(Action $action)
	{
		if (!in_array($action->getName(), [
			'getExclusions', 'getExclusionGridUrl', 'getExclusionCount', 'restoreExclusion',
		], true))
		{
			return parent::getActionResponse($action);
		}

		try
		{
			return parent::getActionResponse($action);
		}
		catch (BinderArgumentException | \TypeError)
		{
			return $this->refuse('INVALID_ARGUMENT');
		}
	}

	/** API-01. @param int[] $entityIds */
	public function startRunAction(
		int $entityTypeId,
		string $gridId,
		array $rule,
		array $entityIds = [],
		bool $autoMerge = false,
	): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();

		if (!$this->guardEntityType($entityTypeId, $userId))
		{
			return null;
		}

		try
		{
			$searchRule = SearchRule::fromArray($rule);
		}
		catch (ArgumentException)
		{
			// An unparseable rule and an empty one are the same thing for the user.
			return $this->refuse('DUPLICATE_SEARCH_RULE_EMPTY');
		}

		if ($searchRule->exceedsConditionLimit())
		{
			return $this->refuse('DUPLICATE_SEARCH_RULE_LIMIT_EXCEEDED');
		}

		$applicability = $this->fields->checkRule($entityTypeId, $searchRule, $userId);
		if ($applicability->missingFieldIds !== [])
		{
			return $this->refuse('DUPLICATE_SEARCH_RULE_FIELD_UNKNOWN', ['missingFieldIds' => $applicability->missingFieldIds]);
		}

		$violation = $applicability->firstStrictnessViolation();
		if ($violation !== null)
		{
			return $this->refuse('DUPLICATE_SEARCH_STRICTNESS_NOT_ALLOWED', [
				'fieldId' => $violation->fieldId,
				'allowedStrictness' => $violation->allowedStrictness,
			]);
		}

		// Kept as soon as the rule is known to be usable, regardless of whether enqueue() itself
		// goes on to succeed: DUPLICATE_SEARCH_RUN_ALREADY_ACTIVE or DUPLICATE_SEARCH_QUEUE_BUSY
		// are about the queue, not about whether this was a reasonable rule to remember.
		$this->ruleMemory->remember($userId, $entityTypeId, $searchRule);

		$result = $this->queue->enqueue(
			$userId,
			$entityTypeId,
			$gridId,
			$searchRule,
			$entityIds ?: null,
			null,
			$autoMerge,
		);
		if (!$result->isSuccess())
		{
			return $this->refuseFromResult($result);
		}

		$runId = (int)$result->getData()['runId'];

		// The same builder as getRunState, cut to what startRun promises: one code path decides
		// what "state" means everywhere it appears on the wire.
		$full = $this->stateView->forRun($runId);

		return ['runId' => $runId, 'state' => $full['state'], 'totalItems' => $full['totalItems']];
	}

	/** API-02. */
	public function getRunStateAction(?int $runId = null, ?int $entityTypeId = null): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();

		if ($runId !== null)
		{
			$run = $this->runs->getById($runId);
			if ($run === null || (int)$run['USER_ID'] !== $userId)
			{
				// A run that never existed, someone else's run and a result the thirty-day
				// cleaner already removed are one and the same answer — the action must not hint
				// at what it does not show.
				return $this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');
			}

			if (!$this->guardEntityType((int)$run['ENTITY_TYPE_ID'], $userId))
			{
				return null;
			}
			if (!$this->guardRunFieldVisibility($run, $userId))
			{
				return null;
			}
			if (!$this->guardReadableRun($run))
			{
				return null;
			}

			return $this->stateView->forRun($runId);
		}

		if ($entityTypeId === null)
		{
			return $this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');
		}

		if (!$this->guardEntityType($entityTypeId, $userId))
		{
			return null;
		}

		$run = $this->runs->findActiveByUserAndType($userId, $entityTypeId)
			?? $this->runs->findLastByUserAndType($userId, $entityTypeId)
		;
		if ($run !== null && !$this->guardRunFieldVisibility($run, $userId))
		{
			return null;
		}
		if ($run !== null && !$this->hasRunStorage($run))
		{
			return ['runId' => null];
		}

		return $this->stateView->forCurrentRunOfType($userId, $entityTypeId);
	}

	/** API-03. */
	public function stopRunAction(int $runId): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();
		$run = $this->runs->getById($runId);
		if ($run === null || (int)$run['USER_ID'] !== $userId)
		{
			return $this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');
		}

		if (!$this->guardEntityType((int)$run['ENTITY_TYPE_ID'], $userId, requireFeature: false))
		{
			return null;
		}
		if (!$this->guardRunFieldVisibility($run, $userId))
		{
			return null;
		}
		if (!$this->guardReadableRun($run))
		{
			return null;
		}

		$result = $this->queue->requestStop($userId, $runId);
		if (!$result->isSuccess())
		{
			return $this->refuse($result->getErrors()[0]->getCode());
		}

		$full = $this->stateView->forRun($runId);

		// stopped means the agent never took the run and it was removed from the queue right
		// away; stopping means it is already running and will stop at the start of its next
		// pass — with a dead agent that wait is unbounded, so the two must stay distinguishable.
		return ['runId' => $runId, 'state' => $full['state']];
	}

	/** API-04 (read half). */
	public function getResultAction(
		int $runId,
		int $limit = self::RESULT_DEFAULT_LIMIT,
		int $afterGroupId = 0,
		int $afterGroupOrderId = 0,
	): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();

		$run = $this->runs->getById($runId);
		if ($run === null || (int)$run['USER_ID'] !== $userId)
		{
			return $this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');
		}

		if (!$this->guardEntityType((int)$run['ENTITY_TYPE_ID'], $userId))
		{
			return null;
		}
		if (!$this->guardRunFieldVisibility($run, $userId))
		{
			return null;
		}
		if (!$this->guardReadableRun($run))
		{
			return null;
		}

		$state = $this->stateView->forRun($runId);
		$data = $this->reader->read(
			$userId,
			$runId,
			min(max($limit, 1), self::RESULT_MAX_LIMIT),
			max($afterGroupId, 0),
			max($afterGroupOrderId, 0),
		);

		return [
			'runId' => $runId,
			'state' => $state['state'],
			'autoMerge' => ($run['AUTO_MERGE'] ?? 'N') === 'Y',
			'processedEntities' => $state['processedEntities'] ?? null,
			'totalEntities' => $state['totalEntities'],
			'resultIncomplete' => $state['resultIncomplete'],
			'incompleteBuckets' => $state['incompleteBuckets'],
			'skippedBuckets' => $state['skippedBuckets'],
		] + $data;
	}

	/** API-UNDO-LIST-01. */
	public function getExclusionsAction(
		int $entityTypeId,
		array $filter = [],
		string $sortBy = 'id',
		string $direction = 'asc',
		int $pageSize = 20,
		?array $cursor = null,
	): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();
		if (!$this->guardExclusionEntityType($entityTypeId, $userId))
		{
			return null;
		}

		try
		{
			$query = new ExclusionQuery($filter, $sortBy, $direction, $pageSize, $cursor);

			return $this->exclusions->read($userId, $entityTypeId, $query);
		}
		catch (\InvalidArgumentException)
		{
			return $this->refuse('INVALID_ARGUMENT');
		}
		catch (\Throwable)
		{
			return $this->refuse('EXCLUSION_OPERATION_FAILED');
		}
	}

	/** API-UNDO-COUNT-01. */
	public function getExclusionCountAction(int $entityTypeId, array $filter = []): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();
		if (!$this->guardExclusionEntityType($entityTypeId, $userId))
		{
			return null;
		}

		try
		{
			return ['count' => $this->exclusions->countEligible($userId, $entityTypeId, $filter)];
		}
		catch (\InvalidArgumentException)
		{
			return $this->refuse('INVALID_ARGUMENT');
		}
		catch (\Throwable)
		{
			return $this->refuse('EXCLUSION_OPERATION_FAILED');
		}
	}

	/** API-UNDO-RESTORE-01. */
	public function restoreExclusionAction(int $entityTypeId, int $entityId): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();
		if ($entityId <= 0)
		{
			return $this->refuse('INVALID_ARGUMENT');
		}
		if (!$this->guardExclusionEntityType($entityTypeId, $userId))
		{
			return null;
		}

		$result = $this->exclusionRestorer->restore($userId, $entityTypeId, $entityId);
		if (!$result->isSuccess())
		{
			$code = (string)$result->getErrors()[0]->getCode();
			$code = match ($code) {
				'INVALID_ARGUMENT', 'EXCLUSION_CHANGED', 'DUPLICATE_SEARCH_ACCESS_DENIED',
				'DUPLICATE_SEARCH_TYPE_UNKNOWN' => $code,
				default => 'EXCLUSION_OPERATION_FAILED',
			};

			return $this->refuse($code);
		}

		return ['success' => true];
	}

	/** API-EXCLUSION-01. */
	public function dismissItemAction(int $entityTypeId, int $runId, int $groupId, int $entityId): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();

		$run = $this->runs->getById($runId);
		if ($run === null || (int)$run['USER_ID'] !== $userId)
		{
			return $this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');
		}
		$runEntityTypeId = (int)$run['ENTITY_TYPE_ID'];
		if ($runEntityTypeId !== $entityTypeId)
		{
			return $this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');
		}

		if (!$this->guardEntityType($runEntityTypeId, $userId))
		{
			return null;
		}
		if (!$this->guardRunFieldVisibility($run, $userId) || !$this->guardReadableRun($run))
		{
			return null;
		}
		if (!$this->access->canWrite($userId, $runEntityTypeId, $entityId))
		{
			return $this->refuse('DUPLICATE_SEARCH_ACCESS_DENIED');
		}
		if ($this->runs->hasActiveByType($runEntityTypeId))
		{
			return $this->refuse('DUPLICATE_SEARCH_RUN_ALREADY_ACTIVE');
		}

		// A stale empty anchor is retryable, but an exclusion still needs a group record and a
		// member visible to this caller.
		if (
			$this->groups->isGroupStale($runId, $groupId) === null
			|| !$this->reader->hasVisibleGroupMember($runEntityTypeId, $userId, $runId, $groupId, $entityId)
		)
		{
			return $this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');
		}

		try
		{
			$totalGroups = $this->freshener->dismiss($userId, $runEntityTypeId, $runId, $groupId, $entityId);
		}
		catch (\Bitrix\Crm\V2\Internal\Service\Duplicate\DuplicateSearchRunAlreadyActiveException)
		{
			return $this->refuse('DUPLICATE_SEARCH_RUN_ALREADY_ACTIVE');
		}
		catch (\Throwable)
		{
			return $this->refuse('DUPLICATE_SEARCH_RESULT_REFRESH_FAILED');
		}

		return ['success' => true, 'totalGroups' => $totalGroups];
	}

	/** API-GROUP-REFRESH-01. */
	public function refreshGroupAction(int $runId, int $groupId): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();
		$run = $this->runs->getById($runId);
		if ($run === null || (int)$run['USER_ID'] !== $userId)
		{
			return $this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');
		}

		$entityTypeId = (int)$run['ENTITY_TYPE_ID'];
		if (!$this->guardEntityType($entityTypeId, $userId))
		{
			return null;
		}
		if (!$this->guardRunFieldVisibility($run, $userId) || !$this->guardReadableRun($run))
		{
			return null;
		}
		if ($this->runs->hasActiveByType($entityTypeId))
		{
			return $this->refuse('DUPLICATE_SEARCH_RUN_ALREADY_ACTIVE');
		}
		if ($this->groups->isGroupStale($runId, $groupId) !== true)
		{
			return $this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');
		}

		try
		{
			$totalGroups = $this->freshener->refreshGroup($runId, $groupId);
		}
		catch (ResultRefreshLimitExceededException)
		{
			return $this->refuse('DUPLICATE_SEARCH_RESULT_REFRESH_LIMIT_EXCEEDED');
		}
		catch (\Throwable)
		{
			return $this->refuse('DUPLICATE_SEARCH_RESULT_REFRESH_FAILED');
		}

		return ['success' => true, 'totalGroups' => $totalGroups];
	}

	/** API-06. */
	public function getGroupItemsAction(
		int $runId,
		int $groupId,
		int $afterEntityId = 0,
		int $limit = self::GROUP_ITEMS_DEFAULT_LIMIT,
	): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();

		$run = $this->runs->getById($runId);
		if ($run === null || (int)$run['USER_ID'] !== $userId)
		{
			return $this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');
		}

		$entityTypeId = (int)$run['ENTITY_TYPE_ID'];
		if (!$this->guardEntityType($entityTypeId, $userId))
		{
			return null;
		}
		if (!$this->guardRunFieldVisibility($run, $userId))
		{
			return null;
		}
		if (!$this->guardReadableRun($run))
		{
			return null;
		}

		// A stale empty anchor is still readable and retryable; only a missing record is unknown.
		if ($this->groups->isGroupStale($runId, $groupId) === null)
		{
			return $this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');
		}

		return $this->reader->readGroupItems(
			$userId,
			$entityTypeId,
			$runId,
			$groupId,
			max($afterEntityId, 0),
			min(max($limit, 1), self::GROUP_ITEMS_MAX_LIMIT),
		);
	}

	/**
	 * API-07. Deliberately separate from getGroupItems: the full field set of a record is heavy
	 * (a deal or a company carries dozens of fields), and loading it for every member on every
	 * open of the result screen would make that screen slow for no benefit — this is fetched only
	 * once the user picks specific records to compare.
	 *
	 * @param int[] $entityIds
	 */
	public function getGroupFieldsAction(int $runId, int $groupId, array $entityIds): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();

		$run = $this->runs->getById($runId);
		if ($run === null || (int)$run['USER_ID'] !== $userId)
		{
			return $this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');
		}

		$entityTypeId = (int)$run['ENTITY_TYPE_ID'];
		if (!$this->guardEntityType($entityTypeId, $userId))
		{
			return null;
		}
		if (!$this->guardRunFieldVisibility($run, $userId))
		{
			return null;
		}
		if (!$this->guardReadableRun($run))
		{
			return null;
		}

		if (count($entityIds) > self::GROUP_FIELDS_MAX_ENTITIES)
		{
			return $this->refuse('DUPLICATE_SEARCH_ITEMS_LIMIT_EXCEEDED', ['limit' => self::GROUP_FIELDS_MAX_ENTITIES]);
		}

		// Same convention as getGroupItems: a group id that never belonged to this run gets no
		// dedicated code, so the refusal cannot be used to probe which groups exist.
		if ($this->groups->countGroupItems($runId, $groupId) === 0)
		{
			return $this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');
		}

		try
		{
			$data = $this->groupFields->read($userId, $entityTypeId, $runId, $groupId, $entityIds);
		}
		catch (CompareLimitExceededException)
		{
			return $this->refuse('DUPLICATE_SEARCH_COMPARE_LIMIT_EXCEEDED');
		}
		if ($data === null)
		{
			// One or more requested records are not among the ones this group shows this user —
			// same refusal as an unknown group, and for the same reason: the answer must not reveal
			// a composition the caller was not shown.
			return $this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');
		}

		return $data;
	}

	/** API-05 (fields half). */
	public function getRuleFieldsAction(int $entityTypeId): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();

		if (!$this->guardEntityType($entityTypeId, $userId))
		{
			return null;
		}

		return [
			'fields' => $this->fields->getFields($entityTypeId, $userId),
			// A restored rule may retain unavailable field IDs for explicit repair in the editor.
			'rule' => $this->ruleMemory->resolve($userId, $entityTypeId),
		];
	}

	/** API-05 (explicit reset). Read the starter rule without consulting or changing saved memory. */
	public function getDefaultRuleAction(int $entityTypeId): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();

		if (!$this->guardEntityType($entityTypeId, $userId))
		{
			return null;
		}

		return ['rule' => $this->fields->getDefaultRule($entityTypeId, $userId)];
	}

	/** API-05 (templates half). */
	public function getTemplatesAction(int $entityTypeId): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();

		if (!$this->guardEntityType($entityTypeId, $userId))
		{
			return null;
		}

		return ['templates' => $this->templates->getList($userId, $entityTypeId)];
	}

	public function saveTemplateAction(int $entityTypeId, string $title, array $rule): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();

		if (!$this->guardEntityType($entityTypeId, $userId))
		{
			return null;
		}

		$result = $this->templates->save($userId, $entityTypeId, $title, $rule);
		if (!$result->isSuccess())
		{
			return $this->refuse($result->getErrors()[0]->getCode());
		}

		return ['templateId' => (int)$result->getData()['templateId']];
	}

	public function deleteTemplateAction(int $templateId): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();
		$template = $this->templateRepository->getById($templateId);
		if ($template === null || (int)$template['USER_ID'] !== $userId)
		{
			return $this->refuse('DUPLICATE_SEARCH_TEMPLATE_NOT_FOUND');
		}

		if (!$this->guardEntityType((int)$template['ENTITY_TYPE_ID'], $userId))
		{
			return null;
		}

		$result = $this->templates->delete($userId, $templateId);
		if (!$result->isSuccess())
		{
			return $this->refuse($result->getErrors()[0]->getCode());
		}

		return ['success' => true];
	}

	/**
	 * RunQueue reports an already-active run with the raw run row (RunQueue has no lang file of
	 * its own to shape it with); the controller reshapes it into the same form getRunState
	 * answers with before it reaches the client, as `customData.activeRun`.
	 */
	private function refuseFromResult(Result $result): null
	{
		$code = (string)$result->getErrors()[0]->getCode();
		$customData = [];

		if ($code === 'DUPLICATE_SEARCH_RUN_ALREADY_ACTIVE')
		{
			$activeRunRow = $result->getData()['activeRun'] ?? null;
			$userId = Container::getInstance()->getContext()->getUserId();
			if (is_array($activeRunRow) && $this->isRunFieldVisibilityAllowed($activeRunRow, $userId))
			{
				$customData['activeRun'] = $this->stateView->forRun((int)$activeRunRow['ID']);
			}
		}

		return $this->refuse($code, $customData);
	}

	private function guardEntityType(int $entityTypeId, int $userId, bool $requireFeature = true): bool
	{
		if (!$this->access->typeExists($entityTypeId))
		{
			$this->refuse('DUPLICATE_SEARCH_TYPE_UNKNOWN');

			return false;
		}

		if (!$this->access->isToolAvailable())
		{
			$this->refuse('DUPLICATE_SEARCH_RESTRICTED');

			return false;
		}

		if (!$this->access->canRead($userId, $entityTypeId))
		{
			$this->refuse('DUPLICATE_SEARCH_ACCESS_DENIED');

			return false;
		}

		if (\CCrmOwnerType::IsClient($entityTypeId))
		{
			$this->refuse('DUPLICATE_SEARCH_RESTRICTED');

			return false;
		}

		if ($requireFeature && !$this->duplicateSearchAccess->isAvailable($entityTypeId, $userId))
		{
			$this->refuse('DUPLICATE_SEARCH_RESTRICTED');

			return false;
		}

		return true;
	}

	private function guardExclusionEntityType(int $entityTypeId, int $userId): bool
	{
		if ($entityTypeId <= 0)
		{
			$this->refuse('INVALID_ARGUMENT');

			return false;
		}
		if (!$this->guardEntityType($entityTypeId, $userId))
		{
			return false;
		}
		if (!$this->schema->isTypeAvailable($entityTypeId))
		{
			$this->refuse('DUPLICATE_SEARCH_RESTRICTED');

			return false;
		}

		return true;
	}

	/** A run is no longer readable once any field in its rule becomes hidden from its owner. */
	private function guardRunFieldVisibility(array $run, int $userId): bool
	{
		if (!$this->isRunFieldVisibilityAllowed($run, $userId))
		{
			$this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');

			return false;
		}

		return true;
	}

	private function guardReadableRun(array $run): bool
	{
		if ($this->runs->isResultReadable($run) && $this->hasRunStorage($run))
		{
			return true;
		}

		$this->refuse('DUPLICATE_SEARCH_RUN_NOT_FOUND');

		return false;
	}

	private function hasRunStorage(array $run): bool
	{
		$typeId = (int)$run['ENTITY_TYPE_ID'];

		return $this->schema->isTypeAvailable($typeId) && $this->schema->exists($typeId);
	}

	private function isRunFieldVisibilityAllowed(array $run, int $userId): bool
	{
		try
		{
			$rule = SearchRule::fromJson((string)$run['RULE']);
		}
		catch (ArgumentException)
		{
			return false;
		}

		return !$this->fields->hasInaccessibleFields((int)$run['ENTITY_TYPE_ID'], $rule, $userId);
	}

	/**
	 * Every service in this delivery reports a bare code with an empty message — domain services
	 * carry no lang file of their own. The controller is the only class that loads
	 * CRM_DUPLICATE_SEARCH_ERROR_*, so it is the only place that can safely turn a code into
	 * text.
	 */
	private function refuse(string $code, array $customData = []): null
	{
		$this->addError(new Error(
			$this->errorMessage($code),
			$code,
			$customData === [] ? null : $customData,
		));

		return null;
	}

	/**
	 * A refusal always reaches the client with words. Both ways of losing a phrase — a code a
	 * service grew before this table did, and a phrase renamed out from under the table — used to
	 * end the same way: an empty string, which the interface showed as a blank error.
	 */
	private function errorMessage(string $code): string
	{
		$messageCode = self::ERROR_MESSAGES[$code] ?? '';
		$message = $messageCode === '' ? '' : (string)Loc::getMessage($messageCode);
		if ($code === 'DUPLICATE_SEARCH_RULE_LIMIT_EXCEEDED')
		{
			$message = str_replace('#LIMIT#', (string)SearchRule::MAX_CONDITIONS, $message);
		}

		return $message === '' ? (string)Loc::getMessage('CRM_DUPLICATE_SEARCH_ERROR_GENERIC') : $message;
	}
}
