<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowState;

/**
 * @see TasksPresenceHolder
 */
trait TasksPresenceMarkTrait
{
	protected ?string $tasksPresence = null;

	public function getTasksPresence(): ?string
	{
		return $this->tasksPresence;
	}

	public function setTasksPresence(string $mark): void
	{
		if ($mark !== 'N' && $mark !== 'Y')
		{
			throw new \InvalidArgumentException('Unknown tasks presence mark: ' . $mark);
		}

		if ($this->tasksPresence === 'Y')
		{
			return;
		}

		$this->tasksPresence = $mark;
	}
}
