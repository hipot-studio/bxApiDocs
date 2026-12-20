<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\Intranet\AnnualSummary;

use Bitrix\Intranet\Infrastructure\Agent\CalcAnnualSummary;
use Bitrix\Main\Config\Option;

/**
 * Reads the list of providers the yearly walk has fixed in its stepper state.
 *
 * The format of the state is the behavior of CalcAnnualSummary, not a contract of intranet; the updater
 * step RunningWalkProviderAppender relies on it the same way. An empty answer means a new walk and turns
 * the old message ids off.
 */
final class RunningWalkState
{
	private const STATE_MODULE = 'main.stepper.intranet';

	/**
	 * @return string[]
	 */
	public function getProviderIds(): array
	{
		$stored = (string)Option::get(self::STATE_MODULE, CalcAnnualSummary::class, '');
		$state = $stored !== '' ? @unserialize($stored, ['allowed_classes' => false]) : null;

		if (!is_array($state) || !isset($state['providerIdList']) || !is_array($state['providerIdList']))
		{
			return [];
		}

		return array_values(array_filter($state['providerIdList'], 'is_string'));
	}
}
