<?php

namespace Bitrix\AiAssistant\RemoteMcp;

use Bitrix\AiAssistant\Config\Restriction;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpLockDto;
use Bitrix\AiAssistant\RemoteMcp\Dto\RegionalAvailabilityDto;
use Bitrix\AiAssistant\RemoteMcp\Enum\LockReason;
use Bitrix\AiAssistant\RemoteMcp\Service\DepartmentService;
use Bitrix\AiAssistant\RemoteMcp\Service\RegionalAvailabilityPolicy;
use Bitrix\Bitrix24\Feature;
use Bitrix\Bitrix24\License;
use Bitrix\Bitrix24\License\Market;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Rest\Marketplace\Client;

final class RemoteMcpFeature
{
	private const MODULE_NAME = 'aiassistant';
	private const BITRIX24_MODULE_NAME = 'bitrix24';
	private const MARKETPLACE_PAYMENT_OPTION = '~mp24_paid';
	private const ACTIVE_SUBSCRIPTION_VALUE = 'Y';
	private const DEMO_SUBSCRIPTION_VALUE = 'T';
	private const INACTIVE_SUBSCRIPTION_VALUE = 'N';
	private const MCP_PAID_PLAN_FEATURE_NAME = 'ai_mcp_remote';
	private const DEMO_LICENSE_CODE = 'demo';
	private const BITRIX_MCP_PAID_REGIONS = ['by', 'kz', 'uz', 'kg', 'am', 'az', 'ge', 'md'];
	public const FEATURE_OPTION_NAME = 'remote_mcp_feature_enabled';
	public const ACTIVE_OPTION_NAME = 'remote_mcp_server_active';
	public const MANAGERS_OPTION_NAME = 'remote_mcp_managers';
	public const TOKEN_CREATORS_OPTION_NAME = 'bitrix_mcp_token_creators';
	public const AUDIENCE_ALL = 'all';
	public const MANAGERS_ALL = self::AUDIENCE_ALL;

	private function __construct()
	{
	}

	private static ?RemoteMcpFeature $instance = null;
	/** @var array<string, string|array> */
	private array $audienceCache = [];
	/** @var array<string, bool> */
	private array $managerCache = [];

	private ?RegionalAvailabilityPolicy $regionalPolicy = null;

