<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Enum\TreeCopy;

/**
 * Cleanup of the partial copy of a stopped tree copy job, persisted to b_disk_tree_copy_job.CLEANUP_PHASE.
 *
 * The copy is looked over for objects the job has not made, then its root goes to the trash, then the
 * descendants, the way Folder::markDeleted() sends a tree there. A copy found holding an object of somebody
 * else in the trash phase, or restored from the trash meanwhile, is taken back out of it (restore).
 */
enum TreeCopyCleanupPhase: string
{
	case Check = 'check';
	case TrashRoot = 'trash_root';
	case Trash = 'trash';
	case Restore = 'restore';
}
