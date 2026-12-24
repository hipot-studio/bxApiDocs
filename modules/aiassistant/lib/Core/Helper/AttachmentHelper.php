<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Helper;

class AttachmentHelper
{
	public static function merge(array ...$groups): array
	{
		$result = [];
		$seenDiskFileIds = [];

		foreach ($groups as $attachments)
		{
			foreach ($attachments as $attachment)
			{
				$diskFileId = $attachment['disk_file_id'] ?? null;
				if ($diskFileId !== null)
				{
					if (isset($seenDiskFileIds[$diskFileId]))
					{
						continue;
					}

					$seenDiskFileIds[$diskFileId] = true;
				}

				$result[] = $attachment;
			}
		}

		return $result;
	}
}