	public static function getInstance(): self
	{
		if (self::$instance === null)
		{
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function isLocked(): bool
	{
		if (PortalDetails::isBox())
		{
			return $this->resolveBoxLock() !== null;
		}

		return !$this->isActive() || !$this->isAvailableByTariff() || !$this->isAvailableBySubscription();
	}

	public function getLockReason(): string
	{
		return $this->resolveLockReason()?->value ?? '';
	}

	/**
	 * The same answer, typed. The string form above stays the wire format its consumers read
	 * today; this one is for the code that has to branch on the reason itself.
	 */
	public function resolveLockReason(): ?LockReason
	{
		if (PortalDetails::isBox())
		{
			return $this->resolveBoxLock()?->reason;
		}

		return $this->resolveReasonBy($this->getRegionalPolicy()->getVerdict());
	}

	/**
	 * Reason and the way out of it in one pass, or null while nothing is locked. A caller that
	 * delivers all three fields asks once instead of running the chain per field and per row.
	 *
	 * The article code and the feature promoter id are mutually exclusive: passed together, the
	 * promoter id wins and the code is lost. A region without the feature carries neither of them -
	 * upselling a feature that does not exist there is exactly what the regional requirements
	 * forbid.
	 */
	public function resolveLock(): ?McpLockDto
	{
		if (PortalDetails::isBox())
		{
			return $this->resolveBoxLock();
		}

		$verdict = $this->getRegionalPolicy()->getVerdict();

		$reason = $this->resolveReasonBy($verdict);
		if ($reason === null)
		{
			return null;
		}

		$hasWayOut = !$verdict->isFeatureMissingInRegion;

		return new McpLockDto(
			$reason,
			$hasWayOut ? $reason->getSliderCode() : null,
			$hasWayOut ? $reason->getSliderFeatureId() : null,
			$verdict->isFeatureMissingInRegion,
		);
	}

	private function resolveBoxLock(): ?McpLockDto
	{
		if ($this->isActive())
		{
			return null;
		}

		return new McpLockDto(LockReason::Disabled, null, null, false);
	}

	/**
	 * A region without the feature is reported as a switched off feature rather than a tariff one:
	 * there is nothing to buy there, and a tariff reason reads as an upsell to every client.
	 */
	private function resolveReasonBy(RegionalAvailabilityDto $verdict): ?LockReason
	{
		if (!$this->isActive() || $verdict->isFeatureMissingInRegion)
		{
			return LockReason::Disabled;
		}

		if (!$this->isAvailableByTariffWith($verdict->availability))
		{
			return $verdict->isVibePlusTariffRefusal()
				? LockReason::TariffVibe
				: LockReason::Tariff;
		}

		if (!$this->isAvailableBySubscription())
		{
			return LockReason::NoSubscription;
		}

		return null;
	}

	/**
	 * Single fields of the lock above, kept as the declared contract of the domain; product
	 * delivery itself goes through resolveLock().
	 */
	public function getLockSliderCode(): ?string
	{
		return $this->resolveLock()?->sliderCode;
	}

	public function getLockSliderFeatureId(): ?string
	{
		return $this->resolveLock()?->sliderFeatureId;
	}

	public function isAvailableByTariff(): bool
	{
		if (PortalDetails::isBox())
		{
			return true;
		}

		return $this->isAvailableByTariffWith($this->getRegionalPolicy()->getVerdict()->availability);
	}

	private function isAvailableByTariffWith(?bool $regionalAvailability): bool
	{
		if ($regionalAvailability !== null)
		{
			return $regionalAvailability;
		}

		return Loader::includeModule('bitrix24') && Feature::isFeatureEnabled('aiassistant_remote_mcp');
	}

	/**
	 * Whether remote MCP does not exist as a feature in the region of this portal. Read by the
	 * registration of the settings page, the grid list provider, the entity selector provider and
	 * the mobile screen payload; the list of zones itself lives in the regional policy.
	 *
	 * Not to be confused with isLocked(): a blocked portal still has the feature and is offered a
	 * way to unblock it, a portal without the feature is shown nothing at all.
	 */
	public function isFeatureMissingInRegion(): bool
	{
		if (PortalDetails::isBox())
		{
			return false;
		}

		return $this->getRegionalPolicy()->isFeatureMissingInRegion();
	}

	public function isAvailableBySubscription(): bool
	{
		if (PortalDetails::isBox())
		{
			return true;
		}

		$region = Application::getInstance()->getLicense()->getRegion();
		if ($region === 'ru')
		{
			return Loader::includeModule('rest') && Client::isSubscriptionAvailable();
		}

		return true;
	}

	/**
	 * Paid access to MCP: where the application store is reachable it is an active or demo store
	 * subscription, otherwise the paid-plan tariff feature. Not to be confused with
	 * isAvailableBySubscription(), which is the regional rule of the remote MCP domain.
	 *
	 * @see \CBitrix24LicenseComponent::getMp24SubscribeInfo()
	 */
	public function isMarketplaceSubscriptionOrPaidPlanAvailable(): bool
	{
		if (PortalDetails::isBox())
		{
			return true;
		}

		if (!$this->isMarketplaceAvailable())
		{
			return Loader::includeModule('bitrix24')
				&& Feature::isFeatureEnabled(self::MCP_PAID_PLAN_FEATURE_NAME);
		}

		$subscription = Option::get(
			self::BITRIX24_MODULE_NAME,
			self::MARKETPLACE_PAYMENT_OPTION,
			self::INACTIVE_SUBSCRIPTION_VALUE,
		);

		return $subscription === self::ACTIVE_SUBSCRIPTION_VALUE
			|| $subscription === self::DEMO_SUBSCRIPTION_VALUE;
	}

	/**
	 * Regional tariff access to incoming Bitrix MCP, evaluated against the current license state.
	 */
	public function isBitrixMcpAvailableByTariff(): bool
	{
		if (!ModuleManager::isModuleInstalled(self::BITRIX24_MODULE_NAME))
		{
			return true;
		}

		try
		{
			if (!Loader::includeModule(self::BITRIX24_MODULE_NAME))
			{
				return false;
			}

			$region = self::normalizeBitrixMcpRegion(Application::getInstance()->getLicense()->getRegion() ?? '');
			if (!self::isBitrixMcpKnownRegion($region))
			{
				return false;
			}

			$license = License::getCurrent();
			if ($region !== 'ru' && !self::isBitrixMcpPaidRegion($region))
			{
				return \CBitrix24::isLicensePaid() && PortalDetails::isOnVibePlus() && $license->isActive();
			}

			$hasTariff = \CBitrix24::isLicensePaid()
				|| \CBitrix24::IsNfrLicense()
				|| ($license->getCode() === self::DEMO_LICENSE_CODE && $license->getDemo()->isActive());

			return $hasTariff && ($region !== 'ru' || $this->isBitrixMcpSubscriptionAvailable());
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function isBitrixMcpSubscriptionAvailable(): bool
	{
		if (!Loader::includeModule('rest') || !Client::isSubscriptionAvailable())
		{
			return false;
		}

		$isPaid = Market::isPaidVersion();
		if (!$isPaid && !Market::isTrialVersion())
		{
			return false;
		}

		// The release Marketplace Date getter truncates the subscription expiry to midnight.
		$till = Market::getEndSubscriptionDate()?->getTimestamp() ?? 0;

		return $till > 0 ? $till > time() : $isPaid;
	}

	public static function isBitrixMcpPaidRegion(string $region): bool
	{
		return in_array(self::normalizeBitrixMcpRegion($region), self::BITRIX_MCP_PAID_REGIONS, true);
	}

	private static function normalizeBitrixMcpRegion(string $region): string
	{
		return strtolower(trim($region));
	}

	private static function isBitrixMcpKnownRegion(string $region): bool
	{
		return $region !== ''
			&& (\CBitrix24::getAreaConfig($region) !== null || in_array($region, ['kg', 'am', 'az', 'ge'], true));
	}

	/**
	 * Public because the refusal message differs between the store path and the tariff path,
	 * and only the caller that reports the refusal needs to tell them apart.
	 */
	public function isMarketplaceAvailable(): bool
	{
		return Loader::includeModule('rest') && Client::isSubscriptionAccess();
	}

	public function isActive(): bool
	{
		return $this->isFeatureOn()
			&& $this->getOptionValue(self::ACTIVE_OPTION_NAME, 'Y') === 'Y';
	}

	public function isFeatureOn(): bool
	{
		return !$this->isFeatureOff();
	}

	public function isFeatureOff(): bool
	{
		return !Restriction::getInstance()->isAvailable()
			|| $this->getOptionValue(self::FEATURE_OPTION_NAME, 'N') === 'N';
	}

	public function getManagers(): string|array
	{
		return $this->getAudience(self::MANAGERS_OPTION_NAME);
	}

	public function isManager(int $userId): bool
	{
		$audience = $this->getManagers();
		$cacheKey = serialize([$userId, $audience]);
		if (array_key_exists($cacheKey, $this->managerCache))
		{
			return $this->managerCache[$cacheKey];
		}

		return $this->managerCache[$cacheKey] = $this->isInAudience($audience, $userId);
	}

	public function getTokenCreators(): string|array
	{
		return $this->getAudience(self::TOKEN_CREATORS_OPTION_NAME);
	}

	/**
	 * Whether the user may issue MCP tokens. Losing the right does not revoke tokens
	 * already issued; it only blocks new ones.
	 */
	public function isTokenCreator(int $userId): bool
	{
		return $this->isInAudience($this->getTokenCreators(), $userId);
	}

	private function getAudience(string $optionName): string|array
	{
		$value = (string)$this->getOptionValue($optionName, self::AUDIENCE_ALL);
		$cacheKey = $optionName . ':' . $value;
		if (array_key_exists($cacheKey, $this->audienceCache))
		{
			return $this->audienceCache[$cacheKey];
		}

		if ($value === self::AUDIENCE_ALL)
		{
			return $this->audienceCache[$cacheKey] = self::AUDIENCE_ALL;
		}

		$decoded = json_decode($value, true);

		// A value that cannot be read is not a permission: an unreadable audience lets nobody in.
		return $this->audienceCache[$cacheKey] = is_array($decoded) ? $decoded : [];
	}

	private function isInAudience(string|array $audience, int $userId): bool
	{
		if ($audience === self::AUDIENCE_ALL)
		{
			return true;
		}

		$departmentIdsToCheck = [];

		foreach ($audience as $entity)
		{
			if (!is_array($entity) || !isset($entity['id'], $entity['entityId']))
			{
				continue;
			}

			$entityId = $this->normalizeAudienceEntityId($entity['id']);
			if ($entityId === null)
			{
				continue;
			}

			if ($entity['entityId'] === 'user' && $entityId === $userId)
			{
				return true;
			}

			if ($entity['entityId'] === 'department')
			{
				$departmentIdsToCheck[] = $entityId;
			}
		}

		if (!empty($departmentIdsToCheck))
		{
			$departmentService = new DepartmentService();
			$userDepartmentIds = $departmentService->getUserDepartmentIds($userId);

			if (!empty($userDepartmentIds))
			{
				$expandedDepartmentIds = $departmentService->getDepartmentsWithDescendants($departmentIdsToCheck);

				if (!empty(array_intersect($userDepartmentIds, $expandedDepartmentIds)))
				{
					return true;
				}
			}
		}

		return false;
	}

	private function normalizeAudienceEntityId(mixed $entityId): ?int
	{
		if (is_int($entityId))
		{
			return $entityId > 0 ? $entityId : null;
		}

		if (!is_string($entityId) || preg_match('/^[1-9][0-9]*$/D', $entityId) !== 1)
		{
			return null;
		}

		$normalizedId = filter_var(
			$entityId,
			FILTER_VALIDATE_INT,
			['options' => ['min_range' => 1]],
		);

		return $normalizedId === false ? null : $normalizedId;
	}

	private function getOptionValue(string $option, mixed $defaultValue)
	{
		return Option::get(self::MODULE_NAME, $option, $defaultValue);
	}

	/**
	 * A policy pinned into the locator wins on every call and is never kept here: this feature is a
	 * singleton that outlives a test, so a pinned policy would leak into the next one. Only the
	 * default policy is remembered, and it reads the portal itself instead of carrying state.
	 */
	private function getRegionalPolicy(): RegionalAvailabilityPolicy
	{
		$serviceLocator = ServiceLocator::getInstance();
		if ($serviceLocator->has(RegionalAvailabilityPolicy::class))
		{
			return $serviceLocator->get(RegionalAvailabilityPolicy::class);
		}

		return $this->regionalPolicy ??= new RegionalAvailabilityPolicy();
	}
}
