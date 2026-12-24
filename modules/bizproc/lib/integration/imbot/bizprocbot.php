<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\ImBot;

use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\Internal\Integration\AI\Security\ChatHistoryParamsSigner;
use Bitrix\Bizproc\Public\Entity\Document\Workflow;
use Bitrix\Bizproc\Result;
use Bitrix\Bizproc\Starter\Dto\DocumentDto;
use Bitrix\Bizproc\Starter\Enum\Scenario;
use Bitrix\Bizproc\Starter\Result\StartResult;
use Bitrix\Bizproc\Starter\Starter;
use Bitrix\Im\Bot;
use Bitrix\Im\Command;
use Bitrix\Im\Model\BotTable;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\MessageCollection;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Security\Random;
use Bitrix\ImBot\Bot\Base;
use Bitrix\Main\SystemException;
use Bitrix\Main\UserTable;

Loader::includeModule('imbot');

class BizprocBot extends Base
{
	public const MODULE_ID = 'bizproc';
	public const REGISTER_PARAM_NAME = 'name';
	public const REGISTER_PARAM_POSITION = 'position';
	public const REGISTER_PARAM_AVATAR = 'avatar';
	public const REGISTER_PARAM_CODE = 'code';
	public const REGISTER_PARAM_TEMPLATE_ID = 'templateId';

	public const FIELD_BOT_ID = 'BOT_ID';
	public const FIELD_CLASS = 'CLASS';
	public const FIELD_NAME = 'NAME';
	public const FIELD_MESSAGE = 'MESSAGE';
	public const FIELD_DIALOG_ID = 'DIALOG_ID';
	public const FIELD_MESSAGE_TYPE = 'MESSAGE_TYPE';
	public const FIELD_FROM_USER_ID = 'FROM_USER_ID';
	public const FIELD_ID = 'ID';
	public const FIELD_CODE = 'CODE';
	public const FIELD_CHAT_HISTORY_SIGNATURE = 'CHAT_HISTORY_SIGNATURE';
	private const IM_BOT_NEW_MESSAGE_TRIGGER = 'ImBotNewMessageTrigger';
	public const COMMAND_DISCUSS_REPORT = 'discussReport';
	private const FIELD_DOCUMENT_ID = 'DOCUMENT_ID';
	private const MESSAGE_FIELD_TO_CHAT_ID = 'TO_CHAT_ID';
	private const MESSAGE_FIELD_SYSTEM = 'SYSTEM';

	public const ACCESS_DENIED_CODE = 403;

	/**
	 * @var array<string, ?int> ['code' => 123, ...]
	 */
	private static array $botIdsByCodes = [];

	/**
	 * In-process guard so the module-wide discuss command is ensured at most once per request,
	 * keeping the hot IM paths (onMessageAdd) from re-touching the shared command list.
	 */
	private static bool $discussReportCommandEnsured = false;

	private const UNAVAILABLE_TARIFF_ERROR_CODE = 'BP_DESIGNER_UNAVAILABLE_BY_TARIFF';

