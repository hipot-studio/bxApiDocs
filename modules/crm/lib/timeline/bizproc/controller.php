<?php

namespace Bitrix\Crm\Timeline\Bizproc;

use Bitrix\Bizproc\Integration\Intranet\Settings\Manager;
use Bitrix\Bizproc\Public\Provider\Approval\AutoDecisionProvider;
use Bitrix\Bizproc\Workflow\Entity\WorkflowUserCommentTable;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Timeline;
use Bitrix\Crm\Timeline\Bizproc\Data\ChangedTaskStatus;
use Bitrix\Crm\Timeline\Bizproc\Data\ChangedWorkflowStatus;
use Bitrix\Crm\Timeline\Bizproc\Data\ChangedCommentStatus;
use Bitrix\Crm\Timeline\Bizproc\Data\CommentStatus;
use Bitrix\Crm\Timeline\TimelineEntry\Facade;
use Bitrix\Crm\Activity\Provider;
use Bitrix\Crm\Service\Timeline\Item\Bizproc\Workflow;
use Bitrix\Main\Analytics\AnalyticsEvent;

final class Controller extends Timeline\Controller
{
	use Workflow;

	public function onWorkflowStatusChange(Timeline\Bizproc\Dto\WorkflowStatusChangedDto $request): void
	{
		$statusMethods = [
			\CBPWorkflowStatus::Created => 'onCreateWorkflow',
			\CBPWorkflowStatus::Completed => 'onCompleteWorkflow',
			\CBPWorkflowStatus::Terminated => 'onTerminateWorkflow',
		];

		$method = $statusMethods[$request->status] ?? null;
		if ($method && method_exists($this, $method))
		{
			$changedWorkflowStatus = ChangedWorkflowStatus::createFromRequest($request);
			if ($changedWorkflowStatus)
			{
				try
				{
					$this->$method($changedWorkflowStatus);

				} catch (\Throwable $error)
				{
				}
			}
		}
	}

	public function onTaskStatusChange(Timeline\Bizproc\Dto\TaskStatusChangedDto $request): void
	{
		$statusMethods = [
			\CBPTaskChangedStatus::Add => 'onCreateTask',
			\CBPTaskChangedStatus::Update => 'onUpdateTask',
			\CBPTaskChangedStatus::Delegate => 'onDelegatedTask',
			\CBPTaskChangedStatus::Delete => 'onDeletedTask',
		];

		$method = $statusMethods[$request->status] ?? null;
		if ($method && method_exists($this, $method))
		{
			$changedTaskStatus = ChangedTaskStatus::createFromRequest($request);
			if ($changedTaskStatus)
			{
				try
				{
					$this->$method($changedTaskStatus);

				} catch (\Throwable $error)
				{
				}
			}
		}
	}

	public function onCommentStatusChange(Timeline\Bizproc\Dto\CommentStatusChangedDto $request): void
	{
		$statusMethods = [
			CommentStatus::Created->value => 'onCreateComment',
			CommentStatus::Deleted->value => 'onDeleteComment',
			CommentStatus::Viewed->value => 'onViewedComment',
		];

		$method = $statusMethods[$request->status->value] ?? null;
		if ($method && method_exists($this, $method))
		{
			$changedCommentStatus = ChangedCommentStatus::createFromRequest($request);
			if ($changedCommentStatus)
			{
				try
				{
					$this->$method($changedCommentStatus);

				} catch (\Throwable $error)
				{
				}
			}
		}
	}

	public function onCreateTask(ChangedTaskStatus $changedTaskStatus): void
	{
		if ($changedTaskStatus->workflow->isWorkflowShowInTimeline())
		{
			$responsibleId = $this->getResponsibleId($changedTaskStatus->documentId);
			$createData = [
				'USERS' => $this->getUsers($changedTaskStatus->users),
				'TASK_ID' => $changedTaskStatus->task->id,
				'TASK_NAME' => $changedTaskStatus->task->name,
				'IS_TASK_PARTICIPANT' => in_array($responsibleId, $changedTaskStatus->users, true),
			];
			$authorId = (int)reset($createData['USERS'])['ID'];
			$data = $this->prepareWorkflowData($changedTaskStatus->workflow->id, $authorId, $createData);
			$this->createTimelineEntry($data, CategoryType::TASK_ADDED, $changedTaskStatus);

			$this->updateFacesInTaskActivity($changedTaskStatus->workflow);
			$this->createTaskActivity($changedTaskStatus);
		}
	}

