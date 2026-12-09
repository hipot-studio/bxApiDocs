<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Dto;

use Bitrix\Bizproc\Internal\Entity\Document\DocumentComplexType;
use Bitrix\Bizproc\Internal\Service\Approval\Ai\CallBudget;

/**
 * What one stage of a run knows about the task it is deciding: whose task it is, which task and of what
 * document, the answers the previous stages already received and what the task may still spend on the
 * model.
 *
 * Neither the answers nor the budget belong to the context itself, and that is the point. The context
 * holds its performer in a readonly field and lives one handling of one message, while an answer has to
 * survive the stages of a run and the limit is per task and shared by every performer of it - so both
 * come from the state of the task ({@see TaskState}, {@see CallBudget}) and the context only carries
 * them to the engine.
 *
 * A run whose task has no stored state yet - the usual case of a first stage - gets an empty state and a
 * budget of its own: the row of the state appears on the first question of the task and not on every
 * task of the queue.
 */
final class Context
{
	public readonly TaskState $state;
	public readonly CallBudget $budget;

	public function __construct(
		public readonly DocumentComplexType $documentType,
		public readonly int $userId,
		public readonly ?int $taskId = null,
		?TaskState $state = null,
		?CallBudget $budget = null,
	)
	{
		$this->state = $state ?? new TaskState(
			(int)$taskId,
			'',
			$userId > 0 ? [$userId] : [],
			$userId > 0 ? $userId : null,
		);
		$this->budget = $budget ?? new CallBudget((int)$taskId, $this->state->aiCalls);
	}
}
