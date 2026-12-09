<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\WorkflowTemplate\SetTemplateTracking;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;

/**
 * Switches the journaling of a template under the restricted tracking of the portal. The rights are checked
 * by the caller; without the restricted tracking nothing is written.
 */
class SetTemplateTrackingCommand extends AbstractCommand
{
	public function __construct(
		public readonly int $templateId,
		public readonly bool $isEnabled,
	)
	{
	}

	protected function beforeRun(): ?Result
	{
		if ($this->templateId <= 0)
		{
			return (new Result())->addError(
				ErrorMessage::INVALID_PARAM_ARG->getCodedError([
					'#PARAM#' => 'templateId',
					'#VALUE#' => $this->templateId,
				]),
			);
		}

		return null;
	}

	protected function execute(): Result
	{
		$till = (new SetTemplateTrackingCommandHandler())($this);

		return (new Result())->setData(['till' => $till]);
	}
}
