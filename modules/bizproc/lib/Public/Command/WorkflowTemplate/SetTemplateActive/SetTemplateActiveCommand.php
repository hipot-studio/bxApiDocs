<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\WorkflowTemplate\SetTemplateActive;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;

/**
 * Switches ACTIVE of a template on behalf of the editor user: the triggers, the schedules and the journal follow
 * the switch, the activation of an AI agent copy awaiting its launch is left undone with the reason and the
 * deactivation of a copy managed by a system AI agent is refused. The rights are checked by the caller.
 */
class SetTemplateActiveCommand extends AbstractCommand
{
	public function __construct(
		public readonly int $templateId,
		public readonly bool $isActive,
		public readonly int $userId,
	)
	{
	}

	protected function beforeRun(): ?Result
	{
		foreach (['templateId' => $this->templateId, 'userId' => $this->userId] as $param => $value)
		{
			if ($value <= 0)
			{
				return (new Result())->addError(
					ErrorMessage::INVALID_PARAM_ARG->getCodedError([
						'#PARAM#' => $param,
						'#VALUE#' => $value,
					]),
				);
			}
		}

		return null;
	}

	protected function execute(): Result
	{
		$outcome = (new SetTemplateActiveCommandHandler())($this);

		$result = new Result();
		if ($outcome->error !== null)
		{
			return $result->addError($outcome->error);
		}

		return $result->setData([
			'changed' => $outcome->changed,
			'isActive' => $outcome->isActive,
			'activationBlock' => $outcome->block?->value,
		]);
	}
}
