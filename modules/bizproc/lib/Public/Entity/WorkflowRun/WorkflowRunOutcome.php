<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\WorkflowRun;

/**
 * How a run ended: the run, the reason, who stopped it, the title of the state of the stop
 * and its first unhandled error.
 */
final readonly class WorkflowRunOutcome
{
	public function __construct(
		public WorkflowRunSnapshot $run,
		public WorkflowFinishReason $reason,
		public ?int $stoppedByUserId,
		public ?string $stoppedByWorkflowId,
		public ?WorkflowRunFault $firstFault,
		public ?string $stateTitle = null,
	)
	{
	}

	/**
	 * The form of the outcome in the payload of the event of the process control nodes and in the queue.
	 * The run is not here: its data are the common fields of a node.
	 *
	 * @return array{
	 *     reason: string,
	 *     stoppedByUserId: ?int,
	 *     stoppedByWorkflowId: ?string,
	 *     stateTitle: ?string,
	 *     firstFault: ?array,
	 * }
	 */
	public function toArray(): array
	{
		return [
			'reason' => $this->reason->value,
			'stoppedByUserId' => $this->stoppedByUserId,
			'stoppedByWorkflowId' => $this->stoppedByWorkflowId,
			'stateTitle' => $this->stateTitle,
			'firstFault' => $this->firstFault?->toArray(),
		];
	}
}
