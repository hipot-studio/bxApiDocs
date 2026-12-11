<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\AiSummary;

use Bitrix\Crm\ItemIdentifier;

final class LeadSummaryTarget
{
	public function __construct(
		public readonly int $leadId,
		public readonly ItemIdentifier $item,
	)
	{
	}
}
