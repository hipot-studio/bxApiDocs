<?php

declare(strict_types=1);

namespace Bitrix\Disk\Public\Dto\TreeCopy;

/**
 * Where a background tree copy stands after a step. A finished copy is either done, cancelled or failed;
 * a failed one tells why in $error. A stopped copy is not finished while its partial copy is being cleaned up.
 * The counters are worth reading only while $isProgressKnown, the total only while $isTotalKnown.
 */
final class TreeCopyProgress
{
	public function __construct(
		public readonly bool $isFinished,
		public readonly bool $isDone,
		public readonly bool $isCancelled,
		public readonly int $copiedCount,
		public readonly int $totalCount,
		public readonly int $skippedCount,
		public readonly ?int $copyRootId,
		public readonly ?string $error,
		/** A failed or cancelled job whose copy the trash has not taken: it is still in the target. */
		public readonly bool $copyLeftInTarget = false,
		/** False when the counters tell nothing: the job is not found. */
		public readonly bool $isProgressKnown = true,
		/** A failed job whose copy was moved out of the target meanwhile: the job left it where it lies. */
		public readonly bool $copyMovedOut = false,
		/** False while the tree is being counted: $totalCount is not the total yet. */
		public readonly bool $isTotalKnown = true,
	)
	{
	}
}
