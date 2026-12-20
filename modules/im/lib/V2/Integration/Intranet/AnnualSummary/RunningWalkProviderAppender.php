<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\Intranet\AnnualSummary;

use Bitrix\Intranet\Infrastructure\Agent\CalcAnnualSummary;
use Bitrix\Main\UpdateSystem\Migration\Option;

/**
 * Puts the metrics of im into the yearly walk that is already running.
 *
 * The walk fixes its list of providers in the stepper state on its first step and goes through it by
 * position, so a provider added after the start is never reached. The step appends the month provider
 * when missing, and removes a pending legacy messages provider if the month has not started.
 * It leaves the position of the walk as it is. A walk with no list yet fills it with every provider itself.
 */
final class RunningWalkProviderAppender
{
	// Literals, not the constants of the providers: loading a provider class pulls in an interface of intranet.
	public const PROVIDER_IDS = ['im.most_active_month', 'im.most_active_month_messages'];

	private const STATE_MODULE = 'main.stepper.intranet';

	public function __construct(
		private readonly Option $option,
	)
	{
	}

	public function append(): bool
	{
		$stored = (string)$this->option->get(self::STATE_MODULE, CalcAnnualSummary::class);
		$state = $stored !== '' ? @unserialize($stored, ['allowed_classes' => false]) : null;

		if (!is_array($state) || empty($state['providerIdList']) || !is_array($state['providerIdList']))
		{
			return false;
		}

		$providerIndex = $state['providerIndex'] ?? null;
		$changed = false;
		$monthIndex = array_search(self::PROVIDER_IDS[0], $state['providerIdList'], true);
		if ($monthIndex === false)
		{
			$state['providerIdList'][] = self::PROVIDER_IDS[0];
			$monthIndex = count($state['providerIdList']) - 1;
			$changed = true;
		}

		$messagesIndex = array_search(self::PROVIDER_IDS[1], $state['providerIdList'], true);
		$monthPending = is_int($providerIndex)
			&& $providerIndex >= 0
			&& $providerIndex < $monthIndex
		;
		if ($monthPending && $messagesIndex !== false && $providerIndex < $messagesIndex)
		{
			array_splice($state['providerIdList'], $messagesIndex, 1);
			$changed = true;
		}
		elseif (!$monthPending && $messagesIndex === false)
		{
			$state['providerIdList'][] = self::PROVIDER_IDS[1];
			$changed = true;
		}

		if (!$changed)
		{
			return false;
		}

		$this->option->set(self::STATE_MODULE, CalcAnnualSummary::class, serialize($state));

		return true;
	}
}
