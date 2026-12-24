<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Enum\TreeCopy;

/**
 * Walk of a running tree copy job, persisted to b_disk_tree_copy_job.PHASE; it stays as it was when the job stops.
 *
 * The tree is counted first, then copied; the catch-up walk goes over the tree once more and copies what the
 * first walk did not meet: objects moved or added behind its cursor. Objects the catch-up walk misses as well
 * (moved behind its cursor while it walks) take two more catch-up walks at most.
 */
enum TreeCopyJobPhase: string
{
	case Count = 'count';
	case Copy = 'copy';
	case CatchUp = 'catch_up';
	case CatchUpAgain = 'catch_up_2';
	case CatchUpLast = 'catch_up_3';

	public function isCatchUp(): bool
	{
		return $this === self::CatchUp || $this === self::CatchUpAgain || $this === self::CatchUpLast;
	}

	/**
	 * The catch-up walk after this one, null when it is the last one.
	 */
	public function nextCatchUp(): ?self
	{
		return match ($this)
		{
			self::Copy => self::CatchUp,
			self::CatchUp => self::CatchUpAgain,
			self::CatchUpAgain => self::CatchUpLast,
			default => null,
		};
	}
}
