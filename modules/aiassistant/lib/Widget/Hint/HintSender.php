<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Widget\Hint;

use Bitrix\AiAssistant\Core\Dto\HintDto;
use Bitrix\AiAssistant\Core\Dto\MessageDto;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Web\UserAgent\Platform;
use Bitrix\Pull\Event;
use CPullWatch;

class HintSender
{
	private const MODULE_ID = 'aiassistant';
	private const COMMAND = 'updateContext';

	/**
	 * Sends a hint to a specific target (user, array of users, or tag).
	 *
	 * @param HintDto $hint The hint data to send.
	 * @return bool
	 */
	public function sendHint(HintDto $hint): bool
	{
		//TODO Пока что передается userId, рассмотреть возможность/необходимость отправки триггеров по тегу и массиву пользователей
		$target = $hint->userId;
		if (is_int($target) || is_array($target))
		{
			return $this->sendHintToTarget($target, $hint);
		}

		if (is_string($target))
		{
			return $this->sendHintByTag($target, $hint);
		}

		return false;
	}

	/**
	 * Sends a hint to a user or an array of users.
	 *
	 * @param int|array $target The user ID or array of user IDs.
	 * @param HintDto $hint The hint data to send.
	 * @return bool
	 */
	protected function sendHintToTarget(int|array $target, HintDto $hint): bool
	{
		if (Event::add($target, $this->prepareEventData($hint)))
		{
			return Event::send();
		}

		return false;
	}

	/**
	 * Sends a hint to users subscribed to a specific tag.
	 *
	 * @param string $tag The tag to which users are subscribed.
	 * @param HintDto $hint The hint data to send.
	 * @return bool
	 */
	protected function sendHintByTag(string $tag, HintDto $hint): bool
	{
		return CPullWatch::AddToStack($tag, $this->prepareEventData($hint));
	}

	/**
	 * Prepares the event data for sending a hint.
	 *
	 * @param HintDto $hint The hint data to include in the event.
	 * @return array The prepared event data.
	 */
	private function prepareEventData(HintDto $hint): array
	{
		return [
			'module_id' => self::MODULE_ID,
			'command' => self::COMMAND,
			'params' => $hint->toArray(),
		];
	}

	public function showChatById(int $userId, string $chatId): void
	{
		Event::add($userId, [
			'module_id' => self::MODULE_ID,
			'command' => $this->isMobile() ? 'openChatMobile' : 'openChat',
			'params' => [
				'chatId' => $chatId,
			],
		]);
		Event::send();
	}

	public function showFeedbackForm(int $userId, MessageDto $message): void
	{
		Event::add($userId, [
			'module_id' => self::MODULE_ID,
			'command' => $this->isMobile() ? 'showFeedbackFormMobile' : 'showFeedbackForm',
			'params' => [
				'contextId' => $message->params['contextId'] ?? '',
				'message' => $message->content ?? '',
			],
		]);
		Event::send();
	}

	private function isMobile(): bool
	{
		$request = Application::getInstance()->getContext()->getRequest();

		return Platform::fromUserAgent((string)$request->getUserAgent())->isMobile();
	}
}
