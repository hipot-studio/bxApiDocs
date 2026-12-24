<?php
namespace Bitrix\StaffTrack\Internal\Integration\Im;

use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Model\CheckInTable;
use Bitrix\StaffTrack\Public\Command\CheckInDto;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Im\Model\RelationTable;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Service\Locator;
use Bitrix\Im\V2\MessageCollection;
use Bitrix\Im\V2\Message\Delete\DeleteService;
use Bitrix\Im\V2\Message\Delete\DeletionMode;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\DepartmentProvider;
use Bitrix\StaffTrack\Internal\Integration\Disk\ExecutorChatAttachments;
use Bitrix\StaffTrack\Internal\Integration\Im\Blocks\CheckInBlocksMessageSender;
use Bitrix\StaffTrack\Internal\Integration\Im\Blocks\CheckInMapActionWriter;

class MessageService
{
	public const COMPONENT_MESSAGE_ID = 'CheckInMessage';
	private const BANNER_COMPONENT_ID = 'SupervisorEnableFeatureMessage';
	private const OFFICES_TARIFF_CHAT_ENTITY_TYPE = 'STAFFTRACK_OFFICES_TARIFF';

	/**
	 * @param CheckInDto $checkInDto
	 * @return Result
	 * @throws LoaderException
	 * @throws \Exception
	 */
	public static function send(CheckInDto $checkInDto): Result
	{
		$result = new Result();

		if (!self::isImModuleLoaded())
		{
			return $result->addError(new Error('IM module is not available'));
		}

		if (empty($checkInDto->dialogIds))
		{
			return $result->addError(new Error('Dialog ids not found'));
		}

		if (Feature::isCheckInV2MessageAvailable())
		{
			return (new CheckInBlocksMessageSender())->send($checkInDto);
		}

		$userId = (int)CurrentUser::get()->getId();
		$messageIds = [];

		foreach ($checkInDto->dialogIds as $dialogId)
		{
			$messageId = self::sendPlainToDialog($checkInDto, (string)$dialogId, $userId, $checkInDto->fileIds);
			if (!empty($messageId))
			{
				$messageIds[] = $messageId;
			}
		}

		$checkInDto->messageIds = $messageIds;

		return $result->setData([
			'messageIds' => $messageIds,
		]);
	}

	/**
	 * The durable delivery worker rechecks the selected chat using the check-in author.
	 *
	 * @param \Closure(): bool $beginSend
	 */
	public static function sendExecutorCheckInToDialog(
		CheckInDto $dto,
		string $dialogId,
		\Closure $beginSend,
	): ExecutorChatSendOutcome
	{
		$actorId = $dto->userId;
		if (!self::isImModuleLoaded())
		{
			throw new \RuntimeException('IM module is not available');
		}
		if ($actorId > 0 && preg_match('/^sg[0-9]+$/iD', $dialogId))
		{
			$chatId = self::getChatId($dialogId, $actorId);
			if ($chatId <= 0)
			{
				// Project chat provisioning can return zero after a transient failure.
				throw new \RuntimeException('Cannot resolve the executor project chat');
			}
			$dialogId = 'chat' . $chatId;
		}
		if (!self::canSendToDialog($dialogId, $actorId))
		{
			return ExecutorChatSendOutcome::Skipped;
		}

		$dto = clone $dto;
		$dto->dialogIds = [$dialogId];
		$attachments = new ExecutorChatAttachments($actorId);
		$sendAllowed = null;
		$startSend = static function () use ($beginSend, &$sendAllowed): bool {
			return $sendAllowed = $beginSend();
		};
		try
		{
			$dto->setFileIds($attachments->stage($dto->fileIds));
			if (Feature::isCheckInV2MessageAvailable())
			{
				$result = (new CheckInBlocksMessageSender())->sendAs($dto, $actorId, $startSend);
				if (in_array($dialogId, $result->getData()['skippedDialogIds'] ?? [], true))
				{
					return ExecutorChatSendOutcome::Skipped;
				}
				$messageIds = $result->getData()['messageIds'] ?? [];
			}
			else
			{
				$messageId = self::sendPlainToDialog($dto, $dialogId, $actorId, $dto->fileIds, $startSend);
				if ($messageId === 0 && $sendAllowed === null)
				{
					return ExecutorChatSendOutcome::Skipped;
				}
				$messageIds = $messageId > 0 ? [$messageId] : [];
			}
		}
		finally
		{
			$attachments->discard();
		}

		if ($sendAllowed === false)
		{
			return ExecutorChatSendOutcome::LeaseLost;
		}

		if ($messageIds === [])
		{
			throw new \RuntimeException('Executor check-in chat send has no confirmed message');
		}

		self::linkExecutorChatMessages($dto->id, $messageIds);

		return ExecutorChatSendOutcome::Sent;
	}

