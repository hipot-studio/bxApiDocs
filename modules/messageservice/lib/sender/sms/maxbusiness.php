<?php

declare(strict_types=1);

namespace Bitrix\MessageService\Sender\Sms;

use Bitrix\ImConnector\Connector;
use Bitrix\ImConnector\Status;
use Bitrix\ImOpenLines\Model\ConfigTable;
use Bitrix\ImOpenLines\Model\QueueTable;
use Bitrix\ImOpenLines\Security\Helper;
use Bitrix\ImOpenLines\Security\Permissions;
use Bitrix\Main\Application;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\PhoneNumber\Format;
use Bitrix\Main\PhoneNumber\Parser;
use Bitrix\MessageService\Integration\Crm;
use Bitrix\MessageService\Internal\Entity\MessageTable;
use Bitrix\MessageService\Internal\Service\MaxBusiness\Outbound;
use Bitrix\MessageService\Message;
use Bitrix\MessageService\MessageStatus;
use Bitrix\MessageService\Sender;

/**
 * The first message to a client of MAX for business: it goes through the open line, so the client gets a session
 * of the line bound to the element of CRM and the answer of the client comes to the same chat.
 *
 * @see \Bitrix\ImConnector\MaxBusiness\FirstMessage
 */
class MaxBusiness extends Sender\BaseConfigurable
{
	public const ID = 'maxbusiness';
	public const NAME = 'MAX';

	public const ERROR_LINE_NOT_WORKING = 'MAXBUSINESS_LINE_NOT_WORKING';
	public const ERROR_EMPTY_TEXT = 'MAXBUSINESS_EMPTY_TEXT';
	public const ERROR_INVALID_PHONE = 'MAXBUSINESS_INVALID_PHONE';
	public const ERROR_NO_ITEM = 'MAXBUSINESS_NO_ITEM';
	public const ERROR_NO_MANAGER = 'MAXBUSINESS_NO_MANAGER';
	public const ERROR_NO_LINE_ACCESS = 'MAXBUSINESS_NO_LINE_ACCESS';

	/** @see \Bitrix\ImConnector\Library::ERROR_CONNECTOR_DELETE_MESSAGE the error of a deletion, not of a delivery */
	private const ERROR_OF_DELETION = 'CONNECTOR_ERROR_DELETE_MESSAGE';

	/**
	 * The codes of a refusal, by the reason a user reads.
	 * Any other code is shown as it is, inside the common phrase.
	 *
	 * @see \Bitrix\ImConnector\MaxBusiness\FirstMessage codes of the first message
	 * @see \Bitrix\ImConnectorServer\Connectors\MaxBusiness\RecipientCheck refusals of the recipient
	 * @see \Bitrix\ImConnector\Provider\ImConnectorServer\Output::ERROR_NETWORK the connector server is not reached
	 */
	private const REASON_BY_CODE = [
		'not_in_max' => 'NOT_IN_MAX',
		'subscription_inactive' => 'SUBSCRIPTION_INACTIVE',
		'no_right' => 'NO_RIGHT',
		'limit_reached' => 'LIMIT_REACHED',
		'rate_limited' => 'RATE_LIMITED',
		'too.many.requests' => 'RATE_LIMITED',
		'internal.error' => 'REMOTE_UNAVAILABLE',
		'ERROR_MAXB_REMOTE_UNAVAILABLE' => 'REMOTE_UNAVAILABLE',
		'NETWORK_ERROR' => 'REMOTE_UNAVAILABLE',
		'ERROR_MAXB_RECIPIENT_NOT_RESOLVED' => 'REMOTE_UNAVAILABLE',
		'ERROR_MAXB_ACCOUNT_NOT_FOUND' => 'LINE_NOT_WORKING',
		'ERROR_MAXB_ORG_NOT_CONNECTED' => 'LINE_NOT_WORKING',
		'ERROR_MAXB_CLIENT_NOT_SAVED' => 'CLIENT_NOT_SAVED',
		'ERROR_MAXB_SESSION_NOT_OPENED' => 'SESSION_NOT_OPENED',
		'ERROR_MAXB_MESSAGE_NOT_ADDED' => 'MESSAGE_NOT_ADDED',
		'ERROR_MAXB_FIRST_MESSAGE_EMPTY_TEXT' => 'EMPTY_TEXT',
		'MAXBUSINESS_ITEM_INVALID' => 'NO_ITEM',
		self::ERROR_LINE_NOT_WORKING => 'LINE_NOT_WORKING',
		self::ERROR_INVALID_PHONE => 'INVALID_PHONE',
		self::ERROR_EMPTY_TEXT => 'EMPTY_TEXT',
		self::ERROR_NO_ITEM => 'NO_ITEM',
		self::ERROR_NO_MANAGER => 'NO_MANAGER',
		self::ERROR_NO_LINE_ACCESS => 'NO_LINE_ACCESS',
	];