	private function createTaskActivity(ChangedTaskStatus $changedTaskStatus): void
	{
		$responsibleId = $this->getResponsibleId($changedTaskStatus->documentId);
		// create only if current responsible is member of task
		if (
			$responsibleId <= 0
			|| !in_array($responsibleId, $changedTaskStatus->users, true)
			|| ($changedTaskStatus->usersAdded && !in_array($responsibleId, $changedTaskStatus->usersAdded, true))
		)
		{
			return;
		}

		$command =
			(new Command\Task\CreateCommand($changedTaskStatus->task, $responsibleId))
				->setWorkflow($changedTaskStatus->workflow)
				->setBindings([
					['OWNER_ID' => $changedTaskStatus->entityId, 'OWNER_TYPE_ID' => $changedTaskStatus->entityTypeId],
				])
		;
		$command->execute();
	}

	private function onUpdateTask(ChangedTaskStatus $changedTaskStatus): void
	{
		if ($changedTaskStatus->isPartiallyCompleted || $changedTaskStatus->isFullyCompleted)
		{
			$this->onCompleteTask($changedTaskStatus);

			return;
		}

		if ($changedTaskStatus->isPartiallyUnCompleted)
		{
			$this->onUnCompleteTask($changedTaskStatus);

			return;
		}

		$this->updateFacesInTaskActivity($changedTaskStatus->workflow);

		if ($changedTaskStatus->usersAdded)
		{
			$this->onUsersAddedToTask($changedTaskStatus);
		}

		if ($changedTaskStatus->usersRemoved)
		{
			$this->onUsersRemovedFromTask($changedTaskStatus);
		}
	}

	public function onCompleteTask(ChangedTaskStatus $changedTaskStatus): void
	{
		$isWorkflowShowInTimeline = $changedTaskStatus->workflow->isWorkflowShowInTimeline();
		if ($changedTaskStatus->isPartiallyCompleted && $isWorkflowShowInTimeline)
		{
			$completeData = [
				'USERS' => $this->getUsers($changedTaskStatus->users),
				'TASK_ID' => $changedTaskStatus->task->id,
				'TASK_NAME' => $this->getTaskNameById($changedTaskStatus->task->id),
			];
			$autoDecision = $this->getAutoDecision($changedTaskStatus);
			if ($autoDecision !== null)
			{
				$completeData['AUTO_DECISION'] = $autoDecision;
			}
			$authorId = (int)reset($completeData['USERS'])['ID'];
			$data = $this->prepareWorkflowData($changedTaskStatus->workflow->id, $authorId, $completeData);
			$this->createTimelineEntry($data, CategoryType::TASK_COMPLETED, $changedTaskStatus);
		}

		$this->markCompletedTaskActivity($changedTaskStatus);
		if ($changedTaskStatus->isFullyCompleted)
		{
			$this->updateFacesInTaskActivity($changedTaskStatus->workflow);
		}
	}

	/**
	 * @return 'yes'|'no'|null the decision the approval automation took for the only performer of the change
	 */
	private function getAutoDecision(ChangedTaskStatus $changedTaskStatus): ?string
	{
		$users = array_values($changedTaskStatus->users);
		if (count($users) !== 1 || !class_exists(AutoDecisionProvider::class))
		{
			return null;
		}

		return (new AutoDecisionProvider())->getForUser($changedTaskStatus->task->id, (int)$users[0]);
	}

