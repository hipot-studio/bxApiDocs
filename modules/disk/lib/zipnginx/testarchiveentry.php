<?php

namespace Bitrix\Disk\ZipNginx;

use Bitrix\Main\Application;
use Bitrix\Main\Engine\Response\Zip\FileEntry;

final class TestArchiveEntry extends FileEntry
{
	public const TEST_FILE = '/bitrix/images/disk/is.png';
	public const ENTRY_NAME = 'is.png';

	protected function __construct()
	{
		$path = self::getAbsolutePath();
		parent::__construct(self::ENTRY_NAME, self::TEST_FILE, is_file($path) ? (int)filesize($path) : 0);
	}

	public static function create(): self
	{
		return new self();
	}

	/**
	 * Returns CRC32 of the test file, or null if the file is not available.
	 *
	 * @return int|null
	 */
	public static function getExpectedCrc32(): ?int
	{
		$path = self::getAbsolutePath();
		if (!is_file($path))
		{
			return null;
		}

		$hash = hash_file('crc32b', $path);

		return $hash === false ? null : (int)hexdec($hash);
	}

	private static function getAbsolutePath(): string
	{
		return Application::getDocumentRoot() . self::TEST_FILE;
	}
}