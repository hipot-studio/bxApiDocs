<?php

namespace Bitrix\CrmMobile\Controller\ReceivePayment;

use Bitrix\Crm\Binding\OrderEntityTable;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Integration\NotificationsManager;
use Bitrix\Crm\Integration\SmsManager;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\CrmMobile\ProductGrid\ProductGridDocumentQuery;
use Bitrix\CrmMobile\ProductGrid\ProductGridCreatePaymentQuery;
use Bitrix\CrmMobile\ProductGrid\ProductGridQuery;
use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Loader;
use Bitrix\Sale\Internals\PaymentTable;
use Bitrix\SalesCenter\Component\ReceivePaymentHelper;
use Bitrix\SalesCenter\Integration\CrmManager;
use Bitrix\SalesCenter\Integration\SaleManager;
use CIntranetUtils;

Loader::requireModule('salescenter');

class Wizard extends Base
{
	private const SENDING_MODE_SMS = 'sms';
	private const SENDING_MODE_CHAT = 'chat';

	public function configureActions()
	{
		return [
			'initializeAction' => [
				'+prefilters' => [
					new CloseSession(),
				],
			],
		];
	}

	public function initializeAction(
		Item $entity,
		array $resendData = [],
		string $sendingMode = self::SENDING_MODE_SMS,
	): array
	{
		if (
			!in_array($sendingMode, [self::SENDING_MODE_SMS, self::SENDING_MODE_CHAT], true)
			|| ($sendingMode === self::SENDING_MODE_CHAT && ($resendData['resendMessageMode'] ?? null) === true)
		)
		{
			$this->addErrors($this->markErrorsAsPublic([ErrorCode::getGeneralError()]));

			return [];
		}

		if ($sendingMode === self::SENDING_MODE_CHAT)
		{
			$entity = $this->getChatPaymentEntity($entity);
		}

		if (!$this->prepareResendData($resendData) || !$this->mayOpenWizard($entity, $resendData))
		{
			return [];
		}

		if ($sendingMode === self::SENDING_MODE_CHAT)
		{
			return [
				'steps' => [
					'product' => $this->getChatProductStepProps($entity),
					'paySystems' => $this->getPaySystemStepProps(),
					'sendMessage' => $this->getSendMessageStepProps($entity, $sendingMode),
				],
			];
		}

		return [
			'steps' => [
				'contact' => $this->getClientStepProps(),
				'product' => $this->getProductStepProps($entity, $resendData),
				'paySystems' => $this->getPaySystemStepProps(),
				'sendMessage' => $this->getSendMessageStepProps($entity, $sendingMode),
			],
		];
	}

	public function getProductGridAction(Item $entity, array $resendData = []): array
	{
		// The products of the record alone (the hint of the button) tell nothing of the client.
		$isResend = ($resendData['resendMessageMode'] ?? null) === true;
		if (
			!$this->prepareResendData($resendData)
			|| ($isResend && !$this->mayOpenWizard($entity, $resendData))
		)
		{
			return [];
		}

		return $this->getProductStepProps($entity, $resendData);
	}

	private function mayOpenWizard(Item $entity, array $resendData): bool
	{
		$isResend = ($resendData['resendMessageMode'] ?? null) === true;
		$mayOpen = $isResend
			? $this->isPaymentOfRecord((int)$resendData['documentId'], $entity)
			: !self::isReceivePaymentClosed($entity)
		;
		if ($mayOpen)
		{
			return true;
		}

		$this->addErrors($this->markErrorsAsPublic([ErrorCode::getAccessDeniedError()]));

		return false;
	}

