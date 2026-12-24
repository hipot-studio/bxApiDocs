<?php

declare(strict_types=1);

namespace Bitrix\Disk\Integration\AiAssistant\Service;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Folder;

final class FolderSessionTerminationPlan
{
	/**
	 * @param list<BaseObject> $boards deprecated, no longer filled by LegacyFolderSessionTerminationScheduler: the
	 *     documents of the subtree are looked for after the sharing is changed
	 * @param int $operatorId the user who changes the access
	 */
	public function __construct(
		public readonly Folder $folder,
		/** @deprecated the documents of the subtree are not collected before the change of the sharing */
		public readonly array $boards = [],
		public readonly int $operatorId = 0,
	)
	{
	}
}