	/** @param list<int> $messageIds */
	private static function linkExecutorChatMessages(int $checkInId, array $messageIds): void
	{
		$connection = CheckInTable::getEntity()->getConnection();
		$connection->startTransaction();
		try
		{
			$query = CheckInTable::query()->setSelect(['ID'])->where('ID', $checkInId);
			$connection->query($query->getQuery() . ' FOR UPDATE')->fetch();
			$point = CheckInTable::getByPrimary($checkInId, ['select' => ['MESSAGE_IDS']])->fetch();
			if (is_array($point))
			{
				$ids = array_values(array_unique(array_merge((array)$point['MESSAGE_IDS'], $messageIds)));
				if (!CheckInTable::update($checkInId, ['MESSAGE_IDS' => $ids])->isSuccess())
				{
					throw new \RuntimeException('Cannot link executor check-in chat message');
				}
			}
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	public static function appendMapAction(CheckInDto $checkInDto): void
	{
		if (empty($checkInDto->messageIds) || !Feature::isCheckInV2MessageAvailable())
		{
			return;
		}

		(new CheckInMapActionWriter())->write($checkInDto);
	}

	public static function createChatWithDepartmentHead(): Result
	{
		$result = new Result();
		$userId = (int)CurrentUser::get()->getId();
		$headId = DepartmentProvider::getHeadId($userId);
		if (!$headId)
		{
			return $result->addError(new Error('Department head not found'));
		}

		$createChatResult = Locator::getMessenger()->createChat([
			'ENTITY_TYPE' => 'SUPERVISOR_CHAT',
			'TITLE' => Loc::getMessage('STAFFTRACK_INTEGRATION_IM_CHAT_FEATURE_TITLE'),
			'SEND_GREETING_MESSAGES' => 'Y',
		]);
		if (!$createChatResult->isSuccess())
		{
			return $result->addErrors($createChatResult->getErrors());
		}

		$chatId = $createChatResult->getResult()['CHAT_ID'];


		self::addUserToChat($chatId, $headId);
		self::addBannerMessage($chatId);

		return $result->setData(['chatId' => $chatId]);
	}

	public function findOfficesTariffChatId(int $userId): int
	{
		$row = RelationTable::query()
			->setSelect(['CHAT_ID'])
			->where('USER_ID', $userId)
			->where('CHAT.ENTITY_TYPE', self::OFFICES_TARIFF_CHAT_ENTITY_TYPE)
			->where('CHAT.ENTITY_ID', (string)$userId)
			->setOrder(['CHAT_ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return (int)($row['CHAT_ID'] ?? 0);
	}

	/**
	 * @param int[] $userIds
	 */
	public function addMissingMembers(int $chatId, array $userIds): void
	{
		$memberIds = array_map('intval', array_values(Chat::getInstance($chatId)->getRelations()->getUserIds()));
		$missingIds = array_values(array_diff($userIds, $memberIds));
		if (empty($missingIds))
		{
			return;
		}

		(new \CIMChat(0))->AddUser($chatId, $missingIds, null, true);
	}

	/**
	 * @param int[] $adminIds
	 */
	public function createOfficesTariffChat(int $userId, array $adminIds): Result
	{
		$result = new Result();

		$createChatResult = Locator::getMessenger()->createChat([
			'TITLE' => Loc::getMessage('STAFFTRACK_INTEGRATION_IM_CHAT_OFFICES_TARIFF_TITLE'),
			'ENTITY_TYPE' => self::OFFICES_TARIFF_CHAT_ENTITY_TYPE,
			'ENTITY_ID' => (string)$userId,
			'AUTHOR_ID' => $userId,
			'USERS' => $adminIds,
			'SEND_GREETING_MESSAGES' => 'Y',
		]);
		if (!$createChatResult->isSuccess())
		{
			return $result->addErrors($createChatResult->getErrors());
		}

		$chatId = (int)$createChatResult->getResult()['CHAT_ID'];

		\CIMMessenger::Add([
			'TO_CHAT_ID' => $chatId,
			'SYSTEM' => 'Y',
			'MESSAGE_TYPE' => 'C',
			'MESSAGE' => Loc::getMessage('STAFFTRACK_INTEGRATION_IM_CHAT_OFFICES_TARIFF_MESSAGE'),
		]);

		return $result->setData(['chatId' => $chatId]);
	}

	/**
	 * @param int $chatId
	 * @return void
	 */
	private static function addBannerMessage(int $chatId): void
	{
		\CIMMessenger::Add([
			'TO_CHAT_ID' => $chatId,
			'SYSTEM' => 'Y',
			'MESSAGE_TYPE' => 'C',
			'MESSAGE' => Loc::getMessage('STAFFTRACK_INTEGRATION_IM_CHAT_FEATURE_BANNER_MESSAGE'),
			'PARAMS' => [
				'COMPONENT_ID' => self::BANNER_COMPONENT_ID,
				'COMPONENT_PARAMS' => [
					'TOOL_ID' => 'checkInV2',
				],
			],
		]);
	}

	/**
	 * @param int $chatId
	 * @param int $userId
	 * @return void
	 */
	private static function addUserToChat(int $chatId, int $userId): void
	{
		(new \CIMChat())->AddUser($chatId, [$userId]);
	}

	/**
	 * @param string $dialogId
	 * @param int $userId
	 * @return int
	 */
	private static function getChatId(string $dialogId, int $userId): int
	{
		return (int)\Bitrix\Im\Dialog::getChatId($dialogId, $userId);
	}

	/**
	 * @param int[] $fileIds
	 * @param (\Closure(): bool)|null $beginSend
	 */
	public static function sendPlainToDialog(
		CheckInDto $checkInDto,
		string $dialogId,
		int $userId,
		array $fileIds,
		?\Closure $beginSend = null,
	): int
	{
		$chatId = self::getChatId($dialogId, $userId);
		if (empty($chatId))
		{
			return 0;
		}

		$description = (string)$checkInDto->description;
		$messageText = !empty(trim($description))
			? $description
			: (string)Loc::getMessage('STAFFTRACK_DEFAULT_CHECK_IN_DESCRIPTION')
		;
		if ($beginSend !== null && !$beginSend())
		{
			return 0;
		}

		$baseMessageId = self::sendBaseMessage($dialogId, $chatId, $userId, $messageText, $fileIds);
		if ($checkInDto->snapshotUrl === null || $checkInDto->snapshotUrl === '')
		{
			return $baseMessageId;
		}

		return self::sendGeoMessage($checkInDto, $dialogId, $userId, $messageText);
	}

	/**
	 * @param int[] $fileIds
	 */
	private static function sendBaseMessage(string $dialogId, int $chatId, int $userId, string $message, array $fileIds): int
	{
		if (!empty($fileIds))
		{
			$diskFileIds = [];
			$params = [
				'USER_ID' => $userId,
			];

			foreach ($fileIds as $fileId)
			{
				$diskFileIds[] = 'disk' . $fileId;
			}

			$result = \CIMDisk::UploadFileFromDisk(
				$chatId,
				$diskFileIds,
				$message,
				$params
			);

			return (int)($result['MESSAGE_ID'] ?? 0);
		}

		return (int)\CIMChat::AddMessage([
			'DIALOG_ID' => $dialogId,
			'FROM_USER_ID' => $userId,
			'MESSAGE' => $message,
		]);
	}

	private static function sendGeoMessage(CheckInDto $checkInDto, string $dialogId, int $userId, string $message): int
	{
		$componentParams = [
			'URL' => $checkInDto->snapshotUrl,
		];

		$componentParams['LOCATION'] = $checkInDto->address;

		$messageId = \CIMChat::AddMessage([
			'DIALOG_ID' => $dialogId,
			'FROM_USER_ID' => $userId,
			'MESSAGE' => $message,
			'PUSH' => 'N',
			'SKIP_COUNTER_INCREMENTS' => 'Y',
			'PARAMS' => [
				'NOTIFY' => 'N',
				'COMPONENT_ID' => self::COMPONENT_MESSAGE_ID,
				'COMPONENT_PARAMS' => $componentParams,
			],
		]);

		return (int)$messageId;
	}

	/**
	 * @param string|null $dialogId
	 * @param int $userId
	 * @return array
	 * @throws LoaderException
	 */
	public static function getDialogInfo(?string $dialogId, int $userId): array
	{
		$defaultResult = [
			'dialogId' => null,
			'dialogName' => null,
			'dialogAvatar' => null,
			'dialogType' => null,
		];

		if (!self::isImModuleLoaded())
		{
			return $defaultResult;
		}

		if (empty($dialogId))
		{
			return $defaultResult;
		}

		if (\Bitrix\Im\Common::isChatId($dialogId))
		{
			$dialogName = null;
			$dialogAvatar = '';
			$dialogType = null;
			if (\Bitrix\Im\Dialog::hasAccess($dialogId, $userId))
			{
				$chatId = (int)\Bitrix\Im\Dialog::getChatId($dialogId, $userId);
				$chat = \Bitrix\Im\V2\Chat::getInstance($chatId);
				if ($chat->getId())
				{
					$dialogName = $chat->getTitle();
					$dialogAvatar = $chat->getAvatar();
					$dialogType = $chat->getExtendedType();
				}
			}
		}
		else
		{
			$chatId = \CIMMessage::GetChatId($dialogId, $userId);
			if (!$chatId)
			{
				return $defaultResult;
			}

			// @phpstan-ignore argument.type (the PHPDoc of Im\User::getInstance() types the user id as null)
			$user = \Bitrix\Im\User::getInstance($dialogId);
			$dialogName = $user->getFullName(false);
			$dialogAvatar = $user->getAvatar();
			$dialogType = 'private';
		}

		return [
			'dialogId' => $dialogId,
			'dialogName' => $dialogName,
			'dialogAvatar' => $dialogAvatar !== '' ? $dialogAvatar : null,
			'dialogType' => $dialogType,
		];
	}

	/**
	 * Whether the person may write to this chat. The chat of a handoff intent is picked on the client and
	 * its name is resolved back by the server, so membership is asked before the chat is stored.
	 *
	 * @param string|null $dialogId
	 * @param int $userId
	 * @return bool
	 * @throws LoaderException
	 */
	public static function hasDialogAccess(?string $dialogId, int $userId): bool
	{
		if (empty($dialogId) || $userId <= 0 || !self::isImModuleLoaded())
		{
			return false;
		}

		return (bool)\Bitrix\Im\Dialog::hasAccess($dialogId, $userId);
	}

	/**
	 * @throws LoaderException
	 */
	public static function canSendToDialog(?string $dialogId, int $userId): bool
	{
		if (empty($dialogId) || $userId <= 0 || !self::isImModuleLoaded())
		{
			return false;
		}

		$chatId = self::getChatId($dialogId, $userId);
		if ($chatId <= 0)
		{
			return false;
		}

		$chat = \Bitrix\Im\V2\Chat::getInstance($chatId)->withContextUser($userId);
		if (empty($chat->getId()))
		{
			return false;
		}

		return $chat->canDo(\Bitrix\Im\V2\Permission\Action::Send);
	}

	/**
	 * @param list<string> $dialogIds
	 * @throws LoaderException
	 */
	public static function preloadUserRelations(array $dialogIds, int $userId): void
	{
		if ($userId <= 0 || !self::isImModuleLoaded())
		{
			return;
		}

		$chats = [];
		foreach ($dialogIds as $dialogId)
		{
			$chatId = \Bitrix\Im\Common::isChatId($dialogId) ? self::getChatId($dialogId, $userId) : 0;
			if ($chatId <= 0)
			{
				continue;
			}

			$chat = \Bitrix\Im\V2\Chat::getInstance($chatId);
			if ($chat->getId())
			{
				$chats[] = $chat;
			}
		}

		\Bitrix\Im\V2\Chat::fillSelfRelations($chats, $userId);
	}

	/**
	 * @return bool
	 * @throws \Bitrix\Main\LoaderException
	 */
	/**
	 * @param int[] $messageIds
	 * @throws LoaderException
	 */
	public function deleteMessages(array $messageIds): void
	{
		if (empty($messageIds) || !self::isImModuleLoaded())
		{
			return;
		}

		$messages = new MessageCollection($messageIds);

		foreach ($messages->getChatIds() as $chatId)
		{
			if ((int)$chatId <= 0)
			{
				continue;
			}

			(new DeleteService($messages->filterByChatId((int)$chatId)))
				->setMode(DeletionMode::Complete)
				->delete()
			;
		}
	}

	public static function isImModuleLoaded(): bool
	{
		return Loader::includeModule('im');
	}
}
