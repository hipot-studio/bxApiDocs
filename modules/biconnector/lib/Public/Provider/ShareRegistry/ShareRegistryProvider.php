<?php

namespace Bitrix\BIConnector\Public\Provider\ShareRegistry;

use Bitrix\BIConnector\Access\Model\DashboardAccessItem;
use Bitrix\BIConnector\Access\Model\DashboardAclBatch;
use Bitrix\BIConnector\Internal\Model\SupersetDashboardShareBanTable;
use Bitrix\BIConnector\Internal\Model\SupersetDashboardShareTable;
use Bitrix\BIConnector\Internal\Services\Share\ShareStatusResolver;
use Bitrix\Main\Application;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;

/**
 * Public links of the whole portal for the registry. Statuses are computed on the fly,
 * working links go first, then the most recently opened ones.
 *
 * SQL cannot tell ACTIVE from NO_RIGHT, so a filter by only one of them reads the working links
 * in chunks of a fixed size and checks the author rights of each chunk in PHP.
 */
class ShareRegistryProvider
{
	private const ROW_SELECT = [
		'ID',
		'DASHBOARD_ID',
		'DASHBOARD_TITLE' => 'DASHBOARD.TITLE',
		'DASHBOARD_TYPE' => 'DASHBOARD.TYPE',
		'DASHBOARD_STATUS' => 'DASHBOARD.STATUS',
		'CREATED_BY_ID',
		'ACTIVE',
		'DATE_EXPIRE',
		'DATE_CREATE',
		'DATE_MODIFY',
		'DATE_LAST_OPENED',
		'DISABLED_BY_ID',
		'DATE_DISABLED',
		'EXTERNAL_FILTER_VALUES',
		'URL_PARAMETER_VALUES',
		'BAN_ID' => 'BAN.ID',
	];

	private const RIGHT_SELECT = [
		'ID',
		'DASHBOARD_ID',
		'DASHBOARD_TYPE' => 'DASHBOARD.TYPE',
		'DASHBOARD_STATUS' => 'DASHBOARD.STATUS',
		'CREATED_BY_ID',
	];

	private readonly ShareStatusResolver $statusResolver;

	private ?DateTime $now = null;

	/** @var array<string, int> Filter key => number of the working links of the filtered right status. */
	private array $checkedWorkingCountByFilter = [];

	/**
	 * @param int $scanChunkSize How many working links a filter by the author right reads and checks at once.
	 */
	public function __construct(
		?ShareStatusResolver $statusResolver = null,
		private readonly int $scanChunkSize = DashboardAclBatch::CHUNK_SIZE,
	)
	{
		$this->statusResolver = $statusResolver ?? new ShareStatusResolver();
	}

	/**
	 * @return array<array{
	 *     id: int,
	 *     dashboardId: int,
	 *     dashboardTitle: string,
	 *     dashboardType: string,
	 *     authorId: int,
	 *     status: string,
	 *     dateExpire: DateTime,
	 *     dateCreate: ?DateTime,
	 *     dateLastOpened: ?DateTime,
	 *     disabledById: ?int,
	 *     dateDisabled: ?DateTime,
	 *     externalFilterValues: ?string,
	 *     urlParameterValues: ?string,
	 *     isDashboardBanned: bool,
	 * }>
	 */
	public function getList(ShareRegistryFilter $filter, ?Pager $pager = null): array
	{
		$offset = $pager?->getOffset() ?? 0;
		$limit = $pager?->getLimit();
		$checkedStatus = $this->getRightCheckedStatus($filter);
		if ($checkedStatus === null)
		{
			$rows = $this->fetchSqlRows($filter, $offset, $limit);
			$this->preloadAuthorAccess(array_filter($rows, fn(array $row): bool => $this->isWorking($row)));

			return array_map(fn(array $row): array => $this->buildItem($row), $rows);
		}

		$items = array_map(
			fn(array $row): array => $this->buildItem($row, $checkedStatus),
			$this->fetchCheckedWorkingRows($filter, $checkedStatus, $offset, $limit),
		);
		if ($limit !== null && count($items) >= $limit)
		{
			return $items;
		}

		$workingCount = $this->checkedWorkingCountByFilter[$this->getFilterKey($filter)];
		$rows = $this->fetchSqlRows(
			$filter,
			max(0, $offset - $workingCount),
			$limit === null ? null : $limit - count($items),
		);
		foreach ($rows as $row)
		{
			$items[] = $this->buildItem($row);
		}

		return $items;
	}

