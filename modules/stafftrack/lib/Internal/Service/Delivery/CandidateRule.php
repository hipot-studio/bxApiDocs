<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Type\Date;

/**
 * Whether a deal of CRM is taken into the runs of a date (AC-027). The client of a deal is its company from the
 * registry, otherwise its primary contact from the registry. A deal is refused when it already stands in runs from
 * today on, when neither of its clients is in the registry and when its client is not delivered to on the weekday
 * of the date, the first of the three that holds being the reason.
 *
 * @phpstan-type Verdict array{client: array|null, reason: string|null}
 */
class CandidateRule
{
	public const REASON_ALREADY_IN_RUNS = 'already_in_runs';
	public const REASON_WITHOUT_ADDRESS = 'without_address';
	public const REASON_OTHER_DAYS = 'other_days';

	/**
	 * @param array{companyId?: int|null, contactId?: int|null} $deal contactId is the primary contact of the deal
	 * @param array<string, array> $registryByKey registry clients by `<type>:<id>`, each with its ISO weekdays
	 *     of delivery in `days`
	 * @param bool $inRuns the deal stands in runs of any author from today on
	 * @return Verdict the registry record of the client as it is, and the reason the deal is refused or null
	 */
	public function evaluate(array $deal, array $registryByKey, Date $date, bool $inRuns): array
	{
		$client = $this->clientOf($deal, $registryByKey);

		$reason = null;
		if ($inRuns)
		{
			$reason = self::REASON_ALREADY_IN_RUNS;
		}
		elseif ($client === null)
		{
			$reason = self::REASON_WITHOUT_ADDRESS;
		}
		elseif (!in_array((int)$date->format('N'), $client['days'] ?? [], true))
		{
			$reason = self::REASON_OTHER_DAYS;
		}

		return ['client' => $client, 'reason' => $reason];
	}

	/**
	 * @param array<string, array> $registryByKey
	 */
	private function clientOf(array $deal, array $registryByKey): ?array
	{
		$companyId = (int)($deal['companyId'] ?? 0);
		if ($companyId > 0 && isset($registryByKey['company:' . $companyId]))
		{
			return $registryByKey['company:' . $companyId];
		}

		$contactId = (int)($deal['contactId'] ?? 0);
		if ($contactId > 0 && isset($registryByKey['contact:' . $contactId]))
		{
			return $registryByKey['contact:' . $contactId];
		}

		return null;
	}
}