	/**
	 * @param array{name: string, position?: string, code?: string, avatar?: string} $params
	 *
	 * @return int
	 * @throws \Bitrix\Main\LoaderException
	 */
	public static function register(array $params = []): int
	{
		if (!Loader::includeModule('im') || !Loader::includeModule('imbot'))
		{
			return 0;
		}

		if (!self::isNameFilledInParams($params))
		{
			return 0;
		}

		$lockName = '';
		$code = (string)($params[self::REGISTER_PARAM_CODE] ?? '');
		if ($code !== '')
		{
			$lockName = 'bizprocbot_'.md5($code);
			if (!Application::getConnection()->lock($lockName))
			{
				return 0;
			}

			try
			{
				$botId = self::getBotIdByCode($code, false);
				if ($botId)
				{
					// Bot already created (e.g. by a concurrent call): ensure the module-wide
					// keyboard command exists before bailing out. Registration is idempotent.
					self::ensureDiscussReportCommand();

					return 0;
				}
			}
			finally
			{
				Application::getConnection()->unlock($lockName);
			}
		}

		try
		{
			$code =  $code ?: Random::getStringByAlphabet(10, Random::ALPHABET_ALPHALOWER);
			$avatarId = (int)($params[self::REGISTER_PARAM_AVATAR] ?? 0);
			$templateId = (int)($params[self::REGISTER_PARAM_TEMPLATE_ID] ?? 0);
			$botId = Bot::register([
				'CODE' => $code,
				'TYPE' => Bot::TYPE_BOT,
				'INSTALL_TYPE' => Bot::INSTALL_TYPE_SILENT,
				'MODULE_ID' => self::MODULE_ID,
				'CLASS' => self::class,
				'METHOD_MESSAGE_ADD' => 'onMessageAdd',/** @see BizprocBot::onMessageAdd */
				'METHOD_MESSAGE_UPDATE' => 'onMessageUpdate',/** @see BizprocBot::onMessageUpdate */
				'METHOD_MESSAGE_DELETE' => 'onMessageDelete',/** @see BizprocBot::onMessageDelete */
				'METHOD_BOT_DELETE' => 'onBotDelete',/** @see BizprocBot::onBotDelete */
				'METHOD_WELCOME_MESSAGE' => 'onChatStart',/** @see BizprocBot::onChatStart */
				'PROPERTIES' => [
					'NAME' => (string)($params[self::REGISTER_PARAM_NAME] ?? ''),
					'WORK_POSITION' => (string)($params[self::REGISTER_PARAM_POSITION] ?? ''),
					'PERSONAL_PHOTO' => self::resolveAvatarForCreate($avatarId, $templateId),
				],
			]);

			if ($botId)
			{
				self::$botIdsByCodes[$code] = (int)$botId;
				self::ensureDiscussReportCommand();
			}

			return (int)$botId;
		}
		finally
		{
			if ($lockName)
			{
				Application::getConnection()->unlock($lockName);
			}
		}
	}

	public static function unRegister(int $botId = 0): bool
	{
		if (!Loader::includeModule('im'))
		{
			return false;
		}

		if ($botId)
		{
			self::$botIdsByCodes = [];

			return Bot::unRegister([self::FIELD_BOT_ID => $botId]);
		}

		return self::unregisterAll();
	}

	private static function unregisterAll(): bool
	{
		$result = BotTable::query()
		   ->where(self::FIELD_CLASS, self::class)
		   ->setSelect([self::FIELD_BOT_ID])
		   ->exec()
		;

		$somethingRemoved = false;
		while ($bot = $result->fetch())
		{
			$removed = Bot::unRegister([self::FIELD_BOT_ID => $bot[self::FIELD_BOT_ID] ?? 0]);
			if (!$somethingRemoved && $removed)
			{
				$somethingRemoved = true;
			}
		}

		self::$botIdsByCodes = [];

		return $somethingRemoved;
	}

