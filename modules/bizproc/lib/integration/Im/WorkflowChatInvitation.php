<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Im;

use Bitrix\Bizproc\Api\Service\WorkflowLegacyCommentService;
use Bitrix\Im\Bot\Keyboard;
use Bitrix\Im\V2\Chat as ImChat;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\Color\Color;
use Bitrix\Im\V2\Message\Send\SendingConfig;
use Bitrix\Im\V2\Result;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Localization\Loc;

/**
 * The one message a new chat of a process gets when the process was discussed in the forum before: a hint
 * with a button that leads to the accumulated comments, the way a chat of a task invites to the comments of
 * the task.
 *
 * It is sent by the call that has just created the chat and by no other, so nothing is written down about
 * it and nothing is ever sent again. The message comes from nobody, which im marks as system: it raises no
 * unread, no push and no row in the list of chats, and the handlers of the module do not hear it as a
 * comment. A failure to send it leaves the chat without the hint, exactly like a chat created before the
 * hint existed, and does not fail the creation of the chat.
 */
class WorkflowChatInvitation
{
	private const AUTHOR_ID = 0;
	private const LOGGER_ID = 'bizproc.workflow.chat';

	public function __construct(
		private readonly WorkflowLegacyCommentService $legacyComments = new WorkflowLegacyCommentService(),
	)
	{
	}

	public function sendIfHistory(string $workflowId, int $chatId): void
	{
		if ($chatId <= 0 || !$this->legacyComments->hasLegacyComments($workflowId))
		{
			return;
		}

		try
		{
			$result = $this->send($chatId, $this->buildMessage($workflowId), $this->buildConfig());
			if ($result->isSuccess())
			{
				return;
			}

			$errors = implode('; ', $result->getErrorMessages());
		}
		catch (\Throwable $exception)
		{
			$errors = $exception->getMessage();
		}

		(new LoggerFactory())->createById(self::LOGGER_ID)?->warning(
			'Invitation to the accumulated comments was not sent for workflowId={workflowId},'
				. ' chatId={chatId}: {errors}',
			[
				'workflowId' => $workflowId,
				'chatId' => $chatId,
				'errors' => $errors,
			],
		);
	}

	protected function send(int $chatId, Message $message, SendingConfig $config): Result
	{
		return ImChat::getInstance($chatId)
			->withContextUser(self::AUTHOR_ID)
			->sendMessage($message, $config)
		;
	}

	private function buildMessage(string $workflowId): Message
	{
		return (new Message())
			->setMessage((string)Loc::getMessage('BIZPROC_IM_WORKFLOW_HAS_FORUM_COMMENTS'))
			->setAuthorId(self::AUTHOR_ID)
			->setContextUser(self::AUTHOR_ID)
			->disableNotify()
			->setKeyboard($this->buildKeyboard($workflowId))
		;
	}

	/**
	 * Two buttons and not one: the web and the mobile application open the accumulated comments by
	 * different addresses, and the keyboard of im shows each of them in its own context only.
	 */
	private function buildKeyboard(string $workflowId): Keyboard
	{
		$text = (string)Loc::getMessage('BIZPROC_IM_WORKFLOW_HAS_FORUM_COMMENTS_BUTTON');

		$keyboard = new Keyboard();
		$keyboard->addButton([
			'TEXT' => $text,
			'LINK' => $this->legacyComments->getSliderUrl($workflowId),
			'CONTEXT' => 'DESKTOP',
			'BG_COLOR_TOKEN' => Color::PRIMARY->value,
		]);
		$keyboard->addButton([
			'TEXT' => $text,
			'LINK' => $this->legacyComments->getMobileUrl($workflowId),
			'CONTEXT' => 'MOBILE',
			'BG_COLOR_TOKEN' => Color::PRIMARY->value,
		]);

		return $keyboard;
	}

	private function buildConfig(): SendingConfig
	{
		return (new SendingConfig())
			->disallowSendPush()
			->disableAddRecent()
		;
	}
}