	public function markCompletedTaskActivity(ChangedTaskStatus $changedTaskStatus): void
	{
		if ($changedTaskStatus->isFullyCompleted)
		{
			$command = new Command\Task\MarkCompletedCommand($changedTaskStatus->task);
			$command->execute();
		}
		else
		{
			// part of task completed
			foreach ($changedTaskStatus->users as $userId)
			{
				$command = (new Command\Task\MarkCompletedCommand($changedTaskStatus->task, (int)$userId));
				$command->execute();
			}
		}
	}

	private function onUnCompleteTask(ChangedTaskStatus $changedTaskStatus): void
	{
		$responsibleId = $this->getResponsibleId($changedTaskStatus->documentId);
		// only for current responsible
		if ($responsibleId > 0 && in_array($responsibleId, $changedTaskStatus->users, true))
		{
			$this->markUnCompletedOrCreateTask($changedTaskStatus, $responsibleId);
		}
	}

	private function onUsersAddedToTask(ChangedTaskStatus $changedTaskStatus): void
	{
		$responsibleId = $this->getResponsibleId($changedTaskStatus->documentId);
		// only for current responsible
		if ($responsibleId > 0 && in_array($responsibleId, $changedTaskStatus->usersAdded, true))
		{
			$this->markUnCompletedOrCreateTask($changedTaskStatus, $responsibleId);
		}
	}

	private function markUnCompletedOrCreateTask(ChangedTaskStatus $changedTaskStatus, int $userId): void
	{
		$command = (new Command\Task\MarkUnCompletedCommand($changedTaskStatus->task, $userId));
		$result = $command->execute();

		// create task, if not found activity
		if ($result->getData()['find'] === false)
		{
			$this->createTaskActivity($changedTaskStatus);
		}
	}

	private function onUsersRemovedFromTask(ChangedTaskStatus $changedTaskStatus): void
	{
		foreach ($changedTaskStatus->usersRemoved as $userId)
		{
			$command = (new Command\Task\MarkCompletedCommand($changedTaskStatus->task, (int)$userId));
			$command->execute();
		}
	}

	public function onDelegatedTask(ChangedTaskStatus $changedTaskStatus): void
	{
		if ($changedTaskStatus->workflow->isWorkflowShowInTimeline())
		{
			$delegateData = [
				'USERS' => $this->getUsers($changedTaskStatus->users),
				'TASK_ID' => $changedTaskStatus->task->id,
				'TASK_NAME' => $this->getTaskNameById($changedTaskStatus->task->id),
				'USERS_REMOVED' => $this->getUsers($changedTaskStatus->usersRemoved),
			];
			$authorId = (int)reset($delegateData['USERS'])['ID'];
			$data = $this->prepareWorkflowData($changedTaskStatus->workflow->id, $authorId, $delegateData);
			$this->createTimelineEntry($data, CategoryType::TASK_DELEGATED, $changedTaskStatus);

			$this->createTaskActivity($changedTaskStatus);
		}

		$this->markDelegatedTaskActivity($changedTaskStatus);
		$this->updateFacesInTaskActivity($changedTaskStatus->workflow);
	}

	private function markDelegatedTaskActivity(ChangedTaskStatus $changedTaskStatus): void
	{
		foreach ($changedTaskStatus->usersRemoved as $userId)
		{
			$userId = (int)$userId;
			if ($userId > 0)
			{
				$command = new Command\Task\MarkDelegatedCommand($changedTaskStatus->task, $userId);
				$command->execute();
			}
		}
	}

	public function onDeletedTask(ChangedTaskStatus $changedTaskStatus): void
	{
		$this->markDeletedTaskActivity($changedTaskStatus);
	}

	private function markDeletedTaskActivity(ChangedTaskStatus $changedTaskStatus): void
	{
		$command = (new Timeline\Bizproc\Command\Task\MarkDeletedCommand($changedTaskStatus->task));
		$command->execute();
	}

