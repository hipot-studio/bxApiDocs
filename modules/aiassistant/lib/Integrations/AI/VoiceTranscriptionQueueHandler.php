<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Integrations\AI;

use Bitrix\AI\Engine\IEngine;
use Bitrix\AiAssistant\Core\Service\Voice\VoiceMessageTurnCoordinator;
use Bitrix\Im\V2\Integration\AI\Transcription\TranscribeManager;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Event;

final class VoiceTranscriptionQueueHandler
{
	public static function onQueueJobExecute(Event $event): void
	{
		self::handle($event, true);
	}

	public static function onQueueJobFail(Event $event): void
	{
		self::handle($event, false);
	}

	private static function handle(Event $event, bool $successful): void
	{
		$engine = $event->getParameter('engine');
		$queue = $event->getParameter('queue');
		if (!$engine instanceof IEngine || !is_string($queue) || $queue === '')
		{
			return;
		}

		$context = $engine->getContext();
		if ($context->getModuleId() !== 'im' || $context->getContextId() !== TranscribeManager::CONTEXT_ID)
		{
			return;
		}

		$parameters = $context->getParameters();
		if (!is_array($parameters))
		{
			return;
		}

		$fileId = (int)($parameters['fileId'] ?? 0);
		$diskFileId = (int)($parameters['diskFileId'] ?? 0);
		$chatId = (int)($parameters['chatId'] ?? 0);
		$messageId = (int)($parameters['messageId'] ?? 0);
		if ($fileId <= 0 || $diskFileId <= 0 || $chatId <= 0 || $messageId <= 0)
		{
			return;
		}

		ServiceLocator::getInstance()
			->get(VoiceMessageTurnCoordinator::class)
			->onTranscriptionFinished(
				$chatId, $fileId, $diskFileId, $messageId, $successful,
				($parameters['launchType'] ?? null) === 'agent',
			)
		;
	}
}
