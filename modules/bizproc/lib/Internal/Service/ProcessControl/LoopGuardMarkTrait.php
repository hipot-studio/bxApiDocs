<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl;

/**
 * @see LoopGuardHolder
 */
trait LoopGuardMarkTrait
{
	protected ?string $loopGuardMark = null;

	public function getLoopGuardMark(): ?string
	{
		return $this->loopGuardMark;
	}

	public function setLoopGuardMark(string $originWorkflowId): void
	{
		$this->loopGuardMark = $originWorkflowId;
	}
}
