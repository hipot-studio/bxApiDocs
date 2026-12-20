<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\Admin;

use Bitrix\Intranet\Util;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

class RemoveRightsHandler
{
	public function __invoke(RemoveRightsCommand $command): Result
	{
		$result = new Result();

		try
		{
			$removed = Util::removeAdminRights(
				[
					'userId' => $command->userId,
					'currentUserId' => $command->currentUserId,
					'isCurrentUserAdmin' => false,
				],
			);
			if ($removed === false)
			{
				$result->addError(new Error('Failed to remove admin rights', 'REMOVE_ADMIN_RIGHTS_FAILED'));
			}
		}
		catch (\Exception $e)
		{
			$result->addError(new Error($e->getMessage()));
		}

		return $result;
	}
}
