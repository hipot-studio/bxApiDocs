<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * The bounds of the chain of the sequential mode as the task node walks it. The steps themselves come from
 * the chain value ({@see \Bitrix\Bizproc\BaseType\Value\UserIterator}) one at a time, already resolved to
 * user ids; what is left here is how far and how wide the node walks them.
 */
final class ChainPlan
{
	/**
	 * The depth of the chain, the ceiling the ADR names. Every step is a task of its own with its own
	 * timers and its own lines in the journal, and the source of the steps is a value of the document in
	 * the general case - so an unbounded chain is an unbounded number of them made by one process.
	 */
	public const MAX_STEPS = 20;

	/**
	 * The executors of one step. A node of the structure whose business process setting names its employees
	 * is authorized whole, so the size of a step says nothing about a mistake of the author. A step wider than
	 * this is cut down to it and the journal says so - a bound that refused the step instead would turn the
	 * size of the company into a failed approval.
	 */
	public const MAX_STEP_USERS = 500;

	private function __construct()
	{
	}
}
