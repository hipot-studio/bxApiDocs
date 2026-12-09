<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage tasks
 * @copyright 2001-2021 Bitrix
 */

namespace Bitrix\Tasks\Rest\Controllers\Scrum;

use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Tasks\Scrum\Form\ItemForm;
use Bitrix\Tasks\Scrum\Service\EpicService;
use Bitrix\Tasks\Scrum\Service\ItemService;
use Bitrix\Tasks\Scrum\Service\PushService;
use Bitrix\Tasks\Scrum\Service\TaskService;

class Task extends BaseController
{
	use UserTrait;

	/**
	 * Answers without the right of the project are allow-lists: a field added to the record later
	 * reaches the members of the project only.
	 */
	private const CARD_FIELDS = ['entityId', 'storyPoints', 'epicId', 'groupId'];
	private const HIDDEN_GROUP_FIELDS = ['storyPoints', 'epicId'];

	private $itemService;

	protected function getReadOnlyActions(): array
	{
		return [
			'getFields',
			'get',
		];
	}

	/**
	 * The only action of the family that picks the right itself: moving a task between entities is
	 * a change of the sprint composition, while editing the fields of the task is the right on that
	 * task. The distinction lives in updateAction and must not spread to new actions.
	 */
	protected function getSelfGuardedActions(): array
	{
		return [
			'update',
		];
	}

	protected function resolveGroupId(string $actionName): ?int
	{
		// Every mutating action of the controller picks its own right, so the gate has no project
		// of the request to check: anything declared nowhere is refused.
		return null;
	}

	/**
	 * Returns available fields.
	 *
	 * @return array
	 */
	public function getFieldsAction(): array
	{
		return [
			'fields' => [
				'entityId' => [
					'type' => 'integer',
				],
				'storyPoints' => [
					'type' => 'string',
				],
				'epicId' => [
					'type' => 'integer',
				],
				'sort' => [
					'type' => 'integer',
				],
				'sortFloat' => [
					'type' => 'float',
				],
				'createdBy' => [
					'type' => 'integer',
				],
				'modifiedBy' => [
					'type' => 'integer',
				],
			],
		];
	}

	/**
	 * Returns item data.
	 *
	 * @param int $id Task id.
	 * @return null
	 */
	public function getAction(int $id)
	{
		$taskId = (int) $id;
		if (!$taskId)
		{
			$this->errorCollection->add([new Error('Task id not found')]);

			return null;
		}

		$scrumTask = $this->getItemService()->getItemBySourceId($taskId);

		if (!$scrumTask->getId())
		{
			// Only a reader of the task or of its board may learn that the record is missing: anyone else
			// gets the refusal of a record they may not read, so probing ids tells nothing about the board.
			// The read right of the project is wider than the rule of the task (`view` without `view_all`).
			$taskGroupId = $this->getTaskGroupId($taskId);
			$canReadTask = (
				$this->checkTaskReadAccess($taskId)
				|| ($taskGroupId > 0 && $this->checkAccess($taskGroupId))
			);
			$this->errorCollection->add([new Error($canReadTask ? 'Task not found' : 'Access denied')]);

			return null;
		}

		$entity = $this->findEntity($scrumTask->getEntityId());
		if (!$entity)
		{
			$this->errorCollection->add([new Error('Access denied')]);

			return null;
		}

		$entityGroupId = $entity->getGroupId();

		$record = [
			'entityId' => $scrumTask->getEntityId(),
			'storyPoints' => $scrumTask->getStoryPoints(),
			'epicId' => $scrumTask->getEpicId(),
			'sort' => $scrumTask->getSort(),
			'sortFloat' => $scrumTask->getSortFloat(),
			'createdBy' => $scrumTask->getCreatedBy(),
			'modifiedBy' => $scrumTask->getModifiedBy(),
			'groupId' => $entityGroupId,
		];

		if ($this->checkAccess($entityGroupId))
		{
			return $record;
		}

		// The right on the task covers the project of the task only: a record left on the board of
		// another project (a failed sync, old data) is refused the same way as a missing right.
		if (
			!$this->checkTaskReadAccess($taskId)
			|| $this->getTaskGroupId($taskId) !== $entityGroupId
		)
		{
			$this->errorCollection->add([new Error('Access denied')]);

			return null;
		}

		$fields = $this->canViewGroup($entityGroupId) ? self::CARD_FIELDS : self::HIDDEN_GROUP_FIELDS;

		return array_intersect_key($record, array_flip($fields));
	}