	public function onCreateComment(ChangedCommentStatus $request): void
	{
		$comments = $this->getResponsibleUserComments($request);
		if (!$comments)
		{
			return;
		}

		$commentData = [
			'UNREAD_CNT' => $comments['UNREAD_CNT'],
			'LAST_COMMENT_DATE' => $comments['MODIFIED']?->getTimestamp(),
			'USERS' => $this->getUsers([$request->authorId]),
			'COMMENTS_VIEWED' => false,
			'VIEWED_BY' => [],
		];
		$data = $this->prepareWorkflowData($request->workflow->id, $request->authorId, $commentData);
		$provider = new Provider\Bizproc\Comment();
		$identifier = new ItemIdentifier($data->getEntityTypeId(), $data->getEntityId());
		$activity = $provider->find($request->workflow->id, $identifier);
		if ($activity)
		{
			\CCrmActivity::Update($activity['ID'], [
				'SETTINGS' => array_merge(
					$activity['SETTINGS'],
					$commentData
				),
			]);
		}
		elseif ((int)$commentData['UNREAD_CNT'] > 0 && $request->workflow->isWorkflowShowInTimeline())
		{
			// A row of the frozen storage existed exactly while the responsible had something unread, so the
			// comment the responsible wrote themselves starts no entry, as before.
			$this->onCreate($data, CategoryType::COMMENT_ADDED);
			$this->createActivity($data, $provider, true);
		}
	}

	public function onDeleteComment(ChangedCommentStatus $request): void
	{
		$comments = $this->getResponsibleUserComments($request);
		if (!$comments)
		{
			return;
		}

		$commentData = [
			'UNREAD_CNT' => $comments['UNREAD_CNT'],
			'LAST_COMMENT_DATE' => $comments['MODIFIED']?->getTimestamp(),
			'USERS' => $this->getUsers([$request->authorId]),
			'COMMENTS_VIEWED' => false,
			'VIEWED_BY' => [],
		];
		$data = $this->prepareWorkflowData($request->workflow->id, $request->authorId, $commentData);
		$provider = new Provider\Bizproc\Comment();
		$identifier = new ItemIdentifier($data->getEntityTypeId(), $data->getEntityId());
		$activity = $provider->find($request->workflow->id, $identifier);
		if ($activity)
		{
			\CCrmActivity::Update($activity['ID'], [
				'SETTINGS' => array_merge(
					$activity['SETTINGS'],
					$commentData
				),
				'COMPLETED' => (int)$commentData['UNREAD_CNT'] === 0 ? 'Y' : 'N',
			]);
		}
	}

	public function onViewedComment(ChangedCommentStatus $request): void
	{
		$comments = $this->getResponsibleUserComments($request);
		if (!$comments)
		{
			return;
		}

		$data = $this->prepareWorkflowData($request->workflow->id, $request->authorId);
		$identifier = new ItemIdentifier($data->getEntityTypeId(), $data->getEntityId());
		$provider = new Provider\Bizproc\Comment();
		$activity = $provider->find($request->workflow->id, $identifier);

		// A process carrying no activity of the discussion still writes the entry: the activity is started
		// by a comment the portal hears about after the switch (onCreateComment), so a process switched over
		// with unread already accumulated has none, and its first reading would otherwise go unrecorded.
		// An activity viewed before VIEWED_BY was kept has no list of readers, so its next reader of any kind
		// is written down once rather than lost.
		$viewedBy = $activity ? $this->getCommentReaders($activity['SETTINGS'] ?? []) : [];
		$wasViewedByAuthor = in_array($request->authorId, $viewedBy, true);

		if ($activity)
		{
			$manager = new Manager();
			$isWaitForClosure = $manager->getControlValue($manager::WAIT_FOR_CLOSURE_COMMENTS_OPTION) === 'Y';
			\CCrmActivity::Update($activity['ID'], [
				'SETTINGS' => array_merge(
					$activity['SETTINGS'],
					[
						'COMMENTS_VIEWED' => true,
						'VIEWED_BY' => $wasViewedByAuthor ? $viewedBy : [...$viewedBy, $request->authorId],
					]
				),
				'COMPLETED' => $isWaitForClosure ? 'N' : 'Y',
			]);
		}

		// The entry follows the turn of each reader from unviewed to viewed and not every signal of reading:
		// the same reader reading the same discussion again says the same thing, and the timeline of the
		// element is not to repeat it. Another reader is news of its own, as it always was.
		if (!$wasViewedByAuthor && $request->workflow->isWorkflowShowInTimeline())
		{
			$this->onCreate($data, CategoryType::COMMENT_READ);
		}
	}

