<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * Overdue action: finish the task by the configured button, as if the executor had pressed it.
 */
final class AutoRejectAction extends OverdueAction
{
	public function __construct(
		public readonly string $buttonId,
	) {}

	public function getType(): OverdueActionType
	{
		return OverdueActionType::AutoReject;
	}

	public function toArray(): array
	{
		return parent::toArray() + ['ButtonId' => $this->buttonId];
	}
}
