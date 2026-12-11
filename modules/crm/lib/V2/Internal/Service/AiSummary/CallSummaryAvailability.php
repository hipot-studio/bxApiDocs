<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\AiSummary;

use Bitrix\Crm\Feature\AiSummaryCallCard;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;

class CallSummaryAvailability
{
	public function __construct(
		private readonly ClientSummaryVisibility $visibility = new ClientSummaryVisibility(),
	)
	{
	}

	public function isAvailableFor(int $userId): bool
	{
		return Feature::isEnabled(AiSummaryCallCard::class, new Context($userId))
			&& $this->visibility->isAvailableFor($userId);
	}
}
