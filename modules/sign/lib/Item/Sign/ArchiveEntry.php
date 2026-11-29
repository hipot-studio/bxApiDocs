<?php

namespace Bitrix\Sign\Item\Sign;

use Bitrix\Sign\Contract;

/**
 * One file to pack into an archive: storage id plus the preferred entry name before uniqueness.
 */
final class ArchiveEntry implements Contract\Item
{
	public function __construct(
		public readonly int $fileId,
		public readonly string $desiredName,
	)
	{
	}
}