	public function getCount(ShareRegistryFilter $filter): int
	{
		$condition = $this->buildCondition($filter, $this->getNow());
		$count = $condition === null ? 0 : (int)$this->createQuery()->where($condition)->queryCountTotal();

		$checkedStatus = $this->getRightCheckedStatus($filter);
		if ($checkedStatus !== null)
		{
			$count += $this->checkedWorkingCountByFilter[$this->getFilterKey($filter)]
				??= $this->countCheckedWorkingLinks($filter, $checkedStatus)
			;
		}

		return $count;
	}

	private function getNow(): DateTime
	{
		return $this->now ??= new DateTime();
	}

	private function createQuery(): Query
	{
		return SupersetDashboardShareTable::query()
			->registerRuntimeField(new Reference(
				'AUTHOR',
				UserTable::class,
				Join::on('this.CREATED_BY_ID', 'ref.ID'),
				['join_type' => Join::TYPE_LEFT],
			))
			->registerRuntimeField(new Reference(
				'BAN',
				SupersetDashboardShareBanTable::class,
				Join::on('this.DASHBOARD_ID', 'ref.DASHBOARD_ID'),
				['join_type' => Join::TYPE_LEFT],
			))
		;
	}

	/**
	 * Links whose status SQL tells: with a filter by only one of ACTIVE and NO_RIGHT
	 * the working links are left out, they are checked in PHP.
	 *
	 * @return ConditionTree|null Null when no such link can match.
	 */
	private function buildCondition(ShareRegistryFilter $filter, DateTime $now): ?ConditionTree
	{
		$condition = $this->buildBaseCondition($filter, $now);

		if (!empty($filter->statuses))
		{
			$statusCondition = $this->buildStatusCondition($filter, $now);
			if ($statusCondition === null)
			{
				return null;
			}

			$condition->where($statusCondition);
		}

		return $condition;
	}

	private function buildBaseCondition(ShareRegistryFilter $filter, DateTime $now): ConditionTree
	{
		$condition = Query::filter()->whereNotNull('DASHBOARD.ID');

		if (!empty($filter->authorIds))
		{
			$condition->whereIn('CREATED_BY_ID', $filter->authorIds);
		}

		if (!empty($filter->dashboardIds))
		{
			$condition->whereIn('DASHBOARD_ID', $filter->dashboardIds);
		}

		if (!empty($filter->disabledByIds))
		{
			// A link switched on again keeps its last disabler, but the registry shows no one for it.
			$condition
				->where('ACTIVE', 'N')
				->whereIn('DISABLED_BY_ID', $filter->disabledByIds)
			;
		}

		foreach ($filter->searchWords as $word)
		{
			$pattern = '%' . $this->escapeLike($word) . '%';
			$condition->where(
				Query::filter()
					->logic(ConditionTree::LOGIC_OR)
					->whereLike('DASHBOARD.TITLE', $pattern)
					->whereLike('AUTHOR.NAME', $pattern)
					->whereLike('AUTHOR.LAST_NAME', $pattern)
					// The name cell falls back to the login for authors without a name.
					->whereLike('AUTHOR.LOGIN', $pattern)
			);
		}

		if ($filter->notOpenedDays !== null)
		{
			$threshold = (clone $now)->add('-' . max(0, $filter->notOpenedDays) . ' days');
			$condition->where(
				Query::filter()
					->logic(ConditionTree::LOGIC_OR)
					->where('DATE_LAST_OPENED', '<', $threshold)
					->where(
						Query::filter()
							->whereNull('DATE_LAST_OPENED')
							->where('DATE_CREATE', '<', $threshold)
					)
			);
		}

		if ($filter->onlyBanned)
		{
			$condition->whereNotNull('BAN.ID');
		}

		return $condition;
	}

	private function escapeLike(string $value): string
	{
		return addcslashes($value, '\\%_');
	}

