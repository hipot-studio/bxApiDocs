<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\AiAgent;

use Bitrix\Bizproc\Internal\Service\AiAgentGrid\OwnershipTransferService;
use Bitrix\Bizproc\Public\Command\AiAgent\Result\AiAgentOwnershipTransferResult;
use CBPWorkflowTemplateUser;

final class TransferAiAgentOwnershipCommandHandler
{
	/**
	 * Validates raw identifiers and delegates to the single ownership transfer path.
	 *
	 * @param TransferAiAgentOwnershipCommand $command raw operation input
	 * @return AiAgentOwnershipTransferResult
	 */
	public function __invoke(TransferAiAgentOwnershipCommand $command): AiAgentOwnershipTransferResult
	{
		foreach ([$command->templateId, $command->expectedOwnerId, $command->newOwnerId, $command->actorId] as $id)
		{
			if (!$this->isPositiveId($id))
			{
				return AiAgentOwnershipTransferResult::createFailure('invalidArgument');
			}
		}

		$committed = false;
		try
		{
			$actor = new CBPWorkflowTemplateUser((int)$command->actorId);
			$result = (new OwnershipTransferService())->transfer(
				(int)$command->templateId,
				(int)$command->expectedOwnerId,
				(int)$command->newOwnerId,
				$actor,
				$committed,
			);

			return AiAgentOwnershipTransferResult::fromServiceResult($result, $committed);
		}
		catch (\Throwable)
		{
			return AiAgentOwnershipTransferResult::createFailure('transferFailed', $committed);
		}
	}

	private function isPositiveId(mixed $value): bool
	{
		if (is_int($value))
		{
			return $value > 0;
		}

		if (!is_string($value) || $value === '' || $value[0] === '0')
		{
			return false;
		}

		$max = (string)PHP_INT_MAX;
		$length = strlen($value);
		$maxLength = strlen($max);

		return ($length < $maxLength || ($length === $maxLength && strcmp($value, $max) <= 0))
			&& preg_match('/^[0-9]+$/D', (string)$value) === 1;
	}
}
