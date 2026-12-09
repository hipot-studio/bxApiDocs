<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Vibecodeconnector\Public\Dto\AiSubscriptionState;
use Bitrix\Vibecodeconnector\Public\Provider\AiSubscriptionStateProvider;

final class InactiveAiSubscriptionStateProvider implements AiSubscriptionStateProvider
{
	public function getState(): AiSubscriptionState
	{
		return new AiSubscriptionState(false);
	}
}
