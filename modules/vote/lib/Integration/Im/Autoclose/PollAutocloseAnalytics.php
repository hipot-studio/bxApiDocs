<?php

declare(strict_types=1);

namespace Bitrix\Vote\Integration\Im\Autoclose;

use Bitrix\Im\V2\Analytics\Event\ChatEvent;
use Bitrix\Im\V2\Chat;
use Bitrix\Main\Application;
use Bitrix\Main\Diag\ExceptionHandlerLog;

final class PollAutocloseAnalytics
{
	private const EVENT_FINISH_POLL = 'finish_poll';
	private const TYPE_DEADLINE = 'deadline';
	private const POLL_ID_PREFIX = 'pollId_';

	public function sendFinishedByDeadline(Chat $chat, int $messageId): void
	{
		try
		{
			(new ChatEvent(self::EVENT_FINISH_POLL, $chat, 0))
				->setType(self::TYPE_DEADLINE)
				->setP2(null)
				->setP3(self::POLL_ID_PREFIX . $messageId)
				->send()
			;
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog(
				$exception,
				ExceptionHandlerLog::CAUGHT_EXCEPTION,
			);
		}
	}
}
