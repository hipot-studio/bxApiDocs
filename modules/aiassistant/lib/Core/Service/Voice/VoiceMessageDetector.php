<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Voice;

use Bitrix\AiAssistant\Core\Dto\MessageDto;

final class VoiceMessageDetector
{
	public function findPendingVoiceAttachments(MessageDto $messageDto, ?array $directAttachments = null): array
	{
		if (($messageDto->params['generationSource'] ?? null) !== null)
		{
			return [];
		}

		$directFileIds = null;
		if ($directAttachments !== null)
		{
			$directFileIds = [];
			foreach ($directAttachments as $attachment)
			{
				$fileId = (int)($attachment['source_file_id'] ?? 0);
				if ($fileId > 0)
				{
					$directFileIds[$fileId] = true;
				}
			}
		}

		$result = [];
		foreach ($messageDto->attachments as $attachment)
		{
			$fileId = (int)($attachment['source_file_id'] ?? 0);
			if (
				($attachment['is_voice_note'] ?? false) !== true
				|| $fileId <= 0
				|| (int)($attachment['disk_file_id'] ?? 0) <= 0
				|| trim((string)($attachment['transcription'] ?? '')) !== ''
				|| ($directFileIds !== null && !isset($directFileIds[$fileId]))
			)
			{
				continue;
			}

			$result[] = $attachment;
		}

		return $result;
	}
}
