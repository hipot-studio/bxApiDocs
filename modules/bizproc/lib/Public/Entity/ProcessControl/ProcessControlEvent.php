<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\ProcessControl;

use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunSnapshot;
use Bitrix\Main\Type\DateTime;

/**
 * An event of a source template the process control nodes are dispatched with.
 * Without a target every subscribed node is tried, with it only the addressed one.
 */
final readonly class ProcessControlEvent
{
	public DateTime $occurredAt;

	/**
	 * @param array<string, mixed> $payload the own data of the kind, added to the common fields
	 * @param ?DateTime $occurredAt null means now
	 */
	public function __construct(
		public ProcessControlEventKind $kind,
		public int $sourceTemplateId,
		public ?WorkflowRunSnapshot $run,
		public bool $isExcluded = false,
		public array $payload = [],
		?DateTime $occurredAt = null,
		public ?ProcessControlTarget $target = null,
	)
	{
		$this->occurredAt = $occurredAt ?? new DateTime();
	}
}
