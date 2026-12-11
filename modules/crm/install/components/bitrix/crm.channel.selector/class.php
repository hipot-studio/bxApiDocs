<?php

use Bitrix\Crm\Component\Base;
use Bitrix\Crm\FieldMultiTable;
use Bitrix\Crm\Integration;
use Bitrix\Crm\Integration\Bitrix24\Product;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\MessageSender\Channel\Correspondents\ToRepository;
use Bitrix\Crm\Multifield\Type\Email;
use Bitrix\Crm\Multifield\Type\Phone;
use Bitrix\Crm\RelationIdentifier;
use Bitrix\Crm\Service;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Uri;
use Bitrix\MessageService\Sender\Sms\EdnaruImHpx;
use Bitrix\MessageService\Sender\Sms\SmsEdnaru;
use Bitrix\MessageService\Sender\Sms\Twilio;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

Loader::includeModule('crm');

class CrmChannelSelectorComponent extends Base
{
	protected ?ItemIdentifier $itemIdentifier;

	/** @var array<string, true> the types of an address the user is not offered by the visibility of fields */
	private array $closedChannelTypes = [];

	public function onPrepareComponentParams($arParams): array
	{
		$id = $arParams['id'] ?? 'channel-selector-' . \Bitrix\Main\Security\Random::getString(5);

		$arParams['id'] = $id;
		$arParams['documentTitle'] = $arParams['documentTitle'] ?? '';
		$arParams['body'] = $arParams['body'] ?? '';
		$arParams['fullBody'] = $arParams['fullBody'] ?? '';
		$arParams['title'] = $arParams['title'] ?? '';
		$arParams['link'] = $arParams['link'] ?? '';
		$arParams['isLinkObtainable'] = ($arParams['isLinkObtainable'] ?? null) === true;
		$arParams['isCombineMessageWithLink'] = (bool)($arParams['isCombineMessageWithLink'] ?? true);
		$arParams['isInsertLinkInMessage'] = (bool)($arParams['isInsertLinkInMessage'] ?? false);
		$arParams['entityTypeId'] = (int)($arParams['entityTypeId'] ?? 0);
		$arParams['entityId'] = (int)($arParams['entityId'] ?? 0);
		$arParams['files'] = (array)($arParams['files'] ?? []);
		$arParams['storageTypeId'] = (int)($arParams['storageTypeId'] ?? 0);
		$arParams['activityEditorId'] = $arParams['activityEditorId'] ?? 'activity-editor-' . $id;
		$arParams['isConfigurable'] = (bool)($arParams['isConfigurable'] ?? false);
		$arParams['configureContext'] = (string)($arParams['configureContext'] ?? null);
		$arParams['config'] = (array)($arParams['config'] ?? null);
		$arParams['isForceDefaultConfig'] = (bool)($arParams['isForceDefaultConfig'] ?? false);
		$arParams['skipTemplate'] = (bool)($arParams['skipTemplate'] ?? false);
		$arParams['templateCode'] = (string)($arParams['templateCode'] ?? null);
		$arParams['templatePlaceholders'] = (array)($arParams['templatePlaceholders'] ?? []);

		return parent::onPrepareComponentParams($arParams);
	}

	protected function init(): void
	{
		parent::init();
		if ($this->getErrors())
		{
			return;
		}

		try
		{
			$itemIdentifier = new ItemIdentifier(
				$this->arParams['entityTypeId'],
				$this->arParams['entityId'],
			);
		}
		catch (ArgumentException $e)
		{
			$itemIdentifier = null;
		}
		if (!($itemIdentifier instanceof ItemIdentifier))
		{
			$this->errorCollection[] = new \Bitrix\Main\Error('Message owner is not specified');
			return;
		}
		$this->itemIdentifier = $itemIdentifier;
	}

