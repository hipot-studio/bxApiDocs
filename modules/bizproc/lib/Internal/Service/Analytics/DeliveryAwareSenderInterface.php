<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Analytics;

/**
 * A sender that knows whether an event it is handed has anywhere to go. A sender without this mark counts as
 * one that delivers.
 */
interface DeliveryAwareSenderInterface extends EventSenderInterface
{
	public function isDeliverable(): bool;
}
