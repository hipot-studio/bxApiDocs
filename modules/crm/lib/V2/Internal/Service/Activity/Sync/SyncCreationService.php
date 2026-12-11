<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Sync;

use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Integration\Call\SyncChatGateway;
use Bitrix\Crm\V2\Internal\Integration\Im\SyncChatCloser;
use Bitrix\Crm\V2\Internal\Integration\Im\SyncChatMessenger;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use CCrmOwnerType;
use Psr\Log\LoggerInterface;

/**
 * @internal
 */
final class SyncCreationService
{
	public const ERROR_CHAT_NOT_CREATED = 'SYNC_CHAT_NOT_CREATED';
	public const ERROR_ACTIVITY_NOT_CREATED = 'SYNC_ACTIVITY_NOT_CREATED';
	public const ERROR_CHAT_NOT_CLOSED = 'SYNC_CHAT_NOT_CLOSED';
	public const ERROR_ROLLBACK_INCOMPLETE = 'SYNC_ROLLBACK_INCOMPLETE';

	// The length of TITLE of an im chat; the subject of the activity is kept equal to the title of the chat.
	private const TITLE_MAX_LENGTH = 255;

	private const OWNER_LINK_MESSAGE_CODES = [
		CCrmOwnerType::Deal => 'CRM_SYNC_CREATION_OWNER_LINK_DEAL',
		CCrmOwnerType::Lead => 'CRM_SYNC_CREATION_OWNER_LINK_LEAD',
	];

	private SyncAvailability $availability;
	private SyncChatGateway $chatGateway;
	private SyncChatCloser $chatCloser;
	private SyncActivityWriter $activityWriter;
	private SyncChatMessenger $chatMessenger;
	private LoggerInterface $logger;

	public function __construct(
		?SyncAvailability $availability = null,
		?SyncChatGateway $chatGateway = null,
		?SyncChatCloser $chatCloser = null,
		?SyncActivityWriter $activityWriter = null,
		?SyncChatMessenger $chatMessenger = null,
		?LoggerInterface $logger = null,
	)
	{
		$this->chatGateway = $chatGateway ?? new SyncChatGateway();
		$this->availability = $availability ?? new SyncAvailability($this->chatGateway);
		$this->chatCloser = $chatCloser ?? new SyncChatCloser();
		$this->activityWriter = $activityWriter ?? new SyncActivityWriter();
		$this->chatMessenger = $chatMessenger ?? new SyncChatMessenger();
		$this->logger = $logger ?? Container::getInstance()->getLogger('Default');
	}

	/**
	 * @return Result data on success: ['chatId' => int, 'dialogId' => string, 'activityId' => int, 'subject' => string]
	 */
	public function create(int $ownerTypeId, int $ownerId, int $userId, string $title = ''): Result
	{
		$checkResult = $this->check($ownerTypeId, $ownerId, $userId);
		if (!$checkResult->isSuccess())
		{
			return $checkResult;
		}
		$item = $checkResult->getData()['item'];
		$subject = $this->normalizeTitle($title, $item);

		$result = new Result();

		$activityResult = $this->activityWriter->add(new ItemIdentifier($ownerTypeId, $ownerId), $userId, $subject);
		if (!$activityResult->isSuccess())
		{
			$this->logFailure('The activity of the sync is not created', $activityResult, null, null);

			return $result->addError($this->makeError(self::ERROR_ACTIVITY_NOT_CREATED));
		}
		$activityId = (int)$activityResult->getData()['activityId'];

		$chatResult = $this->chatGateway->createChat($userId, $activityId);
		if (!$chatResult->isSuccess())
		{
			$this->logFailure('The chat of the sync is not created', $chatResult, $activityId, null);
			$result->addError($this->makeError(self::ERROR_CHAT_NOT_CREATED));
			if (!$this->deleteActivity($activityId, null, $result))
			{
				$this->logIncompleteRollback($activityId, null);
			}

			return $result;
		}
		$chatId = (int)$chatResult->getData()['chatId'];

		$setChatIdResult = $this->activityWriter->setChatId($activityId, $chatId);
		if (!$setChatIdResult->isSuccess())
		{
			$this->logFailure('The chat is not written to the activity of the sync', $setChatIdResult, $activityId, $chatId);
			$result->addError($this->makeError(self::ERROR_ACTIVITY_NOT_CREATED));
			$this->rollbackChatAndActivity($activityId, $chatId, $result);

			return $result;
		}

		$this->decorateChat($item, $userId, $activityId, $chatId, $subject);

		return $result->setData([
			'chatId' => $chatId,
			'dialogId' => (string)$chatResult->getData()['dialogId'],
			'activityId' => $activityId,
			'subject' => $subject,
		]);
	}

	public function getDefaultTitle(Item $item): string
	{
		$title = (string)Loc::getMessage('CRM_SYNC_CREATION_SUBJECT', ['#TITLE#' => (string)$item->getHeading()]);

		return mb_substr($title, 0, self::TITLE_MAX_LENGTH);
	}

	private function normalizeTitle(string $title, Item $item): string
	{
		$title = trim($title);
		// im turns a falsy title into an empty one, so "0" would leave the chat without a name.
		if ($title === '' || $title === '0')
		{
			return $this->getDefaultTitle($item);
		}

		return mb_substr($title, 0, self::TITLE_MAX_LENGTH);
	}

