<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Limiter\QueryLimiter;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

class MartaReadiness
{
	public function __construct(
		private readonly Feature $feature,
		private readonly GuardService $guardService,
		private readonly QueryLimiter $queryLimiter,
	)
	{}

	public function isAvailable(int $userId): bool
	{
		return $userId > 0
			&& $this->feature->isBitrixGptV2AvailableForUser($userId, 'bitrixgpt_v2_available', 'im')
			&& $this->guardService->isMartaAvailable($userId);
	}

	public function check(int $userId): Result
	{
		$result = new Result();
		if (!$this->isAvailable($userId))
		{
			return $result->addError(new Error('Marta is unavailable.', 'AI_UNAVAILABLE'));
		}

		if (!$this->guardService->isAgreementAccepted())
		{
			return $result->addError(new Error('AI agreement is required.', 'MUST_AGREE_WITH_AGREEMENT'));
		}

		if (!$this->queryLimiter->isQueryAvailable($userId))
		{
			return $result->addError(new Error('AI request limit is exceeded.', 'LIMIT_IS_EXCEEDED'));
		}

		return $result;
	}
}
