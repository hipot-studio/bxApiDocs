<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Crm\Integration\Analytics\Dictionary;
use Bitrix\Crm\Integration\ImOpenLines\GoToChat;
use Bitrix\Crm\Integration\ImOpenLines\RobotLineCatalog;
use Bitrix\Crm\Integration\SmsManager;
use Bitrix\Main\Localization\Loc;

class CBPCrmGoToChat extends CBPActivity
{
	private const TELEGRAM_BOT_CONNECTOR_ID = 'telegrambot';

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			'Title' => '',
			'senderType' => '',
			'senderId' => '',
			'from' => '',
			'lineId' => '',
		];
	}

	protected function getConnectorId()
	{
		return static::TELEGRAM_BOT_CONNECTOR_ID;
	}

	public function execute()
	{
		if (!CModule::IncludeModule('crm'))
		{
			return CBPActivityExecutionStatus::Closed;
		}

		if (!GoToChat::isActive())
		{
			$this->trackError(Loc::getMessage('BP_CRM_GO_TO_CHAT_NOT_AVAILABLE'));

			return CBPActivityExecutionStatus::Closed;
		}

		$lineId = $this->lineId ?? '';
		if ($lineId !== '' && (
			(!is_int($lineId) && !is_string($lineId))
			|| preg_match('/^[0-9]+$/D', (string)$lineId) !== 1
			|| (int)$lineId <= 0
			|| (string)(int)$lineId !== ltrim((string)$lineId, '0')
		))
		{
			$this->trackError(GoToChat::getErrorMessage('CRM_IMOL_INVITATION_WRONG_LINE'));

			return CBPActivityExecutionStatus::Closed;
		}

		[$ownerTypeId, $ownerId] = CCrmBizProcHelper::resolveEntityId($this->getDocumentId());
		$owner = new \Bitrix\Crm\ItemIdentifier($ownerTypeId, $ownerId);
		$sender = $this->resolveSender();
		if ($sender === null)
		{
			return CBPActivityExecutionStatus::Closed;
		}
		[$senderType, $senderId, $from] = $sender;
		$goToChat = new GoToChat($senderType, $senderId);

		$channel = \Bitrix\Crm\MessageSender\Channel\ChannelRepository::create($owner)
			->getById($senderType, $senderId)
		;

		$toListItem = current($channel?->getToList() ?? []);
		/* @var \Bitrix\Crm\MessageSender\Channel\Correspondents\To $toListItem */
		$to = $toListItem ? $toListItem->getAddress()->getId() : 0;

		$result =
			$goToChat
				->setOwner($owner)
				->setConnectorId($this->getConnectorId())
				->send($from, $to, $lineId === '' ? null : (int)$lineId)
		;

		if (!$result->isSuccess())
		{
			foreach ($result->getErrorMessages() as $errorMessage)
			{
				$this->trackError($errorMessage);
			}
		}

		$documentType = $this->getDocumentType();
		\CCrmBizProcHelper::sendOperationsAnalytics(
			Dictionary::EVENT_ENTITY_SOCIAL,
			$this,
			$documentType[2] ?? '',
		);

		return CBPActivityExecutionStatus::Closed;
	}

	private function resolveSender(): ?array
	{
		$senderType = (string)($this->senderType ?? '');
		$senderId = (string)($this->senderId ?? '');
		$isProviderExpression = $senderType === 'sms_provider' && static::isExpression($this->getRawProperty('senderId'));
		$expressionFrom = null;
		if ($isProviderExpression && str_contains($senderId, '@'))
		{
			[$expressionFrom, $senderId] = explode('@', $senderId, 2);
		}
		if (
			($senderType === '' && $senderId === '')
			|| ($senderType === 'bitrix24' && $senderId === 'bitrix24')
		)
		{
			return ['bitrix24', 'bitrix24', 'bitrix24'];
		}

		if (($senderType === ':default:' || $isProviderExpression) && $senderId === ':default:')
		{
			$sender = $this->resolveDefaultSender();
			if ($sender !== null)
			{
				return $sender;
			}
		}
		elseif ($senderType === 'sms_provider')
		{
			$provider = SmsManager::getSenderById($senderId);
			if ($provider && $provider->canUse())
			{
				$fromList = $provider->getFromList();
				if ($isProviderExpression)
				{
					$from = $expressionFrom ?? (string)$provider->getDefaultFrom();
				}
				else
				{
					$from = (string)($this->from ?? '');
				}
				foreach ($fromList as $fromInfo)
				{
					if ((string)$fromInfo['id'] === $from)
					{
						return [$senderType, $senderId, $from];
					}
				}

				$this->trackSenderError('CRM_IMOL_INVITATION_WRONG_FROM');

				return null;
			}
		}

		$this->trackSenderError('CRM_IMOL_INVITATION_CHANNEL_NOT_FOUND');

		return null;
	}

	private function resolveDefaultSender(): ?array
	{
		$defaults = SmsManager::getEditorCommon();
		$providers = array_values(array_filter(
			SmsManager::getSenderInfoList(true),
			static fn(array $provider): bool => $provider['canUse']
				&& !$provider['isTemplatesBased'] && !empty($provider['fromList']),
		));
		$selected = null;
		foreach ($providers as $provider)
		{
			if ($provider['id'] === ($defaults['senderId'] ?? null))
			{
				$selected = $provider;
				break;
			}
			if ($selected === null || $provider['isDefault'])
			{
				$selected = $provider;
			}
		}
		if ($selected === null)
		{
			return null;
		}

		$fromList = $selected['fromList'];
		$from = (string)$fromList[0]['id'];
		$configuredFrom = $selected['id'] === ($defaults['senderId'] ?? null)
			? (string)($defaults['from'] ?? '')
			: null
		;
		foreach ($fromList as $fromInfo)
		{
			if ((string)$fromInfo['id'] === $configuredFrom)
			{
				$from = $configuredFrom;
				break;
			}
			if ($fromInfo['isDefault'])
			{
				$from = (string)$fromInfo['id'];
			}
		}

		return ['sms_provider', $selected['id'], $from];
	}

	private function trackSenderError(string $messageCode): void
	{
		$this->trackError(GoToChat::getErrorMessage($messageCode));
	}

	public static function getPropertiesDialog(
		$documentType,
		$activityName,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$arCurrentValues = null,
		$formName = '',
		$popupWindow = null,
		$siteId = ''
	)
	{
		$dialog = new \Bitrix\Bizproc\Activity\PropertiesDialog(static::getFileName(), array(
			'documentType' => $documentType,
			'activityName' => $activityName,
			'workflowTemplate' => $arWorkflowTemplate,
			'workflowParameters' => $arWorkflowParameters,
			'workflowVariables' => $arWorkflowVariables,
			'currentValues' => $arCurrentValues,
			'formName' => $formName,
			'siteId' => $siteId,
		));

		$dialog->setMap(static::getPropertiesMap($documentType));
		$currentValues = $dialog->getCurrentValues();
		foreach ($dialog->getMap() as $property)
		{
			$fieldName = $property['FieldName'];
			$currentValues[$fieldName] ??= '';
		}
		$dialog->setCurrentValues($currentValues);

		$connectorCode = (new static($activityName))->getConnectorId();
		$lines = RobotLineCatalog::getAvailableForConnector($connectorCode);
		$lineId = $currentValues['lineId'];
		$dialog->setRuntimeData([
			'senderType' => $currentValues['senderType'],
			'senderId' => $currentValues['senderId'],
			'from' => $currentValues['from'],
			'lineId' => $lineId,
			'senders' => array_values(array_filter(
				SmsManager::getSenderInfoList(true),
				static fn(array $sender): bool => empty($sender['isTemplatesBased']),
			)),
			'lines' => $lines,
			'connectorCode' => $connectorCode,
			'unavailableLineId' => $lineId !== '' && !in_array((int)$lineId, array_column($lines, 'id'), true)
				? $lineId
				: null,
		]);

		return $dialog;
	}

	protected static function getPropertiesMap(array $documentType, array $context = []): array
	{
		$map = [];
		foreach (['senderType', 'senderId', 'from', 'lineId'] as $property)
		{
			$map[$property] = [
				'FieldName' => $property,
				'Type' => 'string',
			];
		}

		return $map;
	}

	public static function validateProperties($arTestProperties = [], ?CBPWorkflowTemplateUser $user = null): array
	{
		$errors = parent::validateProperties($arTestProperties, $user);
		$senderType = $arTestProperties['senderType'] ?? '';
		$senderId = $arTestProperties['senderId'] ?? '';
		if (($senderType === '') !== ($senderId === ''))
		{
			$property = $senderType === '' ? 'senderType' : 'senderId';
			$errors[] = [
				'code' => 'NotExist',
				'parameter' => $property,
				'message' => (new CBPArgumentNullException($property))->getMessage(),
			];
		}

		return $errors;
	}

	public static function getPropertiesDialogValues(
		$documentType,
		$activityName,
		&$arWorkflowTemplate,
		&$arWorkflowParameters,
		&$arWorkflowVariables,
		$arCurrentValues,
		&$errors
	)
	{
		$errors = [];
		$properties = [];
		foreach (static::getPropertiesMap($documentType) as $property => $field)
		{
			$properties[$property] = $arCurrentValues[$field['FieldName']] ?? '';
		}

		$errors = static::validateProperties($properties, new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser));

		if ($errors)
		{
			return false;
		}

		$currentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$currentActivity['Properties'] = $properties;

		return true;
	}

	protected static function getFileName(): string
	{
		return __FILE__;
	}
}
