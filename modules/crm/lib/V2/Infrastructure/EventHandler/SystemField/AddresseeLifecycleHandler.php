<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\EventHandler\SystemField;

use Bitrix\Crm\V2\Internal\Entity\SystemField\AccessCodePrefix;
use Bitrix\Crm\V2\Internal\Integration\HumanResources\DeletedNodeAccessCodes;
use Bitrix\Crm\V2\Internal\Service\SystemField\SystemFieldSettingsPurger;
use Bitrix\Main\Event;

/**
 * Removes the settings of system fields addressed to somebody who stopped existing - an employee who
 * was dismissed or deleted, a node of the company structure that was disbanded. Kept, such a rule would
 * hide the field from every employee but the administrators of the portal and of CRM.
 *
 * The purge answers the way removing that addressee in the form does: a pipeline left without addressees
 * inherits the level "all pipelines" again, and a field left without addressees anywhere is visible to
 * everyone. A restored employee does not get the settings back.
 *
 * The events are the ones of the platform: every dismissal ends in `CUser::Update()`, the commands of the
 * intranet included, and every deletion of a node ends in the published event of the company structure.
 *
 * @internal
 */
final class AddresseeLifecycleHandler
{
	/**
	 * A dismissal as the platform sees it: the employee is deactivated. The check is on the update that
	 * actually happened - the event carries the fields of the write, so a write of anything else costs
	 * one comparison and stops here.
	 */
	public static function onAfterUserUpdate(array $fields): void
	{
		if (($fields['ACTIVE'] ?? null) !== 'N' || empty($fields['RESULT']))
		{
			return;
		}

		self::purgeUser((int)($fields['ID'] ?? 0));
	}

	/**
	 * An employee removed from the portal for good. A dismissal usually comes first, but not always:
	 * a user created by mistake is deleted outright, and the identifier is never handed out again -
	 * a rule left here would address nobody forever.
	 */
	public static function onAfterUserDelete($userId): void
	{
		self::purgeUser((int)$userId);
	}

	/**
	 * A node of the company structure that was disbanded. The event is sent inside the transaction the
	 * module deletes a node in, so the purge is rolled back together with the deletion it belongs to.
	 */
	public static function onNodeDeleted(Event $event): void
	{
		$accessCodes = (new DeletedNodeAccessCodes())->fromEvent($event);
		if ($accessCodes === [])
		{
			return;
		}

		(new SystemFieldSettingsPurger())->purgeAccessCodes($accessCodes);
	}

	private static function purgeUser(int $userId): void
	{
		if ($userId <= 0)
		{
			return;
		}

		(new SystemFieldSettingsPurger())->purgeAccessCodes([AccessCodePrefix::USER->value . $userId]);
	}
}
