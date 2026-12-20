<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Im\Service\ImplementationSection;

use Bitrix\Im\Model\ChatTable;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\ChatFactory;
use Bitrix\Im\V2\Relation\AddUsersConfig;
use Bitrix\Im\V2\Relation\DeleteUserConfig;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Section\Section;
use Bitrix\Intranet\Internal\Exception\ImplementationSection\ChatNotFoundException;
use Bitrix\Intranet\Internal\Exception\ImplementationSection\ChatUpdateFailedException;
use Bitrix\Intranet\Internal\Integration\Im\Entity\ImplementationSection\ChatUpdate;
use Bitrix\Intranet\Service\ServiceContainer;
use Bitrix\Intranet\Service\UserService;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

class ResponsiblesChatService
{
	private readonly UserService $userService;

	public function __construct(?UserService $userService = null)
	{
		$this->userService = $userService ?? new UserService();
	}

	public function joinChat(int $chatId, int $userId): void
	{
		$this->includeImModule();
		$chat = Chat::getInstance($chatId);

		if (!$chat->isExist())
		{
			throw new ChatNotFoundException();
		}

		if ($chat->getRelationByUserId($userId) !== null)
		{
			return;
		}

		if ($chat->withContextUser($userId)->join()->getRelationByUserId($userId) === null)
		{
			throw new ChatUpdateFailedException('User did not join implementation chat.');
		}
	}

	public function syncResponsible(
		Section $section,
		?int $chatId,
		int $initiatorId,
		?int $previousResponsibleId,
	): ChatUpdate
	{
		$responsibleId = $section->getResponsibleId();

		if ($chatId === null)
		{
			if ($responsibleId === null || $responsibleId === $initiatorId)
			{
				return new ChatUpdate(null);
			}

			$chatId = $this->createChat($initiatorId);
			$this->addUserToChat($chatId, $responsibleId, $initiatorId);

			return new ChatUpdate($chatId, responsibleAdded: true);
		}

		if (!$this->isChatAvailable($chatId))
		{
			throw new ChatNotFoundException();
		}

		$added = $responsibleId !== null && $responsibleId !== $previousResponsibleId;

		if ($added)
		{
			$this->addUserToChat($chatId, $responsibleId, $initiatorId);
		}

		$removed = $this->shouldRemovePreviousResponsible($previousResponsibleId, $responsibleId, $initiatorId)
			&& $this->removeUserFromChat($chatId, $previousResponsibleId, $initiatorId);

		return new ChatUpdate($chatId, $added, $removed);
	}

	public function sendSystemMessages(
		ChatUpdate $update,
		Section $section,
		int $initiatorId,
		?int $removedResponsibleId,
	): void
	{
		if ($update->chatId === null)
		{
			return;
		}

		$messages = $this->buildSystemMessages(
			Loc::getMessage('INTRANET_IMPLEMENTATION_SECTION_SECTION_' . strtoupper($section->getCode()) . '_TITLE')
				?? $section->getCode(),
			$update->responsibleAdded ? $section->getResponsibleId() : null,
			$removedResponsibleId,
			$update->previousResponsibleRemoved,
			$initiatorId,
		);

		if ($messages !== [])
		{
			$this->sendSystemMessage($update->chatId, $initiatorId, implode("\n", $messages));
		}
	}

	protected function buildSystemMessages(
		string $sectionTitle,
		?int $addedUserId,
		?int $removedUserId,
		bool $previousResponsibleRemoved,
		int $initiatorId = 0,
	): array
	{
		$messages = [];

		if (($addedUserId ?? 0) > 0)
		{
			$users = ServiceContainer::getInstance()->userRepository()->findUsersByIds([$initiatorId, $addedUserId]);
			$initiatorGender = $users->getByUserId($initiatorId)?->getGender();
			$responsibleGender = $users->getByUserId($addedUserId)?->getGender();
			$initiatorGender = in_array($initiatorGender, ['M', 'F'], true) ? $initiatorGender : 'U';
			$responsibleGender = in_array($responsibleGender, ['M', 'F'], true) ? $responsibleGender : 'U';
			$messageCode = 'INTRANET_IMPLEMENTATION_SECTION_SECTION_CHAT_RESPONSIBLES_ADDED';

			if ($initiatorGender !== 'M' || $responsibleGender !== 'M')
			{
				$messageCode .= '_' . $initiatorGender . '_' . $responsibleGender;
			}

			$messages[] = $this->getMessage($messageCode, $sectionTitle, $addedUserId, $initiatorId);
		}

		if (($removedUserId ?? 0) > 0)
		{
			$messages[] = $this->getMessage(
				'INTRANET_IMPLEMENTATION_SECTION_SECTION_CHAT_RESPONSIBLES_REMOVED',
				$sectionTitle,
				$removedUserId,
			);
		}

		if ($previousResponsibleRemoved)
		{
			$messages[] = $this->getMessage(
				'INTRANET_IMPLEMENTATION_SECTION_SECTION_CHAT_USERS_REMOVED',
				$sectionTitle,
				$removedUserId,
			);
		}

		return $messages;
	}