	public function onCreateWorkflow(ChangedWorkflowStatus $changedWorkflowStatus): void
	{
		if ($changedWorkflowStatus->workflow->isWorkflowShowInTimeline())
		{
			$data = $this->prepareWorkflowData($changedWorkflowStatus->workflow->id);
			$this->onCreate($data, CategoryType::WORKFLOW_STARTED);
		}

		$this->sendCreateWorkflowAnalytics($changedWorkflowStatus);
	}

	private function sendCreateWorkflowAnalytics(ChangedWorkflowStatus $changedWorkflowStatus): void
	{
		$trackable = [
			\CBPDocumentEventType::Manual,
			\CBPDocumentEventType::Create,
		];

		if (!in_array($changedWorkflowStatus->documentEventType, $trackable, true))
		{
			return;
		}

		[$entityTypeId] = \CCrmBizProcHelper::resolveEntityId($changedWorkflowStatus->documentId);

		$event = new AnalyticsEvent('process_run', 'crm', 'bizproc_operations');
		$event
			->setSection(strtolower(\CCrmOwnerType::resolveName($entityTypeId)))
			->setType(
				$changedWorkflowStatus->documentEventType === \CBPDocumentEventType::Manual ? 'manual' : 'auto'
			)
			->setP1('timelineMode_' . ($changedWorkflowStatus->workflow->isWorkflowShowInTimeline() ? 'yes' : 'no'))
			->send()
		;
	}

	public function onCompleteWorkflow(ChangedWorkflowStatus $changedWorkflowStatus): void
	{
		if ($changedWorkflowStatus->workflow->isWorkflowShowInTimeline())
		{
			$workflowId = $changedWorkflowStatus->workflow->id;

			$settings = $this->getEfficiencyData($workflowId);
			$authorId = $this->getWorkflowAuthor($workflowId);
			$responsibleId = $this->getResponsibleId($changedWorkflowStatus->documentId);
			if (empty($authorId))
			{
				$authorId = $responsibleId;
			}
			$workflowAuthor = $this->getUser($authorId);

			$settings['WORKFLOW_STATUS'] = \CBPWorkflowStatus::Completed;
			$settings['WORKFLOW_STATUS_NAME'] = \CBPWorkflowStatus::Out(\CBPWorkflowStatus::Completed);
			$settings['WORKFLOW_AUTHOR'] = $workflowAuthor;

			$data = $this->prepareWorkflowData($workflowId, additionalData: $settings);
			$workflowParticipants = \CBPTaskService::getWorkflowParticipants($changedWorkflowStatus->workflow->id);
			$isManually = $changedWorkflowStatus->documentEventType === \CBPDocumentEventType::Manual;
			$isWorkflowParticipant = in_array($responsibleId, $workflowParticipants, true);
			$isAuthorResponsible = ($authorId === $responsibleId);
			if (
				($isManually && $isAuthorResponsible)
				|| ($isManually && !$isAuthorResponsible && $isWorkflowParticipant)
				|| (!$isManually && $isWorkflowParticipant)
			)
			{
				$provider = new Provider\Bizproc\Workflow();
				$this->createActivity($data, $provider);
			}

			$this->onCreate($data, CategoryType::WORKFLOW_COMPLETED);
		}

		$this->updateFacesInTaskActivity($changedWorkflowStatus->workflow);
	}

	public function onTerminateWorkflow(ChangedWorkflowStatus $changedWorkflowStatus): void
	{
		if ($changedWorkflowStatus->workflow->isWorkflowShowInTimeline())
		{
			$data = $this->prepareWorkflowData($changedWorkflowStatus->workflow->id);
			$this->onCreate($data, CategoryType::WORKFLOW_TERMINATED);
		}

		$this->updateFacesInTaskActivity($changedWorkflowStatus->workflow);
	}

