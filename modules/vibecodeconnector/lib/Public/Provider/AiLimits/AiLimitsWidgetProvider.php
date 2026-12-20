<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Provider\AiLimits;

use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\AiLimitsView;
use Bitrix\Vibecodeconnector\Public\Service\AiLimits\AiLimitsAccessService;

final class AiLimitsWidgetProvider
{
	public function __construct(
		private readonly AiLimitsPageProvider $pageProvider = new AiLimitsPageProvider(),
		private readonly AiLimitsAccessService $accessService = new AiLimitsAccessService(),
	)
	{
	}

	public function isPersonalEligible(): bool
	{
		return $this->accessService->isPersonalEligible();
	}

	public function isCompanyEligible(): bool
	{
		return $this->accessService->isCompanyEligible();
	}

	public function personal(): ?AiLimitsView
	{
		try
		{
			return $this->pageProvider->personal();
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	public function company(): ?AiLimitsView
	{
		try
		{
			return $this->pageProvider->company();
		}
		catch (\Throwable)
		{
			return null;
		}
	}
}
