<?php

namespace Bitrix\ImConnector\Controller;

use Bitrix\Crm\Component\EntityDetails\TimelineMenuBar\Communications;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\ImConnector\Connectors;
use Bitrix\ImConnector\Library;
use Bitrix\ImConnector\MaxBusiness\FirstMessage;
use Bitrix\ImConnector\Model\StatusConnectorsTable;
use Bitrix\ImConnector\Result;
use Bitrix\ImConnector\Status;
use Bitrix\ImOpenLines;
use Bitrix\ImOpenLines\Config;
use Bitrix\Intranet\ActionFilter\IntranetUser;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\PhoneNumber;

/**
 * The first message to a client of MAX from an element of CRM: the accounts of MAX for business the
 * manager may write from, the check of the recipient and the send itself.
 *
 * Two rights are needed at once: to change the element the message is written from and to take
 * part in the dialogs of the line the account is bound to. The number has to be one of the element:
 * the check of the recipient tells the name of a client of MAX, and nobody looks up a stranger
 * with it.
 */
class MaxBusiness extends Controller
{
	public const
		ERROR_NO_CRM_RIGHT = 'MAXB_NO_CRM_RIGHT',
		ERROR_NO_LINE_RIGHT = 'MAXB_NO_LINE_RIGHT',
		ERROR_ITEM_NOT_FOUND = 'MAXB_ITEM_NOT_FOUND',
		ERROR_PHONE_NOT_OF_ITEM = 'MAXB_PHONE_NOT_OF_ITEM',
		ERROR_CHANNEL_NOT_WORKING = 'MAXB_CHANNEL_NOT_WORKING'
	;

	private const OPTION_LAST_LINE = 'maxbusiness_last_line';

	public function configureActions()
	{
		$prefilters = ['+prefilters' => [new IntranetUser()]];

		return [
			'getOutboundContext' => $prefilters,
			'checkRecipient' => $prefilters,
			'send' => $prefilters,
		];
	}

	public function processBeforeAction(Action $action): bool
	{
		if (
			!Loader::includeModule('imopenlines')
			|| !Loader::includeModule('crm')
			|| !Loader::includeModule('intranet')
		)
		{
			return false;
		}

		return parent::processBeforeAction($action);
	}

	/**
	 * @restMethod imconnector.MaxBusiness.getOutboundContext
	 */
	public function getOutboundContextAction(int $entityTypeId, int $entityId): ?array
	{
		$item = $this->resolveItem($entityTypeId, $entityId);
		if ($item === null)
		{
			return null;
		}

		$accounts = self::readAvailableAccounts($this->getUserId());
		$lastLineId = (int)\CUserOptions::GetOption('imconnector', self::OPTION_LAST_LINE, 0, $this->getUserId());

		return [
			'accounts' => $accounts,
			'lastLineId' => in_array($lastLineId, array_column($accounts, 'lineId'), true) ? $lastLineId : null,
			'phones' => $this->readPhones($item),
		];
	}

	/**
	 * @restMethod imconnector.MaxBusiness.checkRecipient
	 */
	public function checkRecipientAction(int $lineId, string $phone, int $entityTypeId, int $entityId): ?array
	{
		$item = $this->checkLineRight($lineId) && $this->checkChannel($lineId)
			? $this->resolveItem($entityTypeId, $entityId)
			: null
		;
		$phone = $item === null ? null : $this->resolvePhone($item, $phone);
		if ($phone === null)
		{
			return null;
		}

		return $this->unwrap($this->makeFirstMessage()->findRecipient($lineId, $phone));
	}

	/**
	 * @restMethod imconnector.MaxBusiness.send
	 */
	public function sendAction(int $lineId, string $phone, string $text, int $entityTypeId, int $entityId): ?array
	{
		$item = $this->checkLineRight($lineId) && $this->checkChannel($lineId)
			? $this->resolveItem($entityTypeId, $entityId)
			: null
		;
		$phone = $item === null ? null : $this->resolvePhone($item, $phone);
		if ($phone === null)
		{
			return null;
		}

		$sent = $this->unwrap($this->makeFirstMessage()->send($lineId, $phone, $text, $this->getUserId(), $item));
		if ($sent === null)
		{
			return null;
		}

		\CUserOptions::SetOption('imconnector', self::OPTION_LAST_LINE, $lineId, false, $this->getUserId());

		return [
			'chatId' => $sent['chatId'],
			'sessionId' => $sent['sessionId'],
		];
	}

