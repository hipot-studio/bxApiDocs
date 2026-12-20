<?php
declare(strict_types=1);

namespace Bitrix\Disk\Public\Provider\Thumbnail;

/**
 * The file a thumbnail of a Disk object is built from: the object itself, or the original of a link.
 */
final class ThumbnailSource
{
	/**
	 * @param int $objectId object shown on the page, a link or a file
	 * @param int $realObjectId the original file
	 * @param int $fileId b_file of the current version of the original
	 * @param string $name Disk name of the original, the kind of the thumbnail is decided by it
	 * @param int $size size of the original
	 */
	public function __construct(
		public readonly int $objectId,
		public readonly int $realObjectId,
		public readonly int $fileId,
		public readonly string $name,
		public readonly int $size,
	)
	{
	}
}
