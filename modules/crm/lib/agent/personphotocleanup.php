<?php

namespace Bitrix\Crm\Agent;

use Bitrix\Crm\Service\PersonPhotoService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class PersonPhotoCleanup
{
	public static function run(): string
	{
		global $pPERIOD;

		$result = self::processBatch();
		if (!$result->isSuccess())
		{
			$pPERIOD = 60;
		}
		elseif (($result->getData()['hasMore'] ?? false) === true)
		{
			$pPERIOD = 10;
		}
		else
		{
			$pPERIOD = 86400;
		}

		return self::class . '::run();';
	}

	public static function processBatch(int $limit = 100): Result
	{
		try
		{
			$locator = ServiceLocator::getInstance();
			$service = $locator->has(PersonPhotoService::class)
				? $locator->get(PersonPhotoService::class) : new PersonPhotoService();

			return $service->cleanupCommittedPhotos($limit);
		}
		catch (\Throwable)
		{
			return (new Result())->addError(new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'));
		}
	}
}
