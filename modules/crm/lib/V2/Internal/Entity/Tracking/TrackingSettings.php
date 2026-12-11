<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Tracking;

/**
 * The settings of the end-to-end analytics, as the screens crm.tracking.settings and crm.tracking.order keep them.
 *
 * @internal
 */
final readonly class TrackingSettings
{
	/**
	 * @param int $attributionWindow the days, 1…180, a visit gives its source to the deals and the leads after it
	 * @param bool $isOfflineAttributionUsed whether a deal or a lead made outside the sites takes the source of its
	 * contact or company registered within the window
	 * @param bool $isSocialRefDomainUsed whether a visit from a social network without utm_source gets its source by
	 * the referral domain
	 * @param string|null $orderFieldCode the user field of the deal the remote orders are bound by; null - none, the
	 * channel Order is not set up
	 */
	public function __construct(
		public int $attributionWindow,
		public bool $isOfflineAttributionUsed,
		public bool $isSocialRefDomainUsed,
		public ?string $orderFieldCode,
	)
	{
	}
}
