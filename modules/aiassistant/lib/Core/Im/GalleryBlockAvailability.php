<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Im;

use Bitrix\Im\V2\Public\Message\BlocksBuilder\Builder;
use Bitrix\Main\Loader;

/**
 * Tells whether the installed im knows the gallery block: Builder::addGalleryBlock() arrived in
 * im 26.700.0. Drop this class together with its call sites once the module depends on that im.
 *
 * The capability is asked of the method itself and never of the module version, so the block
 * backported into an older im branch is recognised as well.
 */
final class GalleryBlockAvailability
{
	private static ?bool $available = null;

	public static function isAvailable(): bool
	{
		return self::$available ??= Loader::includeModule('im')
			&& method_exists(Builder::class, 'addGalleryBlock');
	}
}
