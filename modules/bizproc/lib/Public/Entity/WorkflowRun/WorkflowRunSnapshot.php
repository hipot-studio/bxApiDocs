<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\WorkflowRun;

use Bitrix\Main\Type\DateTime;

/**
 * What is known about a run at the moment of an event, taken from memory without queries.
 * Scanners build it by this constructor.
 */
final readonly class WorkflowRunSnapshot
{
	/**
	 * @param int $status a status of \CBPWorkflowStatus
	 * @param ?int $startedBy the target user of the run
	 * @param bool $isDebug a test run or a run of the debugger
	 * @param ?string $loopOriginWorkflowId the handler run at the start of the guarded chain
	 */
	public function __construct(
		public string $workflowId,
		public int $templateId,
		public int $status,
		public array $complexDocumentId,
		public array $complexDocumentType,
		public ?int $startedBy,
		public DateTime $occurredAt,
		public bool $isDebug,
		public bool $isLoopGuarded,
		public ?string $loopOriginWorkflowId,
	)
	{
	}
}
