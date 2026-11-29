<?php

declare(strict_types=1);

namespace Bitrix\Vote\Integration\Im;

use Bitrix\Main\Config\Feature;
use Bitrix\Vote\Config\Feature\PollsLifecycleFlag;

/** Global lifecycle rules and reset must use this procedure to wake the worker. */
final class PollLifecycleConfiguration
{
	public static function resetToDefault(): void
	{
		Feature::resetToDefault(PollsLifecycleFlag::class);
		PollStateService::invalidateWorkerFlag();
		PollLifecycleDeliveryAgent::ensure();
	}

	public static function allow(string $rule, array $config = []): void
	{
		Feature::allow(PollsLifecycleFlag::class, $rule, $config);
		PollStateService::invalidateWorkerFlag();
		PollLifecycleDeliveryAgent::ensure();
	}

	public static function deny(string $rule, array $config = []): void
	{
		Feature::deny(PollsLifecycleFlag::class, $rule, $config);
		PollStateService::invalidateWorkerFlag();
		PollLifecycleDeliveryAgent::ensure();
	}

	public static function clearRules(string ...$rules): void
	{
		Feature::clearRules(PollsLifecycleFlag::class, ...$rules);
		PollStateService::invalidateWorkerFlag();
		PollLifecycleDeliveryAgent::ensure();
	}
}