	protected function prepareResult(): array
	{
		$communications = $this->loadCommunications();
		$channels = $this->arParams['channels'] ?? [];

		if (empty($channels))
		{
			if ($this->arParams['needCommonPhoneChannel'])
			{
				$channels[] = $this->getCommonPhoneChannel($communications);
			}
			else
			{
				$channels = $this->getPhoneChannels($communications);
			}
			$channels[] = $this->getEmailChannel($communications);
			$channels[] = $this->getOpenlineChannel($communications);
		}

		$this->applyConfig($channels);

		$smsUrl = null;
		$smsComponentPath = \CComponentEngine::makeComponentPath('bitrix:crm.sms.send');
		if (!empty($smsComponentPath))
		{
			$smsUrl = new Uri(getLocalPath('components' . $smsComponentPath . '/slider.php'));
		}
		$hasVisibleChannels = !empty($communications); // channels are visible if there are any communications
		if (!$hasVisibleChannels)
		{
			foreach ($channels as $channel)
			{
				if ($channel['canBeShown'])
				{
					$hasVisibleChannels = true;
					break;
				}
			}
		}

		return [
			'id' => $this->arParams['id'],
			'channels' => $channels,
			'communications' => $communications,
			'documentTitle' => $this->arParams['documentTitle'],
			'body' => $this->arParams['body'],
			'fullBody' => $this->arParams['fullBody'],
			'title' => $this->arParams['title'],
			'link' => $this->arParams['link'],
			'isLinkObtainable' => $this->arParams['isLinkObtainable'],
			'isCombineMessageWithLink' => $this->arParams['isCombineMessageWithLink'],
			'isInsertLinkInMessage' => $this->arParams['isInsertLinkInMessage'],
			'isConfigurable' => $this->arParams['isConfigurable'],
			'configureContext' => $this->arParams['configureContext'],
			'files' => $this->arParams['files'],
			'storageTypeId' => $this->arParams['storageTypeId'],
			'activityEditorId' => $this->arParams['activityEditorId'],
			'smsUrl' => $smsUrl,
			'entityTypeId' => $this->itemIdentifier->getEntityTypeId(),
			'entityId' => $this->itemIdentifier->getEntityId(),
			'entityTypeName' => \CCrmOwnerType::ResolveName($this->itemIdentifier->getEntityTypeId()),
			'hasVisibleChannels' => $hasVisibleChannels,
			'messageSenderSceneId' => $this->arParams['messageSenderSceneId'],
			'analytics' => $this->arParams['analytics'] ?? [],
		];
	}

	protected function getCommonPhoneChannel(array $communications): array
	{
		return [
			'type' => Phone::ID,
			'status' => !empty($communications[Phone::ID])
				? Loc::getMessage('CRM_CHANNEL_SELECTOR_CHANNEL_STATUS_AVAILABLE')
				: $this->statusOfNoAddress(Phone::ID, 'CRM_CHANNEL_SELECTOR_PHONE_CHANNEL_STATUS_NOT_AVAILABLE'),
			'canBeShown' => true,
			'isAvailable' => !empty($communications[Phone::ID]),
			'id' => 'message-sender-editor',
			'signedTemplate' => $this->arParams['signedTemplate'],
			'title' => Loc::getMessage('CRM_CHANNEL_SELECTOR_PHONE_CHANNEL_TITLE'),
		];
	}

