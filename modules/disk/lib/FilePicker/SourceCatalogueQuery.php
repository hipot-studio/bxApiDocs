<?php

declare(strict_types=1);

namespace Bitrix\Disk\FilePicker;

use Bitrix\Disk\Internal\Service\Storage\StorageType;

final class SourceCatalogueQuery
{
	public const GROUP_PERSONAL = 'personal';
	public const GROUP_COMMON = 'common';
	public const GROUP_GROUPS = 'groups';
	public const GROUP_COLLABS = 'collabs';
	public const GROUPS = [
		self::GROUP_PERSONAL,
		self::GROUP_COMMON,
		self::GROUP_GROUPS,
		self::GROUP_COLLABS,
	];
	public const MAX_QUERY_LENGTH = 255;
	public const DEFAULT_LIMIT = 5;
	public const MAX_LIMIT = 100;

	public static function normalizeQuery(string $query): ?string
	{
		$query = trim($query);

		return mb_strlen($query, 'UTF-8') > self::MAX_QUERY_LENGTH ? null : $query;
	}

	public static function matches(string $title, string $normalizedQuery): bool
	{
		return $normalizedQuery === '' || mb_stripos($title, $normalizedQuery, 0, 'UTF-8') !== false;
	}

	public static function groupOf(string $storageType): ?string
	{
		return match (StorageType::tryFrom($storageType))
		{
			StorageType::User => self::GROUP_PERSONAL,
			StorageType::Common => self::GROUP_COMMON,
			StorageType::Group, StorageType::Project => self::GROUP_GROUPS,
			StorageType::Collab => self::GROUP_COLLABS,
			null => null,
		};
	}

	/**
	 * @return list<array{group: string, sources: list<array>, total: int, hasMore: bool}>
	 */
	public function overview(array $sources, string $query, int $limit): array
	{
		return $this->selectGroups($sources, $query, null, 0, $this->normalizeLimit($limit));
	}

	/**
	 * @return list<array{group: string, sources: list<array>, total: int, hasMore: bool}>
	 */
	public function slice(array $sources, string $query, string $group, int $offset, int $limit): array
	{
		if (!\in_array($group, self::GROUPS, true))
		{
			return [];
		}

		return $this->selectGroups($sources, $query, $group, max(0, $offset), $this->normalizeLimit($limit));
	}

	private function selectGroups(array $sources, string $query, ?string $selectedGroup, int $offset, int $limit): array
	{
		$groups = [];
		foreach ($selectedGroup === null ? self::GROUPS : [$selectedGroup] as $group)
		{
			$groups[$group] = ['group' => $group, 'sources' => [], 'total' => 0, 'hasMore' => false];
		}

		foreach ($sources as $source)
		{
			if (!\is_array($source))
			{
				continue;
			}

			$group = self::groupOf((string)($source['storageType'] ?? ''));
			if (!isset($groups[$group]) || !self::matches((string)($source['title'] ?? ''), $query))
			{
				continue;
			}

			$position = $groups[$group]['total']++;
			$unlimited = $selectedGroup === null && $group === self::GROUP_PERSONAL;
			if ($position >= $offset && ($unlimited || \count($groups[$group]['sources']) < $limit))
			{
				$groups[$group]['sources'][] = $source;
			}
		}

		foreach ($groups as &$group)
		{
			$group['hasMore'] = $offset + \count($group['sources']) < $group['total'];
		}
		unset($group);

		return array_values($groups);
	}

	private function normalizeLimit(int $limit): int
	{
		if ($limit <= 0)
		{
			return self::DEFAULT_LIMIT;
		}

		return min($limit, self::MAX_LIMIT);
	}
}
