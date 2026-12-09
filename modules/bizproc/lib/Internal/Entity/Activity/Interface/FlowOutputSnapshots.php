<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\Interface;

/** An activity that puts snapshots of its outputs into the property context of the admissions it emits. */
interface FlowOutputSnapshots
{
	/** Whether a reader holding the snapshot of this generation may use it instead of the live outputs. */
	public function isOutputSnapshotCurrent(int $generation): bool;
}