	/**
	 * @param $messageId
	 * @param $messageFields
	 *
	 * @return bool
	 * @throws ArgumentException
	 * @throws LoaderException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public static function onMessageAdd($messageId, $messageFields): bool
	{
		if (!Loader::includeModule('im') || !Loader::includeModule('imbot'))
		{
			return false;
		}

		// Runtime self-heal for agents released before this feature: their bot was created without
		// the discuss command and no register()/registerOrUpdateByCode() runs for them again. Because
		// the command is module-wide (COMMON, BOT_ID=0), ensuring it once here — on a path every
		// existing agent traverses — makes the keyboard button dispatch for all of them. Guarded, so
		// the shared command list is not re-touched on every incoming message.
		self::ensureDiscussReportCommand();

		$messageFields = (array)$messageFields;
		if (!self::canBotAnswer($messageFields))
		{
			return false;
		}

		$botId = (int)($messageFields[self::FIELD_BOT_ID] ?? 0);
		$chatId = (int)($messageFields[self::MESSAGE_FIELD_TO_CHAT_ID] ?? $messageFields['CHAT_ID'] ?? 0);
		if ($botId === 0 || $chatId === 0)
		{
			return false;
		}

		$preparedMessageFields = $messageFields;
		$preparedMessageFields[self::FIELD_ID] = $messageId;
		$targetMessage = (new Message())->fill(['PARAMS' => $preparedMessageFields['PARAMS'] ?? []]);
		$targetMessage->load($preparedMessageFields);
		if ($targetMessage->getAuthorId() === $botId)
		{
			return false;
		}

		self::readMessage($chatId, $botId, $targetMessage);
		self::sendTyping($chatId, $botId);

		$sentResult = self::handleMessageSent(
			new \Bitrix\Bizproc\Starter\Event(
				parameters: $preparedMessageFields,
			),
		);

		$triggerErrorSent = false;
		if (!$sentResult->isSuccess() && !self::isSomeWorkflowStarted($sentResult))
		{
			$triggerErrorSent = static::sendTriggerErrorMessageIfNeeded($messageFields, $sentResult);
		}

		if (!self::isSomeWorkflowStarted($sentResult) && !$triggerErrorSent)
		{
			if (!self::answerWithBitrixGpt($botId, $messageId))
			{
				$dialogId = (string)($messageFields[self::FIELD_DIALOG_ID] ?? '');
				self::sendError($botId, $dialogId, (string)Loc::getMessage('BIZPROC_IMBOT_BIZPROCBOT_NO_TRIGGERS_ERROR'));
			}
		}

		return true;
	}

	/**
	 * Ensures the single module-wide "discuss report" slash command that backs the keyboard button
	 * for every bizproc bot.
	 *
	 * It is registered once as COMMON with BOT_ID=0, so \Bitrix\Im\Command::findCommands() dispatches
	 * it by name regardless of which bot's chat the button lives in — one global row therefore covers
	 * all agents, including copies released before this feature, without an updater. A per-bot row
	 * would instead grow the globally cached command list linearly with the number of agents and clear
	 * that hot cache on every single registration.
	 *
	 * HIDDEN keeps it out of the slash-command palette (it is only ever reached via the button).
	 *
	 * Idempotent and cache-safe on repeat: the in-process guard short-circuits after the first call,
	 * and Command::register() itself returns the existing id without clearing the command cache when a
	 * bizproc command with this name already exists.
	 */
	private static function ensureDiscussReportCommand(): void
	{
		if (self::$discussReportCommandEnsured)
		{
			return;
		}

		if (!Loader::includeModule('im'))
		{
			return;
		}

		$commandId = Command::register([
			'MODULE_ID' => self::MODULE_ID,
			'BOT_ID' => 0,
			'COMMAND' => self::COMMAND_DISCUSS_REPORT,
			'COMMON' => 'Y',
			'HIDDEN' => 'Y',
			'SONET_SUPPORT' => 'N',
			'EXTRANET_SUPPORT' => 'N',
			'CLASS' => self::class,
			'METHOD_COMMAND_ADD' => 'onCommandAdd',/** @see BizprocBot::onCommandAdd */
			'METHOD_LANG_GET' => 'onCommandLang',/** @see BizprocBot::onCommandLang */
		]);

		if ($commandId)
		{
			self::$discussReportCommandEnsured = true;
		}
	}

