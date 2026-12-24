<?php

declare(strict_types=1);

namespace Bitrix\StaffTrackMobile\Internal;

use Bitrix\Bitrix24\Feature;
use Bitrix\Main\EventResult;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\StaffTrack\Public\Provider\OfficesAvailabilityProvider;

class TariffPlanRestrictionProvider
{
	private const OFFICES_FEATURE_ID = 'stafftrack_offices';

	public static function getTariffPlanRestrictions(): EventResult
	{
		return (new self())->collect();
	}

	public function collect(): EventResult
	{
		return new EventResult(
			EventResult::SUCCESS,
			[
				'restrictions' => [
					self::OFFICES_FEATURE_ID => [
						'code' => self::OFFICES_FEATURE_ID,
						'title' => Loc::getMessage('STAFFTRACKMOBILE_TARIFF_PLAN_RESTRICTION_OFFICES'),
						'isRestricted' => $this->isTariffLocked(),
						'isPromo' => $this->isCloud() && $this->isPromoEditionAvailable(self::OFFICES_FEATURE_ID),
					],
				],
			],
			'stafftrackmobile',
		);
	}

	protected function isTariffLocked(): bool
	{
		if (!Loader::includeModule('stafftrack'))
		{
			return false;
		}

		$provider = new OfficesAvailabilityProvider();
		// @phpstan-ignore function.alreadyNarrowedType (an older stafftrack has no such method)
		if (!method_exists($provider, 'isTariffLocked'))
		{
			return false;
		}

		return $provider->isTariffLocked();
	}

	protected function isCloud(): bool
	{
		return Loader::includeModule('bitrix24');
	}

	protected function isPromoEditionAvailable(string $featureId): bool
	{
		// @phpstan-ignore class.notFound (bitrix24 is out of the scan of the module)
		return Feature::isPromoEditionAvailableByFeature($featureId);
	}
}
