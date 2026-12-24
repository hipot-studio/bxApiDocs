<?php

declare(strict_types=1);

namespace Bitrix\Disk\Infrastructure\Agent;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Internal\Service\SessionTermination\SubtreeSessionTerminator;
use Bitrix\Disk\Internal\Service\Trash\TrashSessionTerminator;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Goes on with the termination of sessions of an object sent to the trash can whose pass left sessions open. The
 * rounds, the replacement of the agent of an object and the run are those of the base class: the run it carries is
 * the deletion the agent was put for, so a deletion after a restore replaces the agent of the earlier one. The
 * deletions are ordered by time, and a pass of the earlier deletion writing its cursor later leaves the agent of
 * the later one as it is: the round of the later deletion goes over everything the earlier one would have.
 */
final class TrashSessionTerminationAgent extends SubtreeSessionTerminationAgent
{
	/**
	 * Objects whose agents are looked for by a query each; the agents of more are found by one query of the agents
	 * of the trash, which only the objects whose passes left something open have.
	 */
	private const SEPARATE_LOOKUPS_LIMIT = 10;

	/**
	 * The agents of the objects are taken away: by a query of the agents of each object for a few, by one query of
	 * the agents of the trash for a deletion of many objects at once.
	 *
	 * @param int[] $objectIds
	 */
	public static function unscheduleAll(array $objectIds): void
	{
		if ($objectIds === [])
		{
			return;
		}
		if (count($objectIds) <= self::SEPARATE_LOOKUPS_LIMIT)
		{
			foreach ($objectIds as $objectId)
			{
				static::unschedule((int)$objectId);
			}

			return;
		}

		$wanted = array_flip(array_map('intval', $objectIds));
		$agents = \CAgent::GetList(['ID' => 'ASC'], [
			'MODULE_ID' => 'disk',
			'NAME' => static::class . '::run(%',
		]);
		$agentIds = [];
		while ($agent = $agents->Fetch())
		{
			$isOfObject = preg_match('/::run\((\d+),/', (string)$agent['NAME'], $matches) === 1
				&& isset($wanted[(int)$matches[1]])
			;
			if ($isOfObject)
			{
				$agentIds[] = (int)$agent['ID'];
			}
		}
		foreach ($agentIds as $agentId)
		{
			\CAgent::Delete($agentId);
		}
	}

	protected static function isLaterRun(int $run, int $thanRun): bool
	{
		return $run > $thanRun;
	}

	protected static function getTerminator(): SubtreeSessionTerminator
	{
		return ServiceLocator::getInstance()->get(TrashSessionTerminator::class);
	}

	protected static function getLockPrefix(): string
	{
		return 'disk_trash_session_agent_';
	}

	/**
	 * The callback of OnlyOffice replaces the agent of the deletion, see TrashSessionTerminator::scheduleEditingFor().
	 */
	protected static function isReplaced(): bool
	{
		return true;
	}

	/**
	 * An object restored from the trash has its sessions back as they are.
	 */
	protected static function mayRun(BaseObject $object): bool
	{
		return $object->isDeleted();
	}
}
