<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Quota;

use Bitrix\Disk\Internal\Interface\DepartmentDirectoryInterface;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\UserTable;

/**
 * Turns the items picked in the recipient field into the fixed lists of employees they stand for.
 *
 * Every item is resolved on its own, so the client keeps the list of each item and counts the union itself.
 */
class QuotaRecipientResolver
{
	public const ENTITY_USER = 'user';
	public const ENTITY_DEPARTMENT = 'department';

	public function __construct(
		private readonly DepartmentDirectoryInterface $departmentDirectory,
	)
	{
	}

	/**
	 * @return list<array{entityType: string, entityId: int, includeNested: bool}>|null Unique items ordered
	 * by their key; null when the input is no list of known items.
	 */
	public static function normalize(mixed $raw): ?array
	{
		if (!is_array($raw) || $raw === [] || !array_is_list($raw))
		{
			return null;
		}

		$entities = [];
		foreach ($raw as $item)
		{
			if (!is_array($item))
			{
				return null;
			}

			$entityType = $item['entityType'] ?? null;
			$entityId = self::readEntityId($item['entityId'] ?? null);
			if ($entityId === null)
			{
				return null;
			}

			if ($entityType === self::ENTITY_USER)
			{
				// an employee has no subdepartments, the flag is only checked to be a flag
				if (array_key_exists('includeNested', $item) && self::readFlag($item['includeNested']) === null)
				{
					return null;
				}
				$includeNested = false;
			}
			elseif ($entityType === self::ENTITY_DEPARTMENT)
			{
				$includeNested = self::readFlag($item['includeNested'] ?? null);
				if ($includeNested === null)
				{
					return null;
				}
			}
			else
			{
				return null;
			}

			$entity = [
				'entityType' => $entityType,
				'entityId' => $entityId,
				'includeNested' => $includeNested,
			];
			$entities[self::makeKey($entity)] = $entity;
		}
		ksort($entities, SORT_STRING);

		return array_values($entities);
	}

	/**
	 * @param list<array{entityType: string, entityId: int, includeNested: bool}> $entities
	 * @return array{groups: list<array{key: string, userIds: int[]}>, unavailable: string[]}
	 * @throws ArgumentException
	 */
	public function resolve(array $entities): array
	{
		$entities = self::normalize($entities);
		if ($entities === null)
		{
			throw new ArgumentException('Recipients must be a non-empty list of users and departments', 'entities');
		}

		$explicitUserIds = [];
		foreach ($entities as $entity)
		{
			if ($entity['entityType'] === self::ENTITY_USER)
			{
				$explicitUserIds[] = $entity['entityId'];
			}
		}
		$activeUserIds = array_fill_keys($this->findActiveUserIds($explicitUserIds), true);
		$departmentsAvailable = null;

		$groups = [];
		$unavailable = [];
		foreach ($entities as $entity)
		{
			$key = self::makeKey($entity);

			if ($entity['entityType'] === self::ENTITY_USER)
			{
				if (isset($activeUserIds[$entity['entityId']]))
				{
					$groups[] = ['key' => $key, 'userIds' => [$entity['entityId']]];
				}
				else
				{
					$unavailable[] = $key;
				}

				continue;
			}

			$departmentsAvailable ??= $this->departmentDirectory->isAvailable();
			$userIds = $departmentsAvailable ? $this->findDepartmentMemberIds($entity) : null;
			if ($userIds === null)
			{
				$unavailable[] = $key;
			}
			else
			{
				$groups[] = ['key' => $key, 'userIds' => $userIds];
			}
		}

		return ['groups' => $groups, 'unavailable' => $unavailable];
	}

	/**
	 * @param array{entityType: string, entityId: int, includeNested: bool} $entity
	 */
	public static function makeKey(array $entity): string
	{
		if ($entity['entityType'] === self::ENTITY_USER)
		{
			return self::ENTITY_USER . ':' . $entity['entityId'];
		}

		return $entity['entityType'] . ':' . $entity['entityId'] . ':' . (int)$entity['includeNested'];
	}

	/**
	 * @param int[] $userIds
	 * @return int[]
	 */
	private function findActiveUserIds(array $userIds): array
	{
		if ($userIds === [])
		{
			return [];
		}

		$rows = UserTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $userIds)
			->where('ACTIVE', 'Y')
			->where('REAL_USER', 'expr', true)
			->fetchAll()
		;

		return array_map('intval', array_column($rows, 'ID'));
	}

	/**
	 * @param array{entityType: string, entityId: int, includeNested: bool} $entity
	 * @return int[]|null Sorted unique ids; null for a department the structure does not know.
	 */
	private function findDepartmentMemberIds(array $entity): ?array
	{
		$query = $this->departmentDirectory->buildMemberIdQuery([
			['id' => $entity['entityId'], 'includeNested' => $entity['includeNested']],
		]);
		if ($query === null)
		{
			return null;
		}

		$userIds = array_values(array_unique(array_map('intval', array_column($query->fetchAll(), 'ID'))));
		sort($userIds, SORT_NUMERIC);

		return $userIds;
	}

	private static function readEntityId(mixed $value): ?int
	{
		if (is_float($value) && (!is_finite($value) || $value !== floor($value)))
		{
			return null;
		}
		if (!is_int($value) && !is_string($value) && !is_float($value))
		{
			return null;
		}

		$id = filter_var($value, FILTER_VALIDATE_INT);

		return $id === false || $id <= 0 ? null : $id;
	}

	private static function readFlag(mixed $value): ?bool
	{
		return match ($value)
		{
			true, 1, '1', 'true', 'Y' => true,
			false, 0, '0', 'false', 'N' => false,
			default => null,
		};
	}
}
