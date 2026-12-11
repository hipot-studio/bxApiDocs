<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Template;

use Bitrix\Main\Application;
use Bitrix\Main\SystemException;
use Closure;
use Throwable;

class TemplateMutationLock
{
	private const LOCK_PREFIX = 'tasks.template.mutation.';
	private const LOCK_TIMEOUT = 10;

	public function wrap(int $templateId, Closure $operation): mixed
	{
		$connection = Application::getConnection();
		$lockName = self::LOCK_PREFIX . $templateId;

		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			throw new SystemException('Unable to acquire the template mutation lock.');
		}

		try
		{
			return $operation();
		}
		finally
		{
			try
			{
				$connection->unlock($lockName);
			}
			catch (Throwable)
			{
			}
		}
	}
}