	/**
	 * Whether the user has an account of MAX for business to write from at all: the menu of CRM
	 * shows its item by it.
	 *
	 * The rights of Open Lines are read for the current user whatever user is passed, so the menu of
	 * the current user is the one this answers for.
	 */
	public static function hasAvailableLines(int $userId): bool
	{
		if (!Loader::includeModule('imopenlines'))
		{
			return false;
		}

		return self::readAvailableAccounts($userId) !== [];
	}

	protected function makeFirstMessage(): FirstMessage
	{
		return new FirstMessage();
	}

	/**
	 * Lines whose channel works and whose dialogs the user takes part in, with the state of the
	 * account the form shows before anything is sent.
	 *
	 * The statuses of every line are read by one query and the rights by at most two: the form of
	 * a portal with many lines costs no query per line. The cache of the statuses is not asked, it
	 * holds only the lines read one by one when any was.
	 */
	private static function readAvailableAccounts(int $userId): array
	{
		$rows = StatusConnectorsTable::getList([
			'select' => ['LINE', 'ACTIVE', 'CONNECTION', 'REGISTER', 'ERROR', 'DATA'],
			'filter' => ['=CONNECTOR' => Library::ID_MAXBUSINESS_CONNECTOR],
			'order' => ['ID' => 'ASC'],
		]);

		$working = [];
		while ($row = $rows->fetch())
		{
			$lineId = (int)$row['LINE'];
			// a duplicate row of a line is not the status of it: Status takes the first one as well
			if (array_key_exists($lineId, $working))
			{
				continue;
			}

			$isStatus = $row['ACTIVE'] === 'Y'
				&& $row['CONNECTION'] === 'Y'
				&& $row['REGISTER'] === 'Y'
				&& $row['ERROR'] !== 'Y'
			;
			$account = self::readWorkingAccount($isStatus, $row['DATA']);
			$working[$lineId] = $account === null ? null : ['account' => $account, 'data' => $row['DATA']];
		}

		$working = array_intersect_key(array_filter($working), array_flip(self::readActiveLines(array_keys($working))));
		ksort($working);
		$joinable = array_flip(self::readJoinableLines(array_keys($working), $userId));

		$accounts = [];
		foreach ($working as $lineId => ['account' => $account, 'data' => $data])
		{
			if (!isset($joinable[$lineId]))
			{
				continue;
			}

			// the snapshot is kept escaped for the form of the settings, while this answer is data
			$accounts[] = [
				'lineId' => $lineId,
				'name' => htmlspecialcharsback((string)($account['name'] ?? '')),
				'phone' => htmlspecialcharsback((string)($account['phone'] ?? '')),
				'canWriteFirst' => (bool)($account['canWriteFirst'] ?? false),
				'limitState' => (string)($account['limitState'] ?? ''),
				'b2bSubscriptionState' => (string)(
					$data[Connectors\MaxBusiness::DATA_B2B_SUBSCRIPTION_STATE]
					?? Connectors\MaxBusiness::B2B_SUBSCRIPTION_NONE
				),
			];
		}

		return $accounts;
	}

	/**
	 * A line switched off in Open Lines keeps the status of its connector working, and a session
	 * opened on it has its first message refused only after the client and the chat are created.
	 *
	 * @param int[] $lineIds
	 *
	 * @return int[] Lines of those that are switched on.
	 */
	private static function readActiveLines(array $lineIds): array
	{
		if ($lineIds === [])
		{
			return [];
		}

		return array_map('intval', array_column(ImOpenLines\Model\ConfigTable::getList([
			'select' => ['ID'],
			'filter' => ['@ID' => $lineIds, '=ACTIVE' => 'Y'],
		])->fetchAll(), 'ID'));
	}

	/**
	 * Config::canJoin() for many lines at once: the right to join of the current user, then the
	 * queues of the lines and their authors for the users that right covers.
	 *
	 * @param int[] $lineIds
	 *
	 * @return int[] Lines of those whose dialogs the user may join.
	 */
	private static function readJoinableLines(array $lineIds, int $userId): array
	{
		if ($lineIds === [])
		{
			return [];
		}

		$permission = ImOpenLines\Security\Permissions::createWithCurrentUser()->getPermission(
			ImOpenLines\Security\Permissions::ENTITY_JOIN,
			ImOpenLines\Security\Permissions::ACTION_PERFORM
		);
		$allowedUserIds = ImOpenLines\Security\Helper::getAllowedUserIds($userId, $permission);
		if (!is_array($allowedUserIds))
		{
			return $lineIds;
		}

		if ($allowedUserIds === [])
		{
			return [];
		}

		$queued = ImOpenLines\Model\QueueTable::getList([
			'select' => ['CONFIG_ID'],
			'filter' => ['@CONFIG_ID' => $lineIds, '@USER_ID' => $allowedUserIds],
			'group' => ['CONFIG_ID'],
		])->fetchAll();

		$authored = ImOpenLines\Model\ConfigTable::getList([
			'select' => ['ID'],
			'filter' => ['@ID' => $lineIds, '=MODIFY_USER_ID' => $userId],
		])->fetchAll();

		return array_values(array_unique(array_map(
			'intval',
			array_merge(array_column($queued, 'CONFIG_ID'), array_column($authored, 'ID'))
		)));
	}

