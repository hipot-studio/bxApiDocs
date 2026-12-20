<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\AiLimits;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsCache;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsResetService;

final class ResetCommandHandler
{
	public function __construct(
		private readonly AiLimitsResetService $service = new AiLimitsResetService(),
		private readonly AiLimitsCache $cache = new AiLimitsCache(),
	) {}

	public function __invoke(ResetCommand $command): Result
	{
		$actorId = (int)CurrentUser::get()->getId();
		// The platform checks the current offer under locks, including replays of a consumed offer.
		$result = $command->scope() === 'personal'
			? $this->service->resetPersonal($command->request())
			: $this->service->resetCompany($command->request())
		;
		$this->invalidateApplied($result, $actorId);

		return $result;
	}

	public function getOperation(array $selector): Result
	{
		$actorId = (int)CurrentUser::get()->getId();
		$result = $this->service->getOperation($selector);
		$this->invalidateApplied($result, $actorId);

		return $result;
	}

	private function invalidateApplied(Result $result, int $actorId): void
	{
		$operation = $result->getData()['operation'] ?? null;
		if ($result->isSuccess() && $actorId > 0 && is_array($operation)
			&& in_array($operation['kind'] ?? null, ['PERSONAL', 'COMPANY'], true)
			&& ($operation['state'] ?? null) === 'APPLIED')
		{
			try
			{
				if ($operation['kind'] === 'COMPANY')
				{
					$this->cache->invalidatePortal();
				}
				else
				{
					$this->cache->invalidateUser($actorId);
				}
			}
			catch (\Throwable)
			{
				// Local cache failure must not hide the authoritative applied operation.
			}
		}
	}
}
