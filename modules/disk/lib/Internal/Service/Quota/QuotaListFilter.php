<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Quota;

use Bitrix\Disk\Internal\Interface\DepartmentDirectoryInterface;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UI\Filter\NumberType;
use Bitrix\Main\Web\Json;

/**
 * Fields of the filter of the limits list and the reading of what the administrator set in them.
 *
 * The values come from the options of main.ui.filter, a saved preset rather than a request: a value
 * the list does not understand is dropped instead of being refused.
 */
class QuotaListFilter
{
	public const FILTER_ID = 'disk_restrictions_quota_filter';

	public const FIELD_EMPLOYEE = 'EMPLOYEE';
	public const FIELD_QUOTA = 'QUOTA_GB';
	public const FIELD_FILL_STATUS = 'FILL_STATUS';

	private const FIELD_FIND = 'FIND';

	private const ENTITY_USER = 'user';
	private const ENTITY_DEPARTMENT = 'department';

	/** The department selector marks the department taken without its subdepartments by this suffix. */
	private const FLAT_DEPARTMENT_SUFFIX = ':F';

	private const GIGABYTE = 1073741824;

	public function __construct(
		private readonly DepartmentDirectoryInterface $departmentDirectory,
	)
	{
	}

	/**
	 * @return array[] Fields in the form the FILTER parameter of main.ui.filter takes.
	 */
	public function getFields(): array
	{
		$entities = [
			[
				'id' => self::ENTITY_USER,
				'options' => [
					'inviteEmployeeLink' => false,
				],
			],
		];
		if ($this->departmentDirectory->isAvailable())
		{
			$entities[] = [
				'id' => self::ENTITY_DEPARTMENT,
				'options' => [
					'selectMode' => 'usersAndDepartments',
					'allowFlatDepartments' => true,
				],
			];
		}

		$fillStatusItems = [];
		foreach (QuotaListCriteria::FILTERABLE_FILL_STATUSES as $status)
		{
			$fillStatusItems[$status] = Loc::getMessage('DISK_QUOTA_LIST_FILTER_FILL_' . strtoupper($status));
		}

		return [
			[
				'id' => self::FIELD_EMPLOYEE,
				'name' => Loc::getMessage('DISK_QUOTA_LIST_FILTER_FIELD_EMPLOYEE'),
				'type' => 'entity_selector',
				'default' => true,
				'params' => [
					'multiple' => 'Y',
					'addEntityIdToResult' => 'Y',
					'dialogOptions' => [
						'context' => 'DISK_RESTRICTIONS_QUOTA_FILTER',
						'entities' => $entities,
					],
				],
			],
			[
				'id' => self::FIELD_QUOTA,
				'name' => Loc::getMessage('DISK_QUOTA_LIST_FILTER_FIELD_QUOTA'),
				'type' => 'number',
				'default' => true,
			],
			[
				'id' => self::FIELD_FILL_STATUS,
				'name' => Loc::getMessage('DISK_QUOTA_LIST_FILTER_FIELD_FILL_STATUS'),
				'type' => 'list',
				'default' => true,
				'params' => [
					'multiple' => 'Y',
				],
				'items' => $fillStatusItems,
			],
		];
	}

	/**
	 * @param array $raw Values of the filter as {@see \Bitrix\Main\UI\Filter\Options::getFilter()} gives them.
	 */
	public function fromOptions(array $raw): QuotaListCriteria
	{
		$search = is_string($raw[self::FIELD_FIND] ?? null) ? trim($raw[self::FIELD_FIND]) : '';
		[$userIds, $departments] = $this->readEmployees($raw[self::FIELD_EMPLOYEE] ?? null);

		return new QuotaListCriteria(
			search: $search === '' ? null : $search,
			userIds: $userIds,
			departments: $departments,
			quota: $this->readQuota($raw),
			fillStatuses: $this->readFillStatuses($raw[self::FIELD_FILL_STATUS] ?? null),
		);
	}

	/**
	 * @return array{0: int[], 1: list<array{id: int, includeNested: bool}>}
	 */
	private function readEmployees(mixed $value): array
	{
		$userIds = [];
		$departments = [];
		$departmentsAvailable = null;

		foreach ($this->toList($value) as $item)
		{
			[$entityId, $id] = $this->decodeEntityValue($item);
			if ($entityId === self::ENTITY_USER)
			{
				$userId = $this->readPositiveInt($id);
				if ($userId !== null)
				{
					$userIds[$userId] = $userId;
				}

				continue;
			}

			if ($entityId !== self::ENTITY_DEPARTMENT)
			{
				continue;
			}

			$departmentsAvailable ??= $this->departmentDirectory->isAvailable();
			if (!$departmentsAvailable)
			{
				continue;
			}

			$includeNested = !str_ends_with($id, self::FLAT_DEPARTMENT_SUFFIX);
			$departmentId = $this->readPositiveInt(
				$includeNested ? $id : substr($id, 0, -strlen(self::FLAT_DEPARTMENT_SUFFIX)),
			);
			if ($departmentId !== null)
			{
				$key = $departmentId . ':' . (int)$includeNested;
				$departments[$key] = ['id' => $departmentId, 'includeNested' => $includeNested];
			}
		}

		return [array_values($userIds), array_values($departments)];
	}

