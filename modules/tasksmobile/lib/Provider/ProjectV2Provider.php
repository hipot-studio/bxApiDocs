<?php

namespace Bitrix\TasksMobile\Provider;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Entity\Query;
use Bitrix\Main\Entity\Query\Join;
use Bitrix\Main\LoaderException;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\SystemException;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Mobile\Filter\SavedFilterStorage;
use Bitrix\Mobile\Provider\UserRepository;
use Bitrix\Socialnetwork\Collab\Internals\CollabOptionTable;
use Bitrix\Socialnetwork\Component\WorkgroupList;
use Bitrix\Socialnetwork\Helper\Workgroup\Access;
use Bitrix\Socialnetwork\V2\Public\Provider\ProjectProvider as SocialnetworkProjectProvider;
use Bitrix\Socialnetwork\V2\Feature;
use Bitrix\Socialnetwork\WorkgroupTable;
use Bitrix\Tasksmobile\Dto\ProjectListMetaDto;
use Bitrix\Tasks\Internals\Project\Provider as ProjectProvider;
use Bitrix\Tasksmobile\Dto\ProjectListItemDto;
use Bitrix\TasksMobile\Dto\ProjectV2RequestFilter;
use Bitrix\TasksMobile\Filter\ProjectFilterState;

final class ProjectV2Provider
{
	public const MODE_PROJECT = 'tasks_project';
	private const DEFAULT_LIMIT = 20;
	private const DEFAULT_OFFSET = 0;
	private const PRESET_EXTRANET = 'extranet';
	private const HAS_COLLABERS_ALIAS = 'HAS_COLLABERS_OPTION';
	private const HAS_COLLABERS_OPTION_NAME = 'HAS_COLLABERS';
	private const ORDER = [
		'IS_PINNED' => 'DESC',
		'ACTIVITY_DATE' => 'DESC',
		'ID' => 'DESC',
	];
	private const SELECT = [
		'ID',
		'OPENED',
		'CLOSED',
		'VISIBLE',
		'ACTIVITY_DATE',
		'IS_PINNED',
		'SCRUM_MASTER_ID',
	];
	/** Reserved filter key: the counter arrives as counterFilterId, not as a field value. */
	private const COUNTERS_FIELD = 'COUNTERS';

	private const COUNTER_MAP = [
		'expired' => 'EXPIRED',
		'new_comments' => 'NEW_COMMENTS',
		'project_expired' => 'PROJECT_EXPIRED',
		'project_new_comments' => 'PROJECT_NEW_COMMENTS',
		'sonettotalexpired' => 'EXPIRED',
		'sonettotalcomments' => 'NEW_COMMENTS',
	];

	public function __construct(
		private readonly int $userId,
		private readonly string $mode = self::MODE_PROJECT,
		private readonly ?PageNavigation $pageNavigation = null,
	)
	{
	}

	/**
	 * @throws SqlQueryException
	 * @throws ObjectPropertyException
	 * @throws ArgumentException
	 * @throws SystemException
	 * @throws LoaderException
	 */
	public function loadItems(ProjectV2RequestFilter $filter): array
	{
		$normalizedFilter = $this->normalizeFilter($filter);

		ProjectFilterState::rememberApplied($this->mode, $this->userId, $filter->presetId, $filter->tmpFields);

		$presetId = ProjectFilterState::resolvePresetId(
			$this->mode,
			$this->userId,
			$filter->presetId,
			$normalizedFilter,
		);

		$hasCollabersOnly = $this->shouldFilterByCollabers($presetId);
		if ($hasCollabersOnly)
		{
			$presetId = '';
		}

		$projects = $this->loadProjects(
			filter: $normalizedFilter,
			presetId: $presetId,
			hasCollabersOnly: $hasCollabersOnly,
		);

		return $this->buildResult($projects);
	}

	public function getSearchBarPresets(): array
	{
		return [
			'presets' => $this->getPresets(),
			'counters' => [],
		];
	}