	/**
	 * The gateway sees the binding of the account alone: a channel switched off on the line or
	 * broken on the portal is known here and nowhere else.
	 *
	 * @return array|null Snapshot of the account the channel writes from, `null` when it does not work.
	 */
	private static function readAccountOfWorkingChannel(Status $status): ?array
	{
		return self::readWorkingAccount($status->isStatus(), $status->getData());
	}

	private static function readWorkingAccount(bool $isStatus, $data): ?array
	{
		if (!$isStatus)
		{
			return null;
		}

		$account = is_array($data) ? ($data[Connectors\MaxBusiness::DATA_ACCOUNT] ?? null) : null;

		return is_array($account) ? $account : null;
	}

	private function checkChannel(int $lineId): bool
	{
		$status = Status::getInstance(Library::ID_MAXBUSINESS_CONNECTOR, $lineId);
		if (!Config::isConfigActive($lineId) || self::readAccountOfWorkingChannel($status) === null)
		{
			$this->addError(new Error('The channel of the line does not work', self::ERROR_CHANNEL_NOT_WORKING));

			return false;
		}

		return true;
	}

	private function resolveItem(int $entityTypeId, int $entityId): ?ItemIdentifier
	{
		$item = ItemIdentifier::createByParams($entityTypeId, $entityId);
		if ($item === null)
		{
			$this->addError(new Error('The element of CRM is not found', self::ERROR_ITEM_NOT_FOUND));

			return null;
		}

		if (!Container::getInstance()->getUserPermissions($this->getUserId())->item()->canUpdateItemIdentifier($item))
		{
			$this->addError(new Error('No right to change the element of CRM', self::ERROR_NO_CRM_RIGHT));

			return null;
		}

		return $item;
	}

	private function checkLineRight(int $lineId): bool
	{
		if (!Config::canJoin($lineId, null, null, $this->getUserId()))
		{
			$this->addError(new Error('No right to take part in the dialogs of the line', self::ERROR_NO_LINE_RIGHT));

			return false;
		}

		return true;
	}

	/**
	 * The number of the request is compared with the numbers of the element in E.164, the form the
	 * gateway searches by.
	 */
	private function resolvePhone(ItemIdentifier $item, string $phone): ?string
	{
		$phone = self::formatPhone($phone);
		if ($phone === null || !in_array($phone, $this->readPhones($item), true))
		{
			$this->addError(new Error('The number is not one of the element of CRM', self::ERROR_PHONE_NOT_OF_ITEM));

			return null;
		}

		return $phone;
	}

	/**
	 * @return string[] Numbers of the element and of the clients bound to it, in E.164.
	 */
	private function readPhones(ItemIdentifier $item): array
	{
		$phones = [];
		foreach (Communications::createFromItemIdentifier($item)->get() as $communication)
		{
			foreach ($communication['phones'] ?? [] as $phone)
			{
				$formatted = self::formatPhone((string)$phone['value']);
				if ($formatted !== null)
				{
					$phones[] = $formatted;
				}
			}
		}

		return array_values(array_unique($phones));
	}

	private static function formatPhone(string $phone): ?string
	{
		$parsed = PhoneNumber\Parser::getInstance()->parse($phone);

		return $parsed->isValid() ? $parsed->format(PhoneNumber\Format::E164) : null;
	}

	/**
	 * The reason of a refusal of the gateway stays the code of the error: the form explains it.
	 */
	private function unwrap(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			foreach ($result->getErrors() as $error)
			{
				$this->addError(new Error($error->getMessage(), $error->getCode()));
			}

			return null;
		}

		return $result->getResult();
	}

	private function getUserId(): int
	{
		return (int)$this->getCurrentUser()?->getId();
	}
}
