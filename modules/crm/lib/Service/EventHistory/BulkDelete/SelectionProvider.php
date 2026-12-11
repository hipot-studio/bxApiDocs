<?php

namespace Bitrix\Crm\Service\EventHistory\BulkDelete;

final class SelectionProvider
{
	private const MAX_BATCH_SIZE = 50;
	private const MAX_SNAPSHOT_BATCH_SIZE = 500;
	private const FIELDS = ['ID', 'EVENT_TYPE', 'ASSIGNED_BY_ID'];

	public function getUpperId(array $filter): int
	{
		$result = \CCrmEvent::GetListEx(
			['ID' => 'DESC'],
			$this->buildFilter($filter),
			false,
			['nTopCount' => 1],
			['ID'],
		);
		$row = $result->Fetch();

		return $row ? (int)$row['ID'] : 0;
	}

	public function count(array $filter, int $upperId): int
	{
		$queryFilter = $this->buildFilter($filter, ['<=ID' => $upperId]);
		if ($upperId <= 0)
		{
			return 0;
		}

		return (int)\CCrmEvent::GetListEx(
			[],
			$queryFilter,
			[],
			false,
			['ID'],
			['ENABLE_ROW_COUNT_THRESHOLD' => false],
		);
	}

	public function fetchIds(array $filter, int $afterId, int $upperId, int $limit, array $ids = []): array
	{
		if ($limit <= 0 || $upperId <= $afterId || $upperId <= 0)
		{
			return [];
		}
		$bounds = ['>ID' => max(0, $afterId), '<=ID' => $upperId];
		if ($ids !== [])
		{
			foreach ($ids as $id)
			{
				if (!is_int($id) || $id <= 0)
				{
					throw new \RuntimeException('INVALID_SELECTION');
				}
			}
			$bounds['@ID'] = array_values(array_unique($ids));
		}
		$result = \CCrmEvent::GetListEx(
			['ID' => 'ASC'],
			$this->buildFilter($filter, $bounds),
			false,
			['nTopCount' => min($limit, self::MAX_SNAPSHOT_BATCH_SIZE)],
			['ID'],
		);
		$resultIds = [];
		while ($row = $result->Fetch())
		{
			$resultIds[] = (int)$row['ID'];
		}

		return $resultIds;
	}

	public function fetch(array $filter, int $afterId, int $upperId, int $limit, array $ids = []): array
	{
		$bounds = [
			'>ID' => max(0, $afterId),
			'<=ID' => $upperId,
		];
		if ($ids !== [])
		{
			foreach ($ids as $id)
			{
				if (!is_int($id) || $id <= 0)
				{
					throw new \RuntimeException('INVALID_SELECTION');
				}
			}
			$bounds['@ID'] = array_values(array_unique($ids));
		}
		$queryFilter = $this->buildFilter($filter, $bounds);
		if ($limit <= 0 || $upperId <= $afterId || $upperId <= 0)
		{
			return [];
		}
		$result = \CCrmEvent::GetListEx(
			['ID' => 'ASC'],
			$queryFilter,
			false,
			['nTopCount' => min($limit, self::MAX_BATCH_SIZE)],
			self::FIELDS,
		);
		$rows = [];
		while ($row = $result->Fetch())
		{
			$rows[] = [
				'ID' => (int)$row['ID'],
				'EVENT_TYPE' => (int)$row['EVENT_TYPE'],
				'ASSIGNED_BY_ID' => (int)$row['ASSIGNED_BY_ID'],
			];
		}

		return $rows;
	}

	public function findVisible(int $relationId, array $filter): ?array
	{
		if ($relationId <= 0)
		{
			return null;
		}

		return $this->fetch($filter, $relationId - 1, $relationId, 1, [$relationId])[0] ?? null;
	}

	private function buildFilter(array $filter, array $bounds = []): array
	{
		// CSqlUtil recognizes named inner filters only; numeric groups are ignored.
		return [
			'LOGIC' => 'AND',
			'__INNER_FILTER_SCOPE' => $this->normalizeFilter($filter),
			'__INNER_FILTER_BOUNDS' => $bounds,
			'CHECK_PERMISSIONS' => 'Y',
		];
	}

	private function normalizeFilter(array $filter, int $depth = 0): array
	{
		if ($depth > 16)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		$normalized = [];
		foreach ($filter as $key => $value)
		{
			if (
				is_array($value)
				&& (is_int($key) || str_starts_with($key, '__INNER_FILTER'))
			)
			{
				$normalized['__INNER_FILTER_' . count($normalized)] = $this->normalizeFilter($value, $depth + 1);

				continue;
			}
			if (is_string($key))
			{
				if (
					str_starts_with($key, '__')
					|| $key === 'CURRENT_USER'
					|| ($key === 'CHECK_PERMISSIONS' && $value !== 'Y')
					|| ($key === 'PERMISSION' && $value !== 'READ')
				)
				{
					throw new \RuntimeException('INVALID_CONTEXT');
				}
				if ($key === 'CHECK_PERMISSIONS' || $key === 'PERMISSION')
				{
					continue;
				}
				$operation = \CSqlUtil::GetFilterOperation($key);
				if ($operation['FIELD'] === 'ENTITY' && $operation['OPERATION'] === '=')
				{
					// GetListEx translates ENTITY only at the top level, before building SQL groups.
					$parts = is_string($value) ? explode('_', $value) : [];
					if (count($parts) === 2)
					{
						$normalized['__INNER_FILTER_' . count($normalized)] = [
							'ENTITY_TYPE' => \CUserTypeCrm::GetLongEntityType($parts[0]),
							'ENTITY_ID' => (int)$parts[1],
						];
					}

					continue;
				}
			}
			$normalized[$key] = $value;
		}

		return $normalized;
	}
}