	/**
	 * @throws SqlQueryException
	 * @throws ObjectPropertyException
	 * @throws ArgumentException
	 * @throws SystemException
	 * @throws LoaderException
	 */
	public function loadByIds(array $ids = []): array
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
		if (empty($ids))
		{
			return $this->getEmptyResult();
		}

		$projects = $this->loadProjects(
			filter: ['ID' => $ids],
			presetId: '',
			useNavigation: false,
		);

		return $this->buildResult($projects);
	}

	/**
	 * The counter the request asks for, whichever client asks. The preset client names it in
	 * `counterFilterId`; the unified drawer offers the counter as a row of its form, so its value
	 * arrives among the field values - and a row that cannot narrow anything is worse than no row.
	 *
	 * Neither source is trusted as it arrives: the value reaches the query builder, so only the
	 * counters this list knows are accepted.
	 */
	public static function resolveCounter(string $counterFilterId, array $tmpFields): ?string
	{
		$explicit = mb_strtolower(trim($counterFilterId));
		if (isset(self::COUNTER_MAP[$explicit]))
		{
			return self::COUNTER_MAP[$explicit];
		}

		$fieldValue = ($tmpFields[self::COUNTERS_FIELD] ?? null);
		if (!is_scalar($fieldValue))
		{
			return null;
		}

		$fieldValue = mb_strtolower(trim((string)$fieldValue));

		return (self::COUNTER_MAP[$fieldValue] ?? null);
	}

	private function normalizeFilter(ProjectV2RequestFilter $filter): array
	{
		// field values of the unified client are already grid keys, so they seed the filter;
		// the explicit search and counter parameters are layered on top of them. Values are
		// not whitelisted here: WorkgroupList\FilterManager builds the query from its own
		// field list, and the visibility clauses are added before it either way.
		//
		// A portal with the unified filter off has none of them: the flag and not the shape of the
		// request decides, see ProjectFilterState::resolveFieldValues()
		$fieldValues = ProjectFilterState::resolveFieldValues($filter->tmpFields);
		$normalizedFilter = $this->normalizeFieldValues($fieldValues);

		$search = trim($filter->searchString);
		if ($search !== '')
		{
			$normalizedFilter[SavedFilterStorage::SEARCH_FIELD] = $search;
		}

		$counter = self::resolveCounter($filter->counterFilterId, $fieldValues);
		if ($counter !== null)
		{
			$normalizedFilter[self::COUNTERS_FIELD] = $counter;
		}

		return $normalizedFilter;
	}

	/**
	 * Keeps only scalar and list values under non-empty string keys: the map arrives from the
	 * client, and a nested array under an unexpected key would reach the query builder as is.
	 *
	 * COUNTERS is reserved: the counter is a mechanism of its own, arrives as counterFilterId
	 * and is checked against COUNTER_MAP there. Accepting it here as a field value would let a
	 * client route the same parameter around that check.
	 */
	private function normalizeFieldValues(array $tmpFields): array
	{
		$values = [];

		foreach ($tmpFields as $code => $value)
		{
			if (!is_string($code) || $code === '' || $code === self::COUNTERS_FIELD)
			{
				continue;
			}

			if (is_array($value))
			{
				$list = array_values(array_filter($value, static fn ($item) => is_scalar($item)));
				if ($list !== [])
				{
					$values[$code] = $list;
				}

				continue;
			}

			if (is_scalar($value) && $value !== '')
			{
				$values[$code] = $value;
			}
		}

		return $values;
	}

	private function getPresets(): array
	{
		$provider = new ProjectProvider(
			$this->userId,
			$this->mode,
			$this->mode === WorkgroupList::MODE_TASKS_PROJECT
				&& class_exists(Feature::class)
				&& Feature::isNewProjectsOn(),
		);

		return $this->preparePresetsForOutput($provider->getPresets());
	}

	private function preparePresetsForOutput(array $presets, $defaultPresetKey = null): array
	{
		$presets = SavedFilterStorage::stripPseudoPresets($presets);

		if ($defaultPresetKey && isset($presets[$defaultPresetKey]))
		{
			$presets[$defaultPresetKey]['default'] = true;
		}

		return array_map(
			static fn($key) => [
				'id' => $key,
				'name' => $presets[$key]['name'],
				'fields' => ($presets[$key]['preparedFields'] ?? []),
				'default' => (bool)($presets[$key]['default'] ?? false),
			],
			array_keys($presets)
		);
	}

	/**
	 * @throws SqlQueryException
	 * @throws ObjectPropertyException
	 * @throws ArgumentException
	 * @throws SystemException
	 * @throws LoaderException
	 */
	private function loadProjects(
		array $filter,
		string $presetId,
		bool $useNavigation = true,
		bool $hasCollabersOnly = false,
	): array
	{
		$provider = new ProjectProvider(
			$this->userId,
			$this->mode,
			$this->mode === WorkgroupList::MODE_TASKS_PROJECT
				&& class_exists(Feature::class)
				&& Feature::isNewProjectsOn(),
		);

		$query = $provider->getPrimaryProjectsQuery(self::SELECT);
		$query = $provider->getQueryWithFilter($query, $filter, $presetId);
		if ($hasCollabersOnly)
		{
			$this->applyHasCollabersFilter($query);
		}

		$query->setOrder(self::ORDER);

		if ($useNavigation)
		{
			$query
				->setOffset($this->pageNavigation?->getOffset() ?? self::DEFAULT_OFFSET)
				->setLimit($this->pageNavigation?->getLimit() ?? self::DEFAULT_LIMIT)
			;
		}

		$projects = [];
		$result = $query->exec();
		while ($project = $result->fetch())
		{
			$projects[(int)$project['ID']] = $project;
		}

		if (empty($projects))
		{
			return [];
		}

		$projects = $provider->fillActions($projects);
		$projects = $provider->fillMembers($projects);
		$projects = $provider->fillCounters($projects);

		return $projects;
	}

	private function shouldFilterByCollabers(string $presetId): bool
	{
		return mb_strtolower(trim($presetId)) === self::PRESET_EXTRANET;
	}

	private function applyHasCollabersFilter(Query $query): void
	{
		$query->registerRuntimeField(
			new Reference(
				self::HAS_COLLABERS_ALIAS,
				CollabOptionTable::class,
				Join::on('this.ID', 'ref.COLLAB_ID')
					->where('ref.NAME', self::HAS_COLLABERS_OPTION_NAME)
					->where('ref.VALUE', 'Y'),
				['join_type' => 'INNER'],
			)
		);
	}

	private function buildResult(array $projects): array
	{
		if (empty($projects))
		{
			return $this->getEmptyResult();
		}

		return [
			'items' => $this->buildItems($projects),
			'groups' => $this->buildGroups($projects),
			'users' => $this->buildUsers($projects),
			'meta' => $this->buildMeta(false),
		];
	}

	private function buildItems(array $projects): array
	{
		$items = [];
		$hasCollabersMap = $this->getHasCollabersMap(array_keys($projects));

		foreach ($projects as $project)
		{
			$projectId = (int)$project['ID'];

			$items[] = new ProjectListItemDto(
				id: $projectId,
				activityDate: $this->resolveActivityDate($project['ACTIVITY_DATE'] ?? null),
				isPinned: ($project['IS_PINNED'] ?? 'N') === 'Y',
				opened: ($project['OPENED'] ?? 'N') === 'Y',
				closed: ($project['CLOSED'] ?? 'N') === 'Y',
				visible: ($project['VISIBLE'] ?? 'N') === 'Y',
				ownerId: $this->resolveOwnerId($project),
				moderatorIds: $this->resolveModeratorIds($project),
				memberIds: $this->resolveMemberIds($project),
				counter: $project['COUNTER'] ?? [],
				actions: $project['ACTIONS'] ?? [],
				hasCollabers: ($hasCollabersMap[$projectId] ?? false) === true,
			);
		}

		return $items;
	}

	private function buildGroups(array $projects): array
	{
		return GroupProvider::loadByIds(array_keys($projects));
	}

	private function getHasCollabersMap(array $projectIds): array
	{
		if (!class_exists(SocialnetworkProjectProvider::class))
		{
			return [];
		}

		return (new SocialnetworkProjectProvider())->ensureHasCollabersMap($projectIds);
	}

	private function buildUsers(array $projects): array
	{
		$userIds = [];

		foreach ($projects as $project)
		{
			$ownerId = $this->resolveOwnerId($project);
			if ($ownerId > 0)
			{
				$userIds[$ownerId] = $ownerId;
			}

			foreach ($this->resolveModeratorIds($project) as $moderatorId)
			{
				$userIds[$moderatorId] = $moderatorId;
			}

			foreach ($this->resolveMemberIds($project) as $memberId)
			{
				$userIds[$memberId] = $memberId;
			}
		}

		return empty($userIds)
			? []
			: UserRepository::getByIds(array_values($userIds));
	}

	private function resolveOwnerId(array $project): int
	{
		foreach (($project['MEMBERS']['HEADS'] ?? []) as $member)
		{
			if (($member['IS_OWNER'] ?? 'N') === 'Y')
			{
				return (int)($member['ID'] ?? 0);
			}
		}

		return 0;
	}

	private function resolveModeratorIds(array $project): array
	{
		$moderatorIds = [];

		foreach (($project['MEMBERS']['HEADS'] ?? []) as $member)
		{
			if (($member['IS_MODERATOR'] ?? 'N') === 'Y')
			{
				$userId = (int)($member['ID'] ?? 0);
				if ($userId > 0)
				{
					$moderatorIds[] = $userId;
				}
			}
		}

		return $moderatorIds;
	}

	private function resolveMemberIds(array $project): array
	{
		$memberIds = [];

		foreach (($project['MEMBERS']['MEMBERS'] ?? []) as $member)
		{
			if (($member['IS_ACCESS_REQUESTING'] ?? 'N') === 'Y')
			{
				continue;
			}

			$userId = (int)($member['ID'] ?? 0);
			if ($userId > 0)
			{
				$memberIds[] = $userId;
			}
		}

		return $memberIds;
	}

	private function resolveActivityDate(mixed $activityDate): ?int
	{
		if ($activityDate instanceof \DateTimeInterface)
		{
			return $activityDate->getTimestamp();
		}

		if (is_object($activityDate) && method_exists($activityDate, 'getTimestamp'))
		{
			return (int)$activityDate->getTimestamp();
		}

		if (is_numeric($activityDate))
		{
			return (int)$activityDate;
		}

		if (is_string($activityDate))
		{
			$timestamp = strtotime($activityDate);

			return ($timestamp === false ? null : $timestamp);
		}

		return null;
	}

	private function getEmptyResult(): array
	{
		return [
			'items' => [],
			'groups' => [],
			'users' => [],
			'meta' => $this->buildMeta($this->isPortalProjectsEmpty()),
		];
	}

	private function buildMeta(bool $isPortalProjectsEmpty): ProjectListMetaDto
	{
		return new ProjectListMetaDto(
			isPortalProjectsEmpty: $isPortalProjectsEmpty,
			canCreateProject: Access::canCreate(['userId' => $this->userId]),
		);
	}

	private function isPortalProjectsEmpty(): bool
	{
		$row = WorkgroupTable::getList([
			'select' => ['ID'],
			'filter' => [
				'=PROJECT' => 'Y',
			],
			'limit' => 1,
		])->fetch();

		return $row === false;
	}
}
