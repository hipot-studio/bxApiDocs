<?php

declare(strict_types=1);

namespace Bitrix\AI\Limiter\Policy;

use Bitrix\AI\Facade\Bitrix24;
use Bitrix\Bitrix24\Feature;
use Bitrix\Main\Loader;
use Closure;
use Throwable;

/**
 * Places the edition of the portal on the ladder of the West AI tariff policy.
 *
 * Rank -1 is below Essentials (free and demo), 0 is Essentials, 1-3 are Vibe+ Basic, Standard and
 * Professional, 4 is Vibe+ Enterprise. Editions outside the ladder (nfr, legacy ones, a box) have no rank.
 */
final class WestEditionResolver
{
	public const RANK_BELOW_ESSENTIALS = -1;
	public const RANK_ESSENTIALS = 0;
	public const RANK_VIBE_PLUS_ENTERPRISE = 4;

	private const MONTHLY_POOL_FEATURE = 'ai_monthly_pool_by_version';

	private const RANKS = [
		'basic' => self::RANK_ESSENTIALS,
		'std' => self::RANK_ESSENTIALS,
		'pro100' => self::RANK_ESSENTIALS,
		'basic_vibe' => 1,
		'std_vibe' => 2,
		'pro100_vibe' => 3,
	];
	private const ENTERPRISE_PATTERN = '/^(?:ent|entholding)\d+$/';
	private const ENTERPRISE_VIBE_PATTERN = '/^(?:ent|entholding)\d+_vibe$/';

	private readonly Closure $licenseTypeProvider;
	private readonly Closure $freeLicenseProvider;
	private readonly Closure $demoLicenseProvider;
	private readonly Closure $featureChargeableProvider;
	private readonly Closure $featureEnabledProvider;

	public function __construct(
		?Closure $licenseTypeProvider = null,
		?Closure $freeLicenseProvider = null,
		?Closure $demoLicenseProvider = null,
		?Closure $featureChargeableProvider = null,
		?Closure $featureEnabledProvider = null,
	)
	{
		$this->licenseTypeProvider = $licenseTypeProvider
			?? static fn(): ?string => Bitrix24::getLicenseType();
		$this->freeLicenseProvider = $freeLicenseProvider
			?? static fn(): bool => Bitrix24::isFreeLicense();
		$this->demoLicenseProvider = $demoLicenseProvider
			?? static fn(): bool => Bitrix24::isDemoLicense();
		$this->featureChargeableProvider = $featureChargeableProvider
			?? static fn(string $feature): bool => Loader::includeModule('bitrix24')
				&& Feature::isFeatureChargeable($feature);
		$this->featureEnabledProvider = $featureEnabledProvider
			?? static fn(string $feature): bool => Loader::includeModule('bitrix24')
				&& Feature::isFeatureEnabled($feature);
	}

	/**
	 * Returns the rank of an edition, or null for an edition outside the ladder.
	 *
	 * @param string|null $licenseType License type of the portal.
	 * @param bool $isFree Whether the portal is on the free edition.
	 * @param bool $isDemo Whether the portal is on the demo license.
	 * @return int|null
	 */
	public static function rankOf(?string $licenseType, bool $isFree, bool $isDemo): ?int
	{
		// Without a license type the portal is a box: the facade calls it free, but it has no ladder.
		if ($licenseType === null || $licenseType === '')
		{
			return null;
		}

		if ($isFree || $isDemo)
		{
			return self::RANK_BELOW_ESSENTIALS;
		}

		if (isset(self::RANKS[$licenseType]))
		{
			return self::RANKS[$licenseType];
		}

		if (preg_match(self::ENTERPRISE_PATTERN, $licenseType))
		{
			return self::RANK_ESSENTIALS;
		}

		if (preg_match(self::ENTERPRISE_VIBE_PATTERN, $licenseType))
		{
			return self::RANK_VIBE_PLUS_ENTERPRISE;
		}

		return null;
	}

	/**
	 * Returns the rank of the current edition of the portal.
	 *
	 * @return int|null
	 */
	public function getRank(): ?int
	{
		return self::rankOf(
			($this->licenseTypeProvider)(),
			($this->freeLicenseProvider)(),
			($this->demoLicenseProvider)(),
		);
	}

	/**
	 * Returns true while the portal is on an Essentials edition.
	 *
	 * @return bool
	 */
	public function isEssentials(): bool
	{
		return $this->getRank() === self::RANK_ESSENTIALS;
	}

	/**
	 * Returns true while the portal tries Vibe+: it is on the demo license, or on Essentials with the
	 * Vibe+ trial, which brings the monthly pool feature along.
	 *
	 * @return bool
	 */
	public function isVibePlusTrial(): bool
	{
		if (($this->demoLicenseProvider)())
		{
			return true;
		}

		if (!$this->isEssentials())
		{
			return false;
		}

		try
		{
			return ($this->featureChargeableProvider)(self::MONTHLY_POOL_FEATURE)
				&& ($this->featureEnabledProvider)(self::MONTHLY_POOL_FEATURE);
		}
		catch (Throwable)
		{
			return false;
		}
	}
}
