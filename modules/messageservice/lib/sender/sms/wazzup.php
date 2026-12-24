<?php
namespace Bitrix\MessageService\Sender\Sms;

use Bitrix\ImConnector\Library;
use Bitrix\ImConnector\Status;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;
use Bitrix\MessageService\MessageStatus;
use Bitrix\MessageService\Sender;

class Wazzup extends Sender\BaseConfigurable
{
	public const ID = 'wazzup';
	public const NAME = 'Wazzup';
	public const AVAILABLE_CHANNELS = [
		self::CHANNEL_TYPE_TGAPI,
		self::CHANNEL_TYPE_WHATSAPP,
	];

	public const CHANNEL_TYPE_TGAPI = 'tgapi';
	public const CHANNEL_TYPE_WHATSAPP = 'whatsapp';

	public function getId()
	{
		return static::ID;
	}

	public function getName()
	{
		return self::NAME;
	}

	public function getShortName()
	{
		return $this->getName();
	}

	public function getFromList()
	{
		$connectors = Status::getInstanceAllLine(Library::ID_WAZZUP_CONNECTOR);

		$result = [];
		foreach ($connectors as $connector)
		{
			if ($connector->isStatus())
			{
				$connectorData = $connector->getData();
				if (!in_array($connectorData['channelType'], self::AVAILABLE_CHANNELS, true))
				{
					continue;
				}

				$result[] = [
					'id' => $connectorData['channelId'],
					'type' => $connectorData['channelType'],
					'name' => \Bitrix\ImConnector\Connectors\Wazzup::getChannelTitle($connectorData['channelType'], $connectorData['channelName'], true),
				];
			}
		}

		return $result;
	}

	public function isCorrectFrom($from)
	{
		return parent::isCorrectFrom($from);
	}

	public function sendMessage(array $messageFields): Sender\Result\SendMessage
	{
		$result = new Sender\Result\SendMessage();

		if (!$this->canUse())
		{
			return $result->addError(new Error('Service is unavailable'));
		}

		$lineId = $this->getLineIdFromChannelId($messageFields['MESSAGE_FROM']);
		if (!$lineId)
		{
			return $result->addError(new Error('Unknown Channel ID', 'UNKNOWN_CHANNEL_ID'));
		}

		$connector = Status::getInstance(self::ID, $lineId);
		$connectorData = $connector->getData();

		$messageData = [
			'message' => [
				'text' => $messageFields['MESSAGE_BODY']
			],
			'chat' => [
				'id' => $messageFields['MESSAGE_TO'],
				'transport' => $connectorData['channelType'],
			]
		];

		$connectorOutput = new \Bitrix\ImConnector\Output(self::ID, $lineId);
		$connectorOutput->setWaitResponse(true);
		$connectorResult = $connectorOutput->sendMessage([$messageData]);

		if (!$connectorResult->isSuccess())
		{
			$result->addErrors($connectorResult->getErrors());
		}
		else
		{
			$connectorData = $connectorResult->getData();
			if (count($connectorData) > 0)
			{
				$result->setExternalId($connectorData[0]['message']['id'][0]);
				$result->setStatus(\Bitrix\MessageService\MessageStatus::SENDING);
			}
		}

		return $result;
	}

	public static function onReceivedStatusDelivered(Event $event): bool
	{
		$message = self::loadMessageByStatusEvent($event);
		if ($message && $message->getStatusId() < MessageStatus::DELIVERED)
		{
			return $message->updateStatus(MessageStatus::DELIVERED);
		}

		return false;
	}

	public static function onReceivedStatusRead(Event $event): bool
	{
		$message = self::loadMessageByStatusEvent($event);
		if ($message && $message->getStatusId() < MessageStatus::READ)
		{
			return $message->updateStatus(MessageStatus::READ);
		}

		return false;
	}

	/**
	 * The status events of imconnector come from every connector, a custom REST connector included,
	 * so only Wazzup events with a scalar message ID are taken.
	 */
	private static function loadMessageByStatusEvent(Event $event): ?\Bitrix\MessageService\Message
	{
		$params = $event->getParameters();
		if (($params['connector'] ?? null) !== Library::ID_WAZZUP_CONNECTOR)
		{
			return null;
		}

		$externalId = $params['id'] ?? null;
		if (is_array($externalId))
		{
			// Outgoing messages store the first element of the connector message ID list.
			$externalId = reset($externalId);
		}

		if (!is_string($externalId) && !is_int($externalId))
		{
			return null;
		}

		$externalId = (string)$externalId;
		if ($externalId === '')
		{
			return null;
		}

		return \Bitrix\MessageService\Message::loadByExternalId(self::ID, $externalId);
	}

	public function canUse()
	{
		return $this->isRegistered();
	}

	public function isRegistered()
	{
		$connectors = Status::getInstanceAllLine(Library::ID_WAZZUP_CONNECTOR);
		foreach ($connectors as $connector)
		{
			if ($connector->isStatus())
			{
				return true;
			}
		}

		return false;
	}

	public function getExternalManageUrl()
	{
		return '';
	}

	public function getMessageStatus(array $messageFields)
	{
		$result = new Sender\Result\MessageStatus();

		return $result;
	}

	public function register(array $fields)
	{
		// TODO: Implement register() method.
	}

	public function getOwnerInfo()
	{
		// TODO: Implement getOwnerInfo() method.
	}

	public function isTemplatesBased(): bool
	{
		return false;
	}

	public function getManageUrl(): string
	{
		if (!Loader::includeModule('imopenlines'))
		{
			return '';
		}

		$contactCenterUrl = \Bitrix\MessageService\Integration\ImOpenLines::getContactCenterUrl();

		return $contactCenterUrl . 'connector/?ID=' . Library::ID_WAZZUP_CONNECTOR;
	}

	public static function isSupported()
	{
		if (\Bitrix\Main\Application::getInstance()->getLicense()->getRegion() !== 'ru')
		{
			return false;
		}

		return parent::isSupported();
	}

	private function getLineIdFromChannelId(string $channelId): ?int
	{
		if (empty($channelId))
		{
			return null;
		}

		$statuses = Status::getInstanceAllLine(Library::ID_WAZZUP_CONNECTOR);
		foreach ($statuses as $status)
		{
			$statusData = $status->getData();
			if (
				$status->isStatus()
				&& isset($statusData['channelId'])
				&& $statusData['channelId'] === $channelId
			)
			{
				return $status->getLine();
			}
		}

		return null;
	}
}