	protected function getPhoneChannels(array $communications): array
	{
		$channels = [];

		$userId = Service\Container::getInstance()->getContext()->getUserId();

		if (!empty($this->arParams['signedTemplate']) && Product::isRegionRussian(true))
		{
			foreach(Integration\NotificationsManager::getChannelsList([], $userId) as $channel)
			{
				$channels[] = [
					'type' => Phone::ID,
					'title' => $channel->getShortName(),
					'canBeShown' => Integration\NotificationsManager::canUse(),
					'isAvailable' => Integration\NotificationsManager::canSendMessage(),
					'id' => $channel->getId(),
					'signedTemplate' => $this->arParams['signedTemplate'],
					'categoryTitle' => Loc::getMessage('CRM_CHANNEL_SELECTOR_CATEGORY_SMS_2'),
				];
			}
		}

		foreach (Integration\SmsManager::getSenderInfoList(true) as $senderInfo)
		{
			// template based providers can not send links
			if ($senderInfo['isTemplatesBased'])
			{
				continue;
			}

			if ($senderInfo['fromList'])
			{
				foreach ($senderInfo['fromList'] as $provider)
				{
					$channels[] = [
						'type' => Phone::ID,
						'title' => $provider['name'],
						'canBeShown' => $senderInfo['canUse'],
						'isAvailable' => $senderInfo['canUse'] && !empty($communications[Phone::ID]),
						'id' => $provider['id'],
						'categoryTitle' => Loc::getMessage('CRM_CHANNEL_SELECTOR_CATEGORY_SMS'),
					];
				}
			}
			else
			{
				$channels[] = [
					'type' => Phone::ID,
					'title' => $senderInfo['name'],
					'canBeShown' => $senderInfo['canUse'],
					'isAvailable' => $senderInfo['canUse'] && !empty($communications[Phone::ID]),
					'id' => $senderInfo['id'],
					'categoryTitle' => Loc::getMessage('CRM_CHANNEL_SELECTOR_CATEGORY_SMS'),
				];
			}
		}

		return $channels;
	}

	protected function getEmailChannel(array $communications): array
	{
		return [
			'id' => Email::ID,
			'type' => Email::ID,
			'status' => !empty($communications[Email::ID])
				? Loc::getMessage('CRM_CHANNEL_SELECTOR_CHANNEL_STATUS_AVAILABLE')
				: $this->statusOfNoAddress(Email::ID, 'CRM_CHANNEL_SELECTOR_EMAIL_CHANNEL_STATUS_NOT_AVAILABLE'),
			'title' => 'E-mail',
			'canBeShown' => !empty($communications[Email::ID]),
			'isAvailable' => !empty($communications[Email::ID]),
		];
	}

	protected function getOpenlineChannel(array $communications): array
	{
		$isAvailable = true;
		// todo load activities with open lines
		// get session info
		// if there is an active session - the channel is available

		return [
			'id' => \Bitrix\Crm\Multifield\Type\Im::ID,
			'type' => \Bitrix\Crm\Multifield\Type\Im::ID,
			'status' => $isAvailable && !empty($communications[\Bitrix\Crm\Multifield\Type\Im::ID])
				? Loc::getMessage('CRM_CHANNEL_SELECTOR_IM_CHANNEL_STATUS_AVAILABLE')
				: Loc::getMessage('CRM_CHANNEL_SELECTOR_IM_CHANNEL_STATUS_NOT_AVAILABLE'),
			'title' => Loc::getMessage('CRM_CHANNEL_SELECTOR_OPENLINE_CHANNEL_TITLE'),
			'canBeShown' => !empty($communications[\Bitrix\Crm\Multifield\Type\Im::ID]),
			'isAvailable' =>
				$isAvailable
				&& !empty($communications[\Bitrix\Crm\Multifield\Type\Im::ID])
			,
		];
	}