	protected function isPaymentOfRecord(int $paymentId, Item $entity): bool
	{
		if (!Loader::includeModule('sale'))
		{
			return false;
		}

		$payment = PaymentTable::getRow([
			'select' => ['ORDER_ID'],
			'filter' => ['=ID' => $paymentId],
		]);
		if (!is_array($payment) || (int)$payment['ORDER_ID'] <= 0)
		{
			return false;
		}

		return OrderEntityTable::getCount([
			'=ORDER_ID' => (int)$payment['ORDER_ID'],
			'=OWNER_TYPE_ID' => $entity->getEntityTypeId(),
			'=OWNER_ID' => $entity->getId(),
		]) > 0;
	}

	private function prepareResendData(array &$resendData): bool
	{
		if (($resendData['resendMessageMode'] ?? null) !== true)
		{
			return true;
		}

		$documentId = $resendData['documentId'] ?? null;
		if (is_string($documentId) && preg_match('/^[0-9]+$/D', $documentId) === 1)
		{
			$documentId = ltrim($documentId, '0');
			$maxDocumentId = (string)PHP_INT_MAX;
			if (
				strlen($documentId) < strlen($maxDocumentId)
				|| (strlen($documentId) === strlen($maxDocumentId) && strcmp($documentId, $maxDocumentId) <= 0)
			)
			{
				$documentId = (int)$documentId;
			}
		}

		if (!is_int($documentId) || $documentId <= 0)
		{
			$this->addErrors($this->markErrorsAsPublic([ErrorCode::getGeneralError()]));

			return false;
		}

		$resendData['documentId'] = $documentId;

		return true;
	}

	private function getClientStepProps(): array
	{
		return [
			'hasSmsProviders' => SmsManager::isConnected() || NotificationsManager::isConnected(),
			'required' => true,
			'multiple' => false,
			'data' => [
				'compound' => [
					[
						'name' => 'COMPANY_ID',
						'type' => 'company',
						'entityTypeName' => \CCrmOwnerType::CompanyName,
						'tagName' => \CCrmOwnerType::CompanyName,
					],
					[
						'name' => 'CONTACT_IDS',
						'type' => 'multiple_contact',
						'entityTypeName' => \CCrmOwnerType::ContactName,
						'tagName' => \CCrmOwnerType::ContactName,
					],
				],
				'map' => ['data' => 'CLIENT_DATA'],
				'info' => 'CLIENT_INFO',
				'lastCompanyInfos' => 'LAST_COMPANY_INFOS',
				'lastContactInfos' => 'LAST_CONTACT_INFOS',
				'loaders' => [
					'primary' => [
						\CCrmOwnerType::CompanyName => [
							'action' => 'GET_CLIENT_INFO',
							'url' => '/bitrix/components/bitrix/crm.company.show/ajax.php?'.bitrix_sessid_get(),
						],
						\CCrmOwnerType::ContactName => [
							'action' => 'GET_CLIENT_INFO',
							'url' => '/bitrix/components/bitrix/crm.contact.show/ajax.php?'.bitrix_sessid_get(),
						],
					],
					'secondary' => [
						\CCrmOwnerType::CompanyName => [
							'action' => 'GET_SECONDARY_ENTITY_INFOS',
							'url' => '/bitrix/components/bitrix/crm.store.document.detail/ajax.php?'.bitrix_sessid_get(),
						],
					],
				],
				'clientEditorFieldsParams' => $this->prepareClientEditorFieldsParams(),
				'useExternalRequisiteBinding' => true,
				'permissions' => $this->getClientPermissions(),
				'hasSolidBorder' => true,
				'showClientAdd' => true,
				'showClientInfo' => true,
				'fixedLayoutType' => 'contact',
				'entityList' => [
					'contact' => [],
					'company' => [],
				],
			],
		];
	}

