<?php
namespace Bitrix\StaffTrack\Internal\Integration\Im;

use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Public\Command\CheckInDto;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Im\V2\Service\Locator;
use Bitrix\Im\V2\MessageCollection;
use Bitrix\Im\V2\Message\Delete\DeleteService;
use Bitrix\Im\V2\Message\Delete\DeletionMode;
use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Service\OptionService;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\DepartmentProvider;
use Bitrix\StaffTrack\Internal\Integration\Im\Blocks\CheckInBlocksMessageSender;
use Bitrix\StaffTrack\Internal\Integration\Im\Blocks\CheckInMapActionWriter;
use Bitrix\StaffTrack\Internal\Service\CheckIn\DialogSelectionCodec;

class MessageService
{
	public const COMPONENT_MESSAGE_ID = 'CheckInMessage';
	private const BANNER_COMPONENT_ID = 'SupervisorEnableFeatureMessage';

	/**
	 * @param CheckInDto $checkInDto
	 * @return Result
	 * @throws LoaderException
	 * @throws \Exception
	 */
	public static function send(CheckInDto $checkInDto): Result
	{
		$result = new Result();
		if (!$checkInDto)
		{
			return $result->addError(new Error('parameter checkInDto is required'));
		}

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
	 * @param list<int> $fileIds
	 */
	public static function sendPlainToDialog(CheckInDto $checkInDto, string $dialogId, int $userId, array $fileIds): int
	{
		$chatId = self::getChatId($dialogId, $userId);
		if (empty($chatId))
		{
			return 0;
		}

		$messageText = !empty(trim($checkInDto->description)) ? $checkInDto->description : Loc::getMessage('STAFFTRACK_DEFAULT_CHECK_IN_DESCRIPTION');
		self::sendBaseMessage($dialogId, $chatId, $userId, $messageText, $fileIds);

		return self::sendGeoMessage($checkInDto, $dialogId, $userId, $messageText);
	}

	/**
	 * @param list<int> $fileIds
	 */
	private static function sendBaseMessage(string $dialogId, int $chatId, int $userId, string $message, array $fileIds): void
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

			\CIMDisk::UploadFileFromDisk(
				$chatId,
				$diskFileIds,
				$message,
				$params
			);
		}
		else
		{
			\CIMChat::AddMessage([
				'DIALOG_ID' => $dialogId,
				'FROM_USER_ID' => $userId,
				'MESSAGE' => $message,
			]);
		}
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

	public static function saveLastSelectedDialogId(int $userId, ?array $dialogIds): void
	{
		if ($dialogIds === null)
		{
			return;
		}

		OptionService::getInstance()->save(
			$userId,
			Option::LAST_SELECTED_DIALOG_ID,
			(new DialogSelectionCodec())->encode($dialogIds),
		);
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
			if (\Bitrix\Im\Dialog::hasAccess($dialogId, $userId))
			{
				$chatId = (int)\Bitrix\Im\Dialog::getChatId($dialogId, $userId);
				$chat = \Bitrix\Im\V2\Chat::getInstance($chatId);
				if ($chat->getId())
				{
					$dialogName = $chat->getTitle();
					$dialogAvatar = $chat->getAvatar();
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

			$user = \Bitrix\Im\User::getInstance($dialogId);
			$dialogName = $user->getFullName(false);
			$dialogAvatar = $user->getAvatar();
		}

		return [
			'dialogId' => $dialogId,
			'dialogName' => $dialogName,
			'dialogAvatar' => $dialogAvatar !== '' ? $dialogAvatar : null,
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

	private static function isImModuleLoaded(): bool
	{
		return Loader::includeModule('im');
	}
}