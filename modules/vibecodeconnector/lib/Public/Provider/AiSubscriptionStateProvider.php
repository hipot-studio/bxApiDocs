<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Provider;

use Bitrix\Vibecodeconnector\Public\Dto\AiSubscriptionState;

interface AiSubscriptionStateProvider
{
	public function getState(): AiSubscriptionState;
}
