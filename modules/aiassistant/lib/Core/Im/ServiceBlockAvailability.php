<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Im;

use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockItem;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Builder;
use Bitrix\Main\Loader;

final class ServiceBlockAvailability
{
	private static ?bool $available = null;

	public static function isAvailable(): bool
	{
		return self::$available ??= Loader::includeModule('im')
			&& method_exists(BlockItem::class, 'asService')
			&& method_exists(Builder::class, 'addBlock');
	}
}
