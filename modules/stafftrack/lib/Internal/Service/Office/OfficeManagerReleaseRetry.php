<?php

namespace Bitrix\StaffTrack\Internal\Service\Office;

/**
 * The agent retrying the release of an office manager from an office the release could not clear. There is one
 * per office and person, so a save taking the person off the field finds it by its name. The agent belongs to
 * the layer of the entry points and is named here by a string: this layer may not refer to it.
 *
 * The names are held in b_agent of the portals with a retry pending, so the name may not change without a
 * migration of the rows.
 */
class OfficeManagerReleaseRetry
{
	public const AGENT_NAME =
		'Bitrix\\StaffTrack\\Infrastructure\\Agent\\Office\\ReleaseOfficeManagerAgent::retry(%d, %d);'
	;
	public const DELAY = 60;

	private const MODULE_ID = 'stafftrack';

	public function getAgentName(int $officeId, int $userId): string
	{
		return sprintf(self::AGENT_NAME, $officeId, $userId);
	}

	/**
	 * A retry already pending for the office and the person is kept as it is.
	 *
	 * @return bool whether the agent is in place; false when the core refused it
	 */
	public function schedule(int $officeId, int $userId): bool
	{
		return $this->addAgent($this->getAgentName($officeId, $userId)) > 0;
	}

	public function cancel(int $officeId, int $userId): void
	{
		$this->removeAgent($this->getAgentName($officeId, $userId));
	}

	/**
	 * The time of the start is written shifted back by the time zone of the current user, so it is shifted
	 * forth here: a release runs in the request of whoever deactivated the person.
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

	protected function removeAgent(string $name): void
	{
		\CAgent::RemoveAgent($name, self::MODULE_ID);
	}
}
