<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowState;

/**
 * The root activity of a workflow that knows whether the workflow has participants of tasks.
 * Null: unknown (the tree was stored before the mark existed), 'N': no participants, 'Y': there are.
 */
interface TasksPresenceHolder
{
	public function getTasksPresence(): ?string;

	public function setTasksPresence(string $mark): void;
}