	/**
	 * The sync stays without the title of its chat or the link to its owner: a failure here is only logged.
	 */
	private function decorateChat(Item $item, int $userId, int $activityId, int $chatId, string $subject): void
	{
		$titleResult = $this->chatMessenger->setTitle($chatId, $subject);
		if (!$titleResult->isSuccess())
		{
			$this->logFailure('The title of the chat of the sync is not set', $titleResult, $activityId, $chatId);
		}

		$messageCode = self::OWNER_LINK_MESSAGE_CODES[$item->getEntityTypeId()] ?? null;
		if ($messageCode === null)
		{
			return;
		}

		$url = Container::getInstance()->getRouter()->getItemDetailUrl($item->getEntityTypeId(), $item->getId());
		$text = (string)Loc::getMessage($messageCode, [
			'#URL#' => (string)$url,
			'#TITLE#' => (string)$item->getHeading(),
		]);
		$linkResult = $this->chatMessenger->sendOwnerLink($chatId, $userId, $text);
		if (!$linkResult->isSuccess())
		{
			$this->logFailure('The owner link is not sent to the chat of the sync', $linkResult, $activityId, $chatId);
		}
	}

	private function check(int $ownerTypeId, int $ownerId, int $userId): Result
	{
		$result = $this->availability->check($ownerTypeId);
		if (!$result->isSuccess())
		{
			return $result;
		}

		// a missing item is refused as an unreadable one, so that its absence reveals nothing
		$factory = Container::getInstance()->getFactory($ownerTypeId);
		$item = $factory?->getItem($ownerId, [Item::FIELD_NAME_ID, Item::FIELD_NAME_TITLE]);
		$permissions = Container::getInstance()->getUserPermissions($userId);
		if (
			!$item
			|| !$permissions->item()->canRead($ownerTypeId, $ownerId)
			|| !$permissions->activity()->canAddToOwner($ownerTypeId, $ownerId)
		)
		{
			return $result->addError(ErrorCode::getAccessDeniedError());
		}

		return $result->setData(['item' => $item]);
	}

	private function rollbackChatAndActivity(int $activityId, int $chatId, Result $result): void
	{
		$detachResult = $this->chatCloser->detach($chatId);
		$isChatDetached = $detachResult->isSuccess();
		if (!$isChatDetached)
		{
			$this->logFailure('The chat of the sync is not detached', $detachResult, $activityId, $chatId);
			$result->addError($this->makeError(self::ERROR_CHAT_NOT_CLOSED));
		}

		$deleteChatResult = $this->chatCloser->delete($chatId);
		if (!$deleteChatResult->isSuccess())
		{
			$this->logFailure('The chat of the sync is not deleted', $deleteChatResult, $activityId, $chatId);
		}

		$isActivityDeleted = $this->deleteActivity($activityId, $chatId, $result);

		if (!$isChatDetached && !$isActivityDeleted)
		{
			$this->logger->error(
				'{method}: the activity #{activityId} of the sync stays and the chat #{chatId} is bound to it'
				. ' until the messenger deletes the chat',
				[
					'method' => __METHOD__,
					'activityId' => $activityId,
					'chatId' => $chatId,
				],
			);
		}
		elseif (!$isChatDetached || !$isActivityDeleted)
		{
			$this->logIncompleteRollback($activityId, $chatId);
		}
	}

	private function deleteActivity(int $activityId, ?int $chatId, Result $result): bool
	{
		$deleteResult = $this->activityWriter->delete($activityId);
		if ($deleteResult->isSuccess())
		{
			return true;
		}

		$this->logFailure('The activity of the sync is not deleted', $deleteResult, $activityId, $chatId);
		$result->addError($this->makeError(self::ERROR_ROLLBACK_INCOMPLETE));

		return false;
	}

	private function logIncompleteRollback(int $activityId, ?int $chatId): void
	{
		$this->logger->warning(
			'{method}: the sync is rolled back incompletely, activity #{activityId}, chat #{chatId}',
			[
				'method' => __METHOD__,
				'activityId' => $activityId,
				'chatId' => $chatId,
			],
		);
	}

	private function logFailure(string $message, Result $failure, ?int $activityId, ?int $chatId): void
	{
		$this->logger->warning(
			'{method}: {message}, activity #{activityId}, chat #{chatId}: {errors}',
			[
				'method' => __METHOD__,
				'message' => $message,
				'activityId' => $activityId,
				'chatId' => $chatId,
				'errors' => implode('; ', $failure->getErrorMessages()),
			],
		);
	}

	private function makeError(string $code): Error
	{
		$messageCodes = [
			self::ERROR_CHAT_NOT_CREATED => 'CRM_SYNC_CREATION_ERROR_CHAT_NOT_CREATED',
			self::ERROR_ACTIVITY_NOT_CREATED => 'CRM_SYNC_CREATION_ERROR_ACTIVITY_NOT_CREATED',
			self::ERROR_CHAT_NOT_CLOSED => 'CRM_SYNC_CREATION_ERROR_CHAT_NOT_CLOSED',
			self::ERROR_ROLLBACK_INCOMPLETE => 'CRM_SYNC_CREATION_ERROR_ROLLBACK_INCOMPLETE',
		];

		return new Error((string)Loc::getMessage($messageCodes[$code]), $code);
	}
}
