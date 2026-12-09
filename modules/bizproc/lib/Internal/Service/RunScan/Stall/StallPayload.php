<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Stall;

use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessStallTrigger;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowWaitType;
use Bitrix\Main\Type\DateTime;

/**
 * The fields a firing of the node «Процесс не продвигается» hands to the handler. The idle time is counted from the
 * last progress of the run (MODIFIED) to the moment of the firing.
 */
final class StallPayload
{
	public readonly DateTime $lastProgressAt;
	public readonly int $idleSeconds;

	public function __construct(
		DateTime $lastProgressAt,
		DateTime $firedAt,
		public readonly WorkflowWaitType $waitType,
		public readonly ?int $taskId = null,
		public readonly ?string $taskName = null,
	)
	{
		$this->lastProgressAt = clone $lastProgressAt;
		$this->idleSeconds = max(0, $firedAt->getTimestamp() - $lastProgressAt->getTimestamp());
	}

	/** The idle time as a text to the minute, «1 час 20 минут». */
	public function getIdleText(): string
	{
		$seconds = $this->idleSeconds >= 60 ? $this->idleSeconds - $this->idleSeconds % 60 : $this->idleSeconds;

		return trim(\CBPHelper::formatTimePeriod($seconds));
	}

	/**
	 * The data of the event the handler is started with: plain values only, the moment of the last progress as a
	 * Unix timestamp, the way the base hands its moments
	 * ({@see \Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger::FIELD_STARTED_AT}):
	 * the queue of the starts carries the data as JSON, and an object of a moment does not survive it.
	 */
	public function toPayload(): array
	{
		$isTask = $this->waitType === WorkflowWaitType::Task;

		return [
			ProcessStallTrigger::FIELD_LAST_PROGRESS_AT => $this->lastProgressAt->getTimestamp(),
			ProcessStallTrigger::FIELD_IDLE_SECONDS => $this->idleSeconds,
			ProcessStallTrigger::FIELD_IDLE_TEXT => $this->getIdleText(),
			ProcessStallTrigger::FIELD_WAIT_TYPE => $this->waitType->value,
			ProcessStallTrigger::FIELD_TASK_ID => $isTask ? $this->taskId : null,
			ProcessStallTrigger::FIELD_TASK_NAME => $isTask ? $this->taskName : null,
		];
	}
}
