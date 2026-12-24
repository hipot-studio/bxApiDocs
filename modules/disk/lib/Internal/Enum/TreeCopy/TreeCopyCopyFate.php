<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Enum\TreeCopy;

/**
 * What became of the partial copy of a stopped tree copy job, persisted to b_disk_tree_copy_job.COPY_FATE.
 */
enum TreeCopyCopyFate: string
{
	case Trashed = 'trashed';
	/** The trash refused the copy, or the copy holds objects the job has not made. */
	case LeftInTarget = 'left_in_target';
	/** The copy was moved out of the target folder; the job leaves it where it lies. */
	case MovedOut = 'moved_out';
}
