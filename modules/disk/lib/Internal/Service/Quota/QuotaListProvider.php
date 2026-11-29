<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Quota;

use Bitrix\Disk\Internal\Enum\UsageStatus;
use Bitrix\Disk\Internal\Interface\DepartmentDirectoryInterface;
use Bitrix\Disk\Internal\Model\UserQuotaTable;
use Bitrix\Disk\Ui\Avatar;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Filter;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Search\Content;
use Bitrix\Main\UserIndexTable;
use Bitrix\Main\UserTable;

/**
 * Reads the employees who have a personal quota assigned - a page of them, or one of them.
 *
 * A page costs the count of the employees found, one query for the rows themselves and one batch
 * read of the departments of those rows, whatever the length of the list: the used size comes off
 * the stored counter and is aggregated nowhere here, and every condition of the filter is a part of
 * the same query. The quota row of an employee who left the portal is kept, and the list simply
 * passes them by - the row waits for them to be activated again.
 */
class QuotaListProvider
{
	public const SORT_QUOTA = 'quota';
	public const SORT_USED = 'used';
	public const SORT_USAGE = 'usage';

	public const ORDER_ASC = 'asc';
	public const ORDER_DESC = 'desc';

	private const USER_RELATION = 'USER';
	private const USER_INDEX_RELATION = 'USER_INDEX';

	private const USAGE_UNKNOWN_FIELD = 'USAGE_IS_UNKNOWN';
	private const KNOWN_USED_SIZE_FIELD = 'KNOWN_USED_SIZE';
	private const USAGE_RATIO_FIELD = 'USAGE_RATIO';

	/** What every sortable name of the contract stands for; a name outside this list reaches no sql. */
	private const SORT_KEYS = [
		self::SORT_QUOTA => 'QUOTA_SIZE',
		self::SORT_USED => self::KNOWN_USED_SIZE_FIELD,
		self::SORT_USAGE => self::USAGE_RATIO_FIELD,
	];

	private readonly DepartmentDirectoryInterface $departmentDirectory;

	public function __construct(?DepartmentDirectoryInterface $departmentDirectory = null)
	{
		$this->departmentDirectory = $departmentDirectory
			?? ServiceLocator::getInstance()->get(DepartmentDirectoryInterface::class)
		;
	}

	public static function isSortSupported(string $sort): bool
	{
		return isset(self::SORT_KEYS[$sort]);
	}

	public static function isOrderSupported(string $order): bool
	{
		return $order === self::ORDER_ASC || $order === self::ORDER_DESC;
	}

	/**
	 * Employees with a quota, a page of them, with the last known state of their storage.
	 *
	 * The number of employees found is counted first, and a page that begins past it is answered
	 * with no rows rather than read: the last page of the outcome stays reachable however deep it
	 * lies, and a page beyond it costs no walk through the join.
	 *
	 * @param int $offset First row of the page.
	 * @param int $limit Size of the page.
	 * @param QuotaListCriteria|null $criteria Conditions the employees are narrowed by, null for none.
	 * @param string|null $sort Column the rows are ordered by, null for the order by default.
	 * @param string|null $order Direction of that column, ascending unless it says otherwise.
	 * @return array{items: array[], total: int} Rows of the page and the number of employees found.
	 */
	public function getPage(
		int $offset,
		int $limit,
		?QuotaListCriteria $criteria = null,
		?string $sort = null,
		?string $order = null,
	): array
	{
		// the members of the departments are one subquery, resolved once for the count and the page
		$departmentMembers = $this->buildDepartmentMemberQuery($criteria);

		$total = (int)$this->buildQuery($criteria, $departmentMembers)->queryCountTotal();
		if ($offset >= $total)
		{
			return ['items' => [], 'total' => $total];
		}

		$query = $this->buildQuery($criteria, $departmentMembers);
		$this->applyOrder($query, $sort, $order);
		$query->setOffset($offset);
		$query->setLimit($limit);

		$rows = $query->exec()->fetchAll();

		return [
			'items' => $this->buildItems($rows),
			'total' => $total,
		];
	}

	/**
	 * The row of one employee, assembled exactly as the page assembles it.
	 *
	 * Answers with null where the list shows no such employee: the limit of somebody the section
	 * does not manage is stored all the same, and there is simply no row of the list to answer with.
	 *
	 * @param int $userId Employee the row belongs to.
	 * @return array|null
	 */
	public function getItem(int $userId): ?array
	{
		$query = $this->buildQuery(null);
		$query->where('USER_ID', $userId);
		$query->setLimit(1);

		$row = $query->exec()->fetch();
		if (!is_array($row))
		{
			return null;
		}

		return $this->buildItems([$row])[0];
	}

