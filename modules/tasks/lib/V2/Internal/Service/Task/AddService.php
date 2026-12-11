<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task;

use Bitrix\Main\Localization\Loc;
use Throwable;
use Bitrix\Tasks\Control\Exception\TaskNotExistsException;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddGanttLinks;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddParent;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\SendTranscribedTaskAnalytics;
use Bitrix\Tasks\V2\Public\Command\Task\AddTaskCommand;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\FormV2Feature;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddRelatedTasks;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddFavorite;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddHistoryLog;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddLastActivity;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddLegacyFiles;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddMembers;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddParameters;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddScenario;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddScrumItem;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddSearchIndex;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddSync;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddTags;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddUserOptions;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\AddWebDavFiles;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\CleanupUnattachedFiles;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\CleanCache;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\Config\AddConfig;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\LinkCheckListItem;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\Pin;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\PostComment;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\RunAddEvent;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\RunIntegration;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\SendAnalytics;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\SendNotification;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\SendPush;
use Bitrix\Tasks\V2\Internal\LoggerInterface;
use Bitrix\Tasks\V2\Internal\Repository\TaskRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\UserRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\TaskLinkException;
use Bitrix\Tasks\V2\Internal\Exception\User\UserNotFoundException;
use Bitrix\Tasks\V2\Internal\Service\Counter;
use Bitrix\Tasks\V2\Internal\Service\Esg\EgressInterface;
use Bitrix\Tasks\V2\Internal\Service\Task\Prepare\Add\CheckListLinkGuard;
use Bitrix\Tasks\V2\Internal\Service\Task\Prepare\Add\EntityFieldService;
use Bitrix\Tasks\V2\Internal\Service\Task\Stage\StageCompatibilityService;
use Bitrix\Tasks\Internals\Task\ViewedTable;

class AddService
{
	public function __construct(
		private readonly TaskRepositoryInterface $repository,
		private readonly EgressInterface $egressController,
		private readonly Counter\Service $counterService,
		private readonly LoggerInterface $logger,
		private readonly UserRepositoryInterface $userRepository,
		private readonly StageCompatibilityService $stageCompatibilityService,
	)
	{
	}

	/**
	 * @return array{Entity\Task, array, array}
	 *
	 * @throws TaskNotExistsException
	 * @throws Prepare\Add\CheckListLinkRefusedException
	 * @throws TaskLinkException
	 */
	public function add(
		Entity\Task $task,
		AddConfig $config,
		bool $deferSearchIndex = false,
	): array
	{
		$this->loadMessages();

		[$task, $checkListLinkContext] = (new CheckListLinkGuard())($task, $config);

		$source = $task->source;

		try
		{
			[$task, $fields] = (new EntityFieldService())->prepare($task, $config);
			$creatorId = $task->creator?->getId() ?? 0;
			if (!$config->isAllowDeletedCreator() && !$this->userRepository->isExists($creatorId))
			{
				throw new UserNotFoundException('Creator not found');
			}

			if (array_key_exists('STAGE_ID', $fields))
			{
				$stageId = $this->stageCompatibilityService->normalizeStageId($fields['STAGE_ID']);
				if ($stageId !== null)
				{
					$this->stageCompatibilityService->validateStageId(
						$stageId,
						$task->group?->id ?? 0,
						requireActiveSprint: true,
					);
				}
			}
			$id = $this->repository->save($task);
		}
		catch (Throwable $exception)
		{
			(new CleanupUnattachedFiles($config, $this->logger))();

			throw $exception;
		}

		$fields['ID'] = $id;

		if ($checkListLinkContext !== null)
		{
			(new LinkCheckListItem($config))($fields, $checkListLinkContext);
		}

		(new AddScrumItem($config))($fields);

		(new AddMembers($config))($fields);

		(new AddScenario($config))($fields);

		$task = $this->repository->getById($id);

		$isFullFormOn = FormV2Feature::isOn('', $task->group?->id);
		if ($isFullFormOn)
		{
			// notify external services about newly created task
			$this->egressController->processAddTaskCommand(
				command: new AddTaskCommand(
					task: $task,
					config: $config,
				),
			);
		}

		(new AddFavorite($config))($fields);

		(new AddParameters($config))($fields);

		(new AddLegacyFiles($config))($fields);

		(new AddTags($config))($fields);

		(new AddWebDavFiles($config))($fields);

		(new SendNotification($config))($fields);

		(new AddUserOptions($config))($fields);

		$this->counterService->send(new Counter\Command\AfterTaskAdd(data: $fields));

		(new AddSync($config))($fields);

		(new AddHistoryLog($config))($fields);

		$fields = (new RunAddEvent($config))($fields);

		$compatibilityRepository = Container::getInstance()->getTaskCompatabilityRepository();

		$fullTaskData = $compatibilityRepository->getTaskData($fields['ID']);

		if (!$deferSearchIndex)
		{
			(new AddSearchIndex())($fullTaskData);
		}

		(new CleanCache($config))($fullTaskData);

		(new AddLastActivity())($fields);

		(new PostComment($config))($fields, $fullTaskData);

		(new SendPush($config))($fields, $fullTaskData);

		(new AddRelatedTasks($config))($fields);

		(new AddParent($config))($fields);

		(new AddGanttLinks($config))($fields);

		(new Pin($config))($fields);

		(new RunIntegration($config, $this->logger))($fields, $source);

		(new SendAnalytics($config))($fields);

		(new SendTranscribedTaskAnalytics($config))($task);

		// get task object with prepopulated data
		$this->repository->invalidate($id);

		$task = $this->repository->getById($id);

		if ($task === null)
		{
			throw new TaskNotExistsException();
		}

		return [$task, $fields, $fullTaskData];
	}

	private function loadMessages(): void
	{
		Loc::loadMessages($_SERVER['DOCUMENT_ROOT'] . BX_ROOT . '/modules/tasks/lib/control/task.php');
		Loc::loadMessages($_SERVER['DOCUMENT_ROOT'] . BX_ROOT . '/modules/tasks/lib/control/handler/taskfieldhandler.php');
	}
}
