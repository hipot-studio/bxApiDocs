<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Restrictions;

/**
 * @deprecated The private format rules are removed. The updater drops the subscriptions of these handlers,
 * and the class stays until the removal of the rule table is rolled out: a portal may get the new files
 * before its subscriptions are gone, and a missing class would break the deletion of users and sections.
 */
final class FormatPolicyRuleLifecycle
{
	/**
	 * Handler of iblock:OnAfterIBlockSectionDelete.
	 */
	public static function onIblockSectionDelete(mixed ...$args): void
	{
	}

	/**
	 * Handler of main:OnUserDelete. Returns nothing: a false answer would cancel the deletion.
	 */
	public static function onUserDelete(mixed ...$args): void
	{
	}

	/**
	 * Handler of humanresources:OnNodeDeleted.
	 */
	public static function onNodeDeleted(mixed ...$args): void
	{
	}
}