	/**
	 * Updates item fields.
	 *
	 * @param int $id Task id.
	 * @param array $fields Item fields.
	 * @return bool|null
	 */
	public function updateAction(int $id, array $fields)
	{
		$taskId = (int) $id;
		if (!$taskId)
		{
			$this->errorCollection->add([new Error('Task id not found')]);

			return null;
		}

		$inputEntityId = (array_key_exists('entityId', $fields) ? (int) $fields['entityId'] : 0);

		// entityId moves the task between the sprints and the backlog, which is a change of the
		// project and needs the edit right of both projects involved; every other field changes the
		// record of the task itself, so it is gated by the right on that task whether the move is
		// asked for in the same request or not.
		if (
			(!$inputEntityId || $this->hasTaskLevelFields($fields))
			&& !$this->checkTaskEditAccess($taskId)
		)
		{
			$this->errorCollection->add([new Error('Access denied')]);

			return null;
		}

		$groupId = 0;
		if ($inputEntityId)
		{
			$newEntity = $this->findEntity($inputEntityId);
			if (
				!$newEntity
				|| !$this->checkAccess($newEntity->getGroupId())
				|| !$this->checkEditAccess($newEntity->getGroupId())
			)
			{
				$this->errorCollection->add([new Error('Access denied')]);

				return null;
			}

			// The board must not hold a task of another project: the task itself stays where it is,
			// so it has to belong to the project of the target entity already. createScrumTask() and
			// Kanban::addTaskAction() assert the same.
			if ($this->getTaskGroupId($taskId) !== $newEntity->getGroupId())
			{
				$this->errorCollection->add([new Error('Task not found. The task must be in the project of the entity')]);

				return null;
			}

			$groupId = $newEntity->getGroupId();
		}

		$scrumTask = $this->getItemService()->getItemBySourceId($taskId);
		if (!$scrumTask->getId())
		{
			if (!$inputEntityId)
			{
				$this->errorCollection->add([new Error('Entity id not found')]);

				return null;
			}

			$scrumTask = $this->createScrumTask($taskId, $fields);
		}
		else
		{
			$entity = $this->findEntity($scrumTask->getEntityId());
			if (
				!$entity
				|| !$this->checkAccess($entity->getGroupId())
				|| ($inputEntityId && !$this->checkEditAccess($entity->getGroupId()))
			)
			{
				$this->errorCollection->add([new Error('Access denied')]);

				return null;
			}

			// A transfer ends in the target project, so its group, resolved above, stays as the
			// project the epic is checked against.
			if (!$inputEntityId)
			{
				$groupId = $entity->getGroupId();
			}
		}

		if (!$scrumTask->getId())
		{
			$this->errorCollection->add([new Error('Item not created')]);

			return null;
		}

		if ($inputEntityId)
		{
			$scrumTask->setEntityId($inputEntityId);
		}

		if (array_key_exists('storyPoints', $fields) && is_string($fields['storyPoints']))
		{
			$scrumTask->setStoryPoints($fields['storyPoints']);
		}

		if (array_key_exists('epicId', $fields) && is_numeric($fields['epicId']))
		{
			$epicService = new EpicService($this->getUserId());
			$epic = $epicService->getEpic((int) $fields['epicId']);
			if ($epic->getId() > 0 && $epic->getGroupId() !== $groupId)
			{
				$this->errorCollection->add([new Error('Epic not found')]);

				return null;
			}

			$scrumTask->setEpicId($epic->getId());
			$scrumTask->setEpic($epic);
		}

		if (array_key_exists('sortFloat', $fields) && is_numeric($fields['sortFloat']))
		{
			$scrumTask->setSortFloat((float)$fields['sortFloat']);
		}
		elseif (array_key_exists('sort', $fields) && is_numeric($fields['sort']))
		{
			$scrumTask->setSortFloat((float)$fields['sort']);
		}

		if (array_key_exists('createdBy', $fields) && is_numeric($fields['createdBy']))
		{
			$createdBy = (int) $fields['createdBy'];
			if (!$this->existsUser($createdBy))
			{
				$this->errorCollection->add([new Error('createdBy user not found')]);

				return null;
			}

			$scrumTask->setCreatedBy($createdBy);
		}

		if (array_key_exists('modifiedBy', $fields) && is_numeric($fields['modifiedBy']))
		{
			$modifiedBy = (int) $fields['modifiedBy'];
			if (!$this->existsUser($modifiedBy))
			{
				$this->errorCollection->add([new Error('modifiedBy user not found')]);

				return null;
			}

			$scrumTask->setModifiedBy($modifiedBy);
		}

		$pushService = (Loader::includeModule('pull') ? new PushService() : null);
		$result = $this->getItemService()->changeItem($scrumTask, $pushService);
		if (!$result)
		{
			$this->errorCollection->add([new Error('Unable to update task')]);

			return null;
		}

		if(isset($entity) && isset($newEntity))
		{
			if($entity->getEntityType() !== $newEntity->getEntityType())
			{
				TaskService::addTaskMovingToLog($taskId, $newEntity->getGroupId());
			}
		}

		return true;
	}

