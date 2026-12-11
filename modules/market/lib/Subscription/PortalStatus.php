<?php

declare(strict_types=1);

namespace Bitrix\Market\Subscription;

use Bitrix\Market\Internal\Integration\Bitrix24\LicenseProvider;
use Bitrix\Market\Internal\Integration\Rest\SubscriptionProvider;

final class PortalStatus
{
	public const TARIFF_FREE = 'free';
	public const TARIFF_PAID = 'paid';

	public function __construct(
		public readonly string $subscriptionStatus,
		public readonly bool $subscriptionAccess,
		public readonly bool $subscriptionAvailable,
		public readonly bool $subscriptionDemoActive,
		public readonly bool $subscriptionDemoUsed,
		public readonly int $subscriptionFinishTimestamp,
		public readonly string $portalTariff,
	)
	{
	}

	public static function createByDefault(): self
	{
		$provider = new SubscriptionProvider();

		return new self(
			$provider->getStatus(),
			$provider->isAccessible(),
			$provider->isAvailable(),
			$provider->isDemo(),
			$provider->isTrialUsed(),
			$provider->getFinishDate()?->getTimestamp() ?? 0,
			(new LicenseProvider())->isFree() ? self::TARIFF_FREE : self::TARIFF_PAID,
		);
	}

	public function toArray(): array
	{
		return [
			'subscription_status' => $this->subscriptionStatus,
			'subscription_access' => $this->subscriptionAccess ? 'Y' : 'N',
			'subscription_available' => $this->subscriptionAvailable ? 'Y' : 'N',
			'subscription_demo_active' => $this->subscriptionDemoActive ? 'Y' : 'N',
			'subscription_demo_used' => $this->subscriptionDemoUsed ? 'Y' : 'N',
			'subscription_finish_ts' => $this->subscriptionFinishTimestamp,
			'portal_tariff' => $this->portalTariff,
		];
	}
}
