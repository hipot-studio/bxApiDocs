<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Dto\TreeCopy;

use Bitrix\Disk\Internal\Enum\TreeCopy\TreeCopyJobStatus;

/**
 * State of a tree copy job after a step: whether it goes on, how far it is and why it stopped.
 */
final class TreeCopyStepResult
{
	public function __construct(
		public TreeCopyJobStatus $status,
		public int $copiedCount = 0,
		public int $totalCount = 0,
		public int $skippedCount = 0,
		public ?int $copyRootId = null,
		public ?string $error = null,
		public bool $copyLeftInTarget = false,
		/** False when nothing is known of the job, its counters included: it is not found. */
		public bool $isProgressKnown = true,
		/** The copy was moved out of the target while the job ran: the job left it where it lies. */
		public bool $copyMovedOut = false,
		/** False while the tree is being counted: the total is not there yet. */
		public bool $isTotalKnown = true,
	)
	{
	}
}
