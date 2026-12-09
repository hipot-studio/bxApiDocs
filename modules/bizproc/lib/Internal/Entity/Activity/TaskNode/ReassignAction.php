<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * Overdue action: hand the task over to other executors, optionally with a new deadline.
 */
final class ReassignAction extends OverdueAction
{
	public function __construct(
		/** @var list<string> */
		public readonly array $users,
		public readonly ?Deadline $newDeadline = null,
	) {}

	public function getType(): OverdueActionType
	{
		return OverdueActionType::Reassign;
	}

	public function toArray(): array
	{
		$result = parent::toArray() + ['Users' => $this->users];

		if ($this->newDeadline !== null)
		{
			$result['NewDeadline'] = $this->newDeadline->toArray();
		}

		return $result;
	}
}
