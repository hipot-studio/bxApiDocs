<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Stall;

use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowWaitType;
use CBPActivity;

/**
 * The wait of an idle run: its type, the task it waits for, and the root of the run if the state was unpacked to
 * tell the type, so the caller reads the marker of the base from it with no second unpacking.
 */
final class WaitClassification
{
	private function __construct(
		public readonly WorkflowWaitType $type,
		public readonly ?int $taskId = null,
		public readonly ?string $taskName = null,
		public readonly ?CBPActivity $loadedRoot = null,
	)
	{
	}

	public static function none(?CBPActivity $loadedRoot = null): self
	{
		return new self(WorkflowWaitType::None, loadedRoot: $loadedRoot);
	}

	public static function task(int $taskId, string $taskName): self
	{
		return new self(WorkflowWaitType::Task, $taskId, $taskName);
	}

	public static function timer(CBPActivity $loadedRoot): self
	{
		return new self(WorkflowWaitType::Timer, loadedRoot: $loadedRoot);
	}

	public static function externalEvent(CBPActivity $loadedRoot): self
	{
		return new self(WorkflowWaitType::ExternalEvent, loadedRoot: $loadedRoot);
	}

	/** The same wait without the root of the run: what is kept of a classification within a pass. */
	public function withoutRoot(): self
	{
		return $this->loadedRoot === null ? $this : new self($this->type, $this->taskId, $this->taskName);
	}

	/** Whether the run waits for something that resumes it: the mode «Зависание» does not fire on it. */
	public function isLegitimateWait(): bool
	{
		return $this->type !== WorkflowWaitType::None;
	}
}