	protected function loadCommunications(): array
	{
		// What the reader may write to from the record is the one rule of the recipients: a client closed to him
		// in the record is not read at all, and an address of a type closed in its holder is no channel.
		$closedClientTypeIds = ToRepository::closedClientTypeIds($this->itemIdentifier);
		$allIdentifiers = $this->collectIdentifiers();
		$identifiers = array_filter(
			$allIdentifiers,
			fn (ItemIdentifier $identifier): bool => !isset($closedClientTypeIds[$identifier->getEntityTypeId()])
				|| $identifier->getHash() === $this->itemIdentifier->getHash()
			,
		);
		$this->closedChannelTypes = $this->closedChannelTypesOf(
			$identifiers,
			count($identifiers) < count($allIdentifiers),
		);
		$entities = [];
		foreach ($identifiers as $identifier)
		{
			$entities[] = [
				'NAME' => \CCrmOwnerType::ResolveName($identifier->getEntityTypeId()),
				'ID' => $identifier->getEntityId(),
			];
		}
		$rows = [];
		$multiFieldsCollection = FieldMultiTable::getList([
			'filter' => FieldMultiTable::prepareFilter($entities, [
				Phone::ID,
				Email::ID,
				\Bitrix\Crm\Multifield\Type\Im::ID,
			]),
		]);
		while ($multiFieldRow = $multiFieldsCollection->fetchObject())
		{
			$rows[] = $multiFieldRow;
		}
		$closedRows = ToRepository::closedRecipients(
			$this->itemIdentifier,
			array_map(
				static fn ($row): array => [
					'ENTITY_TYPE_ID' => \CCrmOwnerType::ResolveID($row->getEntityId()),
					'ENTITY_ID' => (int)$row->getElementId(),
					'TYPE' => (string)$row->getTypeId(),
				],
				$rows,
			),
		);

		$result = [];
		foreach ($rows as $index => $multiFieldRow)
		{
			$typeId = $multiFieldRow->getTypeId();
			if (
				isset($closedRows[$index])
				|| (
					$typeId === \Bitrix\Crm\Multifield\Type\Im::ID
					&& !FieldMultiTable::isImOpenLinesValue($multiFieldRow['VALUE'])
				)
			)
			{
				continue;
			}
			$entityTypeId = \CCrmOwnerType::ResolveID($multiFieldRow->getEntityId());
			if (!isset($result[$typeId]))
			{
				$result[$typeId] = $multiFieldRow->collectValues();
				$result[$typeId]['ENTITY_TYPE_ID'] = $entityTypeId;
				continue;
			}
			if ($entityTypeId === $this->itemIdentifier->getEntityTypeId())
			{
				continue;
			}
			$foundEntityTypeId = $result[$multiFieldRow->getTypeId()]['ENTITY_TYPE_ID'];
			if ($entityTypeId === \CCrmOwnerType::Company && $foundEntityTypeId === \CCrmOwnerType::Contact)
			{
				$result[$typeId] = $multiFieldRow->collectValues();
				$result[$typeId]['ENTITY_TYPE_ID'] = $entityTypeId;
			}
		}

		return $result;
	}

	/**
	 * The types of an address the user is not offered from the record by the visibility of fields, told by the
	 * types, never by the values: all of them when a client of the record is closed to him, and the types closed
	 * in the records he sees that hold addresses. Costs nothing to a user nothing is closed to.
	 *
	 * @param ItemIdentifier[] $holders
	 * @return array<string, true>
	 */
	private function closedChannelTypesOf(array $holders, bool $isClientClosed): array
	{
		if ($isClientClosed)
		{
			return [Phone::ID => true, Email::ID => true];
		}

		$recipients = [];
		foreach ($holders as $holder)
		{
			if (!Service\Communication\Utils\Common::isClientEntityTypeId($holder->getEntityTypeId()))
			{
				continue;
			}
			foreach ([Phone::ID, Email::ID] as $typeId)
			{
				$recipients[] = [
					'ENTITY_TYPE_ID' => $holder->getEntityTypeId(),
					'ENTITY_ID' => $holder->getEntityId(),
					'TYPE' => $typeId,
				];
			}
		}

		$closed = [];
		foreach (array_keys(ToRepository::closedRecipients($this->itemIdentifier, $recipients)) as $index)
		{
			$closed[$recipients[$index]['TYPE']] = true;
		}

		return $closed;
	}

	/** Why the user has no address of the type to send to: none in the record, or none he may see. */
	private function statusOfNoAddress(string $typeId, string $noAddressMessageCode): ?string
	{
		return isset($this->closedChannelTypes[$typeId])
			? Loc::getMessage('CRM_CHANNEL_SELECTOR_CHANNEL_STATUS_CLOSED_' . $typeId)
			: Loc::getMessage($noAddressMessageCode)
		;
	}

