<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Localization\Loc;
use Bitrix\Vibecodeconnector\Internal\Integration\Ui\CopilotService;

enum UsageGroup: string
{
	case AudioMessages = 'audio_messages';
	case AudioTasks = 'audio_tasks';
	case BitrixGpt = 'bitrixgpt';
	case BitrixGptAgent = 'bitrixgpt_agent';
	case Bizproc = 'bizproc';
	case CrmFields = 'crm_fields';
	case CrmRepeat = 'crm_repeat';
	case CrmSpeech = 'crm_speech';
	case CrmSummarize = 'crm_summarize';
	case CrmTranscribe = 'crm_transcribe';
	case FollowUp = 'follow_up';
	case Internal = 'internal';
	case Other = 'other';
	case Sites = 'sites';
	case TextImages = 'text_images';
	case WebSearch = 'web_search';

	public static function resolveTitle(string $id, ?string $platformTitle): string
	{
		$group = self::tryFrom($id);
		if ($group !== null)
		{
			$title = match ($group)
			{
				self::BitrixGpt => CopilotService::getCopilotName(),
				self::BitrixGptAgent => CopilotService::getAgentName(),
				default => Loc::getMessage(self::messageKey($group)),
			};
			if (is_string($title) && trim($title) !== '')
			{
				return trim($title);
			}
		}
		if ($platformTitle !== null && trim($platformTitle) !== '' && trim($platformTitle) !== trim($id))
		{
			return trim($platformTitle);
		}

		return (string)Loc::getMessage('VIBECODECONNECTOR_AI_LIMITS_USAGE_GROUP_UNKNOWN');
	}

	private static function messageKey(self $group): string
	{
		return 'VIBECODECONNECTOR_AI_LIMITS_USAGE_GROUP_' . strtoupper($group->value);
	}
}
