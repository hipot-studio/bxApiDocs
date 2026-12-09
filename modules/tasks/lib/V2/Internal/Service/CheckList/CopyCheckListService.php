<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList;

use Bitrix\Tasks\CheckList\Internals\CheckList;
use Bitrix\Tasks\CheckList\Task\TaskCheckListFacade;
use Bitrix\Tasks\Util\Result;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Service\Task\UpdateService;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Update\Config\UpdateConfig;

class CopyCheckListService
{
	public function __construct(
		private readonly UpdateService $updateService,
		private readonly CheckListService $checkListService,
	)
	{
	}

	public function copy(
		int $fromTaskId,
		int $toTaskId,
		int $userId,
		?array $checkLists = null,
	): void
	{
		if ($checkLists !== null)
		{
			if ($checkLists === [])
			{
				return;
			}

			(new TaskCheckListMutationScope())->run(
				$toTaskId,
				fn () => $this->checkListService->save(
					checklists: $checkLists,
					taskId: $toTaskId,
					userId: $userId,
				),
			);

			return;
		}

		$sourceCheckListItems = TaskCheckListFacade::getByEntityId($fromTaskId);
		if (empty($sourceCheckListItems))
		{
			return;
		}

		$checkListItemsToCopy = [];
		foreach ($sourceCheckListItems as $id => $item)
		{
			$item['COPIED_ID'] = $item['ID'];
			unset($item['ID']);

			$checkListItemsToCopy[$id] = $item;
		}

		$roots = TaskCheckListFacade::getObjectStructuredRoots(
			$checkListItemsToCopy,
			$toTaskId,
			$userId,
		);

		$copyResult = (new TaskCheckListMutationScope())->run(
			$toTaskId,
			static function () use ($roots): Result {
				$copiedIds = [];
				foreach ($roots as $checkList)
				{
					/** @var CheckList $checkList */
					$result = $checkList->save();
					if (!$result->isSuccess())
					{
						return $result;
					}

					$copiedCheckList = $result->getData()['ITEM'] ?? null;
					if (!$copiedCheckList instanceof CheckList)
					{
						$result->addError('CHECKLIST_COPY_FAILED', 'Checklist copy failed');

						return $result;
					}

					$copiedIds[] = $copiedCheckList->getFields()['ID'];
				}

				$copyResult = new Result();
				$copyResult->setData(['COPIED_IDS' => $copiedIds]);

				return $copyResult;
			},
		);
		if (!$copyResult->isSuccess())
		{
			throw new TaskCheckListMutationResultException($copyResult);
		}
		$copiedIds = $copyResult->getData()['COPIED_IDS'];

		$task = new Entity\Task(id: $toTaskId, checklist: $copiedIds);
		$config = new UpdateConfig($userId);

		$this->updateService->update(
			task: $task,
			config: $config,
		);
	}
}
