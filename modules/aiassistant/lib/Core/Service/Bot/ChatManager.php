<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Bot;

use Bitrix\AiAssistant\Core\Dto\ChatContextDto;
use Bitrix\AiAssistant\Core\Dto\MessageDto;
use Bitrix\AiAssistant\Core\Helper\DialogIdHelper;
use Bitrix\AiAssistant\Core\Message\DefaultMessage;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Trigger\Action\FirstMsgAction;
use Bitrix\AiAssistant\Trigger\Action\FirstMsgAfterCRMAction;
use Bitrix\AiAssistant\Trigger\Service\TriggerManagerService;
use Bitrix\Im\Bot;
use Bitrix\Im\Dialog;
use Bitrix\Im\V2\Chat;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Socialnetwork\Helper\Workgroup;

class ChatManager
{
	public function __construct(
		protected MessageSender $messageSender
	)
	{
	}

	public function getChatContext(MessageDto $messageDto): ChatContextDto
	{
		return new ChatContextDto(
			$messageDto->chatId,
			$messageDto->authorId,
			$this->getAiBotService()->getBotId(),
			$messageDto->id
		);
	}

	public function getChatId(int $userId): int
	{
		return (int)Dialog::getChatId($userId, $this->getAiBotService()->getBotId());
	}

	protected function getAiBotService(): AiBot
	{
		return ServiceLocator::getInstance()->get(AiBot::class);
	}

	public function startWriting(int $userId, ?int $senderBotId = null): void
	{
		Bot::startWriting(['BOT_ID' => $senderBotId ?? $this->getAiBotService()->getBotId()], $userId);
	}

	public function isEmptyChat(int $userId): bool
	{
		$chat = Chat::getInstance(
			$this->getChatId($userId)
		);

		return $chat->isExist() && $chat->getMessageCount() === 0;
	}

	public function sendFirstMessageIfEmptyChat(int $userId): void
	{
		if (!$this->isEmptyChat($userId))
		{
			return;
		}

		$message = $this->getMessageForEmptyChat($userId);

		if (empty($message))
		{
			return;
		}

		$chat = Chat::getInstance(
			$this->getChatId($userId)
		);
		$this->messageSender->sendMessage($chat->getChatId(), new DefaultMessage($message));
	}

	public function processLeaveFromChat(string $dialogId): void
	{
		$chat = $this->getChatByDialogId($dialogId);
		if (!isset($chat))
		{
			return;
		}

		match ($chat->getType())
		{
			// TODO: replace 'E' with Chat::IM_TYPE_OPEN_COLLAB when im module dependency is available
			// @see \Bitrix\Im\V2\Chat::IM_TYPE_OPEN_COLLAB
			Chat::IM_TYPE_COLLAB, 'E' => $this->leaveFromCollab($chat),
			default => $this->leaveFromChat($chat),
		};
	}

	private function wrapInBackgroundJob(callable $targetCallback): void
	{
		Application::getInstance()->addBackgroundJob($targetCallback);
	}

	private function leaveFromChat(Chat $chat): void
	{
		$this->sendMessageBeforeBotLeave($chat);

		$botId = $this->getBotId();
		$chat->withContextUser($botId)->deleteUser($botId);
	}

	private function leaveFromCollab(Chat $chat): void
	{
		if (
			// @see \Bitrix\Im\V2\Chat::IM_TYPE_OPEN_COLLAB
			!in_array($chat->getType(), [Chat::IM_TYPE_COLLAB, 'E'], true)
			|| !Loader::includeModule('socialnetwork')
		)
		{
			return;
		}

		/*
		 * We need to wrap the message sending in the background job in the case of CollabChat due to incorrect message order.
		 * Sending messages about joining and exiting on the side of the socialnetwork module.
		 */
		$this->wrapInBackgroundJob(function () use ($chat) {
			$this->sendMessageBeforeBotLeave($chat);

			$this->excludeFromCollab((int)$chat->getEntityId());
		});
	}

	protected function excludeFromCollab(int $collabId): void
	{
		Workgroup::exclude([
			'groupId' => $collabId,
			'userId' => $this->getBotId(),
		]);
	}

	private function sendMessageBeforeBotLeave(Chat $chat): void
	{
		// a temporary hack to load phrases from the desired file
		Loc::loadLanguageFile($_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/aiassistant/lib/Core/Im/ImBot.php');
		$messageText = Loc::getMessage('AIASSISTANT_BOT_LEAVE_GROUP_CHAT');

		$this->messageSender->sendMessageWithoutMark(
			$chat,
			$this->getBotId(),
			$messageText,
		);
	}

	protected function getMessageForEmptyChat(int $userId): string
	{
		$triggerInitDto = ServiceLocator::getInstance()
			->get(TriggerManagerService::class)
			->getTriggerInitDtoByClassName(
				FirstMsgAfterCRMAction::class,
				$userId
			)
		;

		if ($triggerInitDto === null)
		{
			return '';
		}

		$crmAction = ServiceLocator::getInstance()->get(FirstMsgAfterCRMAction::class);

		if ($crmAction->shouldRunActionWithSkipCheckEmptyChat($triggerInitDto))
		{
			return $crmAction->getMessage();
		}

		return ServiceLocator::getInstance()->get(FirstMsgAction::class)->getMessage();
	}

	protected function getChatByDialogId(string $dialogId): ?Chat
	{
		if (!class_exists(Chat::class))
		{
			return null;
		}

		$chatId = DialogIdHelper::extractChatId($dialogId);
		if ($chatId === null)
		{
			return null;
		}

		// Chat::getInstance() answers a missing chat with a NullChat, not with null
		$chat = Chat::getInstance($chatId);
		if (!$chat->isExist())
		{
			ServiceLocator::getInstance()->get(TracedLogger::class)->warning(
				'ChatManager: chat to leave was not found',
				[
					'dialogId' => $dialogId,
					'chatId' => $chatId,
					'botId' => $this->getBotId(),
				],
			);

			return null;
		}

		return $chat;
	}

	private function getBotId(): int
	{
		return $this->getAiBotService()->getBotId();
	}

	// public function blockInputField(int $chatId, bool $block): void
	// {
	// 	$chat = Chat::getInstance((int)$chatId);
	// 	$chat->getTextFieldEnabled()->set($block);
	// }
	//
}