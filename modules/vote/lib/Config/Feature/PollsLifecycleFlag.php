<?php

declare(strict_types=1);

namespace Bitrix\Vote\Config\Feature;

use Bitrix\Main\Config\Feature\AbstractFlag;

final class PollsLifecycleFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return true;
	}

	protected function onEnable(): void
	{
		\Bitrix\Vote\Integration\Im\PollStateService::invalidateWorkerFlag();
		\Bitrix\Vote\Integration\Im\PollLifecycleDeliveryAgent::ensure();
	}

	protected function onDisable(): void
	{
		\Bitrix\Vote\Integration\Im\PollStateService::invalidateWorkerFlag();
		\Bitrix\Vote\Integration\Im\PollLifecycleDeliveryAgent::ensure();
	}
}
