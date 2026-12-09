<?php

namespace Bitrix\StaffTrack\Infrastructure\Agent\Office;

use Bitrix\StaffTrack\Public\Command\Office\ReleaseOfficeManager;

/**
 * The retry of the release of an office manager from an office the release could not clear. The work and the
 * name to run again under belong to {@see ReleaseOfficeManager}, and an empty one ends the agent.
 *
 * The names are held in b_agent of the portals with a retry pending, so neither the class nor the method may
 * be renamed without a migration of the rows.
 */
class ReleaseOfficeManagerAgent
{
	public static function retry(int $officeId, int $userId): string
	{
		return (new ReleaseOfficeManager())->retryOffice($officeId, $userId)->getData()['nextAgentName'];
	}
}