	private function updateFacesInTaskActivity(Timeline\Bizproc\Data\Workflow $workflow): void
	{
		$command = new Timeline\Bizproc\Command\Task\UpdateFacesCommand($workflow);
		$command->execute();
	}

	private function prepareWorkflowData(string $workflowId, int $authorId = 0, array $additionalData = [])
	{
		$fields = \CBPStateService::getWorkflowStateInfo($workflowId);

		if (!is_array($fields))
		{
			throw new \Bitrix\Main\SystemException('Workflow state info should be an array');
		}

		[$entityTypeId, $entityId] = \CCrmBizProcHelper::resolveEntityId($fields['DOCUMENT_ID']);
		$status = (int)$fields['WORKFLOW_STATUS'];

		$settings = [
			'WORKFLOW_ID' => $fields['ID'],
			'WORKFLOW_TEMPLATE_ID' => $fields['WORKFLOW_TEMPLATE_ID'],
			'WORKFLOW_TEMPLATE_NAME' => $fields['WORKFLOW_TEMPLATE_NAME'],
			'WORKFLOW_STATUS' => $status,
			'WORKFLOW_STATUS_NAME' => \CBPWorkflowStatus::Out($status),
		];
		$startDuration = (new Data\Workflow($workflowId))->getStartDuration();
		if ($startDuration !== null)
		{
			$settings['WORKFLOW_START_DURATION'] = $startDuration;
		}

		if (!empty($additionalData))
		{
			$settings = array_merge($settings, $additionalData);
		}

		if (empty($authorId))
		{
			$authorId = $fields['STARTED_BY'] ?? $this->getResponsibleId($fields['DOCUMENT_ID']);
		}

		return new TimelineParams(
			$workflowId,
			$entityTypeId,
			(int)$entityId,
			$settings,
			(int)$authorId
		);
	}

	private function createActivity(
		TimelineParams $data,
		Provider\Base $provider,
		$incoming = false
	): \Bitrix\Main\Result
	{
		return $provider->createActivity(
			$provider::getProviderTypeId(),
			[
				'BINDINGS' => [
					[
						'OWNER_ID' => $data->getEntityId(),
						'OWNER_TYPE_ID' => $data->getEntityTypeId(),
					],
				],
				'RESPONSIBLE_ID' => $data->getAuthorId(),
				'SUBJECT' => $provider::getSubject(),
				'SETTINGS' => $data->getSettings(),
				'ORIGIN_ID' => $data->getWorkflowId(),
				'IS_INCOMING_CHANNEL' => $incoming ? 'Y' : 'N',
			]
		);
	}

	private function getUsers(array $userIds): array
	{
		if (!$userIds)
		{
			return [];
		}

		$userIterator = \Bitrix\Main\UserTable::query()
			->setSelect(['ID', 'NAME', 'LAST_NAME', 'SECOND_NAME'])
			->setFilter(['ID' => $userIds])
			->exec()
		;
		$users = [];
		while ($user = $userIterator->fetchObject())
		{
			$users[] = [
				'ID' => $user['ID'],
				'FULL_NAME' => \CUser::FormatName(
					\CSite::GetNameFormat(),
					[
						'NAME' => $user->getName(),
						'LAST_NAME' => $user->getLastName(),
						'SECOND_NAME' => $user->getSecondName(),
					],
					false,
					false
				),
			];
		}

		return $users;
	}

	private function getTaskNameById(int $taskId): ?string
	{
		$task = \Bitrix\Bizproc\Workflow\Task\TaskTable::getRow([
			'filter' => ['ID' => $taskId],
			'select' => ['NAME'],
		]);
		if (isset($task))
		{
			return $task['NAME'];
		}

		return null;
	}

	private function getCommentData(string $workflowId, int $userId): array|false
	{
		return WorkflowUserCommentTable::query()
			->setFilter([
				'=WORKFLOW_ID' => $workflowId,
				'=USER_ID' => $userId,
			])
			->setSelect([
				'MODIFIED',
				'UNREAD_CNT',
			])
			->fetch()
		;
	}

