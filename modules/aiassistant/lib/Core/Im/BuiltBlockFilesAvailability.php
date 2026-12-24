<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Im;

use Bitrix\Im\V2\Message\BlocksBuilder\Entity\BlocksBuilder;
use Bitrix\Main\Loader;

/**
 * Tells whether the installed im can name the files a built block really holds:
 * BlocksBuilder::getFilesOfType() arrived in im 26.800.0, later than the gallery block itself, so
 * there are portals with a working gallery and no way to ask what it kept. Drop this class together
 * with its call sites once the module depends on that im.
 *
 * The capability is asked of the method itself and never of the module version, so the method
 * backported into an older im branch is recognised as well.
 */
final class BuiltBlockFilesAvailability
{
	private const BUILT_FILES_METHOD = 'getFilesOfType';

	private static ?bool $available = null;

	public static function isAvailable(): bool
	{
		return self::$available ??= Loader::includeModule('im')
			&& method_exists(BlocksBuilder::class, self::BUILT_FILES_METHOD);
	}
}
