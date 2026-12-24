<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Integrations\Im\EventHandler;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Core\Regeneration\Enum\RegenerateDecision;
use Bitrix\AiAssistant\Core\Regeneration\Service\AnswerVersionService;
use Bitrix\AiAssistant\Core\Regeneration\Service\RegenerationService;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Repository\MessageVoteRepository;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Im\V2\Message;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Localization\Loc;

final class CopilotMessageRegenerateEventHandler
{
	private const MODULE_ID = 'aiassistant';

	/**
	 * Repeats the answer and reports the verdict on the attempt back to im. The type of the result
	 * is part of the contract: any other non-null value the dispatcher wraps into an UNDEFINED
	 * result, and the verdict is then dropped.
	 */
	public static function handle(Event $event): EventResult
	{
		try
		{
			if (self::isVersionedEvent($event))
			{
				Loc::loadMessages(dirname(__DIR__, 3) . '/Controller/AnswerVersions.php');

				return new EventResult(EventResult::SUCCESS, [
					'decision' => RegenerateDecision::Error->value,
					'reason' => null,
					'errorText' => Loc::getMessage('AIASSISTANT_ANSWER_VERSIONS_CLIENT_UNSUPPORTED'),
				], self::MODULE_ID);
			}
			$decision = self::createService()->regenerate(
				$event->getParameter('chat'),
				$event->getParameter('message'),
				$event->getParameter('triggerMessage'),
				$event->getParameter('userId'),
			);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			// Without a verdict the client keeps the button blocked. A bare error is enough here:
			// im then shows its own phrase.
			$decision = [
				'decision' => RegenerateDecision::Error->value,
				'reason' => null,
				'errorText' => null,
			];
		}

		return new EventResult(EventResult::SUCCESS, $decision, self::MODULE_ID);
	}

	private static function isVersionedEvent(Event $event): bool
	{
		foreach (['message', 'triggerMessage'] as $parameter)
		{
			$message = $event->getParameter($parameter);
			if ($message instanceof Message && (int)$message->getId() > 0)
			{
				$service = ServiceLocator::getInstance()->get(AnswerVersionService::class);
				if ($service->isVersionedMessage((int)$message->getId()))
				{
					return true;
				}
			}
		}

		return false;
	}

	private static function createService(): RegenerationService
	{
		$serviceLocator = ServiceLocator::getInstance();

		return new RegenerationService(
			$serviceLocator->get(AiBot::class),
			$serviceLocator->get(TracedLogger::class),
			$serviceLocator->get(MessageParamsRepository::class),
			$serviceLocator->get(MessageVoteRepository::class),
			$serviceLocator->get(AnalyticsService::class),
		);
	}
}
