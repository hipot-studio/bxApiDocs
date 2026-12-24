<?php

declare(strict_types=1);

namespace Bitrix\Disk\Infrastructure\Agent;

use Bitrix\Disk\Internal\Service\Rights\RightsRevokeSessionTerminator;
use Bitrix\Disk\Internal\Service\SessionTermination\SubtreeSessionTerminator;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Goes on with the termination of sessions after a revoke of rights for an object whose pass left sessions open.
 * The rounds, the replacement of the agent of an object and the run of a revoke are those of the base class: the
 * run it carries is the revoke the agent was put for (Bitrix24 task 794050).
 */
final class RightsRevokeSessionTerminationAgent extends SubtreeSessionTerminationAgent
{
	protected static function getTerminator(): SubtreeSessionTerminator
	{
		return ServiceLocator::getInstance()->get(RightsRevokeSessionTerminator::class);
	}

	protected static function getLockPrefix(): string
	{
		return 'disk_rights_revoke_agent_';
	}
}
