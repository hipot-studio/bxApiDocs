<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Tracking;

/**
 * A value of the pool the distribution takes the numbers and the emails of the sources from.
 *
 * @internal
 */
final readonly class PoolItem
{
	/**
	 * @param string $value the normalized value
	 * @param bool $isLine whether the number is one of an inbound line of the telephony, which cannot be removed
	 * @param bool|null $isUsed whether calls came to the number; null for an email
	 */
	public function __construct(
		public CommunicationKind $kind,
		public string $value,
		public bool $isLine,
		public ?bool $isUsed,
	)
	{
	}
}