	private function prepareClientEditorFieldsParams(): array
	{
		$result = [
			\CCrmOwnerType::ContactName => [
				'REQUISITES' => \CCrmComponentHelper::getFieldInfoData(\CCrmOwnerType::Contact, 'requisite'),
			],
			\CCrmOwnerType::CompanyName => [
				'REQUISITES' => \CCrmComponentHelper::getFieldInfoData(\CCrmOwnerType::Company, 'requisite'),
			],
		];
		if (\Bitrix\Main\Loader::includeModule('location'))
		{
			$result[\CCrmOwnerType::ContactName]['ADDRESS'] = \CCrmComponentHelper::getFieldInfoData(\CCrmOwnerType::Contact,'requisite_address');
			$result[\CCrmOwnerType::CompanyName]['ADDRESS'] = \CCrmComponentHelper::getFieldInfoData(\CCrmOwnerType::Company,'requisite_address');
		}

		return $result;
	}

	protected function getClientPermissions(): array
	{
		$entityTypeIds = [\CCrmOwnerType::Contact, \CCrmOwnerType::Company];
		$permissions = [];
		foreach ($entityTypeIds as $entityTypeId)
		{
			$entityTypeName = \CCrmOwnerType::ResolveName($entityTypeId);
			$serviceUserPermissions = Container::getInstance()->getUserPermissions();
			$permissions[$entityTypeName] = [
				'read' => $serviceUserPermissions->entityType()->canReadItems($entityTypeId),
				'add' => $serviceUserPermissions->entityType()->canAddItems($entityTypeId),
			];
		}

		return $permissions;
	}

	private function getProductStepProps(Item $entity, array $resendData): array
	{
		if (isset($resendData['resendMessageMode']) && $resendData['resendMessageMode'] === true)
		{
			$grid = (new ProductGridDocumentQuery($resendData['documentId']))->execute();
		}
		else
		{
			$grid = (new ProductGridCreatePaymentQuery($entity))->execute();
		}

		return [
			'grid' => $grid,
			'hasSmsProviders' => SmsManager::isConnected() || NotificationsManager::isConnected(),
			'requireSmsProvider' => true,
		];
	}

	/**
	 * As in the web chat, the payment is not bound to a closed deal of the session: salescenter creates a new deal with
	 * it, so the wizard starts as for a session without a deal.
	 */
	private function getChatPaymentEntity(Item $entity): Item
	{
		if ($entity->isNew() || !self::isInFinalStage($entity))
		{
			return $entity;
		}

		return Container::getInstance()->getFactory($entity->getEntityTypeId())?->createItem() ?? $entity;
	}

	private function getChatProductStepProps(Item $entity): array
	{
		// The payment query reads the order of a saved item, so a new deal gets the plain grid with no rows.
		// The prices are in the currency the payment passes to salescenter for a new order.
		$grid = $entity->isNew()
			? (new ProductGridQuery($entity, $this->getChatPaymentCurrencyId($entity)))->execute()
			: $this->createChatProductGridQuery(
				$entity,
				$this->getChatPaymentOrderId($entity),
				$this->areChatDealRowsOffered($entity),
			)->execute()
		;

		return [
			'grid' => $grid,
			'requireSmsProvider' => false,
		];
	}

	/**
	 * The rows left to pay in the order the payment from the chat goes to: all the rows of the deal for a new order.
	 * Without the rows of the deal the grid is the empty one of the deal. The prices are in the currency the payment
	 * passes to salescenter for a new order.
	 */
	protected function createChatProductGridQuery(
		Item $entity,
		int $orderId,
		bool $withEntityRows,
	): ProductGridCreatePaymentQuery
	{
		return new ProductGridCreatePaymentQuery(
			$entity,
			$this->getChatPaymentCurrencyId($entity),
			$orderId,
			$withEntityRows,
		);
	}

	private function getPaySystemStepProps(): array
	{
		return [
			'paymentSystemList' => $this->getPaymentSystemList(),
			'cashboxList' => $this->getCashboxList(),
			'isCashboxEnabled' => \Bitrix\SalesCenter\Driver::getInstance()->isCashboxEnabled(),
			'isNeedToSkipPaymentSystems' => $this->getIsNeedToSkipPaymentSystems(),
			'isYookassaAvailable' => $this->isYookassaAvailable(),
		];
	}

