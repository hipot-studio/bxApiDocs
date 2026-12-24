<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Voice;

use Bitrix\AI\Tuning\Manager;
use Bitrix\Im\V2\Integration\AI\Restriction;
use Bitrix\Im\V2\Integration\AI\CopilotError;
use Bitrix\Im\V2\Integration\AI\Transcription\LaunchType;
use Bitrix\Main\Loader;
use Bitrix\Im\V2\Integration\AI\Transcription\Result\TranscribeResult;
use Bitrix\Im\V2\Integration\AI\Transcription\TranscribeManager;

class AgentVoiceTranscriptionLauncher
{
	public const LAUNCH_TYPE_VALUE = 'agent';

	public function launch(
		int $fileId,
		int $diskFileId,
		int $chatId,
		int $messageId,
	): ?TranscribeResult
	{
		$launchType = $this->resolveLaunchType();
		if ($launchType === null)
		{
			return null;
		}

		return $this->transcribe($fileId, $diskFileId, $chatId, $messageId, $launchType);
	}

	public function getProviderName(): string
	{
		if (!Loader::includeModule('ai'))
		{
			return '';
		}

		return (string)((new Manager())->getItem(Restriction::SETTING_TRANSCRIPTION_PROVIDER)?->getValue() ?? '');
	}

	public function getFailureStatus(?TranscribeResult $result): string
	{
		if ($result === null)
		{
			return 'error_unsupported';
		}
		foreach ($result->getErrors() as $error)
		{
			if ($error->getCode() === CopilotError::LIMIT_IS_EXCEEDED_BAAS)
			{
				return 'error_limit_baas';
			}
		}

		return 'error_start';
	}

	protected function resolveLaunchType(): ?LaunchType
	{
		return LaunchType::tryFrom(self::LAUNCH_TYPE_VALUE);
	}

	protected function transcribe(
		int $fileId,
		int $diskFileId,
		int $chatId,
		int $messageId,
		LaunchType $launchType,
	): TranscribeResult
	{
		return (new TranscribeManager($fileId, $diskFileId, $chatId, $messageId))
			->transcribeFile($launchType)
		;
	}
}