	/**
	 * @param array[] $rows Rows of the query of the list.
	 * @return array[]
	 */
	private function buildItems(array $rows): array
	{
		if ($rows === [])
		{
			return [];
		}

		Avatar::preload(array_column($rows, 'USER_PERSONAL_PHOTO'));

		$userIds = array_map(static fn(array $row): int => (int)$row['USER_ID'], $rows);
		$departments = $this->departmentDirectory->findDepartmentsByUserIds($userIds);

		return array_map(
			fn(array $row): array => $this->buildItem($row, $departments[(int)$row['USER_ID']] ?? []),
			$rows,
		);
	}

	private function buildQuery(?QuotaListCriteria $criteria, ?Query $departmentMembers = null): Query
	{
		$query = UserQuotaTable::query();
		$query->registerRuntimeField(new Reference(
			self::USER_RELATION,
			UserTable::class,
			Join::on('this.USER_ID', 'ref.ID'),
			['join_type' => 'INNER'],
		));
		$query->setSelect([
			'USER_ID',
			'QUOTA_SIZE',
			'USED_SIZE',
			'USED_SIZE_STATUS',
			'USER_NAME' => self::USER_RELATION . '.NAME',
			'USER_SECOND_NAME' => self::USER_RELATION . '.SECOND_NAME',
			'USER_LAST_NAME' => self::USER_RELATION . '.LAST_NAME',
			'USER_LOGIN' => self::USER_RELATION . '.LOGIN',
			'USER_EMAIL' => self::USER_RELATION . '.EMAIL',
			'USER_PERSONAL_PHOTO' => self::USER_RELATION . '.PERSONAL_PHOTO',
			// the table of users is joined for the name anyway, so the position costs no query
			'USER_WORK_POSITION' => self::USER_RELATION . '.WORK_POSITION',
		]);

		// Dismissal is deactivation, and a service account is nobody to assign a limit to.
		$query->where(self::USER_RELATION . '.ACTIVE', 'Y');
		$query->where(self::USER_RELATION . '.REAL_USER', 'expr', true);

		$this->applySearch($query, $criteria?->search);

		if ($criteria !== null)
		{
			$this->applyEmployees($query, $criteria, $departmentMembers);
			$this->applyQuota($query, $criteria->quota);
			$this->applyFillStatuses($query, $criteria->fillStatuses);
		}

		return $query;
	}

	/**
	 * A department the structure does not know, or a structure that is gone, matches nobody: the
	 * filter asked for its members, and widening it to everybody would answer another question.
	 */
	private function buildDepartmentMemberQuery(?QuotaListCriteria $criteria): ?Query
	{
		if ($criteria === null || $criteria->departments === [])
		{
			return null;
		}

		return $this->departmentDirectory->buildMemberIdQuery($criteria->departments);
	}

	/**
	 * Employees picked by name and members of the departments picked are one condition: a row is
	 * taken if it is either of them, and a quota row is one per employee, so nobody comes twice.
	 */
	private function applyEmployees(Query $query, QuotaListCriteria $criteria, ?Query $departmentMembers): void
	{
		if (!$criteria->hasEmployees())
		{
			return;
		}

		$employees = Query::filter()->logic('or');
		if ($criteria->userIds !== [])
		{
			$employees->whereIn('USER_ID', $criteria->userIds);
		}
		if ($departmentMembers !== null)
		{
			$employees->whereIn('USER_ID', $departmentMembers);
		}

		if (!$employees->hasConditions())
		{
			$query->whereExpr('1 = 0', []);

			return;
		}

		$query->where($employees);
	}