	/**
	 * Handles the "discuss report" keyboard command: the clicking manager opens the report
	 * discussion. The report id comes from COMMAND_PARAMS and the actor from FROM_USER_ID;
	 * membership is re-checked server-side by the timeman domain service (COMMAND_PARAMS is
	 * not trusted).
	 *
	 * On success the clicking manager's active client is asked to auto-open the freshly resolved
	 * discussion chat through the im pull facade; the second participant is not notified here.
	 *
	 * @param int|string $messageId
	 * @param array<string, mixed>|mixed $messageFields
	 */
	public static function onCommandAdd($messageId, $messageFields): bool
	{
		$messageFields = (array)$messageFields;
		if ((string)($messageFields['COMMAND'] ?? '') !== self::COMMAND_DISCUSS_REPORT)
		{
			return false;
		}

		$reportId = (int)($messageFields['COMMAND_PARAMS'] ?? 0);
		$senderId = (int)($messageFields[self::FIELD_FROM_USER_ID] ?? 0);
		if ($reportId <= 0 || $senderId <= 0)
		{
			return false;
		}

		// The service is not registered in services, so ServiceLocator::get() resolves it by class name
		// and throws when it is absent. Module updates are not atomic: an older timeman may be installed
		// without this class, and the delivery of the bot message must not become fatal because of that.
		if (
			!Loader::includeModule('timeman')
			|| !class_exists(\Bitrix\Timeman\V2\Internal\Service\ReportDiscussionService::class)
		)
		{
			return false;
		}

		$discussResult = ServiceLocator::getInstance()
			->get(\Bitrix\Timeman\V2\Internal\Service\ReportDiscussionService::class)
			->discuss($reportId, $senderId)
		;

		if (!$discussResult->isSuccess())
		{
			(new \Bitrix\Main\Diag\LoggerFactory())->createById('bizproc.imbot')?->warning(
				'Report discussion failed for reportId={reportId}, senderId={senderId}: {errors}',
				[
					'reportId' => $reportId,
					'senderId' => $senderId,
					'errors' => implode('; ', $discussResult->getErrorMessages()),
				],
			);

			return true;
		}

		$dialogId = (string)($discussResult->getData()['dialogId'] ?? '');
		if (self::isDiscussChatDialogId($dialogId))
		{
			static::openDiscussionChatForSender($senderId, $dialogId);
		}

		return true;
	}

	private static function isDiscussChatDialogId(string $dialogId): bool
	{
		return (bool)preg_match('/^chat\d+$/D', $dialogId);
	}

	/**
	 * Transport boundary for the auto-open: asks the clicking manager's active client to open the
	 * discussion chat via the im pull event. The event class is guarded because module updates are not
	 * atomic (im may still be an older version) - when it is missing the chat is created but not
	 * auto-opened (logged no-op), never a fatal. Isolated as an overridable seam so the gating in
	 * onCommandAdd can be tested without raising a real pull.
	 */
	protected static function openDiscussionChatForSender(int $senderId, string $dialogId): void
	{
		if (
			!Loader::includeModule('im')
			|| !class_exists(\Bitrix\Im\V2\Pull\Event\ApplicationOpenChat::class)
		)
		{
			(new \Bitrix\Main\Diag\LoggerFactory())->createById('bizproc.imbot')?->warning(
				'Auto-open chat pull event is unavailable for senderId={senderId}, dialogId={dialogId}',
				['senderId' => $senderId, 'dialogId' => $dialogId],
			);

			return;
		}

		try
		{
			$sendResult = (new \Bitrix\Im\V2\Pull\Event\ApplicationOpenChat($senderId, $dialogId))->send();
			if (!$sendResult->isSuccess())
			{
				(new \Bitrix\Main\Diag\LoggerFactory())->createById('bizproc.imbot')?->warning(
					'Auto-open chat pull was not sent for senderId={senderId}, dialogId={dialogId}: {errors}',
					[
						'senderId' => $senderId,
						'dialogId' => $dialogId,
						'errors' => implode('; ', $sendResult->getErrorMessages()),
					],
				);
			}
		}
		catch (\Throwable $exception)
		{
			// The event resolves a named pull service, which no class_exists guard can cover
			(new \Bitrix\Main\Diag\LoggerFactory())->createById('bizproc.imbot')?->warning(
				'Auto-open chat pull failed for senderId={senderId}, dialogId={dialogId}: {error}',
				[
					'senderId' => $senderId,
					'dialogId' => $dialogId,
					'error' => $exception->getMessage(),
				],
			);
		}
	}

	/**
	 * @param string $command
	 * @param string|null $lang
	 *
	 * @return array{TITLE: string, PARAMS: string}|false
	 */
	public static function onCommandLang($command, $lang = null): array|false
	{
		$title = Loc::getMessage('BIZPROC_IMBOT_BIZPROCBOT_COMMAND_DISCUSS_REPORT_TITLE', null, $lang);
		if ($title === null || $title === '')
		{
			return false;
		}

		return [
			'TITLE' => $title,
			'PARAMS' => (string)Loc::getMessage('BIZPROC_IMBOT_BIZPROCBOT_COMMAND_DISCUSS_REPORT_PARAMS', null, $lang),
		];
	}

