<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Im;

use Bitrix\Im\V2\Application\Features;
use Bitrix\Main\Loader;

/**
 * Tells whether this portal shows the file block of a message. Unlike the gallery, the block is
 * kept behind a portal option (`im.message_file_audio_block_available`, `N` by default), so the
 * presence of the feature method alone answers nothing and its value is asked as well.
 *
 * The answer is also what every symbol of the file block release of im stands behind: the feature
 * method arrived together with BlockType::File and BuilderError::FILE_*, so a set filled only for
 * an open block never lets an older im meet a constant it does not have.
 *
 * Reading back what the block was built with came one release later, and without it a block im cut
 * down in silence would pass for a whole one - which is exactly the silent loss of a file this
 * feature exists to prevent. Such a portal keeps the split it had before the block instead.
 *
 * The answer is read once per request: an option flipped in the middle of one answer would split
 * its files between two rules.
 */
final class FileBlockAvailability
{
	private const FILE_BLOCK_FEATURE_METHOD = 'isMessageFileAudioBlockAvailable';

	private static ?bool $available = null;

	public static function isAvailable(): bool
	{
		return self::$available ??= Loader::includeModule('im')
			&& method_exists(Features::class, self::FILE_BLOCK_FEATURE_METHOD)
			&& BuiltBlockFilesAvailability::isAvailable()
			&& Features::{self::FILE_BLOCK_FEATURE_METHOD}();
	}
}
