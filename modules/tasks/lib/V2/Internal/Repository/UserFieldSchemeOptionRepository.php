<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Tasks\Util\User;

class UserFieldSchemeOptionRepository implements UserFieldSchemeOptionRepositoryInterface
{
	public function get(string $optionName, int $userId): mixed
	{
		return User::getOption($optionName, $userId);
	}
}
