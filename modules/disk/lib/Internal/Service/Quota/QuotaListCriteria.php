<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Quota;

/**
 * Conditions the list of employees with a quota is narrowed by.
 *
 * Employees and departments are one condition: a row matches either of them. Different conditions
 * are all met at once.
 */
final readonly class QuotaListCriteria
{
	public const QUOTA_EXACT = 'exact';
	public const QUOTA_RANGE = 'range';
	public const QUOTA_MORE = 'more';
	public const QUOTA_LESS = 'less';

	public const FILL_WITHIN = 'within';
	public const FILL_REACHED = 'reached';
	public const FILL_EXCEEDED = 'exceeded';
	public const FILL_UNKNOWN = 'unknown';

	/** Statuses a filter can ask for: an unknown usage is no status of the filling. */
	public const FILTERABLE_FILL_STATUSES = [
		self::FILL_WITHIN,
		self::FILL_REACHED,
		self::FILL_EXCEEDED,
	];

	/**
	 * @param string|null $search Words to look the employee up by, full text.
	 * @param int[] $userIds Employees picked by name.
	 * @param list<array{id: int, includeNested: bool}> $departments Departments picked.
	 * @param array{op: string, fromBytes: int|null, toBytes: int|null}|null $quota Limit compared in bytes.
	 * @param string[] $fillStatuses Statuses of the filling, any of them.
	 */
	public function __construct(
		public ?string $search = null,
		public array $userIds = [],
		public array $departments = [],
		public ?array $quota = null,
		public array $fillStatuses = [],
	)
	{
	}

	public function withSearch(?string $search): self
	{
		return new self($search, $this->userIds, $this->departments, $this->quota, $this->fillStatuses);
	}

	public function hasEmployees(): bool
	{
		return $this->userIds !== [] || $this->departments !== [];
	}

	public function isEmpty(): bool
	{
		return trim((string)$this->search) === ''
			&& !$this->hasEmployees()
			&& $this->quota === null
			&& $this->fillStatuses === [];
	}
}
