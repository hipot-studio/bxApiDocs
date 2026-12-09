<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\AiAgent;

use Bitrix\Bizproc\Internal\AiAgent\Lifecycle\Service\SystemAiAgentLifecycleService;
use Bitrix\Bizproc\Public\Command\AiAgent\Result\AiAgentOwnershipTransferResult;
use Bitrix\Main\DI\ServiceLocator;

final class TransferSystemAiAgentOwnershipCommandHandler
{
	public function __invoke(TransferSystemAiAgentOwnershipCommand $command): AiAgentOwnershipTransferResult
	{
		$committed = false;
		try
		{
			$result = ServiceLocator::getInstance()
				->get(SystemAiAgentLifecycleService::SERVICE_CODE)
				->transferOwnership(
					$command->systemCode,
					$command->context,
					$command->newOwnerId,
					$command->expectedConstants,
					$committed,
				)
			;

			return AiAgentOwnershipTransferResult::fromServiceResult($result, $committed);
		}
		catch (\Throwable)
		{
			return AiAgentOwnershipTransferResult::createFailure('transferFailed', $committed);
		}
	}
}
