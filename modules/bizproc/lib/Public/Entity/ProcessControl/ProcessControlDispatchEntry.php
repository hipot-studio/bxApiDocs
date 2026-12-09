<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\ProcessControl;

/**
 * The result of a dispatched event for one handler template, or for one node of it when addressed.
 */
final readonly class ProcessControlDispatchEntry
{
	/**
	 * @param ?string $triggerName null when every subscribed node of the handler was tried
	 * @param ?string $refusal a refusal code of the status Refused
	 * @param list<string> $workflowIds the started runs
	 * @param list<string> $errors
	 */
	public function __construct(
		public int $handlerTemplateId,
		public ?string $triggerName,
		public ProcessControlDispatchStatus $status,
		public ?string $refusal = null,
		public array $workflowIds = [],
		public array $errors = [],
	)
	{
	}
}
