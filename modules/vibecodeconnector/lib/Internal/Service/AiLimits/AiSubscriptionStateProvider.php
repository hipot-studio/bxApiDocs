<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Vibecodeconnector\Internal\Dto\AiLimits\AiSubscriptionState;

interface AiSubscriptionStateProvider
{
	public function getState(): AiSubscriptionState;
}
