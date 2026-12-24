<?php

namespace Bitrix\Disk\Document;

use Bitrix\Disk\Document\Contract\CloudImportInterface;

final class GooglePickerConfiguration
{
	public static function isComplete(?DocumentHandler $handler): bool
	{
		return $handler !== null
			&& is_callable([$handler, 'getAppId'])
			&& is_callable([$handler, 'getApiKey'])
			&& trim((string)$handler->getAppId()) !== ''
			&& trim((string)$handler->getApiKey()) !== ''
		;
	}

	public static function isAvailable(?DocumentHandler $handler): bool
	{
		return $handler instanceof CloudImportInterface
			&& self::isComplete($handler)
			&& $handler->checkAccessibleTokenService()
		;
	}
}