	/**
	 * The gateway may report the delivery or the refusal of the first message from inside the very sending, by a
	 * request of its own: the record does not know its chat message yet, so the status waits here for the sending.
	 */
	private const EARLY_STATUS_CACHE_DIR = '/messageservice/maxbusiness/early_status';
	/** How long an early status waits for the sending to end, seconds */
	private const EARLY_STATUS_TTL = 300;
	/**
	 * How long a line counts as sending, seconds: only then a status of an unknown chat message is kept. The delivery
	 * of a reply of an operator of the line is kept too meanwhile, so the window only covers the timeouts of a sending:
	 * the check of the recipient inside the first message waits for the gateway up to a minute, the sending follows.
	 */
	private const SENDING_TTL = 90;

	/** @var array<int, array{status: int, code: string}> Early statuses kept by this process, by the chat message */
	private static array $earlyStatuses = [];
	/** @var array<int, true> Lines this process is sending from */
	private static array $sendingLines = [];

	/** @var array<int, array>|null Accounts of the working lines by the line, read once per sender. */
	private ?array $workingLines = null;

	public static function isSupported()
	{
		if (Application::getInstance()->getLicense()->getRegion() !== 'ru')
		{
			return false;
		}

		return parent::isSupported();
	}

	/**
	 * The connector list of imconnector already applies the feature flag and the regional allow list.
	 */
	public static function isFeatureEnabled(): bool
	{
		if (!Loader::includeModule('imconnector'))
		{
			return false;
		}

		return array_key_exists(self::ID, Connector::getListConnectorReal(false, false));
	}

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
		$result = [];
		foreach ($this->getWorkingLines() as $lineId => $account)
		{
			// the snapshot of the account is kept escaped for the form of the settings of the line
			$accountName = htmlspecialcharsback((string)($account['name'] ?? ''));

			$result[] = [
				'id' => (string)$lineId,
				'name' => $accountName !== ''
					? $accountName
					: (string)Loc::getMessage('MESSAGESERVICE_SENDER_SMS_MAXBUSINESS_FROM_LINE', [
						'#LINE_ID#' => $lineId,
					]),
			];
		}

