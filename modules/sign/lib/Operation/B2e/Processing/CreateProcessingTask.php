<?php

namespace Bitrix\Sign\Operation\B2e\Processing;

use Bitrix\Main;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Item;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Integration\Tasks\ProcessingTaskService;
use Bitrix\Sign\Type\Document\ProcessingMethod;
use Bitrix\Sign\Type\DocumentStatus;

/**
 * Puts the task of the processing on the responsible once a document of an employee has ended as
 * accepted. One application is one task, and the document is done whatever the task does: a failure
 * here never takes the acceptance back.
 */
final class CreateProcessingTask implements Contract\Operation
{
	public const RESULT_TASK_ID = ProcessingTaskService::RESULT_TASK_ID;
	public const RESULT_TASK_TITLE = ProcessingTaskService::RESULT_TASK_TITLE;

	public const ERROR_TASK_ALREADY_TAKEN = 'SIGN_PROCESSING_TASK_ALREADY_TAKEN';

	private const LOCK_NAME_PREFIX = 'sign_processing_task_';

	private readonly DocumentRepository $documentRepository;
	private ?ProcessingTaskService $taskService;

	public function __construct(
		private Item\Document $document,
		?DocumentRepository $documentRepository = null,
		?ProcessingTaskService $taskService = null,
	)
	{
		$this->documentRepository = $documentRepository ?? Container::instance()->getDocumentRepository();
		// Asked of the container only once a task is really due: the operation is built on every
		// completion of a B2E document, and most of them are due none.
		$this->taskService = $taskService;
	}

	public function launch(): Main\Result
	{
		$result = new Main\Result();

		$documentId = $this->document->id ?? 0;
		if ($documentId < 1)
		{
			return $result->addError(new Main\Error('Empty document ID.'));
		}

		if (!$this->isTaskDue($this->document))
		{
			return $result;
		}

		// The lock is taken before the module of tasks is reached and not after: two callbacks of one
		// document would otherwise both create a task and only one of them would be written down, and
		// the other task would be left orphaned on the responsible with nothing pointing at it.
		if (!$this->acquireLock($documentId))
		{
			return $result;
		}

		try
		{
			return $this->createUnderLock($documentId);
		}
		finally
		{
			$this->releaseLock($documentId);
		}
	}

	/**
	 * The document is read anew under the lock: whether a task is due is decided by the state of the
	 * document, and the holder of the lock before this one could have created the task already.
	 */
	private function createUnderLock(int $documentId): Main\Result
	{
		$document = $this->documentRepository->getById($documentId);
		if ($document === null)
		{
			return (new Main\Result())->addError(new Main\Error('Document is not found.'));
		}

		if (!$this->isTaskDue($document))
		{
			return new Main\Result();
		}

		$result = $this->createTask($document, $documentId);
		if ($result->getErrorCollection()->getErrorByCode(self::ERROR_TASK_ALREADY_TAKEN))
		{
			// the document has its task, so the history and the responsible have nothing to learn
			$this->logLeftoverTask($result);

			return $result;
		}

		$this->recordInHistory($document, $result);
		$this->notifyOfFailure($document, $result);

		return $result;
	}

	private function createTask(Item\Document $document, int $documentId): Main\Result
	{
		$result = new Main\Result();

		$createResult = $this->getTaskService()->createForDocument($document);
		if (!$createResult->isSuccess())
		{
			return $result->addErrors($createResult->getErrors());
		}

		$taskId = (int)($createResult->getData()[ProcessingTaskService::RESULT_TASK_ID] ?? 0);
		if ($taskId < 1)
		{
			return $result->addError(new Main\Error('Task is created without an id.'));
		}

		// The conditional write is the second line of defence behind the lock: it refuses to overwrite
		// a task somebody else wrote down, and a refusal here means the created task belongs to nobody.
		if (!$this->documentRepository->setTaskIdIfEmpty($documentId, $taskId))
		{
			return $result->addError(
				new Main\Error(
					'Document already carries a task of the processing.',
					self::ERROR_TASK_ALREADY_TAKEN,
					['documentId' => $documentId, 'taskId' => $taskId],
				),
			);
		}

		$this->document->taskId = $taskId;

		return $result->setData([
			self::RESULT_TASK_ID => $taskId,
			self::RESULT_TASK_TITLE => (string)($createResult->getData()[ProcessingTaskService::RESULT_TASK_TITLE] ?? ''),
		]);
	}