	public static function onChatStart($dialogId, $joinFields): bool
	{
		if (!Loader::includeModule('im'))
		{
			return false;
		}

		$joinFields = (array)$joinFields;
		$botId = (int)($joinFields[self::FIELD_BOT_ID] ?? 0);
		if (empty($botId))
		{
			return false;
		}

		if (self::canBotAnswer($joinFields))
		{
			// @TODO add welcome text

			return true;
		}

		static::addMessage($botId, $dialogId, Loc::getMessage('BIZPROC_IMBOT_BIZPROCBOT_GROUP_CHAT_DENIED'));
		self::leaveChat($dialogId, $botId);

		return false;
	}

	private static function canBotAnswer(array $fields): bool
	{
		$chatType = $fields[self::FIELD_MESSAGE_TYPE] ?? null;

		$allowedTypes = [
			Chat::IM_TYPE_CHAT,
			Chat::IM_TYPE_PRIVATE,
			Chat::IM_TYPE_OPEN,
			Chat::IM_TYPE_COLLAB,
			Chat::IM_TYPE_CHANNEL,
			Chat::IM_TYPE_OPEN_CHANNEL,
		];

		if (defined(Chat::class . '::IM_TYPE_OPEN_COLLAB'))
		{
			$allowedTypes[] = Chat::IM_TYPE_OPEN_COLLAB;
		}

		return in_array($chatType, $allowedTypes, true);
	}

	private static function leaveChat(string $dialogId, int $botId): void
	{
		$chat = Chat::getInstance((int)str_replace('chat', '', $dialogId));
		$chat->deleteUser($botId);
	}

	private static function addMessage(int $botId, string $dialogId, string $message): bool
	{
		/** @var bool|int $messageId */
		$messageId = Bot::addMessage(
			[
				self::FIELD_BOT_ID => $botId,
			],
			[
				self::FIELD_DIALOG_ID => $dialogId,
				self::FIELD_MESSAGE => $message,
			],
		);

		return (bool)$messageId;
	}

	/**
	 * Get bizproc bot names by ids
	 *
	 * @param int $limit
	 *
	 * @return array<int, string>
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public static function getBotNamesByIds(int $limit = 100): array
	{
		if (!Loader::includeModule('im'))
		{
			return [];
		}

		$result = BotTable::query()
			->where(self::FIELD_CLASS, self::class)
			->registerRuntimeField(
			  'USER',
			  new Reference(
				  'USER',
				  UserTable::class,
				  Join::on('this.BOT_ID', 'ref.ID'),
				  ['join_type' => Join::TYPE_INNER]
			  )
			)
			->setSelect([
			  self::FIELD_BOT_ID => self::FIELD_BOT_ID,
			  self::FIELD_NAME => 'USER.NAME',
			])
			->addOrder(self::FIELD_BOT_ID)
			->setLimit($limit)
			->exec()
		;

		$namesByIds = [];
		while ($row = $result->fetch())
		{
			$id = $row[self::FIELD_BOT_ID] ?? null;
			$name = $row[self::FIELD_NAME] ?? null;
			if ($id && $name)
			{
				$namesByIds[$id] = $name;
			}
		}

		return $namesByIds;
	}

	public static function isExistsById(int $botId): bool
	{
		if (!Loader::includeModule('im'))
		{
			return false;
		}

		$row = BotTable::query()
			->where(self::FIELD_CLASS, self::class)
			->where(self::FIELD_BOT_ID, $botId)
			->setLimit(1)
			->setSelect([self::FIELD_BOT_ID])
			->fetch()
		;

		return isset($row[self::FIELD_BOT_ID]);
	}

	private static function sendTriggerErrorMessageIfNeeded(array $messageFields, \Bitrix\Bizproc\Result $sentResult): bool
	{
		foreach ($sentResult->getErrors() as $error)
		{
			if ($error->getCode() === self::UNAVAILABLE_TARIFF_ERROR_CODE)
			{
				return self::sendError(
					(int)$messageFields[self::FIELD_BOT_ID],
					(string)$messageFields[self::FIELD_DIALOG_ID],
					(string)Loc::getMessage('BIZPROC_IMBOT_BIZPROCBOT_UNAVAILABLE_BY_TARIFF'),
				);
			}
			if ($error->getCode() === self::ACCESS_DENIED_CODE)
			{
				return self::sendError(
					(int)$messageFields[self::FIELD_BOT_ID],
					(string)$messageFields[self::FIELD_DIALOG_ID],
					$error->getMessage(),
				);
			}
		}

		return false;
	}

	/**
	 * @param array{name: string, position?: string, code?: string, avatar?: string} $params
	 *
	 * @return int
	 * @throws \Bitrix\Main\LoaderException
	 */
	public static function registerOrUpdateByCode(array $params = []): int
	{
		if (!Loader::includeModule('im') || !Loader::includeModule('imbot'))
		{
			return 0;
		}

		if (!self::isNameFilledInParams($params))
		{
			return 0;
		}

		$code = $params[self::REGISTER_PARAM_CODE] ?? '';
		if (empty($code))
		{
			return self::register($params);
		}

		$botId = self::getBotIdByCode($code);
		if (!$botId)
		{
			return self::register($params);
		}

		// Existing bot (e.g. agent released before this feature): the create branch never runs,
		// so ensure the module-wide keyboard command exists here too. Registration is idempotent.
		self::ensureDiscussReportCommand();

		$updated = Bot::update(
			[self::FIELD_BOT_ID => $botId],
			['PROPERTIES' => self::prepareBotUpdateProperties($params, $botId)],
		);

		return $updated ? (int)$botId : 0;
	}