		return $result;
	}

	public function canUse()
	{
		return $this->isRegistered();
	}

	public function isRegistered()
	{
		return $this->getWorkingLines() !== [];
	}

	/**
	 * Every message opens a session of the open line with an operator, which a mass mailing must not do.
	 */
	public function isMailingSupported(): bool
	{
		return false;
	}

	public function getExternalManageUrl()
	{
		return '';
	}

	public function getManageUrl(): string
	{
		$contactCenterUrl = \Bitrix\MessageService\Integration\ImOpenLines::getContactCenterUrl();
		if ($contactCenterUrl === '')
		{
			return '';
		}

		return $contactCenterUrl . 'connector/?ID=' . self::ID;
	}

	public function getMessageStatus(array $messageFields)
	{
		return new Sender\Result\MessageStatus();
	}

	public function register(array $fields)
	{
	}

	public function getOwnerInfo()
	{
	}

	public function isTemplatesBased(): bool
	{
		return false;
	}

	public function sendMessage(array $messageFields): Sender\Result\SendMessage
	{
		$result = new Sender\Result\SendMessage();

		$from = (string)($messageFields['MESSAGE_FROM'] ?? '');
		if (!$this->isCorrectFrom($from))
		{
			return $result->addError(self::makeError(self::ERROR_LINE_NOT_WORKING));
		}

		$text = $this->prepareMessageBodyForSend((string)($messageFields['MESSAGE_BODY'] ?? ''));
		if ($text === '')
		{
			return $result->addError(self::makeError(self::ERROR_EMPTY_TEXT));
		}

		$phone = Parser::getInstance()->parse((string)($messageFields['MESSAGE_TO'] ?? ''));
		if (!$phone->isValid())
		{
			return $result->addError(self::makeError(self::ERROR_INVALID_PHONE));
		}

		$item = $this->findItem($messageFields['MESSAGE_HEADERS'] ?? null);
		if ($item === null)
		{
			return $result->addError(self::makeError(self::ERROR_NO_ITEM));
		}

		[$entityTypeId, $entityId] = $item;
		$managerId = (int)($messageFields['AUTHOR_ID'] ?? 0);
		if ($managerId <= 0)
		{
			$managerId = (int)Crm::getResponsibleId($entityTypeId, $entityId);
		}
		if ($managerId <= 0)
		{
			return $result->addError(self::makeError(self::ERROR_NO_MANAGER));
		}
		if (!$this->canJoinLine((int)$from, $managerId))
		{
			return $result->addError(self::makeError(self::ERROR_NO_LINE_ACCESS));
		}

		self::markLineSending((int)$from);
		$sent = ServiceLocator::getInstance()->get(Outbound::class)->send(
			(int)$from,
			$phone->format(Format::E164),
			$text,
			$managerId,
			$entityTypeId,
			$entityId,
		);
		if (!$sent->isSuccess())
		{
			return $result->addErrors($this->localizeErrors($sent->getErrors()));
		}

		$messageId = (int)($sent->getData()['messageId'] ?? 0);
		if ($messageId <= 0)
		{
			return $result->setStatus(MessageStatus::SENT);
		}

		$result->setExternalId((string)$messageId);
		$early = self::takeEarlyStatus($messageId);
		if ($early !== null && $early['status'] === MessageStatus::ERROR)
		{
			$recordId = (int)($messageFields['ID'] ?? 0);
			if ($recordId <= 0)
			{
				// a direct sending stores the ID of the chat message whatever the result
				return $result->addError(self::makeError($early['code']));
			}

			// the queue stores the ID of the chat message of a successful result only: the record ends up as after a
			// refusal that comes later, the reason first, then the status
			MessageTable::update($recordId, ['EXEC_ERROR' => self::makeError($early['code'])->getMessage()]);

			return $result->setStatus(MessageStatus::ERROR);
		}

		return $result->setStatus($early['status'] ?? MessageStatus::SENT);
	}

	/**
	 * Handler of imconnector:OnReceivedStatusDelivery: the message of the chat of the line has reached MAX.
	 */
	public static function onReceivedStatusDelivery(Event $event): bool
	{
		$params = $event->getParameters();
		if (($params['connector'] ?? null) !== self::ID)
		{
			return false;
		}

		$chatMessageId = $params['im']['message_id'] ?? null;
		$message = self::loadByChatMessageId($chatMessageId);
		if ($message === null)
		{
			self::keepEarlyStatus($chatMessageId, $params['line'] ?? null, MessageStatus::DELIVERED, '');

			return false;
		}
		if ($message->getStatusId() < MessageStatus::DELIVERED)
		{
			return $message->updateStatus(MessageStatus::DELIVERED);
		}

		return false;
	}

	/**
	 * Handler of imconnector:OnReceivedError: MAX has refused the message of the chat of the line.
	 */
	public static function onReceivedError(Event $event): bool
	{
		$params = $event->getParameters();
		if (
			($params['connector'] ?? null) !== self::ID
			|| ($params['code'] ?? null) === self::ERROR_OF_DELETION
		)
		{
			return false;
		}

		$chatMessageId = $params['messageId'] ?? null;
		$message = self::loadByChatMessageId($chatMessageId);
		if ($message === null)
		{
			self::keepEarlyStatus($chatMessageId, $params['line'] ?? null, MessageStatus::ERROR, self::readRefusalCode($params));

			return false;
		}
		if (!in_array((int)$message->getStatusId(), [MessageStatus::DELIVERED, MessageStatus::ERROR], true))
		{
			// the reason goes first: the change of the status shows it in CRM
			$message->update(['EXEC_ERROR' => self::makeError(self::readRefusalCode($params))->getMessage()]);

			return $message->updateStatus(MessageStatus::ERROR);
		}

		return false;
	}

	/**
	 * The code of the gateway when it has told one, the code of the open line otherwise.
	 */
	private static function readRefusalCode(array $params): string
	{
		$reason = is_array($params['params'] ?? null) ? ($params['params']['reason'] ?? null) : null;
		if (is_scalar($reason) && (string)$reason !== '')
		{
			return (string)$reason;
		}

		$code = $params['code'] ?? null;

		return is_scalar($code) ? (string)$code : '';
	}

	/**
	 * A status of a chat message no record knows yet is kept only while its line is sending, since the delivery of
	 * every message of the line comes here. The first status wins, as it does for a record.
	 */
	private static function keepEarlyStatus(mixed $chatMessageId, mixed $lineId, int $status, string $code): void
	{
		$chatMessageId = is_scalar($chatMessageId) ? (int)$chatMessageId : 0;
		$lineId = is_scalar($lineId) ? (int)$lineId : 0;
		if ($chatMessageId <= 0 || $lineId <= 0 || !self::isLineSending($lineId))
		{
			return;
		}

		$key = 'message_' . $chatMessageId;
		if (isset(self::$earlyStatuses[$chatMessageId]) || self::readShared($key, self::EARLY_STATUS_TTL) !== null)
		{
			return;
		}

		$value = ['status' => $status, 'code' => $code];
		self::$earlyStatuses[$chatMessageId] = $value;
		self::writeShared($key, $value, self::EARLY_STATUS_TTL);
	}

	/**
	 * @return array{status: int, code: string}|null
	 */
	private static function takeEarlyStatus(int $chatMessageId): ?array
	{
		$key = 'message_' . $chatMessageId;
		$value = self::$earlyStatuses[$chatMessageId] ?? self::readShared($key, self::EARLY_STATUS_TTL);
		if ($value === null)
		{
			return null;
		}

		unset(self::$earlyStatuses[$chatMessageId]);
		Cache::createInstance()->clean($key, self::EARLY_STATUS_CACHE_DIR);

		$status = (int)($value['status'] ?? 0);
		if (!in_array($status, [MessageStatus::DELIVERED, MessageStatus::ERROR], true))
		{
			return null;
		}

		return ['status' => $status, 'code' => (string)($value['code'] ?? '')];
	}

	/**
	 * The mark is left to expire rather than removed: another sending of the same line may still be in progress.
	 */
	private static function markLineSending(int $lineId): void
	{
		self::$sendingLines[$lineId] = true;
		self::writeShared('line_' . $lineId, ['sending' => true], self::SENDING_TTL);
	}

	private static function isLineSending(int $lineId): bool
	{
		return isset(self::$sendingLines[$lineId]) || self::readShared('line_' . $lineId, self::SENDING_TTL) !== null;
	}

	private static function readShared(string $key, int $ttl): ?array
	{
		$cache = Cache::createInstance();
		if (!$cache->initCache($ttl, $key, self::EARLY_STATUS_CACHE_DIR))
		{
			return null;
		}

		$value = $cache->getVars();

		return is_array($value) ? $value : null;
	}

	private static function writeShared(string $key, array $value, int $ttl): void
	{
		$cache = Cache::createInstance();
		$cache->clean($key, self::EARLY_STATUS_CACHE_DIR);
		if ($cache->startDataCache($ttl, $key, self::EARLY_STATUS_CACHE_DIR))
		{
			$cache->endDataCache($value);
		}
	}

	private static function loadByChatMessageId(mixed $chatMessageId): ?Message
	{
		if (!is_scalar($chatMessageId) || (int)$chatMessageId <= 0)
		{
			return null;
		}

		return Message::loadByExternalId(self::ID, (string)(int)$chatMessageId);
	}

	/**
	 * @return array{int, int}|null The element of CRM the message is bound to: the first binding is the root one.
	 */
	private function findItem(mixed $headers): ?array
	{
		$bindings = is_array($headers) && is_array($headers['bindings'] ?? null) ? $headers['bindings'] : [];
		foreach ($bindings as $binding)
		{
			$entityTypeId = is_array($binding) ? (int)($binding['OWNER_TYPE_ID'] ?? 0) : 0;
			$entityId = is_array($binding) ? (int)($binding['OWNER_ID'] ?? 0) : 0;
			if ($entityTypeId > 0 && $entityId > 0)
			{
				return [$entityTypeId, $entityId];
			}
		}

		return null;
	}

	/**
	 * @param Error[] $errors Errors of the first message.
	 * @return Error[] The same codes with the reason readable by a user.
	 */
	private function localizeErrors(array $errors): array
	{
		return array_map(fn(Error $error): Error => self::makeError((string)$error->getCode()), $errors);
	}

	private static function makeError(string $code): Error
	{
		$reason = self::REASON_BY_CODE[$code] ?? null;
		if ($reason !== null)
		{
			$message = Loc::getMessage('MESSAGESERVICE_SENDER_SMS_MAXBUSINESS_ERROR_' . $reason);
		}
		else
		{
			$message = Loc::getMessage('MESSAGESERVICE_SENDER_SMS_MAXBUSINESS_ERROR_UNKNOWN', ['#CODE#' => $code]);
		}

		return new Error((string)$message, $code);
	}

	/**
	 * Whether the user may write to clients from the line: the same check the sender makes for the operator.
	 */
	public function canUserJoinLine(int $lineId, int $userId): bool
	{
		return $lineId > 0 && $userId > 0 && $this->canJoinLine($lineId, $userId);
	}

	/**
	 * Config::canJoin() of the open line for the operator: the first message puts the operator into the chat of the
	 * client with its history. Config::canJoin() reads the role of the current user, and the queue sends without one,
	 * so the role here is the role of the operator.
	 */
	private function canJoinLine(int $lineId, int $userId): bool
	{
		$allowedUserIds = Helper::getAllowedUserIds(
			$userId,
			Permissions::createWithUserId($userId)->getPermission(
				Permissions::ENTITY_JOIN,
				Permissions::ACTION_PERFORM,
			),
		);
		if (!is_array($allowedUserIds))
		{
			return true;
		}
		if ($allowedUserIds === [])
		{
			return false;
		}

		$queued = QueueTable::getList([
			'select' => ['ID'],
			'filter' => ['=CONFIG_ID' => $lineId, '@USER_ID' => $allowedUserIds],
			'limit' => 1,
		])->fetch();
		if ($queued)
		{
			return true;
		}

		return (bool)ConfigTable::getList([
			'select' => ['ID'],
			'filter' => ['=ID' => $lineId, '=MODIFY_USER_ID' => $userId],
			'limit' => 1,
		])->fetch();
	}

	/**
	 * A working line: the connector works, the account of MAX is known and the line is active.
	 *
	 * @return array<int, array> Accounts of the working lines by the line, in the order of their connection.
	 */
	private function getWorkingLines(): array
	{
		// the sender is one per hit, and lists of senders ask it for its numbers many times
		$this->workingLines ??= $this->readWorkingLines();

		return $this->workingLines;
	}

	/**
	 * @return array<int, array>
	 */
	private function readWorkingLines(): array
	{
		if (!Loader::includeModule('imconnector') || !Loader::includeModule('imopenlines'))
		{
			return [];
		}

		$accounts = [];
		foreach (Status::getInstanceAllLine(self::ID) as $lineId => $status)
		{
			$data = $status->getData();
			$account = is_array($data) ? ($data['account'] ?? null) : null;
			if ($status->isStatus() && is_array($account))
			{
				$accounts[(int)$lineId] = $account;
			}
		}

		if ($accounts === [])
		{
			return [];
		}

		$activeLines = array_column(ConfigTable::getList([
			'select' => ['ID'],
			'filter' => ['@ID' => array_keys($accounts), '=ACTIVE' => 'Y'],
		])->fetchAll(), 'ID');

		return array_intersect_key($accounts, array_flip(array_map('intval', $activeLines)));
	}
}