	protected function isChatAvailable(int $chatId): bool
	{
		$this->includeImModule();

		return Chat::getInstance($chatId)->isExist();
	}

	protected function createChat(int $initiatorId): int
	{
		$this->includeImModule();
		$avatarId = $this->saveChatAvatar();

		if ($avatarId <= 0)
		{
			throw new ChatUpdateFailedException('Implementation chat avatar was not saved.');
		}

		$chatId = 0;

		try
		{
			$chatResult = ChatFactory::getInstance()
				->withContextUser($initiatorId)
				->addChat([
					'AUTHOR_ID' => $initiatorId,
					'TITLE' => Loc::getMessage('INTRANET_IMPLEMENTATION_SECTION_SHARED_CHAT_TITLE')
						?: 'Bitrix24 activity. Responsible persons',
					'AVATAR' => $avatarId,
					'COLOR' => 'DARK_BLUE',
					'USERS' => [$initiatorId],
					'SKIP_ANALYTICS' => 'Y',
				])
			;
			$chatId = $chatResult->isSuccess() ? (int)$chatResult->getChatId() : 0;

			if ($chatId <= 0)
			{
				throw new ChatUpdateFailedException(
					implode('; ', ['Implementation chat was not created.', ...$chatResult->getErrorMessages()]),
				);
			}
		}
		finally
		{
			if ($chatId <= 0)
			{
				$this->deleteUnusedAvatar($avatarId);
			}
		}

		return $chatId;
	}

	protected function addUserToChat(int $chatId, int $userId, int $initiatorId): void
	{
		$this->includeImModule();
		Chat::getInstance($chatId)
			->withContextUser($initiatorId)
			->addUsers([$userId], new AddUsersConfig(hideHistory: false, withMessage: false, skipAnalytics: true))
		;
	}

	protected function removeUserFromChat(int $chatId, int $userId, int $initiatorId): bool
	{
		$this->includeImModule();
		$chat = Chat::getInstance($chatId);

		if ($chat->getRelationByUserId($userId) === null)
		{
			return false;
		}

		$deleteResult = $chat->withContextUser($initiatorId)->deleteUser($userId, new DeleteUserConfig(false));

		if (!$deleteResult->isSuccess())
		{
			throw new ChatUpdateFailedException(implode('; ', $deleteResult->getErrorMessages()));
		}

		return true;
	}

	protected function sendSystemMessage(int $chatId, int $initiatorId, string $message): void
	{
		$this->includeImModule();
		$messageId = \CIMChat::AddMessage([
			'TO_CHAT_ID' => $chatId,
			'FROM_USER_ID' => $initiatorId,
			'MESSAGE' => $message,
			'SYSTEM' => 'Y',
			'SKIP_USER_CHECK' => 'Y',
		]);

		if (!$messageId)
		{
			throw new ChatUpdateFailedException('Implementation chat system message was not sent.');
		}
	}

	private function shouldRemovePreviousResponsible(
		?int $previousResponsibleId,
		?int $responsibleId,
		int $initiatorId,
	): bool
	{
		return $previousResponsibleId !== null
			&& $previousResponsibleId !== $responsibleId
			&& $previousResponsibleId !== $initiatorId
			&& !in_array($previousResponsibleId, $this->userService->getAdminUserIds(), true);
	}

	private function includeImModule(): void
	{
		if (!Loader::includeModule('im'))
		{
			throw new ChatUpdateFailedException('IM module is not available.');
		}
	}

	private function saveChatAvatar(): int
	{
		$file = \CFile::MakeFileArray(
			Application::getDocumentRoot() . '/bitrix/images/intranet/implementation-section/chat-avatar.webp',
		);

		return $file ? (int)\CFile::SaveFile($file, 'im') : 0;
	}

	private function deleteUnusedAvatar(int $avatarId): void
	{
		if (!ChatTable::query()->setSelect(['ID'])->where('AVATAR', $avatarId)->setLimit(1)->fetch())
		{
			\CFile::Delete($avatarId);
		}
	}

	private function getMessage(string $messageCode, string $sectionTitle, int $userId, int $initiatorId = 0): string
	{
		return Loc::getMessage($messageCode, [
			'#SECTION_TITLE#' => $sectionTitle,
			'#USERS#' => $this->formatUserTag($userId),
			'#INITIATOR#' => $initiatorId > 0 ? $this->formatUserTag($initiatorId) : '',
		]) ?: $sectionTitle . ': ' . $this->formatUserTag($userId);
	}

	private function formatUserTag(int $userId): string
	{
		return "[USER={$userId}][/USER]";
	}
}