	/**
	 * Compared the way NumberType reads the operators: a range takes its bounds in, more and less
	 * leave the value itself out.
	 *
	 * The bound is put into the sql as a number of its own rather than as a value of the field: the
	 * field converts a value to a 32-bit integer, and every limit from two gigabytes up would be cut.
	 *
	 * @param array{op: string, fromBytes: int|null, toBytes: int|null}|null $quota
	 */
	private function applyQuota(Query $query, ?array $quota): void
	{
		if ($quota === null)
		{
			return;
		}

		$from = $quota['fromBytes'];
		$to = $quota['toBytes'];

		$bounds = match ($quota['op'])
		{
			QuotaListCriteria::QUOTA_EXACT => [['=', $from ?? $to]],
			QuotaListCriteria::QUOTA_RANGE => [['>=', $from], ['<=', $to]],
			QuotaListCriteria::QUOTA_MORE => [['>', $from]],
			QuotaListCriteria::QUOTA_LESS => [['<', $to]],
			default => [],
		};

		foreach ($bounds as [$operator, $bytes])
		{
			if ($bytes !== null)
			{
				$query->whereExpr('%s ' . $operator . ' ' . (int)$bytes, ['QUOTA_SIZE']);
			}
		}
	}

	/**
	 * The filling is judged by the bytes, not by the rounded percent the row shows, and a usage
	 * nobody knows belongs to no status at all (AC-026).
	 *
	 * @param string[] $statuses
	 */
	private function applyFillStatuses(Query $query, array $statuses): void
	{
		$operators = [
			QuotaListCriteria::FILL_WITHIN => '<',
			QuotaListCriteria::FILL_REACHED => '=',
			QuotaListCriteria::FILL_EXCEEDED => '>',
		];

		$filling = Query::filter()->logic('or');
		foreach ($statuses as $status)
		{
			if (isset($operators[$status]))
			{
				$filling->whereColumn('USED_SIZE', $operators[$status], 'QUOTA_SIZE');
			}
		}

		if (!$filling->hasConditions())
		{
			return;
		}

		$query->whereNotNull('USED_SIZE');
		$query->where('USED_SIZE_STATUS', '!=', UsageStatus::Calculating->value);
		$query->where($filling);
	}

	/**
	 * Turns the sorting of the contract into an order the database does over the whole outcome.
	 *
	 * The name that arrives is matched against the closed list of the contract and never reaches the
	 * sql; an unknown one is refused by the action before it gets here. The employee closes every
	 * order: rows equal in the sorted column would drift between neighbouring pages otherwise, and a
	 * portal where everybody was given the same limit is exactly such a case.
	 */
	private function applyOrder(Query $query, ?string $sort, ?string $order): void
	{
		if ($sort === null || !self::isSortSupported($sort))
		{
			$query->setOrder(['USER_ID' => 'ASC']);

			return;
		}

		$rules = [];

		if (in_array($sort, [self::SORT_USED, self::SORT_USAGE], true))
		{
			// what has never been counted is no size at all, so it stands last either way round (AC-069)
			$this->registerUsageFields($query);
			$rules[self::USAGE_UNKNOWN_FIELD] = 'ASC';
		}

		$rules[self::SORT_KEYS[$sort]] = $order === self::ORDER_DESC ? 'DESC' : 'ASC';
		$rules['USER_ID'] = 'ASC';

		$query->setOrder($rules);
	}

	/**
	 * The keys the order of the usage is built of.
	 *
	 * The ratio is counted in real numbers on purpose: postgresql truncates the division of two
	 * integers, and everybody filled below the brim would share one key. Dividing by zero cannot
	 * happen - a quota is a gigabyte at the least, {@see \Bitrix\Disk\Public\Command\Quota\SetUserQuotaCommand}.
	 *
	 * An unknown usage is not a zero: which group a row lands in is decided by USAGE_IS_UNKNOWN
	 * alone, and the sizes are only made free of nulls so that the rows of one group keep the same
	 * order on both databases.
	 */
	private function registerUsageFields(Query $query): void
	{
		$calculating = Application::getConnection()
			->getSqlHelper()
			->convertToDbString(UsageStatus::Calculating->value)
		;

		$query->registerRuntimeField(new ExpressionField(
			self::USAGE_UNKNOWN_FIELD,
			"CASE WHEN %s IS NULL OR %s = {$calculating} THEN 1 ELSE 0 END",
			['USED_SIZE', 'USED_SIZE_STATUS'],
		));
		$query->registerRuntimeField(new ExpressionField(
			self::KNOWN_USED_SIZE_FIELD,
			'COALESCE(%s, 0)',
			['USED_SIZE'],
		));
		$query->registerRuntimeField(new ExpressionField(
			self::USAGE_RATIO_FIELD,
			'COALESCE(%s, 0) * 1.0 / %s',
			['USED_SIZE', 'QUOTA_SIZE'],
		));
	}

