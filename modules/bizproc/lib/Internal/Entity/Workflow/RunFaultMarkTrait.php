<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Workflow;

use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunFault;

/**
 * @see RunFaultHolder
 */
trait RunFaultMarkTrait
{
	/** The array form keeps the stored tree free of objects of the record. */
	private ?array $runFault = null;

	public function getRunFault(): ?WorkflowRunFault
	{
		return $this->runFault === null ? null : WorkflowRunFault::fromArray($this->runFault);
	}

	public function markRunFault(WorkflowRunFault $fault): bool
	{
		if ($this->runFault !== null)
		{
			return false;
		}

		$this->runFault = $fault->toArray();

		return true;
	}
}