	/**
	 * Who has read the discussion since its last comment was written or taken back, as kept in the
	 * settings of the activity of the discussion.
	 *
	 * @return list<int>
	 */
	private function getCommentReaders(array $settings): array
	{
		$viewedBy = $settings['VIEWED_BY'] ?? [];
		if (!is_array($viewedBy))
		{
			return [];
		}

		return array_values(array_unique(array_filter(array_map('intval', $viewedBy), static fn($id) => $id > 0)));
	}

	/**
	 * What the one responsible for the element has of the discussion of the process: how much of it they
	 * have not read and when it was last written in. null - they have nothing to do with the discussion,
	 * and the timeline of the element is left alone, exactly as when b_bp_workflow_user_comment held no row
	 * for them.
	 *
	 * The answer comes with the signal now: bizproc holds the discussion in a chat and its table is frozen.
	 * The table is still read when the signal carries no answer, because the modules of a portal are
	 * updated apart and crm may be updated before bizproc.
	 */
	private function getResponsibleUserComments(ChangedCommentStatus $request): ?array
	{
		$responsibleId = $this->getResponsibleId($request->documentId);

		if ($request->commentInfo)
		{
			$unreadCount = $request->commentInfo->getUnreadCount($responsibleId);

			return $unreadCount === null ? null : [
				'UNREAD_CNT' => $unreadCount,
				'MODIFIED' => $request->commentInfo->getLastCommentAt($responsibleId),
			];
		}

		return $this->getCommentData($request->workflow->id, $responsibleId) ?: null;
	}

	private function createTimelineEntry(
		TimelineParams $data,
		int $categoryType,
		ChangedTaskStatus $changedTaskStatus
	)
	{
		$responsibleId = $this->getResponsibleId($changedTaskStatus->documentId);
		$userIds = array_column($changedTaskStatus->task->getUsers(), 'ID');
		$isUserTaskParticipant = in_array($responsibleId, $userIds, true);
		$isAccessControlEnabled = $changedTaskStatus->task->getAccessControl();

		if (!$isUserTaskParticipant && $isAccessControlEnabled)
		{
			return;
		}

		$this->onCreate($data, $categoryType);
	}

	public function onCreate(TimelineParams $data, int $typeCategoryId): void
	{
		if (empty($data->getEntityTypeId()) && empty($data->getEntityId()))
		{
			return;
		}

		$bindings[] = [
			'ENTITY_TYPE_ID' => $data->getEntityTypeId(),
			'ENTITY_ID' => $data->getEntityId(),
		];
		$authorId = $data->getAuthorId();
		$params = [
			'TYPE_CATEGORY_ID' => $typeCategoryId,
			'ENTITY_TYPE_ID' => $data->getEntityTypeId(),
			'ENTITY_ID' => $data->getEntityId(),
			'AUTHOR_ID' => ($authorId > 0) ? $authorId : self::getCurrentOrDefaultAuthorId(),
			'SETTINGS' => $data->getSettings(),
			'BINDINGS' => $bindings,
		];

		if ($data->hasAssociatedEntityTypeId())
		{
			$params['ASSOCIATED_ENTITY_TYPE_ID'] = $data->getAssociatedEntityTypeId();
		}

		if ($data->hasAssociatedEntityId())
		{
			$params['ASSOCIATED_ENTITY_ID'] = $data->getAssociatedEntityId();
		}

		$timelineEntryId = $this->getTimelineEntryFacade()->create(
			Facade::BIZPROC,
			$params
		);
		if ($timelineEntryId <= 0)
		{
			return;
		}

		foreach ($bindings as $binding)
		{
			$this->sendPullEventOnAdd(
				new ItemIdentifier($binding['ENTITY_TYPE_ID'], $binding['ENTITY_ID']),
				$timelineEntryId
			);
		}
	}

	public function prepareHistoryDataModel(array $data, array $options = null): array
	{
		return $data;
	}

	private function getResponsibleId(array $documentId): int
	{
		return \CCrmBizProcHelper::getDocumentResponsibleId($documentId);
	}
}
