<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Rest;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Internal\Dto\AiLimits\AiSubscriptionState;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiSubscriptionStateProvider;

final class MarketAiSubscriptionStateProvider implements AiSubscriptionStateProvider
{
	public function getState(): AiSubscriptionState
	{
		try
		{
			if (!Loader::includeModule('rest'))
			{
				return new AiSubscriptionState(false);
			}

			$isCloud = ModuleManager::isModuleInstalled('bitrix24');
			$module = $isCloud ? 'bitrix24' : 'main';

			return match (Option::get($module, '~mp24_paid', $isCloud ? 'N' : 'unknown')) {
				'Y' => $this->getPaidState($module),
				'N', 'T' => new AiSubscriptionState(false, count: 0),
				default => new AiSubscriptionState(false),
			};
		}
		catch (\Throwable)
		{
			return new AiSubscriptionState(false);
		}
	}

	private function getPaidState(string $module): AiSubscriptionState
	{
		$finish = Option::get($module, '~mp24_paid_date');
		if ($finish === '' || $finish === '0')
		{
			return new AiSubscriptionState(true);
		}

		$timestamp = filter_var($finish, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if ($timestamp === false)
		{
			return new AiSubscriptionState(false);
		}

		$checkedAt = new DateTime();
		if ($timestamp <= $checkedAt->getTimestamp())
		{
			return new AiSubscriptionState(false, count: 0, checkedAt: $checkedAt);
		}

		$endsAt = DateTime::createFromTimestamp($timestamp)->setTimeZone(new \DateTimeZone('UTC'));

		return strlen($endsAt->format('Y')) === 4
			? new AiSubscriptionState(true, endsAt: $endsAt, checkedAt: $checkedAt)
			: new AiSubscriptionState(false, checkedAt: $checkedAt);
	}
}