	private function buildStatusCondition(ShareRegistryFilter $filter, DateTime $now): ?ConditionTree
	{
		$statuses = array_flip($filter->statuses);
		$variants = [];

		if (isset($statuses[ShareStatusResolver::STATUS_DISABLED]))
		{
			$variants[] = Query::filter()->where('ACTIVE', 'N');
		}

		if (isset($statuses[ShareStatusResolver::STATUS_EXPIRED]))
		{
			$variants[] = Query::filter()
				->where('ACTIVE', 'Y')
				->where('DATE_EXPIRE', '<', $now)
			;
		}

		if (isset($statuses[ShareStatusResolver::STATUS_ACTIVE], $statuses[ShareStatusResolver::STATUS_NO_RIGHT]))
		{
			$variants[] = $this->getWorkingCondition($now);
		}

		if (empty($variants))
		{
			return null;
		}

		$condition = Query::filter()->logic(ConditionTree::LOGIC_OR);
		foreach ($variants as $variant)
		{
			$condition->where($variant);
		}

		return $condition;
	}

	private function getWorkingCondition(DateTime $now): ConditionTree
	{
		return Query::filter()
			->where('ACTIVE', 'Y')
			->where('DATE_EXPIRE', '>=', $now)
		;
	}

	private function getFilterKey(ShareRegistryFilter $filter): string
	{
		return serialize(get_object_vars($filter));
	}

	/**
	 * @return string|null ACTIVE or NO_RIGHT when the filter asks for only one of them.
	 */
	private function getRightCheckedStatus(ShareRegistryFilter $filter): ?string
	{
		$wantsActive = in_array(ShareStatusResolver::STATUS_ACTIVE, $filter->statuses, true);
		$wantsNoRight = in_array(ShareStatusResolver::STATUS_NO_RIGHT, $filter->statuses, true);
		if ($wantsActive === $wantsNoRight)
		{
			return null;
		}

		return $wantsActive ? ShareStatusResolver::STATUS_ACTIVE : ShareStatusResolver::STATUS_NO_RIGHT;
	}

	private function createWorkingQuery(ShareRegistryFilter $filter, array $select): Query
	{
		$now = $this->getNow();

		return $this->createQuery()
			->setSelect($select)
			->where($this->buildBaseCondition($filter, $now))
			->where($this->getWorkingCondition($now))
		;
	}

	private function addRegistryOrder(Query $query): Query
	{
		return $query
			->registerRuntimeField(new ExpressionField(
				'IS_WORKING',
				"CASE WHEN %s = 'Y' AND %s >= " . $this->toSqlDateTime($this->getNow()) . ' THEN 1 ELSE 0 END',
				['ACTIVE', 'DATE_EXPIRE'],
			))
			->registerRuntimeField(new ExpressionField(
				'IS_NEVER_OPENED',
				'CASE WHEN %s IS NULL THEN 1 ELSE 0 END',
				['DATE_LAST_OPENED'],
			))
			->setOrder([
				'IS_WORKING' => 'DESC',
				'IS_NEVER_OPENED' => 'ASC',
				'DATE_LAST_OPENED' => 'DESC',
				'ID' => 'DESC',
			])
		;
	}

	/**
	 * @return array[] Rows of the links whose status SQL tells, in the registry order.
	 */
	private function fetchSqlRows(ShareRegistryFilter $filter, int $offset, ?int $limit): array
	{
		$condition = $this->buildCondition($filter, $this->getNow());
		if ($condition === null)
		{
			return [];
		}

		$query = $this->addRegistryOrder($this->createQuery()->setSelect(self::ROW_SELECT)->where($condition));
		if ($limit !== null)
		{
			$query->setLimit($limit)->setOffset($offset);
		}

		return $query->fetchAll();
	}

	/**
	 * Reads the working links in the registry order chunk by chunk and stops as soon as the page is full.
	 *
	 * @return array[] Rows of the page among the working links of the status.
	 */
	private function fetchCheckedWorkingRows(
		ShareRegistryFilter $filter,
		string $status,
		int $offset,
		?int $limit,
	): array
	{
		$filterKey = $this->getFilterKey($filter);
		if ($offset >= ($this->checkedWorkingCountByFilter[$filterKey] ?? PHP_INT_MAX))
		{
			return [];
		}

		$rows = [];
		$matchedCount = 0;
		$chunkOffset = 0;
		do
		{
			$chunk = $this->addRegistryOrder($this->createWorkingQuery($filter, self::ROW_SELECT))
				->setLimit($this->scanChunkSize)
				->setOffset($chunkOffset)
				->fetchAll()
			;
			foreach ($this->filterByRightStatus($chunk, $status) as $row)
			{
				if ($matchedCount++ >= $offset)
				{
					$rows[] = $row;
				}
				if (count($rows) === $limit)
				{
					return $rows;
				}
			}
			$chunkOffset += $this->scanChunkSize;
		}
		while (count($chunk) === $this->scanChunkSize);

		$this->checkedWorkingCountByFilter[$filterKey] = $matchedCount;

		return $rows;
	}

