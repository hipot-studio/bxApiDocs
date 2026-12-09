<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Im;

use Bitrix\Im\V2\Relation\AddUsersConfig;
use Bitrix\Im\V2\Relation\Reason;

/**
 * Tells an invitation to the chat of a process - a person asks for colleagues to be added - from the additions
 * nobody is to be told about: an auto-join, a structure, a sharing link, a fake addition of the legacy API,
 * a cascade from a child chat, an addition without an initiator, adding only oneself and the module's own writing.
 *
 * Needs the module im to be loaded; reads nothing from the database.
 *
 * @internal
 */
final class ChatAdditionClassifier
{
	/**
	 * @param int $initiatorId the user who adds, 0 when nobody does
	 * @param array $userIds the users being added
	 * @param bool $moduleWriting whether bizproc itself writes the members of the chat
	 */
	public static function isInvitation(
		int $initiatorId,
		array $userIds,
		AddUsersConfig $config,
		bool $moduleWriting,
	): bool
	{
		if (
			$moduleWriting
			|| $initiatorId <= 0
			|| $config->byAutoJoin
			|| $config->reason === Reason::STRUCTURE
			|| $config->bySharingLink()
			|| $config->isFakeAdd
			|| $config->originChat !== null
		)
		{
			return false;
		}

		foreach ($userIds as $userId)
		{
			$userId = (int)$userId;
			if ($userId > 0 && $userId !== $initiatorId)
			{
				return true;
			}
		}

		return false;
	}
}
