<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\File;

use Bitrix\Bizproc\Internal\Service\Activity\FileAttachmentOrigin;
use Bitrix\Bizproc\Internal\Service\Activity\WorkflowFileSources;

/**
 * The public point of the policy on the origin of `b_file` ids for other modules: an activity hands out a file
 * only when its workflow came by it itself - a file field of the document, a trusted output of an executed
 * activity, a file passed at the start. It adds no rules of its own and answers what the policy of bizproc does.
 *
 * Whether only the file fields of the document count is chosen by the caller: the facade does not know the author
 * of the template. Rights, logging and Disk objects are not its concern. The contract stays compatible once released.
 */
final class FileAttachmentOriginFilter
{
	/**
	 * The service property of an activity: ids of `b_file` the activity has read by itself from the file fields
	 * of an element during this execution. It is trusted only for the activity classes on the map of bizproc.
	 */
	public const TRUSTED_FILE_IDS_PROPERTY = WorkflowFileSources::TRUSTED_FILE_IDS_PROPERTY;

	/**
	 * @param bool $documentFieldsOnly Only the file fields of the document are sources.
	 * @return list<int> the admitted ids in the order of their first occurrence in $fileIds, without repeats
	 */
	public function filterAllowed(\CBPActivity $activity, array $fileIds, bool $documentFieldsOnly = false): array
	{
		return (new FileAttachmentOrigin())->filterAllowed($activity, $fileIds, $documentFieldsOnly);
	}
}