	private function countCheckedWorkingLinks(ShareRegistryFilter $filter, string $status): int
	{
		$count = 0;
		$lastId = 0;
		do
		{
			$chunk = $this->createWorkingQuery($filter, self::RIGHT_SELECT)
				->where('ID', '>', $lastId)
				->setOrder(['ID' => 'ASC'])
				->setLimit($this->scanChunkSize)
				->fetchAll()
			;
			$count += count($this->filterByRightStatus($chunk, $status));
			$lastId = (int)($chunk[count($chunk) - 1]['ID'] ?? $lastId);
		}
		while (count($chunk) === $this->scanChunkSize);

		return $count;
	}

	/**
	 * @param array[] $rows Working links.
	 * @return array[] The links whose author rights give the status, ACTIVE or NO_RIGHT.
	 */
	private function filterByRightStatus(array $rows, string $status): array
	{
		$this->preloadAuthorAccess($rows);

		return array_values(array_filter(
			$rows,
			fn(array $row): bool => $this->getWorkingStatus($row) === $status,
		));
	}

	private function getWorkingStatus(array $row): string
	{
		$authorId = (int)$row['CREATED_BY_ID'];

		return $this->statusResolver->canAuthorOpen($authorId, $this->buildDashboardAccessItem($row))
			? ShareStatusResolver::STATUS_ACTIVE
			: ShareStatusResolver::STATUS_NO_RIGHT
		;
	}

	private function isWorking(array $row): bool
	{
		return $row['ACTIVE'] === 'Y' && $row['DATE_EXPIRE']->getTimestamp() >= time();
	}

	private function preloadAuthorAccess(array $rows): void
	{
		$this->statusResolver->forgetDashboardAccess();

		$dashboardsByAuthor = [];
		foreach ($rows as $row)
		{
			$dashboard = $this->buildDashboardAccessItem($row);
			if ($dashboard !== null)
			{
				$dashboardsByAuthor[(int)$row['CREATED_BY_ID']][] = $dashboard;
			}
		}

		$this->statusResolver->preloadAuthorAccess($dashboardsByAuthor);
	}

	private function buildDashboardAccessItem(array $row): ?DashboardAccessItem
	{
		if ($row['DASHBOARD_STATUS'] === null)
		{
			return null;
		}

		return DashboardAccessItem::createFromArray([
			'ID' => (int)$row['DASHBOARD_ID'],
			'TYPE' => $row['DASHBOARD_TYPE'],
			'STATUS' => $row['DASHBOARD_STATUS'],
		]);
	}

	/**
	 * @param string|null $status Status already known from the author rights; null to resolve it.
	 */
	private function buildItem(array $row, ?string $status = null): array
	{
		$isActive = $row['ACTIVE'] === 'Y';
		$authorId = (int)$row['CREATED_BY_ID'];
		$disabledById = $row['DISABLED_BY_ID'] === null ? null : (int)$row['DISABLED_BY_ID'];
		$isDashboardBanned = $row['BAN_ID'] !== null;

		return [
			'id' => (int)$row['ID'],
			'dashboardId' => (int)$row['DASHBOARD_ID'],
			'dashboardTitle' => (string)$row['DASHBOARD_TITLE'],
			'dashboardType' => (string)$row['DASHBOARD_TYPE'],
			'authorId' => $authorId,
			'status' => $status ?? $this->statusResolver->resolve(
				$isActive,
				$authorId,
				$row['DATE_EXPIRE'],
				$this->buildDashboardAccessItem($row),
			),
			'dateExpire' => $row['DATE_EXPIRE'],
			'dateCreate' => $row['DATE_CREATE'],
			'dateLastOpened' => $row['DATE_LAST_OPENED'],
			'disabledById' => $isActive ? null : $disabledById,
			'dateDisabled' => $isActive ? null : ($row['DATE_DISABLED'] ?? $row['DATE_MODIFY']),
			'externalFilterValues' => $row['EXTERNAL_FILTER_VALUES'],
			'urlParameterValues' => $row['URL_PARAMETER_VALUES'],
			'isDashboardBanned' => $isDashboardBanned,
		];
	}

	private function toSqlDateTime(DateTime $value): string
	{
		return Application::getConnection()->getSqlHelper()->convertToDbDateTime($value);
	}
}
