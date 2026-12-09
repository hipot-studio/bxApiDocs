<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl\RunStarted;

use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunSnapshot;
use Bitrix\Main\Messenger\Entity\AbstractMessage;
use Bitrix\Main\Type\DateTime;

/**
 * One accepted start of a run of the new designer some node «Процесс запущен» may listen to: the snapshot of the run
 * taken from memory at its creation, the type of the start and the parent run. The names of the properties are the
 * keys of the stored JSON, so the message is restored by the standard {@see self::createFromData()}.
 */
final class RunStartedMessage extends AbstractMessage
{
	/**
	 * @param int $status a status of \CBPWorkflowStatus, always the one of a created run
	 * @param ?int $startedBy the target user of the run
	 * @param int $startedAt the timestamp of the start the state of the run is written with
	 * @param string $runStartType a value of {@see \Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunStartType}
	 * @param ?string $parentWorkflowId the parent run of a child, null for any other start
	 */
	public function __construct(
		public readonly string $workflowId,
		public readonly int $templateId,
		public readonly int $status,
		public readonly array $documentId,
		public readonly array $documentType,
		public readonly ?int $startedBy,
		public readonly int $startedAt,
		public readonly string $runStartType,
		public readonly ?string $parentWorkflowId,
	)
	{
	}

	/**
	 * The run as the foundation of the process control nodes takes it: a run under the marker against loops, a test
	 * run and a debug never get a message, so the snapshot is neither of them.
	 */
	public function toSnapshot(): WorkflowRunSnapshot
	{
		return new WorkflowRunSnapshot(
			workflowId: $this->workflowId,
			templateId: $this->templateId,
			status: $this->status,
			complexDocumentId: $this->documentId,
			complexDocumentType: $this->documentType,
			startedBy: $this->startedBy,
			occurredAt: DateTime::createFromTimestamp($this->startedAt),
			isDebug: false,
			isLoopGuarded: false,
			loopOriginWorkflowId: null,
		);
	}

	public function jsonSerialize(): array
	{
		return [
			'workflowId' => $this->workflowId,
			'templateId' => $this->templateId,
			'status' => $this->status,
			'documentId' => $this->documentId,
			'documentType' => $this->documentType,
			'startedBy' => $this->startedBy,
			'startedAt' => $this->startedAt,
			'runStartType' => $this->runStartType,
			'parentWorkflowId' => $this->parentWorkflowId,
		];
	}
}
