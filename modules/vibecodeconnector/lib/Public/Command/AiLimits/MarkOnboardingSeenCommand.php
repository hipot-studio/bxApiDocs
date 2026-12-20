<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\AiLimits;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\OnboardingState;
use Bitrix\Vibecodeconnector\Public\Service\AiLimits\AiLimitsAccessService;

final class MarkOnboardingSeenCommand extends AbstractCommand
{
	public function __construct(
		private readonly AiLimitsAccessService $accessService = new AiLimitsAccessService(),
		private readonly OnboardingState $state = new OnboardingState(),
	)
	{
	}

	protected function execute(): Result
	{
		$result = new Result();
		try
		{
			$actorId = $this->accessService->getCurrentOnboardingActorId();
		}
		catch (AccessDeniedException)
		{
			return $result->addError(new Error('Access denied', 'ACCESS_DENIED'));
		}
		if (!$this->state->markSeen($actorId))
		{
			return $result->addError(new Error('Could not save onboarding state', 'ONBOARDING_STATE_UNAVAILABLE'));
		}

		return $result->setData(['seen' => true]);
	}
}
