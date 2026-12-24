<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Visit;

/**
 * The agent retrying a hook command of CRM on a visit whose runs were held: CRM does not repeat the call and goes on
 * with its activity whatever the answer, so the command is kept here. There is one per command, visit and author.
 * The agents belong to the layer of the entry points and are named here by a string: this layer may not refer to
 * them.
 *
 * The names are held in b_agent of the portals with a retry pending, so a name may not change without a
 * migration of the rows.
 */
abstract class VisitHookRetry
{
	public const DELAY = 60;

	private const MODULE_ID = 'stafftrack';

	public function getAgentName(int $visitId, int $authorId): string
	{
		return sprintf($this->getAgentNameFormat(), $visitId, $authorId);
	}

	/**
	 * A retry already pending for the visit and the author is kept as it is.
	 *
	 * @return bool whether the agent is in place; false when the core refused it
	 */
	public function schedule(int $visitId, int $authorId): bool
	{
		return $this->addAgent($this->getAgentName($visitId, $authorId)) > 0;
	}

	/**
	 * @return string the call of the agent with the placeholders of the visit and the author
	 */
	abstract protected function getAgentNameFormat(): string;

	/**
	 * The time of the start is written shifted back by the time zone of the current user, so it is shifted forth
	 * here: the command runs in the request of the user of CRM.
	 *
	 * @return int the agent, a pending one of the same name included, or 0 when the core refused it
	 */
	protected function addAgent(string $name): int
	{
		return (int)\CAgent::AddAgent(
			$name,
			self::MODULE_ID,
			'N',
			self::DELAY,
			'',
			'Y',
			ConvertTimeStamp(time() + \CTimeZone::GetOffset() + self::DELAY, 'FULL'),
			existError: false,
		);
	}
}
