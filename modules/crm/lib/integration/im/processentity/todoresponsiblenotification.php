<?php

namespace Bitrix\Crm\Integration\Im\ProcessEntity;

use Bitrix\Crm\Activity\Entity\ToDo;
use Bitrix\Crm\Entity\MessageBuilder\ProcessToDoActivityResponsible;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Uri;
use CCrmOwnerType;

final class ToDoResponsibleNotification
{
	protected const MODULE_ID = 'crm';
	protected const NOTIFY_EVENT = 'changeAssignedBy';
	protected const NOTIFY_TAG_PLACEHOLDER = 'CRM|TODO_ACTIVITY|#ACTIVITY_ID#';

	public function __construct(
		protected ToDo $todo,
		protected ProcessToDoActivityResponsible $messageBuilder,
	)
	{
	}

	public function sendWhenAdd(int $toUserId, ?int $fromUserId = null): void
	{
		if ($fromUserId === $toUserId || !$this->canSend())
		{
			return;
		}

		$this->send($this->messageBuilder::BECOME, $toUserId, $fromUserId);
	}

	public function sendWhenUpdate(
		int $currentResponsibleId,
		int $previousResponsibleId,
		?int $fromUserId = null,
	): void
	{
		if ($previousResponsibleId === $currentResponsibleId || !$this->canSend())
		{
			return;
		}

		$receivers = [
			new Receiver($currentResponsibleId, $this->messageBuilder::BECOME),
			new Receiver($previousResponsibleId, $this->messageBuilder::NO_LONGER),
		];

		foreach ($receivers as $receiver)
		{
			$this->send($receiver->getMessageType(), $receiver->getId(), $fromUserId);
		}
	}

	private function canSend(): bool
	{
		return Loader::includeModule('im');
	}

	private function getDefaultNotifyData(): CIMNotifyDTO
	{
		return (new CIMNotifyDTO())
			->setMessageType(IM_MESSAGE_SYSTEM)
			->setNotifyType(IM_NOTIFY_FROM)
			->setNotifyModule(self::MODULE_ID)
			->setNotifyEvent(self::NOTIFY_EVENT)
			->setNotifyTag($this->getNotifyTag())
		;
	}

	private function getNotifyTag(): string
	{
		return str_replace('#ACTIVITY_ID#', $this->todo->getId(), self::NOTIFY_TAG_PLACEHOLDER);
	}

	private function getNotifyMessage(string $messageType, int $toUserId): callable
	{
		return $this->getMessageCallback($messageType, $toUserId);
	}

	private function getNotifyMessageOut(string $messageType, int $toUserId): callable
	{
		return function (?string $languageId = null) use ($messageType, $toUserId)
		{
			$getMessageCallback = $this->getMessageCallback($messageType, $toUserId);
			if (!($getMessageCallback instanceof \Closure))
			{
				return null;
			}

			$message = $getMessageCallback($languageId);

			// remove link in message for MESSAGE_OUT
			return strip_tags($message);
		};
	}

	private function getMessageCallback(string $messageType, int $toUserId): callable
	{
		[ $type, $replace ] = $this->getMessageBuilderData($messageType, $toUserId);

		return $this->messageBuilder
			->setType($type)
			->getMessageCallback($replace)
		;
	}

	private function getMessageParams(string $messageType, int $toUserId): ?array
	{
		$messageBuilder = clone $this->messageBuilder;
		$messageBuilder->setType($messageType);

		[ $type, $replace ] = $this->getMessageBuilderData($messageType, $toUserId);
		$notifyMessageSubjectCallback = $messageBuilder->getMessageSubjectCallback($replace);

		if ($notifyMessageSubjectCallback === null)
		{
			return null;
		}

		return [
			'COMPONENT_ID' => 'CrmEntity',
			'COMPONENT_PARAMS' => [
				'SUBJECT' => $notifyMessageSubjectCallback,
			],
		];
	}

	private function getMessageBuilderData(string $messageType, int $toUserId): array
	{
		$subject = $this->getToDoTitle();
		$entityName = $this->getOwnerTitle($toUserId);

		$isEmptySubject = $subject === '';
		$isEmptyEntityName = $entityName === null;

		/**
		 * Under certain conditions, we change the message type to:
		 * @see ProcessToDoActivityResponsible::BECOME_EX
		 * @see ProcessToDoActivityResponsible::BECOME_EMPTY_SUBJECT
		 * @see ProcessToDoActivityResponsible::NO_LONGER_EX
		 * @see ProcessToDoActivityResponsible::NO_LONGER_EMPTY_SUBJECT
		 */
		$messageType = match(true){
			$isEmptySubject => "{$messageType}_EMPTY_SUBJECT",
			$isEmptyEntityName => "{$messageType}_EX",
			default => $messageType,
		};

		$replace = match(true){
			$isEmptySubject => [
				'#TODO_ID#' => $this->todo->getId(),
			],
			$isEmptyEntityName => [
				'#SUBJECT#' => htmlspecialcharsbx(trim($subject)),
			],
			default => [
				'#SUBJECT#' => htmlspecialcharsbx(trim($subject)),
				'#ENTITY_TITLE#' => htmlspecialcharsbx($entityName),
			],
		};

		$replace['#URL#'] = $this->getOwnerUrl();

		return [$messageType, $replace];
	}

	private function getOwnerTitle(int $toUserId): ?string
	{
		$owner = $this->todo->getOwner();

		if (!CCrmOwnerType::isUseFactoryBasedApproach($owner->getEntityTypeId()))
		{
			return null;
		}

		$factory = Container::getInstance()->getFactory($owner->getEntityTypeId());
		if ($factory)
		{
			$item = $factory->getItem($owner->getEntityId());
			if ($item)
			{
				// The notification is read by its addressee and not by the one who caused it.
				return trim((string)LegacyRowConcealment::forReader(
					$toUserId,
					static fn () => $item->getHeading(),
				));
			}
		}

		return null;
	}

	private function getToDoTitle(): string
	{
		$todo = [
			'SUBJECT' => $this->todo->getSubject(),
			'COMPLETED' => 'N',
		];

		return \Bitrix\Crm\Activity\Provider\ToDo\ToDo::getActivityTitle($todo);
	}

	private function getOwnerUrl(): ?Uri
	{
		return Container::getInstance()->getRouter()->getItemDetailUrl(
			$this->todo->getOwner()->getEntityTypeId(),
			$this->todo->getOwner()->getEntityId(),
		);
	}

	private function send(string $messageType, int $toUserId, ?int $fromUserId = null): void
	{
		$message = $this->getNotifyMessage($messageType, $toUserId);
		$messageOut = $this->getNotifyMessageOut($messageType, $toUserId);

		$notifyData = $this->getDefaultNotifyData()
			->setToUserId($toUserId)
			->setNotifyMessage($message)
			->setNotifyMessageOut($messageOut)
			->setNotifyTag($this->getNotifyTag() . '|' . $toUserId) // notify tag must be unique
		;

		if ($fromUserId)
		{
			$notifyData->setFromUserId($fromUserId);
			$notifyData->setNotifyParams($this->getMessageParams($messageType, $toUserId));
		}
		else
		{
			$notifyData
				->setFromUserId(0)
				->setMessageType(IM_MESSAGE_SYSTEM)
				->setNotifyType(IM_NOTIFY_SYSTEM)
			;
		}

		\CIMNotify::Add($notifyData->toArray());
	}
}
