<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\WorkflowRun;

/**
 * Explicit cause of a stop of a run and who stopped it, passed down the stop paths of the runtime.
 * The title of the state of the stop is carried by the cause of the node «Terminate process» only: in the kill mode
 * the runtime gets no title of its own.
 */
final readonly class WorkflowStopCause
{
	private function __construct(
		public WorkflowFinishReason $reason,
		public ?int $userId = null,
		public ?string $initiatorWorkflowId = null,
		public ?string $stateTitle = null,
	)
	{
	}

	public static function manual(int $userId): self
	{
		return new self(WorkflowFinishReason::Manual, userId: $userId);
	}

	public static function terminateNode(string $initiatorWorkflowId, ?string $stateTitle = null): self
	{
		return new self(
			WorkflowFinishReason::TerminateNode,
			initiatorWorkflowId: $initiatorWorkflowId,
			stateTitle: $stateTitle === '' ? null : $stateTitle,
		);
	}

	public static function documentDeleted(?int $userId = null): self
	{
		return new self(WorkflowFinishReason::DocumentDeleted, userId: $userId);
	}

	public static function publication(?int $userId = null): self
	{
		return new self(WorkflowFinishReason::Publication, userId: $userId);
	}

	public static function system(): self
	{
		return new self(WorkflowFinishReason::System);
	}
}