	/**
	 * @return array{0: string|null, 1: string} Entity and the id inside it; nulls for a value of no entity.
	 */
	private function decodeEntityValue(mixed $item): array
	{
		if (!is_string($item))
		{
			return [null, ''];
		}

		try
		{
			$decoded = Json::decode($item);
		}
		catch (ArgumentException)
		{
			return [null, ''];
		}

		if (
			!is_array($decoded)
			|| !is_string($decoded[0] ?? null)
			|| !(is_string($decoded[1] ?? null) || is_int($decoded[1] ?? null))
		)
		{
			return [null, ''];
		}

		return [$decoded[0], (string)$decoded[1]];
	}

	/**
	 * The operator is read by the parsing main.ui.filter gives every number field; the limit is
	 * compared in bytes, and a bound that falls between two bytes is moved to the side that keeps
	 * the comparison what it was.
	 *
	 * @return array{op: string, fromBytes: int|null, toBytes: int|null}|null
	 */
	private function readQuota(array $raw): ?array
	{
		$logic = NumberType::getLogicFilter(
			array_intersect_key($raw, array_flip([
				self::FIELD_QUOTA . NumberType::getPostfix(),
				self::FIELD_QUOTA . '_from',
				self::FIELD_QUOTA . '_to',
			])),
			[],
		);

		$exact = $this->readBytes($logic['=' . self::FIELD_QUOTA] ?? null, 'round');
		if ($exact !== null)
		{
			return ['op' => QuotaListCriteria::QUOTA_EXACT, 'fromBytes' => $exact, 'toBytes' => $exact];
		}

		$from = $this->readBytes($logic['>=' . self::FIELD_QUOTA] ?? null, 'ceil');
		$to = $this->readBytes($logic['<=' . self::FIELD_QUOTA] ?? null, 'floor');
		if ($from !== null || $to !== null)
		{
			return ['op' => QuotaListCriteria::QUOTA_RANGE, 'fromBytes' => $from, 'toBytes' => $to];
		}

		$more = $this->readBytes($logic['>' . self::FIELD_QUOTA] ?? null, 'floor');
		if ($more !== null)
		{
			return ['op' => QuotaListCriteria::QUOTA_MORE, 'fromBytes' => $more, 'toBytes' => null];
		}

		$less = $this->readBytes($logic['<' . self::FIELD_QUOTA] ?? null, 'ceil');
		if ($less !== null)
		{
			return ['op' => QuotaListCriteria::QUOTA_LESS, 'fromBytes' => null, 'toBytes' => $less];
		}

		return null;
	}

	/**
	 * @param callable(float): float $rounding How a bound between two bytes becomes a whole byte.
	 */
	private function readBytes(mixed $gigabytes, callable $rounding): ?int
	{
		if (is_int($gigabytes) || is_float($gigabytes))
		{
			$gigabytes = (string)$gigabytes;
		}
		if (!is_string($gigabytes) || preg_match('/^\s*(\d+)(?:[.,](\d+))?\s*$/D', $gigabytes, $matches) !== 1)
		{
			return null;
		}

		$bytes = ((float)($matches[1] . '.' . ($matches[2] ?? '0'))) * self::GIGABYTE;
		if ($bytes >= (float)PHP_INT_MAX)
		{
			return null;
		}

		if (($matches[2] ?? '') === '' || (int)$matches[2] === 0)
		{
			// a whole number of gigabytes is counted in integers, exactly
			return (int)$matches[1] * self::GIGABYTE;
		}

		return (int)$rounding($bytes);
	}

	/**
	 * @return string[]
	 */
	private function readFillStatuses(mixed $value): array
	{
		$statuses = [];
		foreach ($this->toList($value) as $status)
		{
			if (is_string($status) && in_array($status, QuotaListCriteria::FILTERABLE_FILL_STATUSES, true))
			{
				$statuses[$status] = $status;
			}
		}

		return array_values($statuses);
	}

	private function toList(mixed $value): array
	{
		if (is_array($value))
		{
			return array_values($value);
		}

		return $value === null || $value === '' ? [] : [$value];
	}

	private function readPositiveInt(string $value): ?int
	{
		if (preg_match('/^[0-9]+$/D', $value) !== 1)
		{
			return null;
		}

		$id = (int)$value;

		return $id > 0 ? $id : null;
	}
}
