<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Dto\TreeCopy;

use Bitrix\Disk\BaseObject;

/**
 * Objects to copy read after the cursor of a tree copy walk, and how far the walk has looked.
 */
final class TreeCopyWalkPortion
{
	/**
	 * @param array<array{object: BaseObject, depth: int}> $entries In the order of the walk.
	 * @param int|null $scannedDepth Position of the last row of the path read, null when none was read.
	 * @param bool $isTreeEnd Nothing is left after the rows read: a full portion never tells it.
	 */
	public function __construct(
		public readonly array $entries,
		public readonly ?int $scannedDepth,
		public readonly ?int $scannedObjectId,
		public readonly bool $isTreeEnd,
	)
	{
	}
}
