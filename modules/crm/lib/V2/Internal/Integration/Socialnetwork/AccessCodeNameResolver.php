<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Socialnetwork;

use Bitrix\Main\Loader;
use CSocNetLogDestination;

/**
 * The picker of addressees of the social network as the settings of the system fields need it: how the
 * employees and the departments of the intranet behind the access codes are named.
 *
 * The names come from the picker and not from the users of the platform because the picker is what the
 * selector of the addressees is filled from: a code our setting stores was chosen in that selector, and
 * the configurator of the user fields shows the very same names
 * ({@see \Bitrix\Crm\UserField\Visibility\VisibilityManager::getUserFieldsAccessCodesAndData()}). A name
 * of our own formatting would differ from the one an administrator saw while picking the addressee.
 *
 * The dependency is optional. A portal without the module is answered nothing here, and it is up to the
 * caller what an addressee left unnamed is shown by.
 *
 * Nothing of the module leaves this class - an access code answers with a name, a string, so that the
 * rest of the code keeps knowing only the codes the platform stores.
 *
 * @internal
 */
final class AccessCodeNameResolver
{
	/**
	 * The names of the employees, keyed by the access code of an employee (`U<id>`) the way the picker
	 * keys them.
	 *
	 * The picker answers about the current user as well, whatever it was asked, which is why the answer
	 * is a map: a code nobody asked about is simply never looked up in it.
	 *
	 * @param int[] $userIds
	 * @return array<string, string> access code of the employee => displayed name
	 */
	public function resolveUserNames(array $userIds): array
	{
		if ($userIds === [] || !Loader::includeModule('socialnetwork'))
		{
			return [];
		}

		$names = [];
		foreach (CSocNetLogDestination::getUsers(['id' => array_unique($userIds)]) as $accessCode => $user)
		{
			$names[(string)$accessCode] = (string)($user['name'] ?? '');
		}

		return $names;
	}

	/**
	 * The names of the departments of the structure of the intranet, for the intranet access codes
	 * (`DR<id>`) a portal that has not moved to the new company structure addresses a setting with.
	 *
	 * The structure of the intranet is where a code of that kind comes from, so it is the source to ask
	 * for a name first; it answers only for a reader the portal counts as an employee of the intranet,
	 * and stops answering at all once the portal has moved. A code it leaves unnamed is absent from the
	 * answer, for the caller to take to the source that still knows.
	 *
	 * @param string[] $accessCodes
	 * @return array<string, string> intranet access code => name of the department
	 */
	public function resolveIntranetDepartmentNames(array $accessCodes): array
	{
		if ($accessCodes === [] || !Loader::includeModule('socialnetwork'))
		{
			return [];
		}

		$departments = CSocNetLogDestination::GetStucture(['LAZY_LOAD' => true])['department'] ?? [];

		$names = [];
		foreach ($accessCodes as $accessCode)
		{
			$name = (string)($departments[$accessCode]['name'] ?? '');
			if ($name !== '')
			{
				$names[$accessCode] = $name;
			}
		}

		return $names;
	}
}
