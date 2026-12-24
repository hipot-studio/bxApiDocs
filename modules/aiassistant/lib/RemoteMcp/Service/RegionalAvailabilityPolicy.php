<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\RemoteMcp\Dto\RegionalAvailabilityDto;
use Bitrix\Bitrix24\Feature as TariffFeature;
use Bitrix\Main\Loader;
use Closure;

/**
 * Regional availability of remote MCP: which region gets the feature, which one gets it by the
 * Vibe+ tariff line, and which one keeps its previous access rules.
 *
 * The answer is three-valued. `true` and `false` decide, `null` means the rule does not apply and
 * the decision stays with the code that asked - the pattern the Vibe+ line-up already uses in
 * `rest` and `vibecodeconnector`. "Does not apply" never turns into "available" on its own.
 *
 * The `cn` zone never reaches here: it is closed earlier by the module-wide zone restriction, and
 * this policy neither duplicates nor replaces it.
 *
 * Portal signals come in as closures with working defaults, so the policy is unit-testable
 * without a stand. Nothing here is cached: the tariff state and the options have their own cache
 * in the kernel, and both answers are needed at the moment of the action.
 */
final class RegionalAvailabilityPolicy
{
	private const REGIONS_OUTSIDE_WEST_MATRIX = ['by', 'kz', 'uz'];
	private const RUSSIAN_REGION = 'ru';
	private const MCP_FEATURE = 'mcp';

	private readonly Closure $regionProvider;
	private readonly Closure $matrixEnabledProvider;
	private readonly Closure $tariffLineAvailableProvider;
	private readonly Closure $tariffFeatureEnabledProvider;

	public function __construct(
		?Closure $regionProvider = null,
		?Closure $matrixEnabledProvider = null,
		?Closure $tariffLineAvailableProvider = null,
		?Closure $tariffFeatureEnabledProvider = null,
	)
	{
		$this->regionProvider = $regionProvider ?? static fn(): string => PortalDetails::getPortalZone();
		$this->matrixEnabledProvider = $matrixEnabledProvider
			?? static fn(): bool => Feature::getInstance()->isRemoteMcpRegionalMatrixEnabled();
		$this->tariffLineAvailableProvider = $tariffLineAvailableProvider
			?? static fn(): bool => PortalDetails::isVibePlusTariffLineAvailable();
		$this->tariffFeatureEnabledProvider = $tariffFeatureEnabledProvider
			?? static fn(string $feature): bool => Loader::includeModule('bitrix24')
				&& TariffFeature::isFeatureEnabled($feature);
	}

	/**
	 * Every answer of the policy in one pass, for a caller that needs more than one of them.
	 */
	public function getVerdict(): RegionalAvailabilityDto
	{
		if (!$this->isMatrixEnabled())
		{
			return new RegionalAvailabilityDto(null, false);
		}

		$region = $this->getRegion();

		if ($this->isRegionOutsideWestMatrix($region))
		{
			return new RegionalAvailabilityDto(null, false);
		}

		if ($region === self::RUSSIAN_REGION)
		{
			return new RegionalAvailabilityDto(null, false);
		}

		return new RegionalAvailabilityDto($this->getWestAvailability(), false);
	}

	/**
	 * Whether remote MCP is available by the tariff of this region: `true` available,
	 * `false` unavailable, `null` the rule does not apply and the previous behaviour stands.
	 */
	public function getAvailability(): ?bool
	{
		return $this->getVerdict()->availability;
	}

	public function isFeatureMissingInRegion(): bool
	{
		return $this->getVerdict()->isFeatureMissingInRegion;
	}

	/**
	 * Ladder of the Vibe+ tariff line. Before the line starts the provider of its state answers
	 * that the line is unavailable, and the whole west branch keeps the previous behaviour - which
	 * is why this feature needs no launch date of its own.
	 */
	private function getWestAvailability(): ?bool
	{
		if (!($this->tariffLineAvailableProvider)())
		{
			return null;
		}

		return ($this->tariffFeatureEnabledProvider)(self::MCP_FEATURE);
	}

	private function isMatrixEnabled(): bool
	{
		return ($this->matrixEnabledProvider)();
	}

	/**
	 * An empty zone is not caught by the fallback of the portal signal, so it is read here as the
	 * russian one - the branch it took before the west ladder existed.
	 */
	private function getRegion(): string
	{
		$region = trim(($this->regionProvider)());

		return $region === '' ? self::RUSSIAN_REGION : $region;
	}

	private function isRegionOutsideWestMatrix(string $region): bool
	{
		return in_array($region, self::REGIONS_OUTSIDE_WEST_MATRIX, true);
	}
}