	/**
	 * The history of the document is where the fate of the task is read, and it keeps both endings -
	 * a created task with its link and a creation that did not happen.
	 */
	private function recordInHistory(Item\Document $document, Main\Result $result): void
	{
		$eventHandlerService = Container::instance()->getEventHandlerService();
		$taskId = (int)($result->getData()[self::RESULT_TASK_ID] ?? 0);

		if (!$result->isSuccess() || $taskId < 1)
		{
			$eventHandlerService->handleProcessingTaskFailed($document);

			return;
		}

		$eventHandlerService->handleProcessingTaskCreated(
			$document,
			$taskId,
			(string)($result->getData()[self::RESULT_TASK_TITLE] ?? ''),
		);
	}

	/**
	 * The responsible learns from the bot of a task that did not happen, and of a created one from the
	 * module of tasks alone. The clerk and the representative who have the card open get a live warning
	 * of the same failure.
	 *
	 * The notice is a side effect of the failure and not a part of it, so its own failure is only logged.
	 */
	private function notifyOfFailure(Item\Document $document, Main\Result $result): void
	{
		$isTaskCreated = $result->isSuccess() && (int)($result->getData()[self::RESULT_TASK_ID] ?? 0) > 0;
		if ($isTaskCreated)
		{
			return;
		}

		$isResponsibleNotAssignable = (bool)$result->getErrorCollection()->getErrorByCode(
			ProcessingTaskService::ERROR_RESPONSIBLE_NOT_ASSIGNABLE,
		);

		// the clerk with the document open is warned at once; nothing is kept for later
		Container::instance()->getPullService()->sendProcessingTaskFailed(
			$document,
			[$document->createdById, $document->representativeId],
			$isResponsibleNotAssignable,
		);

		// a responsible the task may not be put on is not told of the application either
		if ($isResponsibleNotAssignable)
		{
			Container::instance()->getLogger()->warning(
				'Processing task of document {documentId} is not created: the user who set the template up '
				. 'may not assign a task to the responsible',
				['documentId' => $document->id],
			);

			return;
		}

		$noticeResult = Container::instance()->getHrBotMessageService()->handleProcessingTaskFailed($document);
		if (!$noticeResult->isSuccess())
		{
			Container::instance()->getLogger()->error(
				'Failed to tell the responsible of document {documentId} about the processing task: {errors}',
				[
					'documentId' => $document->id,
					'errors' => implode('; ', $noticeResult->getErrorMessages()),
				],
			);
		}
	}

	/**
	 * The task created by the losing run points at nothing, so it is left for an administrator to find.
	 */
	private function logLeftoverTask(Main\Result $result): void
	{
		$error = $result->getErrorCollection()->getErrorByCode(self::ERROR_TASK_ALREADY_TAKEN);
		$customData = (array)$error?->getCustomData();

		Container::instance()->getLogger()->warning(
			'Processing task {taskId} is left without a document: document {documentId} already carries a task',
			[
				'taskId' => $customData['taskId'] ?? 0,
				'documentId' => $customData['documentId'] ?? 0,
			],
		);
	}

	private function getTaskService(): ProcessingTaskService
	{
		return $this->taskService ??= Container::instance()->getProcessingTaskService();
	}

	/**
	 * A task is due to an accepted application of an employee whose template
	 * asked for one and has none yet. Signing by the representative keeps its own way of working, and
	 * a cancelled application never gets a task.
	 */
	private function isTaskDue(Item\Document $document): bool
	{
		return $document->isInitiatedByEmployee()
			&& in_array($document->processingMethod, [ProcessingMethod::REVIEW, ProcessingMethod::AUTO], true)
			&& $document->taskEnabled
			&& ($document->taskId ?? 0) < 1
			&& $document->status === DocumentStatus::DONE
		;
	}

	/**
	 * Zero timeout: a document another callback is already putting a task for is refused right away
	 * instead of holding the request until it is done.
	 *
	 * @see \Bitrix\Sign\Service\Sign\MemberService::setupB2eMembers() the lock of the composition,
	 *      taken by the same two rules
	 */
	private function acquireLock(int $documentId): bool
	{
		return Main\Application::getConnection()->lock(self::LOCK_NAME_PREFIX . $documentId, 0);
	}

	private function releaseLock(int $documentId): bool
	{
		return Main\Application::getConnection()->unlock(self::LOCK_NAME_PREFIX . $documentId);
	}
}