	public static function getBotIdByCode(string $code, bool $withCache = true): ?int
	{
		if (!Loader::includeModule('im'))
		{
			return null;
		}

		if ($withCache && array_key_exists($code, self::$botIdsByCodes))
		{
			return self::$botIdsByCodes[$code];
		}

		$row = BotTable::query()
		   ->where(self::FIELD_CLASS, self::class)
		   ->where(self::FIELD_CODE, $code)
		   ->setLimit(1)
		   ->setSelect([self::FIELD_BOT_ID])
		   ->fetch()
		;

		self::$botIdsByCodes[$code] = empty($row[self::FIELD_BOT_ID]) ? null : (int)$row[self::FIELD_BOT_ID];

		return self::$botIdsByCodes[$code];
	}

	/**
	 * Bulk variant of getBotIdByCode: resolves many bot codes with a single query and warms the cache.
	 *
	 * @param string[] $codes
	 * @return array<string, int> Map of [code => botId] only for codes bound to an existing bot.
	 */
	public static function getBotIdsByCodes(array $codes): array
	{
		if (!Loader::includeModule('im'))
		{
			return [];
		}

		$result = [];
		$codesToQuery = [];

		foreach ($codes as $code)
		{
			$code = (string)$code;
			if ($code === '')
			{
				continue;
			}

			if (array_key_exists($code, self::$botIdsByCodes))
			{
				if (self::$botIdsByCodes[$code] !== null)
				{
					$result[$code] = self::$botIdsByCodes[$code];
				}

				continue;
			}

			$codesToQuery[$code] = $code;
		}

		if (empty($codesToQuery))
		{
			return $result;
		}

		$rows = BotTable::query()
			->where(self::FIELD_CLASS, self::class)
			->whereIn(self::FIELD_CODE, array_values($codesToQuery))
			->setSelect([self::FIELD_BOT_ID, self::FIELD_CODE])
			->fetchAll()
		;

		foreach ($rows as $row)
		{
			$code = (string)($row[self::FIELD_CODE] ?? '');
			if ($code === '')
			{
				continue;
			}

			$botId = empty($row[self::FIELD_BOT_ID]) ? null : (int)$row[self::FIELD_BOT_ID];
			self::$botIdsByCodes[$code] = $botId;
			unset($codesToQuery[$code]);

			if ($botId !== null)
			{
				$result[$code] = $botId;
			}
		}

		// codes without a bot row: cache null to avoid re-querying them later
		foreach ($codesToQuery as $code)
		{
			self::$botIdsByCodes[$code] = null;
		}

		return $result;
	}

