<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowState;

/**
 * The root activity of a workflow that keeps one budget of loop iterations for every loop of the process.
 * The budget lives as long as the workflow instance: it is not renewed when the workflow resumes.
 */
interface IterationBudgetHolder
{
	public function consumeIterationBudget(int $count = 1): void;

	public function isIterationBudgetExhausted(): bool;

	/** Zero means no limit. */
	public function getIterationBudgetLimit(): int;
}
