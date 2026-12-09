<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task\Action\Add;

use Bitrix\Tasks\Kanban\StagesTable;
use Bitrix\Tasks\Scrum\Form\ItemForm;
use Bitrix\Tasks\Scrum\Service\ItemService;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\Trait\ConfigTrait;

class AddScrumItem
{
	use ConfigTrait;

	public function __invoke(array $fields): void
	{
		$taskId = (int)($fields['ID'] ?? 0);
		$stageId = (int)($fields['STAGE_ID'] ?? 0);
		if ($taskId <= 0 || $stageId <= 0)
		{
			return;
		}

		$stage = Container::getInstance()->getStageRepository()->getById($stageId);
		if (
			$stage === null
			|| $stage->entityType !== StagesTable::WORK_MODE_ACTIVE_SPRINT
			|| $stage->entityId === null
		)
		{
			return;
		}

		$itemService = new ItemService($this->config->getUserId());
		$item = $itemService->getItemBySourceId($taskId);
		if ($item->getId() > 0)
		{
			return;
		}

		$item = new ItemForm();
		$item->setEntityId($stage->entityId);
		$item->setCreatedBy($this->config->getUserId());
		$item->setSourceId($taskId);
		$itemService->createTaskItem($item);
		if ($item->getId() > 0)
		{
			Container::getInstance()->getTaskStageService()->upsert($taskId, $stageId);
		}
	}
}