	private static function isNameFilledInParams(array $params): bool
	{
		return !empty((string)($params[self::REGISTER_PARAM_NAME] ?? null));
	}

	/**
	 * Avatar for bot creation: the wizard-supplied avatar wins; otherwise the agent default
	 * (or null for non-agent bots, which keeps the previous behavior).
	 *
	 * @return array|null File array for CUser::Add, or null.
	 */
	private static function resolveAvatarForCreate(int $avatarId, int $templateId): ?array
	{
		if (self::isCorrectAvatarFileId($avatarId))
		{
			return \CFile::makeFileArray($avatarId);
		}

		return AiAgentBotAvatar::getFileArrayByTemplateId($templateId);
	}

	private static function prepareBotUpdateProperties(array $params, int $botId): array
	{
		$botPropertiesToUpdate = [
			'NAME' => (string)($params[self::REGISTER_PARAM_NAME] ?? ''),
			'WORK_POSITION' => (string)($params[self::REGISTER_PARAM_POSITION] ?? ''),
		];

		$avatarId = (int)($params[self::REGISTER_PARAM_AVATAR] ?? 0);
		if ($avatarId > 0 && self::isCorrectAvatarFileId($avatarId))
		{
			$botPropertiesToUpdate['PERSONAL_PHOTO'] = \CFile::CloneFile($avatarId);

			return $botPropertiesToUpdate;
		}

		$templateId = (int)($params[self::REGISTER_PARAM_TEMPLATE_ID] ?? 0);
		if (AiAgentBotAvatar::resolvePathByTemplateId($templateId) === null)
		{
			$botPropertiesToUpdate['DELETE_PERSONAL_PHOTO'] = 'Y';
		}
		elseif (method_exists(self::class, 'botHasPhoto') && !self::botHasPhoto($botId))
		{
			$defaultAvatarId = AiAgentBotAvatar::getFileIdByTemplateId($templateId);
			if ($defaultAvatarId !== null)
			{
				$botPropertiesToUpdate['PERSONAL_PHOTO'] = $defaultAvatarId;
			}
		}

		return $botPropertiesToUpdate;
	}

	private static function handleMessageSent(\Bitrix\Bizproc\Starter\Event $event): \Bitrix\Bizproc\Result
	{
		$messageFields = $event->getParameters();
		$messageId = (int)($messageFields[BizprocBot::FIELD_ID] ?? 0);
		$botId = (int)($messageFields[BizprocBot::FIELD_BOT_ID] ?? 0);
		$messageAuthorId = (int)($messageFields[BizprocBot::FIELD_FROM_USER_ID] ?? 0);

		$result = new Result();
		if ($messageId <= 0 || $botId <= 0 || $messageAuthorId <= 0)
		{
			$result->addError(new Error('bot not configured correctly.'));

			return $result;
		}

		$document = Workflow::getComplexId((string)$messageId);
		$documentType = Workflow::getComplexType();
		$messageFields[self::FIELD_DOCUMENT_ID] = $document;
		// the chatHistory context of ai gives the history only for a pair the bot has signed here
		$messageFields[self::FIELD_CHAT_HISTORY_SIGNATURE] = (new ChatHistoryParamsSigner())->sign($messageId, $botId);

		return Starter::getByScenario(Scenario::onEvent)
			->addEvent(
				code: self::IM_BOT_NEW_MESSAGE_TRIGGER,
				documents: [new DocumentDto($document, $documentType)],
				parameters: $messageFields,
				eventType: \CBPDocumentEventType::Trigger,
				userId: $messageAuthorId,
			)
			->setParameters($messageFields)
			->start()
		;
	}

	private static function sendTyping(int $chatId, int $botId): void
	{
		if (
			!enum_exists(Chat\InputAction\Type::class)
			|| !method_exists(Chat\InputAction\Action::class, 'notify')
		)
		{
			return;
		}

		$action = new Chat\InputAction\Action(Chat::getInstance($chatId), Chat\InputAction\Type::Writing);
		$action->setContextUser($botId)->notify();
		if (Loader::includeModule('pull'))
		{
			\Bitrix\Pull\Event::send();
		}
	}

