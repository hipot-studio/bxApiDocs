<?php

namespace Bitrix\Crm\Controller\Timeline\Calendar;

use Bitrix\Calendar\Sharing\Link\CrmDealLink;
use Bitrix\Crm\Component\EntityDetails\TimelineMenuBar;
use Bitrix\Crm\Integration\Calendar\EventData;
use Bitrix\Crm\Integration\Calendar\Helper;
use Bitrix\Crm\Integration\Calendar\Notification;
use Bitrix\Crm\Integration\MailManager;
use Bitrix\Crm\Integration\SmsManager;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\MessageSender\Channel;
use Bitrix\Crm\MessageSender\Channel\ChannelRepository;
use Bitrix\Crm\MessageSender\Channel\Correspondents\ToRepository;
use Bitrix\Crm\Multifield\Type\Email;
use Bitrix\Crm\Multifield\Type\Phone;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;

class Sharing extends Controller
{
	public function sendLinkAction(
		int $contactId,
		int $contactTypeId,
		int $ownerId,
		int $ownerTypeId,
		string $channelId,
		string $senderId,
		array $ruleArray,
		array $memberIds = [],
	): bool
	{
		if (!$this->canUpdateDeal($ownerTypeId, $ownerId))
		{
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());

			return false;
		}

		// A client of a type closed to the reader in the deal is not a recipient he may send anything to.
		$deal = new ItemIdentifier(\CCrmOwnerType::Deal, $ownerId);
		$channelOf = static fn (): ?Channel => self::channelOfTheSender($deal, $channelId);
		if ($this->isClosedRecipient($deal, $contactTypeId, $contactId, $channelOf))
		{
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());

