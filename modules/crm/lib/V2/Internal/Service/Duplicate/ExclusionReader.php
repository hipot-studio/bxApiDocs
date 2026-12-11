<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\ExclusionQuery;

final class ExclusionReader
{
	public function __construct(private readonly ExclusionSelection $selection = new ExclusionSelection())
	{
	}

	/** @return array{items: array, hasMore: bool, nextCursor: ?array} */
	public function read(int $userId, int $typeId, ExclusionQuery $query, int $offset = 0): array
	{
		$items = $this->selection->read($userId, $typeId, $query, offset: $offset);
		$hasMore = count($items) > $query->pageSize;
		if ($hasMore)
		{
			array_pop($items);
		}
		$eligible = array_fill_keys($this->selection->eligibleIds(
			$userId, $typeId, array_map(static fn(Item $item): int => $item->getId(), $items),
		), true);
		$rows = [];
		foreach ($items as $item)
		{
			$url = Container::getInstance()->getRouter()->getItemDetailUrl($typeId, $item->getId());
			$rows[] = [
				'entityId' => $item->getId(),
				'title' => (string)($item->getHeading() ?? ''),
				'detailUrl' => $url?->getUri() ?? '',
				'canRestore' => isset($eligible[$item->getId()]),
			];
		}
		$cursor = null;
		if ($items !== [])
		{
			$last = end($items);
			$cursor = ['entityId' => $last->getId()];
			if ($query->sortBy === 'name')
			{
				$cursor['titleValue'] = (string)($last->get(Item::FIELD_NAME_TITLE) ?? '');
			}
		}

		return ['items' => $rows, 'hasMore' => $hasMore, 'nextCursor' => $cursor];
	}

	public function countEligible(int $userId, int $typeId, array $filter, ?int $bound = null): int
	{
		return $this->selection->countEligible($userId, $typeId, new ExclusionQuery($filter), $bound);
	}

	public function countReadable(int $userId, int $typeId, ExclusionQuery $query): int
	{
		return $this->selection->countReadable($userId, $typeId, $query);
	}
}
