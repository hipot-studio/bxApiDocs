<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

/**
 * The request of a recount of the number at the «Deliveries» menu item after a change of the deliveries. The request
 * is the row of a one-shot agent of the portal due in the window: a request while the row is there changes nothing,
 * so a series of changes in the window makes one pass. The pass takes the request before it counts, so a change made
 * during the pass requests another one.
 *
 * The agent belongs to the layer of the entry points and is named here by a string: this layer may not refer to it.
 * The name is held in b_agent of the portals with a recount pending, so it may not change without a migration of
 * the rows.
 */
class DeliveriesMenuCounterRecount
{
	public const AGENT_NAME =
		'Bitrix\\StaffTrack\\Infrastructure\\Agent\\Delivery\\DeliveriesMenuCounterRecountAgent::run();';

	/** The window joining the changes into one pass, in seconds. */
	public const DELAY = 10;

	private const MODULE_ID = 'stafftrack';

	/**
	 * A request already pending is kept as it is, its time included. The time of the start is written shifted back
	 * by the time zone of the current user, so it is shifted forth here.
	 */
	public function request(): void
	{
		\CAgent::AddAgent(
			self::AGENT_NAME,
			self::MODULE_ID,
			'N',
			self::DELAY,
			'',
			'Y',
			ConvertTimeStamp(time() + \CTimeZone::GetOffset() + self::DELAY, 'FULL'),
			existError: false,
		);
	}

	public function take(): void
	{
		\CAgent::RemoveAgent(self::AGENT_NAME, self::MODULE_ID);
	}

	public function isRequested(): bool
	{
		$agents = \CAgent::GetList([], ['=NAME' => self::AGENT_NAME, 'MODULE_ID' => self::MODULE_ID]);

		return (bool)$agents->Fetch();
	}
}
