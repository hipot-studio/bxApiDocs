<?php

declare(strict_types=1);

namespace Bitrix\Market\Integration\Rest;

use Bitrix\Market\Internal\Services\UninstallForm\RemovalReasonStorage;
use Bitrix\Rest\AppTable;

final class RemovalReasonHandler
{
	public static function onRestAppDelete(array $fields): void
	{
		try
		{
			$app = AppTable::getByClientId((int)($fields['APP_ID'] ?? 0));
			if (empty($app['CODE']))
			{
				return;
			}

			(new RemovalReasonStorage())->sendOnAppDeleted((string)$app['CODE']);
		}
		catch (\Throwable)
		{
		}
	}
}
