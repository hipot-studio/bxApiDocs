<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl;

/**
 * The root activity of a run that keeps the decision of the runtime about the chain of the run, see
 * {@see LoopGuard}. The mark is neither a property nor a parameter of the root: no setting of a node, no parameter
 * or variable of a template sets it, and it is not moved into the read-only data. It travels with the stored tree.
 *
 * Null: no decision - the run was stored before the mark existed or was created past the runtime.
 * '': the run is outside any chain.
 * A run id: the handler run at the start of the chain of the run.
 */
interface LoopGuardHolder
{
	public function getLoopGuardMark(): ?string;

	public function setLoopGuardMark(string $originWorkflowId): void;
}
