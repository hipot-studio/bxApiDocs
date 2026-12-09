<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TestRun\Dto;

/**
 * Summary of the test run the user has open on a template. The link to the document is built by the
 * controller of the designer, so it is none of the service.
 */
final class ActiveRun
{
	/**
	 * @param array $documentId `[moduleId, entity, documentId]`
	 * @param float $startTime Unix time of the start, in seconds
	 * @param string[] $waitingBlockIds Nodes the process waited in at its last save; a skip of the wait reads the process itself
	 * @param RunSummary|null $summary Plan confirmed at the start; none for the runs started without one
	 * @param PendingTask[]|null $pendingTasks Tasks the process waits for; null where the status does not read them
	 */
	public function __construct(
		public readonly int $sessionId,
		public readonly ?string $workflowId,
		public readonly array $documentId,
		public readonly string $blockId,
		public readonly int $draftId,
		public readonly float $startTime,
		public readonly array $waitingBlockIds = [],
		public readonly ?RunSummary $summary = null,
		public readonly ?array $pendingTasks = null,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'sessionId' => $this->sessionId,
			'workflowId' => $this->workflowId,
			'documentId' => $this->documentId,
			'blockId' => $this->blockId,
			'draftId' => $this->draftId,
			'startTime' => $this->startTime,
			'waitingBlockIds' => $this->waitingBlockIds,
			'summary' => $this->summary?->toArray(),
			...($this->pendingTasks === null ? [] : [
				'pendingTasks' => array_map(
					static fn(PendingTask $task): array => $task->toArray(),
					$this->pendingTasks,
				),
			]),
		];
	}
}