			return false;
		}

		$sendingResult = Helper::getInstance()->sendLinkToClient($ownerId, $contactId, $contactTypeId, $channelId, $senderId, $ruleArray, $memberIds);
		if ($sendingResult->getErrors())
		{
			$this->addErrors($sendingResult->getErrors());

			return false;
		}

		$linkHash = $sendingResult->getData()['linkHash'];
		$timelineResult = Helper::getInstance()->addTimelineEntry($linkHash, EventData::SHARING_ON_INVITATION_SENT);
		if (!$timelineResult)
		{
			$this->addError(new Error('Timeline entry not created'));

			return false;
		}

		return true;
	}

	public function generateJointSharingLinkAction(
		int $entityTypeId,
		int $entityId,
		array $memberIds,
	): array
	{
		if (!$this->canUpdateDeal($entityTypeId, $entityId))
		{
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());

			return [];
		}

		$broker = Container::getInstance()->getEntityBroker(\CCrmOwnerType::Deal);
		if (!$broker)
		{
			return [];
		}

		$deal = $broker->getById($entityId);
		if (!$deal)
		{
			return [];
		}

		$ownerId = $deal->getAssignedById();

		$result = Helper::getInstance()->generateJointLink($entityId, $ownerId, $memberIds);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return [];
		}

		return $result->getData();
	}

	public function onLinkCopiedAction(string $linkHash, int $ownerId, int $ownerTypeId): bool
	{
		if (
			!$this->canUpdateExistingItem($ownerTypeId, $ownerId)
			|| $ownerTypeId !== \CCrmOwnerType::Deal
			|| Helper::getInstance()->getCrmDealIdByLinkHash($linkHash) !== $ownerId
		)
		{
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());

			return false;
		}

		$timelineResult = Helper::getInstance()->addTimelineEntry($linkHash, EventData::SHARING_ON_LINK_COPIED);
		if (!$timelineResult)
		{
			$this->addError(new Error('Timeline entry not created'));
		}

		return true;
	}

	public function onRuleUpdatedAction(string $linkHash, int $ownerId, int $ownerTypeId): bool
	{
		if (
			!$this->canUpdateExistingItem($ownerTypeId, $ownerId)
			|| $ownerTypeId !== \CCrmOwnerType::Deal
			|| Helper::getInstance()->getCrmDealIdByLinkHash($linkHash) !== $ownerId
		)
		{
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());

			return false;
		}

		$timelineResult = Helper::getInstance()->addTimelineEntry($linkHash, EventData::SHARING_ON_RULE_UPDATED);
		if (!$timelineResult)
		{
			$this->addError(new Error('Timeline entry not created'));
		}

		return true;
	}

	public function getConferenceChatIdAction(int $eventId, int $ownerId, int $ownerTypeId)
	{
		if (
			!$this->canUpdateExistingItem($ownerTypeId, $ownerId)
			|| $ownerTypeId !== \CCrmOwnerType::Deal
			|| Helper::getInstance()->getCrmDealIdByEventId($eventId) !== $ownerId
		)
		{
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());

			return false;
		}

		$result = Helper::getInstance()->getConferenceChatId($eventId);
		if (!$result)
		{
			$this->addError(new Error('Error while trying to get chat id'));
		}

		return $result;
	}

	public function completeWithStatusAction(int $activityId, int $ownerTypeId, int $ownerId, string $status)
	{
		if (
			!$this->canUpdateExistingItem($ownerTypeId, $ownerId)
			|| !$this->hasActivityBinding($activityId, $ownerTypeId, $ownerId)
		)
		{
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());

			return false;
		}

		$result = Helper::getInstance()->completeActivityWithStatus($activityId, $ownerTypeId, $ownerId, $status);
		if (!$result)
		{
			$this->addError(new Error('Error while trying to complete activity'));
		}

		return $result;
	}

	public function cancelMeetingAction(int $eventId, int $ownerId, int $ownerTypeId)
	{
		if (
			!$this->canUpdateExistingItem($ownerTypeId, $ownerId)
			|| $ownerTypeId !== \CCrmOwnerType::Deal
			|| Helper::getInstance()->getCrmDealIdByEventId($eventId) !== $ownerId
		)
		{
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());

			return false;
		}

		$result = Helper::getInstance()->cancelMeeting($eventId);
		if (!$result)
		{
			$this->addError(new Error('Error while trying to cancel meeting'));
		}

		return $result;
	}
	
	public function getConfigAction(int $entityTypeId, int $entityId): array
	{
		$result = [];
		if (!\Bitrix\Crm\Service\Container::getInstance()->getUserPermissions()->item()->canUpdate($entityTypeId, $entityId))
		{
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());

			return $result;
		}

		if (!\Bitrix\Main\Loader::includeModule('calendar'))
		{
			$this->addError(new Error('Calendar module not found'));

			return $result;
		}

		$context = new TimelineMenuBar\Context($entityTypeId, $entityId);

		$sharing = new TimelineMenuBar\Item\Sharing($context);
		$result = $sharing->getConfig();
		$result['smsConfig'] = $this->getSmsConfig();

		return $result;
	}

	private function getSmsConfig(): array
	{
		return [
			'contactCenterUrl' => \Bitrix\Crm\Service\Container::getInstance()->getRouter()->getContactCenterUrl(),
		];
	}

	/**
	 * Whether the recipient of a link is closed to the reader: a client of a closed type, or a record whose
	 * address the link goes to is of a closed type - an e-mail by the mail, a phone by every other channel.
	 *
	 * @param \Closure(): ?Channel $channelOf asked only when an address of the recipient is closed
	 */
	private function isClosedRecipient(
		ItemIdentifier $deal,
		int $recipientTypeId,
		int $recipientId,
		\Closure $channelOf,
	): bool
	{
		if (ToRepository::isClosedRecipient($deal, $recipientTypeId, $recipientId))
		{
			return true;
		}

		$closedTypeIds = ToRepository::closedAddressTypeIds($recipientTypeId, $recipientId, [Email::ID, Phone::ID]);

		return $closedTypeIds !== []
			&& isset($closedTypeIds[$channelOf()?->getSender() === MailManager::class ? Email::ID : Phone::ID])
		;
	}

	/**
	 * The channel a link to the slots goes by, told by the one that chooses its sender
	 * ({@see Notification\Manager::getSenderInstance()}): the address the link is sent to is of that channel,
	 * whatever another sender names a channel of its own.
	 */
	private static function channelOfTheSender(ItemIdentifier $deal, string $channelId): ?Channel
	{
		if (!\Bitrix\Main\Loader::includeModule('calendar'))
		{
			return Helper::getInstance()->getChannelById($deal, $channelId);
		}

		$link = (new CrmDealLink())->setEntityId($deal->getEntityId())->setChannelId($channelId);
		$isByMail = Notification\Manager::getSenderInstance($link) instanceof Notification\MailService;

		return ChannelRepository::create($deal)->getById(
			$isByMail ? MailManager::getSenderCode() : SmsManager::getSenderCode(),
			$channelId,
		);
	}

	private function canUpdateDeal(int $entityTypeId, int $entityId): bool
	{
		if ($entityTypeId !== \CCrmOwnerType::Deal)
		{
			return false;
		}

		return Container::getInstance()->getUserPermissions()->item()->canUpdate(\CCrmOwnerType::Deal, $entityId);
	}

	private function canUpdateExistingItem(int $ownerTypeId, int $ownerId): bool
	{
		if ($ownerId <= 0 || !\CCrmOwnerType::IsDefined($ownerTypeId))
		{
			return false;
		}

		$container = Container::getInstance();

		return $container->getUserPermissions()->item()->canUpdate($ownerTypeId, $ownerId)
			&& $container->getFactory($ownerTypeId)?->getItem($ownerId, ['ID']) !== null
		;
	}

	private function hasActivityBinding(int $activityId, int $ownerTypeId, int $ownerId): bool
	{
		foreach (Helper::getInstance()->getActivityBindings($activityId) as $binding)
		{
			if ((int)$binding['OWNER_TYPE_ID'] === $ownerTypeId && (int)$binding['OWNER_ID'] === $ownerId)
			{
				return true;
			}
		}

		return false;
	}
}
