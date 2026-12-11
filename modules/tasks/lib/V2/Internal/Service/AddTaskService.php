<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service;

use Bitrix\Tasks\Control\Exception\TaskNotExistsException;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Repository\TaskRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\ItemLinkChangeBuffer;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\LinkChatNotifier;
use Bitrix\Tasks\V2\Internal\Service\Consistency\ConsistencyResolverInterface;
use Bitrix\Tasks\V2\Internal\Service\Interaction\InteractionRecorder;
use Bitrix\Tasks\V2\Internal\Service\Ranking\EventType;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddSearchIndex;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddUserFields;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\Config\AddConfig;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\Integration\RunBizProc;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\Integration\RunCrm;
use Bitrix\Tasks\V2\Internal\Service\Task\AddService;

class AddTaskService
{
	public function __construct(
		private readonly AddService $addService,
		private readonly ConsistencyResolverInterface $consistencyResolver,
		private readonly TaskRepositoryInterface $taskRepository,
		private readonly InteractionRecorder $interactionRecorder,
	)
	{
	}

	/**
	 * @throws TaskNotExistsException
	 */
	public function add(Task $task, AddConfig $config): Task
	{
		if ($config->isUseConsistency())
		{
			[$task, $fields, $fullTaskData] = $this->consistencyResolver->resolve('task.add')->wrap(
				fn (): array => $this->addService->add(
					task: $task,
					config: $config,
					deferSearchIndex: true,
				),
			);
		}
		else
		{
			[$task, $fields, $fullTaskData] = $this->addService->add(
				task: $task,
				config: $config,
				deferSearchIndex: true,
			);
		}

		// Outside the consistency wrapper: a rolled back add must not leave an event
		// on a task that does not exist.
		$this->interactionRecorder->record(
			userId: $config->getUserId(),
			taskId: (int)$task->id,
			eventType: EventType::Create,
			relationKind: null,
			origin: $config->getOrigin(),
		);

		$this->announceCheckListLink($config, (int)$task->id);

		try
		{
			(new AddUserFields($config))($fields);
		}
		finally
		{
			(new AddSearchIndex())($fullTaskData);
			$this->taskRepository->invalidate($task->id);
		}

		(new RunBizProc($config))($fields);

		$this->taskRepository->invalidate($task->id);

		(new RunCrm($config))($fields);

		$this->taskRepository->invalidate($task->id);

		$task = $this->taskRepository->getById($task->id);

		if ($task === null)
		{
			throw new TaskNotExistsException();
		}

		return $task;
	}

	/**
	 * Both announcements of a new link leave in a background job, and the queue of the request knows nothing of
	 * a rollback: a job put there inside the transaction would tell the chat of the source task about a task
	 * that no longer exists. They are made here for the same reason the interaction above is — the write is
	 * over and will not be taken back.
	 *
	 * Both services are asked of the container at the moment of the announcement and not at construction: the
	 * one that releases a link does the same, and a single instance of this service outlives any test that
	 * puts its own in their place.
	 */
	private function announceCheckListLink(AddConfig $config, int $taskId): void
	{
		$context = $config->getRuntime()->getCheckListLinkAnnouncement();
		if ($context === null)
		{
			return;
		}

		$config->getRuntime()->setCheckListLinkAnnouncement(null);

		$sourceTaskId = (int)$context->link->sourceTaskId;
		$itemId = (int)$context->link->itemId;

		Container::getInstance()->get(ItemLinkChangeBuffer::class)->markChanged($sourceTaskId, $itemId);

		Container::getInstance()->get(LinkChatNotifier::class)->notifyTaskCreated(
			sourceTaskId: $sourceTaskId,
			itemId: $itemId,
			checkListId: $context->checkListRootId,
			itemTitle: $context->itemTitle,
			createdTaskId: $taskId,
			userId: (int)$context->link->createdBy,
		);
	}
}
