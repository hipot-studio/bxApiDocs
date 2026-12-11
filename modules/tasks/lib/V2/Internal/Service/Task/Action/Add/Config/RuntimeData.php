<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\Config;

use Bitrix\Tasks\Internals\TaskObject;
use Bitrix\Tasks\Processor;
use Bitrix\Tasks\V2\Internal\Service\Task\Prepare\Add\CheckListLinkContext;

class RuntimeData
{
	private ?Processor\Task\Result $shiftResult;
	private bool $isCommentAdded;
	private bool $clientDeadlineProvided;
	private array $fields;
	private array $fullTaskData;
	private TaskObject $task;
	private array $clonedAttachmentIds = [];
	private ?CheckListLinkContext $checkListLinkAnnouncement = null;

	public function __construct(
		?Processor\Task\Result $shiftResult = null,
		bool $isCommentAdded = false,
		bool $clientDeadlineProvided = false,
	)
	{
		$this->shiftResult = $shiftResult;
		$this->isCommentAdded = $isCommentAdded;
		$this->clientDeadlineProvided = $clientDeadlineProvided;
	}

	public function getShiftResult(): ?Processor\Task\Result
	{
		return $this->shiftResult;
	}

	/**
	 * The link written inside the transaction, kept here until the transaction is over: both announcements it
	 * owes the portal leave in a background job, and a queued job survives a rollback the task does not.
	 */
	public function getCheckListLinkAnnouncement(): ?CheckListLinkContext
	{
		return $this->checkListLinkAnnouncement;
	}

	public function setCheckListLinkAnnouncement(?CheckListLinkContext $context): RuntimeData
	{
		$this->checkListLinkAnnouncement = $context;

		return $this;
	}

	public function setShiftResult(?Processor\Task\Result $shiftResult): RuntimeData
	{
		$this->shiftResult = $shiftResult;

		return $this;
	}

	public function isCommentAdded(): bool
	{
		return $this->isCommentAdded;
	}

	public function setIsCommentAdded(bool $isCommentAdded): RuntimeData
	{
		$this->isCommentAdded = $isCommentAdded;

		return $this;
	}

	/**
	 * Whether the client supplied a deadline itself. Captured before the add
	 * prepare pipeline may substitute the user's default auto deadline, so the
	 * onboarding SC-003 counter can tell a manual deadline apart from an
	 * automatically applied one.
	 */
	public function isClientDeadlineProvided(): bool
	{
		return $this->clientDeadlineProvided;
	}

	public function setClientDeadlineProvided(bool $clientDeadlineProvided): RuntimeData
	{
		$this->clientDeadlineProvided = $clientDeadlineProvided;

		return $this;
	}

	public function getFields(): array
	{
		return $this->fields;
	}

	public function setFields(array $fields): RuntimeData
	{
		$this->fields = $fields;

		return $this;
	}

	public function getFullTaskData(): array
	{
		return $this->fullTaskData;
	}

	public function setFullTaskData(array $fullTaskData): RuntimeData
	{
		$this->fullTaskData = $fullTaskData;

		return $this;
	}

	public function getClonedAttachmentIds(): array
	{
		return $this->clonedAttachmentIds;
	}

	public function setClonedAttachmentIds(array $ids): static
	{
		$this->clonedAttachmentIds = $ids;

		return $this;
	}

	public function getTask(): TaskObject
	{
		return $this->task;
	}

	public function setTask(TaskObject $task): RuntimeData
	{
		$this->task = $task;

		return $this;
	}
}