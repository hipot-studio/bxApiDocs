<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * What happens when the task is overdue (DTO-01). The subtype carries its own settings, so an
 * incomplete action cannot be built at all: auto-rejection without an exit button and a
 * reassignment without a recipient are rejected by the parsing (AC-035/AC-036).
 */
abstract class OverdueAction implements Arrayable
{
	abstract public function getType(): OverdueActionType;

	public function toArray(): array
	{
		return ['Type' => $this->getType()->value];
	}
}
