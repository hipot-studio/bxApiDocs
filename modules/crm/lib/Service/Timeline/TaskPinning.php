<?php

namespace Bitrix\Crm\Service\Timeline;

use Bitrix\Crm\Activity\Provider\Tasks;
use Bitrix\Crm\Integration\Tasks\TaskObject;
use Bitrix\Crm\Timeline\Entity\TimelineTable;
use Bitrix\Crm\Timeline\TimelineType;

final class TaskPinning
{
	public function isTaskCompleted(int $taskId): bool
	{
		if ($taskId <= 0)
		{
			return false;
		}

		$task = TaskObject::getObject($taskId);

		return $task !== null && !$task->isDeleted() && $task->isCompleted();
	}

	public function canPinHistoryItem(int $id): bool
	{
		$item = TimelineTable::query()
			->setSelect([
				'TYPE_ID',
				'TYPE_CATEGORY_ID',
				'ASSOCIATED_ENTITY_TYPE_ID',
				'ASSOCIATED_ENTITY_CLASS_NAME',
				'SOURCE_ID',
			])
			->where('ID', $id)
			->fetch()
		;
		if (!$item)
		{
			return false;
		}

		if (
			(int)$item['TYPE_ID'] === TimelineType::ACTIVITY
			&& (int)$item['TYPE_CATEGORY_ID'] === \CCrmActivityType::Provider
			&& (int)$item['ASSOCIATED_ENTITY_TYPE_ID'] === \CCrmActivityType::Provider
			&& $item['ASSOCIATED_ENTITY_CLASS_NAME'] === Tasks\Task::getId()
		)
		{
			return $this->isTaskCompleted((int)$item['SOURCE_ID']);
		}

		return true;
	}
}