	private function getPaymentSystemList(): array
	{
		$paymentSystemList = SaleManager::getInstance()->getPaySystemList([
			'!=ACTION_FILE' => [
				'inner',
				'cash',
			],
		]);
		\Bitrix\Main\Type\Collection::sortByColumn($paymentSystemList, ['SORT' => SORT_ASC]);

		return $paymentSystemList;
	}

	private function getCashboxList(): array
	{
		// SaleManager rows carry cashbox credentials in SETTINGS, so the client gets only the fields named here.
		return array_map(
			static fn (array $cashbox): array => [
				'ID' => $cashbox['ID'],
				'NAME' => $cashbox['NAME'],
			],
			array_values(SaleManager::getInstance()->getCashboxList()),
		);
	}

	private function getIsNeedToSkipPaymentSystems(): bool
	{
		return \CUserOptions::GetOption(
			'salescenter',
			'is_need_to_skip_payment_systems',
		);
	}

	private function isYookassaAvailable(): bool
	{
		$licensePrefix = Loader::includeModule('bitrix24') ? \CBitrix24::getLicensePrefix() : '';
		$portalZone = Loader::includeModule('intranet') ? CIntranetUtils::getPortalZone() : '';

		if (Loader::includeModule('bitrix24'))
		{
			if ($licensePrefix !== 'ru')
			{
				return false;
			}
		}
		elseif (Loader::includeModule('intranet') && $portalZone !== 'ru')
		{
			return false;
		}

		return true;
	}

	private function getSendMessageStepProps(Item $entity, string $sendingMode): array
	{
		if ($sendingMode === self::SENDING_MODE_CHAT)
		{
			$currentUserId = (int)$this->getCurrentUser()?->getId();

			return [
				'contactPhone' => '',
				'entityResponsible' => $currentUserId > 0
					? $this->getUserProps($currentUserId)
					: ['name' => '', 'photo' => ''],
				'orderPublicUrl' => UrlManager::getInstance()->getHostUrl() . '/',
				'currentSenderCode' => '',
				'senders' => [],
				'sendingMethod' => self::SENDING_MODE_CHAT,
				'sendingMethodDesc' => ReceivePaymentHelper::getSendingMethodDescByType(
					self::SENDING_MODE_CHAT,
					'create',
				),
			];
		}

		$entityResponsible = $this->getUserProps($entity->getAssignedById());

		$currentSender = \Bitrix\Crm\MessageSender\SenderPicker::getCurrentSender();
		$currentSenderCode = $currentSender ? $currentSender::getSenderCode() : '';

		return [
			'contactPhone' => CrmManager::getInstance()->getItemContactPhoneFormatted($entity),
			'entityResponsible' => $entityResponsible,
			'orderPublicUrl' => UrlManager::getInstance()->getHostUrl() . '/',
			'currentSenderCode' => $currentSenderCode,
			'senders' => ReceivePaymentHelper::getSendersData(),
			'sendingMethod' => 'sms',
			'sendingMethodDesc' => ReceivePaymentHelper::getSendingMethodDescByType('sms', 'create'),
		];
	}

	private function getUserProps(?int $userId): array
	{
		$userProps = [
			'name' => '',
			'photo' => '',
		];

		$userTableResult = \CUser::GetList(
			'ID',
			'ASC',
			['ID' => $userId],
			['FIELDS' => ['ID', 'PERSONAL_PHOTO', 'NAME']]
		);
		if ($user = $userTableResult->Fetch())
		{
			$userProps['name'] = $user['NAME'];

			$fileInfo = \CFile::ResizeImageGet(
				$user['PERSONAL_PHOTO'] ?? '',
				['width' => 40, 'height' => 40],
				BX_RESIZE_IMAGE_EXACT,
				true,
				false,
				true
			);

			if (is_array($fileInfo) && isset($fileInfo['src']))
			{
				$userProps['photo'] = $fileInfo['src'];
			}
		}

		return $userProps;
	}
}
