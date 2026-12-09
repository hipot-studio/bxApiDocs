<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository\Mapper;

use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\Trait\CastTrait;

class CheckListTaskLinkMapper
{
	use CastTrait;

	public function mapToCollection(array $links): Entity\CheckList\TaskLinkCollection
	{
		$entities = [];
		foreach ($links as $link)
		{
			$entities[] = $this->mapToEntity($link);
		}

		return new Entity\CheckList\TaskLinkCollection(...$entities);
	}

	public function mapToEntity(array $link): Entity\CheckList\TaskLink
	{
		return Entity\CheckList\TaskLink::mapFromArray([
			'id' => $link['ID'] ?? null,
			'itemId' => $link['ITEM_ID'] ?? null,
			'taskId' => $link['TASK_ID'] ?? null,
			'sourceTaskId' => $link['SOURCE_TASK_ID'] ?? null,
			'createdBy' => $link['CREATED_BY'] ?? null,
			'createdAtTs' => $this->castDateTime($link['CREATED_AT'] ?? null),
		]);
	}

	public function mapFromEntity(Entity\CheckList\TaskLink $link): array
	{
		return [
			'ITEM_ID' => $link->itemId,
			'TASK_ID' => $link->taskId,
			'SOURCE_TASK_ID' => $link->sourceTaskId,
			'CREATED_BY' => $link->createdBy,
			'CREATED_AT' => $this->castTimestamp($link->createdAtTs),
		];
	}
}