	/**
	 * Looks the employee up in the full text index of users instead of the name the administrator
	 * sees: that name is assembled in php by the name template of the portal and exists in no column.
	 *
	 * The administrative half of the index is read, the one that covers the login and the mail beside
	 * the name, {@see \Bitrix\Main\UserTable::generateSearchAdminContent()}. The section belongs to a
	 * full administrator of the portal, who is shown those very fields in the list of employees.
	 *
	 * Words shorter than the smallest token of the index are left out of the query: the index keeps
	 * none of them, and the words of a search are asked for together, so one of those would answer
	 * for nobody at all - a mail ending in a two letter domain, or a name like "Ян Иванов". A search
	 * made of such words alone is nothing the index can be asked about, and answers with nobody.
	 */
	private function applySearch(Query $query, ?string $search): void
	{
		$token = Content::prepareStringToken(trim((string)$search));
		if ($token === '')
		{
			return;
		}

		$match = Filter\Helper::matchAgainstWildcard($token, '*');
		if ($match === '')
		{
			$query->whereExpr('1 = 0', []);

			return;
		}

		$query->registerRuntimeField(new Reference(
			self::USER_INDEX_RELATION,
			UserIndexTable::class,
			Join::on('this.USER_ID', 'ref.USER_ID'),
			['join_type' => 'INNER'],
		));
		$query->whereMatch(self::USER_INDEX_RELATION . '.SEARCH_ADMIN_CONTENT', $match);
	}

	/**
	 * @param list<array{id: int, name: string}> $departments Departments the employee belongs to.
	 */
	private function buildItem(array $row, array $departments): array
	{
		$quotaSize = (int)$row['QUOTA_SIZE'];
		$usedSize = $row['USED_SIZE'] === null ? null : (int)$row['USED_SIZE'];
		$status = UsageStatus::tryFrom((string)$row['USED_SIZE_STATUS']) ?? UsageStatus::Stale;

		return [
			'userId' => (int)$row['USER_ID'],
			'userName' => $this->formatName($row),
			'userPosition' => $this->formatPosition($row),
			'userAvatar' => Avatar::getSrc((int)$row['USER_PERSONAL_PHOTO']) ?: null,
			'quotaSize' => $quotaSize,
			'usedSize' => $usedSize,
			'usageStatus' => $status->value,
			'usagePercent' => $this->calculateUsagePercent($usedSize, $quotaSize, $status),
			'isOverLimit' => $usedSize !== null && $usedSize > $quotaSize,
			'departments' => $departments,
			'fillStatus' => $this->resolveFillStatus($usedSize, $quotaSize, $status),
		];
	}

	/**
	 * The same judgement the filter makes in the query, {@see self::applyFillStatuses()}.
	 */
	private function resolveFillStatus(?int $usedSize, int $quotaSize, UsageStatus $status): string
	{
		if ($usedSize === null || $status === UsageStatus::Calculating)
		{
			return QuotaListCriteria::FILL_UNKNOWN;
		}

		return match ($usedSize <=> $quotaSize)
		{
			-1 => QuotaListCriteria::FILL_WITHIN,
			0 => QuotaListCriteria::FILL_REACHED,
			default => QuotaListCriteria::FILL_EXCEEDED,
		};
	}

	/**
	 * A position nobody filled in and a position filled in with nothing are one and the same for the
	 * list: telling them apart would give the row a second line with nothing on it.
	 */
	private function formatPosition(array $row): ?string
	{
		$position = trim((string)$row['USER_WORK_POSITION']);

		return $position === '' ? null : $position;
	}

	private function formatName(array $row): string
	{
		return (string)\CUser::formatName(\CSite::getNameFormat(), [
			'NAME' => $row['USER_NAME'],
			'LAST_NAME' => $row['USER_LAST_NAME'],
			'SECOND_NAME' => $row['USER_SECOND_NAME'],
			'EMAIL' => $row['USER_EMAIL'],
			'ID' => $row['USER_ID'],
			'LOGIN' => $row['USER_LOGIN'],
		], true, false);
	}

	/**
	 * Rounds down: the interface reads a hundred as a quota fully taken, and rounding to the nearest
	 * would report that of 19.996 gigabytes out of 20. A size still being recalculated is no percent
	 * at all - the row shows the recalculation instead.
	 */
	private function calculateUsagePercent(?int $usedSize, int $quotaSize, UsageStatus $status): ?int
	{
		if ($usedSize === null || $status === UsageStatus::Calculating || $quotaSize <= 0)
		{
			return null;
		}

		return (int)floor($usedSize * 100 / $quotaSize);
	}
}
