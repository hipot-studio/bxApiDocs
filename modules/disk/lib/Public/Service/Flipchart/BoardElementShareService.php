<?php

declare(strict_types=1);

namespace Bitrix\Disk\Public\Service\Flipchart;

use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\TypeFile;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\Add\ChatCreateFields;
use Bitrix\Im\V2\Chat\ChatFactory;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

/**
 * Shares one element of a board in a chat: the verified link of the element and a group chat
 * created with one extra system message about the board. The link and the name of the board are
 * always taken from Disk, never from the client.
 */
final class BoardElementShareService
{
	public const STATUS_COMPLETE = 'complete';
	public const STATUS_PARTIAL = 'partial';

	private const ERROR_BOARD_NOT_FOUND = 'DISK_BOARD_ELEMENT_SHARE_BOARD_NOT_FOUND';
	private const ERROR_INVALID_ELEMENT = 'DISK_BOARD_ELEMENT_SHARE_INVALID_ELEMENT';
	private const ERROR_INVALID_TITLE = 'DISK_BOARD_ELEMENT_SHARE_INVALID_TITLE';
	private const ERROR_INVALID_USERS = 'DISK_BOARD_ELEMENT_SHARE_INVALID_USERS';
	private const ERROR_CHAT_NOT_CREATED = 'DISK_BOARD_ELEMENT_SHARE_CHAT_NOT_CREATED';

	/**
	 * @return Result data `['url' => string]`: the absolute link of the element of the board.
	 */
	public function resolveLink(int $fileId, string $elementId, int $userId): Result
	{
		$result = new Result();
		$board = $this->resolveBoard($fileId, $elementId, $userId, $result);
		if ($board === null)
		{
			return $result;
		}

		return $result->setData(['url' => $this->getElementUrl($board, $elementId)]);
	}

	/**
	 * Creates a group chat of the sender and the users and adds one system message about the board.
	 * A chat whose system message is not confirmed is reported as partial: it is neither removed nor
	 * retried.
	 *
	 * @param array $userIds Identifiers of the members besides the sender.
	 * @return Result data `['status' => 'complete', 'chatId', 'dialogId', 'systemMessageId']`
	 *     or `['status' => 'partial', 'chatId', 'dialogId']`.
	 */
	public function createChat(int $fileId, string $elementId, string $title, array $userIds, int $userId): Result
	{
		$result = new Result();
		$board = $this->resolveBoard($fileId, $elementId, $userId, $result);
		if ($board === null)
		{
			return $result;
		}

		$title = trim($title);
		if ($title === '')
		{
			return $result->addError($this->createError(self::ERROR_INVALID_TITLE));
		}

		$memberIds = $this->normalizeUserIds($userIds);
		if ($memberIds === null)
		{
			return $result->addError($this->createError(self::ERROR_INVALID_USERS));
		}

		if (!Loader::includeModule('im'))
		{
			return $result->addError($this->createError(self::ERROR_CHAT_NOT_CREATED));
		}

		$fields = new ChatCreateFields(
			type: Chat::IM_TYPE_CHAT,
			title: $title,
			authorId: $userId,
			users: $memberIds,
		);
		$access = $fields->checkAccess($userId);
		if (!$access->isSuccess())
		{
			return $result->addErrors($access->getErrors());
		}

		$added = ChatFactory::getInstance()->withContextUser($userId)->addChat($fields->toArray());
		$chatId = $added->isSuccess() ? (int)$added->getChat()?->getChatId() : 0;
		if ($chatId <= 0)
		{
			$errors = $added->getErrors();

			return $errors
				? $result->addErrors($errors)
				: $result->addError($this->createError(self::ERROR_CHAT_NOT_CREATED))
			;
		}

		$data = [
			'status' => self::STATUS_PARTIAL,
			'chatId' => $chatId,
			'dialogId' => 'chat' . $chatId,
		];
		$messageId = (int)\CIMMessenger::Add([
			'MESSAGE_TYPE' => Chat::IM_TYPE_CHAT,
			'TO_CHAT_ID' => $chatId,
			'FROM_USER_ID' => $userId,
			'MESSAGE' => $this->buildSystemMessage($board, $elementId),
			'SYSTEM' => 'Y',
		]);
		if ($messageId > 0)
		{
			$data['status'] = self::STATUS_COMPLETE;
			$data['systemMessageId'] = $messageId;
		}

		return $result->setData($data);
	}

	private function resolveBoard(int $fileId, string $elementId, int $userId, Result $result): ?File
	{
		if (trim($elementId) === '')
		{
			$result->addError($this->createError(self::ERROR_INVALID_ELEMENT));

			return null;
		}

		$file = $userId > 0 && $fileId > 0 ? File::loadById($fileId) : null;
		$storage = $file instanceof File ? $file->getStorage() : null;
		if (
			!$file instanceof File
			|| $storage === null
			|| !TypeFile::isBoard($file)
			|| !$file->canRead($storage->getSecurityContext($userId))
		)
		{
			// One refusal for a missing, foreign and unreadable file: it does not disclose which one.
			$result->addError($this->createError(self::ERROR_BOARD_NOT_FOUND));

			return null;
		}

		return $file;
	}

	/**
	 * @return int[]|null Unique positive identifiers, or null when the list is empty or malformed.
	 */
	private function normalizeUserIds(array $userIds): ?array
	{
		$memberIds = [];
		foreach ($userIds as $userId)
		{
			$isPositiveInt = is_int($userId) && $userId > 0;
			$isPositiveDigits = is_string($userId) && preg_match('/^[1-9]\d*$/D', $userId) === 1;
			if (!$isPositiveInt && !$isPositiveDigits)
			{
				return null;
			}
			$memberIds[(int)$userId] = (int)$userId;
		}

		return $memberIds ? array_values($memberIds) : null;
	}

	private function getElementUrl(File $board, string $elementId): string
	{
		return Driver::getInstance()->getUrlManager()->getUrlForViewBoardElement($board, $elementId, true);
	}

	/**
	 * The name of the board is data inside the link: the brackets and the ampersand are written as
	 * entities, which the messenger renders back as they are, so the name can neither open nor close a tag.
	 * Inside a link the messenger decodes `&amp;` twice, so the ampersand is encoded twice: a name that
	 * itself holds an entity, like `&amp;`, keeps it as text.
	 */
	private function buildSystemMessage(File $board, string $elementId): string
	{
		$url = str_replace(['[', ']'], ['%5B', '%5D'], $this->getElementUrl($board, $elementId));
		$name = str_replace(
			['&', '[', ']'],
			['&amp;amp;', '&#91;', '&#93;'],
			$board->getNameWithoutExtension(),
		);

		return (string)Loc::getMessage('DISK_BOARD_ELEMENT_SHARE_CHAT_CREATED_FROM_BOARD', [
			'#BOARD_LINK#' => '[url=' . $url . ']' . $name . '[/url]',
		]);
	}

	private function createError(string $code): Error
	{
		return new Error((string)Loc::getMessage($code . '_MESSAGE'), $code);
	}
}
