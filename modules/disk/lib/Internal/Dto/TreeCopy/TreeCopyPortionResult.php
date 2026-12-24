<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Dto\TreeCopy;

/**
 * What one portion of a tree copy did with each of its objects.
 */
final class TreeCopyPortionResult
{
	/**
	 * @param array<int, int> $copied Source id => id of its copy.
	 * @param int[] $leftBehind Source ids left behind as closed, or under a folder left behind.
	 * @param int $orphansSkipped Objects whose parent has no copy: moved inside the tree after it was passed.
	 * @param int $filesSkippedOnCopy Files left behind though the one copying sees them.
	 * @param int|null $stoppedBeforeId The object the portion was stopped at, not handled; null when all were.
	 */
	public function __construct(
		public array $copied = [],
		public array $leftBehind = [],
		public int $orphansSkipped = 0,
		public int $filesSkippedOnCopy = 0,
		public ?int $stoppedBeforeId = null,
	)
	{
	}
}