	private static function isSomeWorkflowStarted(\Bitrix\Bizproc\Result $startResult): bool
	{
		return $startResult instanceof StartResult && !empty($startResult->getWorkflowIds());
	}

	private static function readMessage(int $chatId, int $botId, Message $message): void
	{
		$chat = Chat::getInstance($chatId);
		if ($chat->getRelationByUserId($botId))
		{
			$messages = (new MessageCollection())->add($message);
			$chat
				->withContextUser($botId)
				->readMessages($messages, true)
			;
		}
	}

	private static function sendError(int $botId, string $dialogId, string $message): bool
	{
		/** @var bool|int $messageId */
		$messageId = Bot::addMessage(
			[
				self::FIELD_BOT_ID => $botId,
			],
			[
				self::FIELD_DIALOG_ID => $dialogId,
				self::FIELD_MESSAGE => $message,
				self::MESSAGE_FIELD_SYSTEM => 'Y',
			],
		);

		return (bool)$messageId;
	}

	private static function isCorrectAvatarFileId(int $fileId): bool
	{
		if (empty($fileId))
		{
			return false;
		}

		$fileArray = \CFile::makeFileArray($fileId);
		$maxWidth = (int)Option::get('main', 'profile_image_width', 0);
		$maxHeight = (int)Option::get('main', 'profile_image_height', 0);
		$maxSize = (int)Option::get('main', 'profile_image_size', 0);

		$error = \CFile::CheckImageFile($fileArray, $maxSize, $maxWidth, $maxHeight);

		return empty($error);
	}

	/**
	 * @param int $botId
	 * @param int $messageId
	 *
	 * @return bool true — answer initiated; false — need to call NO_TRIGGERS_ERROR.
	 * @throws ArgumentException
	 * @throws LoaderException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	private static function answerWithBitrixGpt(int $botId, int $messageId): bool
	{
		if (!Loader::includeModule('aiassistant'))
		{
			return false;
		}

		if (!\Bitrix\AiAssistant\Config\Feature::getInstance()->isBitrixGptV2Available())
		{
			return false;
		}

		if (!self::hasLaunchedTemplateForBot($botId))
		{
			return false;
		}

		$original = \Bitrix\AiAssistant\Core\Im\ImBot::getMessageById($messageId);
		if ($original === null)
		{
			return false;
		}

		$dto = new \Bitrix\AiAssistant\Core\Dto\MessageDto(
			id: $original->id,
			chatId: $original->chatId,
			authorId: $original->authorId,
			type: $original->type,
			content: $original->content,
			params: [...$original->params, 'senderBotId' => $botId],
			dateCreate: $original->dateCreate,
		);

		try
		{
			\Bitrix\Main\DI\ServiceLocator::getInstance()
				->get(\Bitrix\AiAssistant\Core\Service\AiBot::class)
				->handleIncomingMessage($dto);
		}
		catch (\Throwable $e)
		{
			(new \Bitrix\Main\Diag\LoggerFactory())->createById('bizproc.imbot')?->warning(
				'BitrixGPT fallback failed for botId={botId}, messageId={messageId}: {error}',
				['botId' => $botId, 'messageId' => $messageId, 'error' => $e->getMessage()],
			);

			return false;
		}

		return true;
	}

	/**
	 * @throws LoaderException
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	private static function hasLaunchedTemplateForBot(int $botId): bool
	{
		if (!Loader::includeModule('imbot'))
		{
			return false;
		}

		$botRow = BotTable::query()
			->where(self::FIELD_BOT_ID, $botId)
			->where(self::FIELD_CLASS, self::class)
			->setSelect(['CODE'])
			->fetch()
		;

		if (!$botRow)
		{
			return false;
		}

		$code = (string)($botRow['CODE'] ?? '');
		if (!preg_match('/\d+/', $code, $matches))
		{
			return false;
		}

		$templateId = (int)$matches[0];
		if ($templateId <= 0)
		{
			return false;
		}

		$template = \Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable::getRow([
			'filter' => ['=ID' => $templateId],
			'select' => ['ID'],
		]);

		return $template !== null;
	}
}