	protected function applyConfig(array &$channels): void
	{
		$config = $this->getConfig();
		$sortedChannels = [];
		$processedIds = [];
		$channelIndexes = array_flip(array_column($channels, 'id'));
		foreach ($config as $channel)
		{
			if (isset($channelIndexes[$channel['id']]))
			{
				$sortedChannel = $channels[$channelIndexes[$channel['id']]];
				$sortedChannel['isHidden'] = $channel['isHidden'] !== false;
				$sortedChannels[] = $sortedChannel;
				$processedIds[$channel['id']] = $channel['id'];
			}
		}
		foreach ($channels as $channel)
		{
			if (!isset($processedIds[$channel['id']]))
			{
				$channel['isHidden'] = true;
				$sortedChannels[] = $channel;
			}
		}

		$channels = $sortedChannels;
	}

	protected function getConfig(): array
	{
		$config = $this->arParams['isForceDefaultConfig'] ? $this->arParams['config'] : $this->loadConfig();
		if (empty($config))
		{
			$config = $this->getDefaultConfig();
		}

		return array_merge($this->getDefaultConfig(), $config);
	}

	protected function loadConfig(): ?array
	{
		$options = CUserOptions::GetOption('crm', 'channel-selector');
		if (empty($options) || empty($options['items']))
		{
			return null;
		}

		try
		{
			$items = \Bitrix\Main\Web\Json::decode($options['items']);
		}
		catch(ArgumentException $e)
		{
			$items = [];
		}

		return $items;
	}

	protected function getDefaultConfig(): array
	{
		$config = [
			[
				'id' => 'message-sender-editor',
				'isHidden' => false,
			],
		];

		if (Loader::includeModule('messageservice'))
		{
			$config[] = [
				'id' => Twilio::ID,
				'isHidden' => false,
			];
			$config[] = [
				'id' => SmsEdnaru::ID,
				'isHidden' => false,
			];
			$config[] = [
				'id' => EdnaruImHpx::ID,
				'isHidden' => false,
			];
		}

		$config[] = [
			'id' => 'EMAIL',
			'isHidden' => false,
		];
		$config[] = [
			'id' => 'IM',
			'isHidden' => false,
		];

		return $config;
	}

	protected function collectIdentifiers(): array
	{
		$identifiers = [$this->itemIdentifier];

		// A client item is its own client: building Company/Contact relations for it would ask for a
		// self-relation, which RelationIdentifier rejects. Deliberately duplicates the isClientEnabled()
		// gate below, so the component stays safe if that flag changes again.
		if (Service\Communication\Utils\Common::isClientEntityTypeId($this->itemIdentifier->getEntityTypeId()))
		{
			return $identifiers;
		}

		$factory = Service\Container::getInstance()->getFactory($this->itemIdentifier->getEntityTypeId());
		$isClientEnabled = !$factory || ($factory && $factory->isClientEnabled());
		if ($isClientEnabled)
		{
			$companyRelation = Service\Container::getInstance()->getRelationManager()->getRelation(
				new RelationIdentifier(
					\CCrmOwnerType::Company,
					$this->itemIdentifier->getEntityTypeId(),
				)
			);
			if ($companyRelation && $companyRelation->isPredefined())
			{
				foreach ($companyRelation->getParentElements($this->itemIdentifier) as $identifier)
				{
					$identifiers[] = $identifier;
				}
			}
			$contactRelation = Service\Container::getInstance()->getRelationManager()->getRelation(
				new RelationIdentifier(
					\CCrmOwnerType::Contact,
					$this->itemIdentifier->getEntityTypeId(),
				)
			);
			if ($contactRelation && $contactRelation->isPredefined())
			{
				foreach ($contactRelation->getParentElements($this->itemIdentifier) as $identifier)
				{
					$identifiers[] = $identifier;
				}
			}
		}

		return $identifiers;
	}

	protected function render()
	{
		if (!$this->arParams['skipTemplate'])
		{
			$this->includeComponentTemplate();
		}
	}

	/**
	 * @return array|null
	 */
	public function executeComponent(): ?array
	{
		$this->init();
		if ($this->getErrors())
		{
			$this->render();

			return null;
		}

		$this->arResult = $this->prepareResult();
		$this->render();

		return $this->arResult;
	}
}