	/**
	 * Fields of the record of the task itself: everything but entityId, which moves the task between
	 * the sprints and the backlog of the project. A key the action does not know counts as a field of
	 * the task as well, so a field added to updateAction is gated by the right on the task by default.
	 */
	private function hasTaskLevelFields(array $fields): bool
	{
		return !empty(array_diff_key($fields, ['entityId' => true]));
	}

	/**
	 * @param int $id
	 * @param array $fields
	 * @return ItemForm
	 */
	private function createScrumTask(int $id, array $fields): ItemForm
	{
		$scrumItem = new ItemForm();

		$entityId = array_key_exists('entityId', $fields) ? (int)$fields['entityId'] : 0;
		if (!$entityId)
		{
			return $scrumItem;
		}

		$entity = $this->findEntity($entityId);
		if (!$entity)
		{
			$this->errorCollection->add([new Error('Entity not found.')]);

			return $scrumItem;
		}
		if (!$this->checkAccess($entity->getGroupId()) || !$this->checkEditAccess($entity->getGroupId()))
		{
			$this->errorCollection->add([new Error('Access denied')]);

			return $scrumItem;
		}

		$task = null;
		try
		{
			$task = (new \CTaskItem($id, $this->getUserId()))->getData();
		}
		catch (\Exception $e)
		{

		}

		if (!$task)
		{
			$this->errorCollection->add([new Error('Task not found.')]);

			return $scrumItem;
		}

		if (
			!$this->checkAccess((int) $task['GROUP_ID'])
			|| !$this->checkEditAccess((int)$task['GROUP_ID'])
			|| (int) $task['GROUP_ID'] !== $entity->getGroupId()
		)
		{
			$this->errorCollection->add([new Error('Access denied')]);

			return $scrumItem;
		}

		$createdBy = 0;
		if (array_key_exists('createdBy', $fields) && is_numeric($fields['createdBy']))
		{
			$createdBy = (int) $fields['createdBy'];
			if (!$this->existsUser($createdBy))
			{
				$this->errorCollection->add([new Error('createdBy user not found')]);

				return $scrumItem;
			}
		}
		$scrumItem->setCreatedBy($createdBy ?? $this->getUserId());

		$scrumItem->setEntityId($entityId);
		$scrumItem->setSourceId((int) $task['ID']);

		$sort = $this->getItemService()->getFirstItemSort($entityId) / 2;
		if (array_key_exists('sortFloat', $fields) && is_numeric($fields['sortFloat']))
		{
			$sort = (float)$fields['sortFloat'];
		}
		elseif (array_key_exists('sort', $fields) && is_numeric($fields['sort']))
		{
			$sort = (float)$fields['sort'];
		}
		$scrumItem->setSortFloat($sort);

		return $this->getItemService()->createTaskItem($scrumItem);
	}

	/**
	 * @return ItemService
	 */
	private function getItemService(): ItemService
	{
		if (!$this->itemService)
		{
			$this->itemService = new ItemService();
		}
		return $this->itemService;
	}
}
