<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\Json;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitSlotRule;

/**
 * The slots of the time of a visit the portal offers, one list for the portal. A setting of the business, not
 * a feature flag.
 *
 * @phpstan-import-type VisitSlot from VisitSlotRule
 */
class VisitSlotRepository
{
	/** Two hours each from 08:00 to 20:00, in minutes from midnight. */
	public const DEFAULT_SLOTS = [
		['from' => 480, 'to' => 600],
		['from' => 600, 'to' => 720],
		['from' => 720, 'to' => 840],
		['from' => 840, 'to' => 960],
		['from' => 960, 'to' => 1080],
		['from' => 1080, 'to' => 1200],
	];

	private const MODULE_ID = 'stafftrack';
	private const OPTION_NAME = 'deliveries_visit_slots';

	/**
	 * @return list<VisitSlot> {@see self::DEFAULT_SLOTS} while the option is not set or breaks {@see VisitSlotRule}
	 */
	public function list(): array
	{
		try
		{
			$slots = Json::decode(Option::get(self::MODULE_ID, self::OPTION_NAME, ''));
		}
		catch (ArgumentException)
		{
			$slots = null;
		}

		return (new VisitSlotRule())->read($slots) ?? self::DEFAULT_SLOTS;
	}

	/**
	 * @param list<VisitSlot> $slots a list {@see VisitSlotRule} has read
	 */
	public function save(array $slots): void
	{
		Option::set(
			self::MODULE_ID,
			self::OPTION_NAME,
			Json::encode(array_map(
				static fn (array $slot): array => ['from' => $slot['from'], 'to' => $slot['to']],
				array_values($slots),
			)),
		);
	}
}
