<?php

namespace Bitrix\AiAssistant\Core\Im;

use Bitrix\AiAssistant\Core\Helper\ChatScenarioHelper;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Config\ChatConfig;
use Bitrix\AiAssistant\Core\Dto\AnswerPayloadDto;
use Bitrix\AiAssistant\Core\Dto\CommandMessageDto;
use Bitrix\AiAssistant\Core\Dto\MessageDto;
use Bitrix\AiAssistant\Core\Dto\OutboundFileDeliveryReportDto;
use Bitrix\AiAssistant\Core\Dto\ReactionDto;
use Bitrix\AiAssistant\Core\Dto\RepeatUsageContextDto;
use Bitrix\AiAssistant\Core\Dto\RepeatUsageStateDto;
use Bitrix\AiAssistant\Core\Enum\ButtonStyle;
use Bitrix\AiAssistant\Core\Enum\ChatMode;
use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\AiAssistant\Core\Enum\UserPlatform;
use Bitrix\AiAssistant\Core\Helper\AttachmentMetadataSnapshotBuilder;
use Bitrix\AiAssistant\Core\Im\Param\RepeatUsageContextParam;
use Bitrix\AiAssistant\Core\Im\Param\RequestTemplateParam;
use Bitrix\AiAssistant\Core\Im\Payload\AnswerPayloadAssembler;
use Bitrix\AiAssistant\Core\Message\DefaultMessage;
use Bitrix\AiAssistant\Core\Message\ErrorMessage;
use Bitrix\AiAssistant\Core\Message\Message;
use Bitrix\AiAssistant\Core\Message\MessageCollection;
use Bitrix\AiAssistant\Core\Message\MessageFilter;
use Bitrix\AiAssistant\Core\Message\StatusMessage;
use Bitrix\AiAssistant\Core\Model\MessageParamsTable;
use Bitrix\AiAssistant\Core\Regeneration\Service\RegenerationService;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\AiAssistant\Core\Service\Bot\MessageRedirectService;
use Bitrix\AiAssistant\Core\Service\Bot\SourceMarkerConverter;
use Bitrix\AiAssistant\Core\Service\Command\BaseCommand;
use Bitrix\AiAssistant\Core\Service\Command\CommandProcessor;
use Bitrix\AiAssistant\Core\Service\RequestTemplateParser;
use Bitrix\AiAssistant\DataProviders\History\BbCode\IdPreservingDecoder;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Integrations\Timeman\WorkTime;
use Bitrix\AiAssistant\RemoteMcp\Contract\McpSelectionContract;
use Bitrix\AiAssistant\RemoteMcp\Service\ChatMcpSelectionState;
use Bitrix\Im\Bot;
use Bitrix\Im\Bot\Keyboard;
use Bitrix\Im\Command;
use Bitrix\Im\Model\BotTable;
use Bitrix\Im\Model\CommandTable;
use Bitrix\Im\Model\RelationTable;
use Bitrix\Im\V2;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\CopilotChat;
use Bitrix\Im\V2\Message\BlocksBuilder\BuilderService;
use Bitrix\Im\V2\Message\Delete\DeleteService;
use Bitrix\Im\V2\Message\Delete\DeletionMode;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Im\V2\Service\Context;
use Bitrix\ImBot\Bot\Base;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Intranet\Component\UserProfile\ProfilePost;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\EventManager;
use Bitrix\Main\IO\File;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;
use Bitrix\Main\Web\UserAgent\Browser;
use Throwable;


Loc::loadMessages(__FILE__);

class ImBot extends Base
{
	private const SORT_FOR_REGISTER_EVENT = 99;
	private const BOT_REGISTER_LOCK_NAME = 'aiassistant_bot_register';
	private const BOT_REGISTER_LOCK_TIMEOUT = 5;
	protected const PRIVATE_CHAT_PARAMS_BATCH_SIZE = 500;
	private const BOT_OPTION_PLANNER_MESSAGE_DISABLED = 'planner_message_disabled';

	public const BOT_CODE = 'AiAssistantBot';
	public const MODULE_ID = 'aiassistant';
	public const COMMAND_ACTION = 'aiassistant_action';
	public const AI_ASSISTANT_MESSAGE_TYPE = 'AiAssistantMessage';
	public const AVATAR_URI = '/bitrix/modules/aiassistant/install/images/marta/avatar.png';
	public const PARAM_GENERATION_SOURCE = 'AI_ASSISTANT_GENERATION_SOURCE';
	public const PARAM_COPILOT_MCP_AUTH_IDS = 'COPILOT_MCP_AUTH_IDS';
	public const PARAM_MCP_AUTH_SOURCE = 'mcpAuthSource';
	public const PARAM_SESSION_USER_ID = 'aiSessionUserId';
	public const PARAM_AI_ASSISTANT_SOURCE_RESPONSE = 'AI_ASSISTANT_SOURCE_RESPONSE';
	public const PARAM_TERMINAL_CONTEXT_ID = 'AI_ASSISTANT_TERMINAL_CONTEXT_ID';

	// The request template a message was started from travels as a triple, and only as a whole:
	// RequestTemplateParser is its single reader and drops all three unless every part checks out.
	// The names themselves live on RequestTemplateParam, so that the type declaration im reads in
	// its own lazy path does not have to load this class; these are re-exports for readers here.
	public const PARAM_REQUEST_TEMPLATE_ID = RequestTemplateParam::ID_PARAM_NAME;
	public const PARAM_REQUEST_TEMPLATE_TYPE = RequestTemplateParam::TYPE_PARAM_NAME;
	public const PARAM_REQUEST_TEMPLATE_VERSION = RequestTemplateParam::VERSION_PARAM_NAME;

	// Usage attribution of the repeated turn travels with the new message as a hidden pair: the
	// snapshot itself and a separate version marker that makes it trustworthy. Only the pair counts,
	// so a snapshot written by an older build cannot be read as a current one.
	public const PARAM_REPEAT_USAGE_CONTEXT = RepeatUsageContextParam::NAME;
	public const PARAM_REPEAT_USAGE_CONTEXT_VERSION = RepeatUsageContextParam::VERSION_PARAM_NAME;
	public const REPEAT_USAGE_CONTEXT_VERSION = RepeatUsageContextDto::VERSION;

	// Analytics value of the old repeat marker. It says how the turn was started, not whose quota
	// it belongs to, so it never confirms a snapshot.
	public const GENERATION_SOURCE_REGENERATE = 'regenerate';

	// A scheduled run publishes its request as the task owner; this marker keeps the bot from
	// answering a message it has already submitted itself. The name is a cross-module contract:
	// imbot CopilotChatBot mirrors it as a literal (MESSAGE_PARAMS_SCHEDULED_TASK_RUN_ID), because
	// its own check runs where this module may be absent, so a rename here breaks that check.
	public const PARAM_SCHEDULED_TASK_RUN_ID = 'SCHEDULED_TASK_RUN_ID';
	public const MCP_AUTH_SOURCE_COPILOT = 'copilot';
	public const MCP_AUTH_SOURCE_AI_ASSISTANT = 'ai_assistant';

 	/**
	 * @throws LoaderException
	 */
	public static function register(array $params = []): int
	{
		if (!Loader::includeModule('im'))
		{
			return 0;
		}

		// Every registration path ends here, so a BitrixGPT portal cannot get Marta back through any
		// caller. Removing a bot already there is the job of the watchdog, not of this refusal.
		if (Feature::getInstance()->isBitrixGptV2EnabledForPortal())
		{
			return 0;
		}

		$languageId = PortalDetails::getPortalZone();
		if (isset($params['LANG']))
		{
			$languageId = $params['LANG'];
			Loc::loadLanguageFile(__FILE__, $languageId);
		}

		$validBotId = self::getValidatedBotId();
		if (
			$validBotId > 0
			&& self::hasActionCommandRow($validBotId)
			&& self::hasSettingsCommandRow($validBotId)
		)
		{
			// Race-safe outside the lock: event registration is INSERT IGNORE by UNIQUE_ID.
			self::registerEvents();

			return $validBotId;
		}

		$connection = Application::getConnection();
		if (!$connection->lock(self::BOT_REGISTER_LOCK_NAME, self::BOT_REGISTER_LOCK_TIMEOUT))
		{
			return 0;
		}

		try
		{
			$validBotId = self::getValidatedBotId();
			if ($validBotId > 0)
			{
				self::ensureRegistrations($validBotId);

				return $validBotId;
			}

			$botId = (int)Bot::register([
				'CODE' => self::BOT_CODE,
				'TYPE' => Bot::TYPE_SUPERVISOR,
				'MODULE_ID' => self::MODULE_ID,
				'CLASS' => self::class,
				'LANG' => $languageId,
				'INSTALL_TYPE' => Bot::INSTALL_TYPE_SILENT,
				'METHOD_MESSAGE_ADD' => 'onMessageAdd',/** @see self::onMessageAdd */
				'METHOD_MESSAGE_UPDATE' => 'onMessageUpdate',/** @see self::onMessageUpdate */
				'METHOD_MESSAGE_DELETE' => 'onMessageDelete',/** @see self::onMessageDelete */
				'METHOD_BOT_DELETE' => 'onBotDelete',/** @see self::onBotDelete */
				'METHOD_WELCOME_MESSAGE' => 'onChatStart',/** @see self::onChatStart */
				'METHOD_REACTION_CHANGE' => 'onReactionChange',/** @see self::onReactionChange */
				'REACTIONS_ENABLED' => 'Y',
				'BACKGROUND_ID' => bot::BACKGROUND_NONE,
				'PROPERTIES' => [
					'NAME' => Loc::getMessage('AIASSISTANT_BOT_NAME_MSGVER_1', null, $languageId),
					'COLOR' => Loc::getMessage('AIASSISTANT_BOT_COLOR', null, $languageId),
					'PERSONAL_GENDER' => Loc::getMessage('AIASSISTANT_BOT_GENDER', null, $languageId),
					'PERSONAL_PHOTO' => self::uploadAvatar($languageId),
					'WORK_POSITION' => Loc::getMessage('AIASSISTANT_BOT_WORK_POSITION', null, $languageId),
				],
			]);

			if ($botId <= 0)
			{
				return 0;
			}

			self::setBotId($botId);
			self::ensureRegistrations($botId);
			self::updateBotProfileAbout($botId, $languageId);

			return $botId;
		}
		finally
		{
			$connection->unlock(self::BOT_REGISTER_LOCK_NAME);
		}
	}

	/**
	 * The bot belongs to this module and has a working common action command.
	 */
	public static function isRegistered(): bool
	{
		$botId = self::getValidatedBotId();

		return $botId > 0 && self::hasActionCommandRow($botId);
	}

	/**
	 * The bot the portal answers with as its assistant, not necessarily Marta: on a BitrixGPT portal
	 * without her it is the copilot bot.
	 */
	public static function getAssistantBotId(): int
	{
		$martaBotId = self::getBotId();
		if ($martaBotId > 0)
		{
			return $martaBotId;
		}

		if (Feature::getInstance()->isBitrixGptV2EnabledForPortal() && Loader::includeModule('imbot'))
		{
			return (int)CopilotChatBot::getBotId();
		}

		return 0;
	}

	/**
	 * Returns the bot id from the option only when the bot row actually belongs to this module.
	 */
	public static function getValidatedBotId(): int
	{
		if (!Loader::includeModule('im'))
		{
			return 0;
		}

		$botId = self::getBotId();
		if ($botId <= 0)
		{
			return 0;
		}

		$botRow = BotTable::query()
			->setSelect(['BOT_ID'])
			->where('BOT_ID', $botId)
			->where('MODULE_ID', self::MODULE_ID)
			->where('CODE', self::BOT_CODE)
			->where('CLASS', self::class)
			->fetch()
		;

		return $botRow === false ? 0 : $botId;
	}

	private static function ensureRegistrations(int $botId): void
	{
		self::registerCommands($botId);
		self::registerEvents();
	}

	/**
	 * Checks the actual command row directly in the database: the command list cache
	 * is not reliable enough to decide whether re-registration is needed.
	 */
	private static function hasActionCommandRow(int $botId): bool
	{
		$rows = self::getActionCommandRows();

		return count($rows) === 1
			&& self::isWorkingActionCommandRow($rows[0], $botId)
			&& self::isActionCommandAvailable($rows[0])
		;
	}

	/** Ensures one own action command and confirms its public execution route. */
	public static function ensureActionCommand(): bool
	{
		try
		{
			if (!Loader::includeModule('im'))
			{
				return false;
			}

			$botId = self::getValidatedBotId();
			$rows = self::getActionCommandRows();
			$selected = self::selectWorkingActionCommandRow($rows, $botId);

			if ($selected === null && $rows !== [])
			{
				$selected = $rows[0];
				if (self::getMatchingActionCommandRow($selected) === null)
				{
					return self::reportActionCommandFailure('Action command changed before repair');
				}

				$fields = [
					'COMMON' => 'Y',
					'HIDDEN' => 'Y',
					'CLASS' => self::class,
					'METHOD_COMMAND_ADD' => 'onCommandAdd',
				];
				if ($selected['BOT_ID'] === null || ((int)$selected['BOT_ID'] !== 0 && (int)$selected['BOT_ID'] !== $botId))
				{
					$fields['BOT_ID'] = 0;
				}

				$fields = array_filter(
					$fields,
					static fn(mixed $value, string $field): bool => $selected[$field] !== $value,
					ARRAY_FILTER_USE_BOTH,
				);
				$result = CommandTable::update((int)$selected['ID'], $fields);
				self::clearActionCommandCaches([(int)$selected['BOT_ID'], (int)($fields['BOT_ID'] ?? $selected['BOT_ID'])]);
				if (!$result->isSuccess())
				{
					return self::reportActionCommandFailure('Action command repair failed');
				}

				$selected = CommandTable::getById((int)$selected['ID'])->fetch();
			}
			elseif ($selected === null)
			{
				Command::clearCache();
				$commandId = (int)Command::register([
					'MODULE_ID' => self::MODULE_ID,
					'BOT_ID' => 0,
					'COMMAND' => self::COMMAND_ACTION,
					'COMMON' => 'Y',
					'HIDDEN' => 'Y',
					'CLASS' => self::class,
					'METHOD_COMMAND_ADD' => 'onCommandAdd',
				]);
				self::clearActionCommandCaches([0]);
				$selected = $commandId > 0 ? CommandTable::getById($commandId)->fetch() : false;
			}

			if (!is_array($selected) || !self::isWorkingActionCommandRow($selected, $botId))
			{
				return self::reportActionCommandFailure('Action command row could not be confirmed');
			}

			// Concurrent registrations must agree on the survivor, not keep their own newly created ids.
			$rows = self::getActionCommandRows();
			$selected = self::selectWorkingActionCommandRow($rows, $botId);
			if ($selected === null)
			{
				return self::reportActionCommandFailure('Action command survivor could not be confirmed');
			}

			if (!self::isActionCommandAvailable($selected))
			{
				self::clearActionCommandCaches([(int)$selected['BOT_ID']]);
				if (!self::isActionCommandAvailable($selected))
				{
					return self::reportActionCommandFailure('Action command execution route could not be confirmed');
				}
			}

			foreach ($rows as $row)
			{
				if ((int)$row['ID'] === (int)$selected['ID'])
				{
					continue;
				}

				if (self::getMatchingActionCommandRow($row) === null)
				{
					return self::reportActionCommandFailure('Duplicate action command changed before removal');
				}

				Command::unRegister([
					'COMMAND_ID' => (int)$row['ID'],
					'MODULE_ID' => self::MODULE_ID,
					'BOT_ID' => (int)$row['BOT_ID'],
					'FORCE' => 'Y',
				]);
				self::clearActionCommandCaches([(int)$row['BOT_ID']]);
				if (CommandTable::getById((int)$row['ID'])->fetch() !== false)
				{
					return self::reportActionCommandFailure('Duplicate action command removal failed');
				}
			}

			$rows = self::getActionCommandRows();
			if (
				count($rows) !== 1
				|| (int)$rows[0]['ID'] !== (int)$selected['ID']
				|| !self::isWorkingActionCommandRow($rows[0], $botId)
				|| !self::isActionCommandAvailable($rows[0])
			)
			{
				return self::reportActionCommandFailure('Action command normalization could not be confirmed');
			}

			return true;
		}
		catch (Throwable $exception)
		{
			return self::reportActionCommandFailure('Action command normalization failed: ' . $exception->getMessage());
		}
	}

	private static function getActionCommandRows(): array
	{
		return CommandTable::query()
			->setSelect(['ID', 'MODULE_ID', 'COMMAND', 'BOT_ID', 'COMMON', 'HIDDEN', 'CLASS', 'METHOD_COMMAND_ADD'])
			->where('MODULE_ID', self::MODULE_ID)
			->where('COMMAND', self::COMMAND_ACTION)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;
	}

	private static function selectWorkingActionCommandRow(array $rows, int $botId): ?array
	{
		$selected = null;
		foreach ($rows as $row)
		{
			if (!self::isWorkingActionCommandRow($row, $botId))
			{
				continue;
			}

			$selected ??= $row;
			if ((int)$row['BOT_ID'] === 0)
			{
				return $row;
			}
		}

		return $selected;
	}

	private static function isWorkingActionCommandRow(array $row, int $botId): bool
	{
		return (int)($row['ID'] ?? 0) > 0
			&& ($row['MODULE_ID'] ?? null) === self::MODULE_ID
			&& ($row['COMMAND'] ?? null) === self::COMMAND_ACTION
			&& isset($row['BOT_ID'])
			&& ((int)$row['BOT_ID'] === 0 || ($botId > 0 && (int)$row['BOT_ID'] === $botId))
			&& ($row['COMMON'] ?? null) === 'Y'
			&& ($row['HIDDEN'] ?? null) === 'Y'
			&& ($row['CLASS'] ?? null) === self::class
			&& ($row['METHOD_COMMAND_ADD'] ?? null) === 'onCommandAdd'
			&& is_callable([self::class, 'onCommandAdd'])
		;
	}

	private static function isActionCommandAvailable(array $row): bool
	{
		$cached = Command::getListCache()[(int)$row['ID']] ?? null;

		return is_array($cached)
			&& (int)($cached['ID'] ?? 0) === (int)$row['ID']
			&& (int)($cached['COMMAND_ID'] ?? 0) === (int)$row['ID']
			&& self::isWorkingActionCommandRow($cached, (int)$row['BOT_ID'])
			&& (int)$cached['BOT_ID'] === (int)$row['BOT_ID']
		;
	}

	private static function getMatchingActionCommandRow(array $expected): ?array
	{
		$row = CommandTable::getById((int)$expected['ID'])->fetch();
		if (
			!is_array($row)
			|| (int)$row['ID'] !== (int)$expected['ID']
			|| $row['MODULE_ID'] !== self::MODULE_ID
			|| $row['COMMAND'] !== self::COMMAND_ACTION
			|| $row['BOT_ID'] !== $expected['BOT_ID']
		)
		{
			return null;
		}

		return $row;
	}

	private static function clearActionCommandCaches(array $botIds): void
	{
		Command::clearCache();
		V2\Entity\Command\ChatCommandList::cleanAllCache();
		foreach (array_unique($botIds) as $botId)
		{
			V2\Entity\Command\Command::cleanCache($botId);
		}
	}

	private static function reportActionCommandFailure(string $message): bool
	{
		try
		{
			static::getTracedLogger()->warning($message);
		}
		catch (Throwable)
		{
		}

		return false;
	}

	/**
	 * The settings commands were added after portals already had the action row, so their absence
	 * is a state to heal through the locked path, not a reason to skip the fast return.
	 */
	private static function hasSettingsCommandRow(int $botId): bool
	{
		$commandRow = CommandTable::query()
			->setSelect(['ID'])
			->where('MODULE_ID', self::MODULE_ID)
			->where('COMMAND', 'disable')
			->where('CLASS', self::class)
			->where('BOT_ID', $botId)
			->fetch()
		;

		return $commandRow !== false;
	}

	/**
	 * The post is cosmetic and goes through a path written for a web request: it reads SITE_ID,
	 * $USER and the socialnetwork constants. It is called after the registration is complete and
	 * swallows its own failures, so no part of the registration depends on it.
	 *
	 * The socialnetwork module is included right here because without it blog writes no post at
	 * all, and a retry pass takes the branch that never calls this method again.
	 */
	protected static function updateBotProfileAbout(int $botId, string $languageId): void
	{
		try
		{
			Loader::includeModule('socialnetwork');

			$profilePost = new ProfilePost(
				[
					'profileId' => $botId,
					'permissions' => ['edit' => true],
				]
			);
			$profilePost->sendProfileBlogPostFormAction([
				'text' => Loc::getMessage('AIASSISTANT_BOT_ABOUT', null, $languageId),
			]);
		}
		catch (Throwable $exception)
		{
			static::getTracedLogger()->warning('Unable to write the bot profile post: {message}', [
				'message' => $exception->getMessage(),
			]);
		}
	}

	/**
	 * @param string $lang
	 *
	 * @return array|bool|string
	 */
	public static function uploadAvatar($lang = LANGUAGE_ID)
	{
		$avatarUrl = '';

		$martaAvatarUrl = static::getAvatarUri();
		if (File::isFileExists($martaAvatarUrl))
		{
			$avatarUrl = $martaAvatarUrl;
			$avatarUrl = $avatarUrl ? \CFile::makeFileArray($avatarUrl) : '';
		}

		return $avatarUrl;
	}

	public static function getAvatarUri(): string
	{
		return Application::getDocumentRoot() . static::AVATAR_URI;
	}

	private static function registerEvents(): void
	{
		$eventManager = EventManager::getInstance();
		foreach (self::getEventHandlerList() as $handler)
		{
			$eventManager->registerEventHandlerCompatible(
				$handler['module'],
				$handler['event'],
				self::MODULE_ID,
				$handler['class'] ?? self::class,
				$handler['handler'],
				self::SORT_FOR_REGISTER_EVENT
			);
		}
	}

	public static function updateRegisterCommands(): void
	{
		self::ensureActionCommand();

		$botId = self::getValidatedBotId();
		if ($botId > 0)
		{
			self::registerPlannerCommands($botId);
		}

		// On a BitrixGPT portal the assistant chat is served by the copilot bot instead of Marta;
		// the planner commands are registered for it too so the toggle works on both frontends.
		if (Loader::includeModule('imbot'))
		{
			$copilotBotId = self::getValidatedCopilotBotId();
			if ($copilotBotId > 0)
			{
				self::registerPlannerCommands($copilotBotId);
			}
		}
	}

	private static function getValidatedCopilotBotId(): int
	{
		$copilotBotId = (int)CopilotChatBot::getBotId();
		if ($copilotBotId <= 0)
		{
			return 0;
		}

		$botRow = BotTable::query()
			->setSelect(['BOT_ID'])
			->where('BOT_ID', $copilotBotId)
			->where('MODULE_ID', 'imbot')
			->where('CODE', CopilotChatBot::BOT_CODE)
			->fetch()
		;

		return $botRow === false ? 0 : $copilotBotId;
	}

	private static function registerCommands(int $botId): void
	{
		self::ensureActionCommand();

		self::registerPlannerCommands($botId);
	}

	private static function registerPlannerCommands(int $botId): void
	{
		foreach (['disable', 'enable'] as $command)
		{
			Command::register([
				'MODULE_ID' => self::MODULE_ID,
				'BOT_ID' => $botId,
				'COMMAND' => $command,
				'HIDDEN' => 'Y',
				'CLASS' => self::class,
				'METHOD_COMMAND_ADD' => 'onSettingsCommandAdd',
			]);
		}
	}

	/**
	 * @inheritDoc
	 * @return bool
	 */
	public static function onCommandAdd($messageId, $messageFields): bool
	{
		if (($messageFields['SYSTEM'] ?? '') === 'Y')
		{
			return false;
		}

		if ($messageFields['COMMAND_CONTEXT'] === 'TEXTAREA')
		{
			if (
				$messageFields['MESSAGE_TYPE'] !== IM_MESSAGE_PRIVATE
				|| $messageFields['FROM_USER_ID'] === self::getBotId()
				|| $messageFields['TO_USER_ID'] === self::getBotId()
			)
			{
				$senderBotId = isset($messageFields['PARAMS']['senderBotId']) ? (int)$messageFields['PARAMS']['senderBotId'] : null;
				Bot::startWriting(['BOT_ID' => $senderBotId ?? self::getBotId()], $messageFields['DIALOG_ID']);
			}
		}

		if ($messageFields['COMMAND_CONTEXT'] !== 'KEYBOARD')
		{
			return false;
		}

		$imMessage = new V2\Message($messageId);
		$chatId = $imMessage->getChatId() ?? 0;

		$commandParams = (string)($messageFields['COMMAND_PARAMS'] ?? '');
		$buttons = $imMessage->getParams()->get(Params::KEYBOARD)->getValue();
		if (
			!is_array($buttons)
			|| !static::hasStoredKeyboardCommand($buttons, $commandParams)
		)
		{
			return false;
		}

		static $acceptedCommands = [];
		$clickKey = hash('sha256', (int)$messageId . ':' . $commandParams);
		if (isset($acceptedCommands[$clickKey]))
		{
			return false;
		}
		$acceptedCommands[$clickKey] = true;

		$params = Json::decode($commandParams);

		if (!is_array($params))
		{
			static::disableButtonsForMessage($imMessage);

			return false;
		}

		$message = (string)($params[0] ?? '');
		$command = (string)($params[1] ?? '');
		$commandData = is_array($params[2] ?? null) ? $params[2] : [];
		$platform = static::resolveCommandPlatform();

		$clickedParams = $command === CommandProcessor::COMMAND_SUGGEST_REPLY ? $commandParams : null;
		static::disableButtonsForMessage($imMessage, $clickedParams);

		static::getAiBotService()->handleCommand(
			new CommandMessageDto(
				(int)($messageFields['FROM_USER_ID'] ?? 0),
				$chatId,
				$messageId,
				$message,
				$command,
				$commandData,
				$platform,
			)
		);

		return true;
	}

	/**
	 * Slash commands /disable and /enable in the personal chat with the assistant (Marta or the
	 * BitrixGPT copilot chat) toggle the daily plan notifications for the user: both the legacy
	 * Martha plan message and the bizproc day-planner agent read the same per-user option.
	 */
	public static function onSettingsCommandAdd($messageId, $messageFields): bool
	{
		$messageType = (string)($messageFields['MESSAGE_TYPE'] ?? '');
		if ($messageType !== IM_MESSAGE_PRIVATE && $messageType !== Chat::IM_TYPE_COPILOT)
		{
			return false;
		}

		$command = $messageFields['COMMAND'] ?? '';
		if ($command !== 'disable' && $command !== 'enable')
		{
			return false;
		}

		$params = trim((string)($messageFields['COMMAND_PARAMS'] ?? ''));
		if ($params !== '' && !in_array($params, ['plan', 'welcome'], true))
		{
			return false;
		}

		$userId = (int)($messageFields['FROM_USER_ID'] ?? 0);
		$dialogId = (string)($messageFields['DIALOG_ID'] ?? '');
		if ($userId <= 0 || $dialogId === '')
		{
			return false;
		}

		$disabled = $command === 'disable';
		self::setPlannerMessageDisabled($userId, $disabled);

		$message = Loc::getMessage(
			$disabled
				? 'AI_ASSISTANT_PLANNER_MESSAGE_DISABLED'
				: 'AI_ASSISTANT_PLANNER_MESSAGE_ENABLED',
		);

		$botId = $messageType === Chat::IM_TYPE_COPILOT
			? (int)CopilotChatBot::getBotId()
			: ((int)($messageFields['TO_USER_ID'] ?? 0) ?: self::getBotId());
		$botFields = ['BOT_ID' => $botId];
		Bot::startWriting($botFields, $dialogId);
		Bot::addMessage($botFields, [
			'DIALOG_ID' => $dialogId,
			'MESSAGE' => $message,
		]);

		return true;
	}

	protected static function hasStoredKeyboardCommand(array $buttons, string $commandParams): bool
	{
		if ($commandParams === '')
		{
			return false;
		}

		foreach ($buttons as $button)
		{
			if (
				!is_array($button)
				|| ($button['COMMAND'] ?? null) !== self::COMMAND_ACTION
				|| ($button['COMMAND_PARAMS'] ?? null) !== $commandParams
				|| ($button['DISABLED'] ?? 'N') === 'Y'
			)
			{
				continue;
			}

			return true;
		}

		return false;
	}

	/**
	 * Keyboard click dispatch in the im module builds message fields manually and
	 * never includes PLATFORM_CONTEXT (it is added only on the message events path),
	 * so the platform of the click is detected from the request User-Agent, the same
	 * way im\Bot resolves it when no explicit context is set.
	 */
	private static function resolveCommandPlatform(): string
	{
		$browserName = Browser::detect()->getName() ?? '';

		return in_array($browserName, ['Bitrix24.Mobile', Bot::PLATFORM_CONTEXT_MOBILE], true)
			? Bot::PLATFORM_CONTEXT_MOBILE
			: Bot::PLATFORM_CONTEXT_WEB
		;
	}

	private static function disableButtonsForMessage(V2\Message $message, ?string $onlyClickedParams = null): void
	{
		$buttons = $message->getParams()->get(Params::KEYBOARD)->getValue();
		if (!isset($buttons) || !is_array($buttons))
		{
			return;
		}

		$keyboard = new Keyboard($buttons[0]['BOT_ID']);
		foreach ($buttons as $buttonData)
		{
			if ($onlyClickedParams !== null)
			{
				if (($buttonData['COMMAND_PARAMS'] ?? null) === $onlyClickedParams)
				{
					$buttonData['DISABLED'] = 'Y';
				}
			}
			elseif (!isset($buttonData['BLOCK']) || $buttonData['BLOCK'] !== 'N')
			{
				// Default mode: disable the whole keyboard except buttons explicitly kept active.
				$buttonData['DISABLED'] = 'Y';
			}

			$keyboard->addButton($buttonData);
		}

		$message->getParams()->get(Params::KEYBOARD)->setValue($keyboard);
		$message->save();
	}

	public static function onContextGet($dialogId, array $params): bool
	{
		//self::getAiBotService()->handleContextGet($dialogId, $params);

		return true;
	}

	public static function addMessage(int $dialogId, Message $message, ?int $senderBotId = null): int
	{
		$params = ['messageType' => $message->getType()->value, ...$message->getParams()];
		$paramsIm = [];
		$commandToken = $params[BaseCommand::PUBLICATION_PARAM] ?? null;
		if ($message instanceof DefaultMessage && is_string($commandToken)
			&& preg_match('/^[a-f0-9]{64}$/D', $commandToken) === 1)
		{
			$paramsIm[BaseCommand::PUBLICATION_PARAM] = $commandToken;
		}
		$outboundFileReport = null;
		$surveyBlockPublished = null;
		if ($message instanceof ErrorMessage)
		{
			$paramsIm[Params::COMPONENT_ID] = 'ErrorMessage';
			$message->setContent($message->getContent());
		}
		if (!$message->getNotify())
		{
			$paramsIm[Params::NOTIFY] = 'N';
		}

		$botId = $senderBotId ?? self::getBotId();
		$isCopilotSender = Loader::includeModule('imbot') && $botId === CopilotChatBot::getBotId();

		$replyMessageId = $message->getReplyId();
		if ($replyMessageId !== null)
		{
			$paramsIm[Params::REPLY_ID] = $replyMessageId;
		}

		$terminalContextId = $params['contextId'] ?? null;
		if ($message instanceof DefaultMessage && is_string($terminalContextId) && $terminalContextId !== '')
		{
			$paramsIm[Params::COMPONENT_PARAMS][self::PARAM_TERMINAL_CONTEXT_ID] = $terminalContextId;
			$paramsIm[self::PARAM_TERMINAL_CONTEXT_ID] = $terminalContextId;
		}

		$triggerMessageId = $params[Params::COPILOT_TRIGGER_MESSAGE_ID] ?? null;
		if (is_numeric($triggerMessageId) && (int)$triggerMessageId > 0)
		{
			$paramsIm[Params::COPILOT_TRIGGER_MESSAGE_ID] = (int)$triggerMessageId;
		}

		if ($message instanceof StatusMessage)
		{
			$sendMessageId = \CIMMessenger::add([
				'DIALOG_ID' => 'chat' . $dialogId,
				'FROM_USER_ID' => $botId,
				'SYSTEM' => 'Y',
				'PUSH' => $message->getNotify() ? 'Y' : 'N',
				'SKIP_COUNTER_INCREMENTS' => 'Y',
				'MESSAGE' => $message->getContent(),
				'PARAMS' => $paramsIm,
				'KEYBOARD' => static::processKeyboard($message, $botId),
			]);
		}
		else
		{
			if (!$message instanceof ErrorMessage)
			{
				if ($isCopilotSender)
				{
					$paramsIm[Params::COMPONENT_ID] = CopilotChatBot::MESSAGE_COMPONENT_ID;
					$requestRole = $params[Params::COPILOT_ROLE] ?? null;
					$paramsIm[Params::COPILOT_ROLE] = is_string($requestRole) && $requestRole !== ''
						? $requestRole
						: (new V2\Integration\AI\RoleManager())->getMainRole($dialogId)
					;
				}
				else
				{
					$paramsIm[Params::COMPONENT_ID] = self::AI_ASSISTANT_MESSAGE_TYPE;
					if (!empty($message->getSources()))
					{
						$paramsIm[Params::COMPONENT_PARAMS][self::PARAM_AI_ASSISTANT_SOURCE_RESPONSE] = true;
					}
				}
			}

			$chat = Chat::getInstance($dialogId);

			$messageText = $message->getContent();
			if (!empty($message->getSources()))
			{
				$messageText = (new SourceMarkerConverter())->strip($messageText);
			}

			$blocksBuilder = static::buildBlocksBuilder($message, $chat, $outboundFileReport, $surveyBlockPublished);
			if ($blocksBuilder !== null)
			{
				$paramsIm[Params::BLOCK] = $blocksBuilder;
				$payloadText = $blocksBuilder->getPayloadText();
				if ($payloadText !== BuilderService::getPlaceholder())
				{
					$messageText = $payloadText;
				}
			}

			// Judged by the text the chat is about to store: the search for the answer to repeat reads
			// back this very string later, and any other input would let the two sides disagree.
			$publicationInfo = self::resolveRegenerationPublicationInfo(
				$chat,
				$message,
				$messageText,
				$isCopilotSender,
				(int)($paramsIm[Params::COPILOT_TRIGGER_MESSAGE_ID] ?? 0),
				$params['aiResponseMode'] ?? null,
				$params[self::PARAM_SESSION_USER_ID] ?? null,
			);
			if ($publicationInfo !== null)
			{
				$paramsIm[Params::COPILOT_CAN_REGENERATE] = $publicationInfo['canRegenerate'];
				if ($publicationInfo['triggerAuthorId'] !== null && RegenerationService::isTriggerAuthorWritable())
				{
					$paramsIm[Params::COPILOT_TRIGGER_AUTHOR_ID] = $publicationInfo['triggerAuthorId'];
				}
			}

			if ($chat->getRelationByUserId($botId) === null)
			{
				$payload = [
					'FROM_USER_ID' => $botId,
					'TO_CHAT_ID' => $dialogId,
					'MESSAGE' => $messageText,
					'PARAMS' => $paramsIm,
					'KEYBOARD' => static::processKeyboard($message, $botId),
					'SKIP_USER_CHECK' => 'Y',
				];
				if ($isCopilotSender)
				{
					$payload['URL_PREVIEW'] = 'N';
				}
				$sendMessageId = \CIMMessenger::Add($payload);
			}
			else
			{
				$messagePayload = [
					'DIALOG_ID' => 'chat' . $dialogId,
					'MESSAGE' => $messageText,
					'PARAMS' => $paramsIm,
					'KEYBOARD' => static::processKeyboard($message, $botId),
				];
				if ($isCopilotSender)
				{
					$messagePayload['URL_PREVIEW'] = 'N';
				}
				$sendMessageId = Bot::addMessage(['BOT_ID' => $botId], $messagePayload);
			}

			if ($sendMessageId)
			{
				// What the payload really carried is reported the moment the message is there, before
				// the title or anything else may throw: the reader already sees it either way.

				// Only an answer that really reached the chat may call its files delivered: without a
				// report the tail step owns the whole set and delivers it itself.
				$message->setOutboundFileDeliveryReport($outboundFileReport);
				// The same rule for the question about the answer: only a form that really travelled
				// with the published payload may be counted as asked.
				$message->setSurveyBlockPublished($surveyBlockPublished);

				if (($publicationInfo['triggerAuthorId'] ?? null) !== null)
				{
					RegenerationService::revokeOlderGroupAnswersOfAuthor(
						(int)$chat->getChatId(),
						$publicationInfo['triggerAuthorId'],
						(int)$sendMessageId,
					);
				}
			}

			if ($message->isDialogTitleAllowed())
			{
				self::generateDialogTitleIfNeeded($chat, $sendMessageId, $messageText, $message->getType());
			}
		}

		if ($sendMessageId)
		{
			if (!static::getMessageParamsRepository()->setMessageParams((int)$sendMessageId, $dialogId, $params))
			{
				static::getTracedLogger()->warning('Unable to persist message metadata {messageId}', [
					'messageId' => (int)$sendMessageId,
					'chatId' => $dialogId,
				]);
			}
		}

		return $sendMessageId;
	}

	/**
	 * Eligibility of a finalized answer for a repeat, resolved before the message is sent so the
	 * first push already carries it: nothing later republishes the params of a posted message.
	 * Null leaves the param out, and its absence already reads as a denial - that is the answer for
	 * a message that is not an answer at all, for a chat other than a Copilot chat,
	 * and for an im that does not declare the param yet.
	 *
	 * @return array{canRegenerate: bool, triggerAuthorId: ?int}|null
	 */
	private static function resolveRegenerationPublicationInfo(
		Chat $chat,
		Message $message,
		string $publishedText,
		bool $isCopilotSender,
		int $triggerMessageId,
		mixed $answerMode,
		mixed $sessionUserId = null,
	): ?array
	{
		if (
			$message->getType()->isTransparentForRegeneration()
			|| !RegenerationService::isRegenerateSignalWritable($chat)
		)
		{
			return null;
		}

		$mode = is_string($answerMode) ? $answerMode : null;
		if (ChatScenarioHelper::isGroupCopilot($chat))
		{
			return RegenerationService::getPublishedGroupAnswerInfo(
				$chat,
				$isCopilotSender,
				$publishedText,
				$mode,
				$triggerMessageId,
				is_numeric($sessionUserId) && (int)$sessionUserId > 0 ? (int)$sessionUserId : null,
			);
		}

		return [
			'canRegenerate' => RegenerationService::canRegenerate($isCopilotSender, $publishedText, $mode, $triggerMessageId),
			'triggerAuthorId' => null,
		];
	}

	/**
	 * Must run before CIMMessenger::Add so the first push already carries the builder;
	 * otherwise cards render only after a chat reload.
	 *
	 * A payload is assembled for an answer that has sources, files of its own or a notice about the
	 * files it could not carry; an answer with none of the three keeps travelling as plain text.
	 *
	 * @param OutboundFileDeliveryReportDto|null $outboundFileReport out: what the assembled payload
	 *        did with the outbound files. Null means nothing was assembled and the tail step owns
	 *        the whole set.
	 * @param bool|null $surveyBlockPublished out: whether the assembled payload carries the form of
	 *        the survey. Null means no payload was assembled - an answer that leaves as plain text
	 *        asks nothing.
	 */
	protected static function buildBlocksBuilder(
		Message $message,
		Chat $chat,
		?OutboundFileDeliveryReportDto &$outboundFileReport = null,
		?bool &$surveyBlockPublished = null,
	): ?\Bitrix\Im\V2\Message\BlocksBuilder\Entity\BlocksBuilder
	{
		$outboundFileReport = null;
		$surveyBlockPublished = null;

		if ($message instanceof ErrorMessage)
		{
			return null;
		}

		if (!Loader::includeModule('im'))
		{
			return null;
		}

		$sources = $message->getSources();
		$classification = $message->getOutboundFileClassification();
		$galleryFileIds = $classification?->galleryFileIds ?? [];
		$fileBlockFileIds = $classification?->fileBlockFileIds ?? [];
		$surveyBlock = $message->getSurveyBlock();

		try
		{
			$payload = new AnswerPayloadDto(
				text: $message->getContent(),
				sources: $sources,
				galleryFileIds: $galleryFileIds,
				undeliveredImageCount: $classification?->undeliveredImageCount ?? 0,
				fileBlockFileIds: $fileBlockFileIds,
				fallbackReasons: $classification?->fallbackReasons ?? [],
				surveyBlock: $surveyBlock,
			);

			$assembler = ServiceLocator::getInstance()->get(AnswerPayloadAssembler::class);

			// Something to show inside the answer, or something to tell about the files that are not
			// there: either of the two needs a payload, and a set the folder check rejected leaves
			// nothing but the notice.
			if (
				$sources === []
				&& $galleryFileIds === []
				&& $fileBlockFileIds === []
				&& $surveyBlock === null
				&& !$assembler->hasNotice($payload)
			)
			{
				return null;
			}

			$builderResult = $assembler->build($payload, $chat, $outboundFileReport, $surveyBlockPublished);

			if ($builderResult === null)
			{
				return null;
			}

			if (!$builderResult->isSuccess())
			{
				// No payload leaves the chat, so no file of the set may count as delivered and the
				// form of the survey is not asked either.
				$outboundFileReport = null;
				$surveyBlockPublished = null;
				static::getTracedLogger()->warning(
					'BlocksBuilder create failed for the answer payload',
					[
						'sources_count' => count($sources),
						'gallery_files_count' => count($galleryFileIds),
						'file_block_files_count' => count($fileBlockFileIds),
						'errors' => array_map(
							static fn(\Bitrix\Main\Error $error): string => $error->getCode() . ':' . $error->getMessage(),
							$builderResult->getErrors(),
						),
					],
				);

				return null;
			}

			return $builderResult->getBlocksBuilder();
		}
		catch (\Throwable $e)
		{
			$outboundFileReport = null;
			$surveyBlockPublished = null;
			static::getTracedLogger()->warning(
				'BlocksBuilder create threw exception for the answer payload',
				[
					'sources_count' => count($sources),
					'gallery_files_count' => count($galleryFileIds),
					'file_block_files_count' => count($fileBlockFileIds),
					'exception' => $e::class,
					'message' => $e->getMessage(),
					'trace' => $e->getTraceAsString(),
				],
			);

			return null;
		}
	}

	private static function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	public static function generateDialogTitleIfNeeded(
		Chat $chat,
		int $messageId,
		string $text,
		MessageType $messageType
	): void
	{
		if (
			$messageType->shouldSkipContext()
			|| !self::isDialogHasDefaultTitle($chat)
			|| strlen($text) < 30
		)
		{
			return;
		}

		self::generateDialogTitle($chat, $messageId, new DefaultMessage($text));
	}

	protected static function generateDialogTitle(Chat $chat, int $messageId, Message $message): void
	{
		Application::getInstance()->addBackgroundJob(
			[CopilotChatBot::class, 'getDialogMeaning'],
			[
				['CHAT_ID' => $chat->getChatId(), 'MESSAGE' => $message->getContent(), 'MESSAGE_ID' => $messageId],
				$chat,
			]
		);
	}

	protected static function isDialogHasDefaultTitle(Chat $chat): bool
	{
		if (!$chat instanceof CopilotChat)
		{
			return false;
		}

		if (method_exists(V2\Chat\Copilot\CopilotTitle::class, 'canGenerateFinal'))
		{
			return (new V2\Chat\Copilot\CopilotTitle($chat->getChatId()))->canGenerateFinal();
		}

		if (method_exists(V2\Chat\Copilot\CopilotTitle::class, 'isDefault'))
		{
			return (new V2\Chat\Copilot\CopilotTitle($chat->getChatId()))->isDefault();
		}

		if ($template = CopilotChat::getTitleTemplate())
		{
			$template = strtr($template, ['#NUMBER#' => '[0-9]+']);

			return (bool)preg_match("/{$template}/", $chat->getTitle());
		}

		return false;
	}

	public static function updateStatusMessage(int $dialogId, Message $message): void
	{

	}

	public static function startWriting($dialogId, ?int $senderBotId = null): void
	{
		\CIMMessenger::StartWriting(
			$dialogId,
			$senderBotId ?? self::getBotId(),
			'',
			false,
			false,
			'AIASSISTANT_BOT_THINKING_MESSAGE',
			60,
		);
	}

	public static function onMessageUpdate($messageId, $messageFields): void
	{
//		static::getAiBotService()->handleUpdatedMessage($messageId, $messageFields);
	}

	/**
	 * Returns event handler list.
	 * @return array{module: string, event: string, class: string, handler: string}[]
	 */
	public static function getEventHandlerList(): array
	{
		return [
			[
				'module' => 'timeman',
				'event' => 'onAfterTmDayStart',
				'class' => WorkTime::class,
				'handler' => 'onAfterTmDayStart', /** @see WorkTime::onAfterTmDayStart() */
			],
		];
	}

	public static function onChatStart($dialogId, $joinFields): bool
	{
		return static::getAiBotService()->onChatStartHandle(
			$dialogId,
			$joinFields,
			Loc::getMessage('AIASSISTANT_BOT_LEAVE_GROUP_CHAT')
		);
	}

	public static function onReactionChange(int $messageId, array $params): bool
	{
		static::getAiBotService()->onReactionHandle(
			new ReactionDto(
				$params['CHAT_ID'],
				$params['REACTION_AUTHOR_ID'],
				$messageId,
				$params['REACTION_TYPE'] ?? '',
				$params['REACTION'] ?? ''
			)
		);

		return true;
	}

	public static function onMessageAdd($messageId, $messageFields): bool
	{
		if (!self::canBotAnswer($messageFields))
		{
			return false;
		}

		if (static::isScheduledTaskRequest((int)$messageId, $messageFields))
		{
			return false;
		}

		$authorId = (int)($messageFields['FROM_USER_ID'] ?? 0);
		$chatId = (int)($messageFields['TO_CHAT_ID'] ?? 0);
		$messageText = $messageFields['MESSAGE'] ?? null;
		if ($authorId > 0 && $chatId > 0 && is_string($messageText) && $messageText !== '')
		{
			$redirectService = ServiceLocator::getInstance()->get(MessageRedirectService::class);
			if ($redirectService->shouldRedirectToBgpt())
			{
				$redirectService->sendRedirectMessageToBgpt($chatId, $messageText);

				return true;
			}
		}

		$chat = Chat::getInstance((int)$messageFields['TO_CHAT_ID']);
		$message = $chat->getMessage($messageId);
		if ($message !== null)
		{
			$mcpParams = self::extractMcpAuthParams($messageFields['PARAMS'] ?? []);
			$requestTemplateParser = static::getRequestTemplateParser();
			$requestTemplate = $requestTemplateParser->confirm(
				$requestTemplateParser->parse($messageFields['PARAMS'] ?? []),
			);
			$persistentParams = [
				'messageType' => MessageType::Default->value,
				'userPlatform' => ($messageFields['PLATFORM_CONTEXT'] === Bot::PLATFORM_CONTEXT_MOBILE)
					? UserPlatform::Mobile->value
					: UserPlatform::Web->value
				,
				...$mcpParams,
				'generationSource' => $messageFields['PARAMS'][self::PARAM_GENERATION_SOURCE] ?? null,
				'requestTemplate' => $requestTemplate,
				'pageContext' => $messageFields['PARAMS']['COPILOT_PAGE_CONTEXT'] ?? null,
			];
			static::getMessageParamsRepository()->setIncomingMessageParams(
				$messageId,
				$chat->getChatId(),
				$persistentParams,
			);

			$messagesMetaParams = [
				$messageId => $persistentParams,
			];
			self::markUserMessageAsRead($chat, $messageId);

			$senderBotId = isset($messageFields['PARAMS']['senderBotId']) ? (int)$messageFields['PARAMS']['senderBotId'] : null;
			self::startWriting('chat' . $chat->getChatId(), $senderBotId);
			static::getAiBotService()->handleIncomingMessage(static::convertMessageToDto($message, $messagesMetaParams));
		}

		return true;
	}

	/**
	 * The single point where the MCP selection message params are parsed on the way into a chat
	 * transport. Transports of both the assistant bot and BitrixGPT call it instead of parsing
	 * `PARAMS` themselves: a second reader drifts away from the writer in `createUserMessage()`.
	 * Analytics reads a part of the same names on its own path and does not go through here.
	 *
	 * Precondition: the caller has module `im` loaded. The scalar param names are constants of
	 * `Params`, so without the module the very first read of them is a fatal error.
	 *
	 * The two scalar params belong to two different selectors. `AI_ASSISTANT_MCP_AUTH_ID` reaches
	 * the message from the client payload on a plain numeric check, while its copilot counterpart
	 * is additionally gated by the rollout flag of the chat selector. A transport that serves only
	 * the copilot selector therefore names its own source and keeps the flag meaningful. The plural
	 * param never comes from a client at all: it is written by `createUserMessage()` and is always
	 * copilot, so the allowed list does not apply to it.
	 *
	 * @param list<string> $allowedScalarSources MCP_AUTH_SOURCE_* the caller accepts in scalar form
	 * @return array{
	 *     mcpAuthIds: list<int>,
	 *     mcpAuthId: ?int,
	 *     mcpAuthSource: ?string,
	 *     mcpAuthIdsInvalid?: true
	 * }
	 */
	public static function extractMcpAuthParams(
		array $params,
		array $allowedScalarSources = [self::MCP_AUTH_SOURCE_COPILOT, self::MCP_AUTH_SOURCE_AI_ASSISTANT],
	): array
	{
		if (array_key_exists(self::PARAM_COPILOT_MCP_AUTH_IDS, $params))
		{
			$mcpAuthIds = self::normalizeMcpAuthIds($params[self::PARAM_COPILOT_MCP_AUTH_IDS]);
			if ($mcpAuthIds === null)
			{
				return [
					'mcpAuthIds' => [],
					'mcpAuthId' => null,
					self::PARAM_MCP_AUTH_SOURCE => self::MCP_AUTH_SOURCE_COPILOT,
					'mcpAuthIdsInvalid' => true,
				];
			}

			return [
				'mcpAuthIds' => $mcpAuthIds,
				'mcpAuthId' => null,
				self::PARAM_MCP_AUTH_SOURCE => self::MCP_AUTH_SOURCE_COPILOT,
			];
		}

		$scalarParams = [
			Params::COPILOT_MCP_AUTH_ID => self::MCP_AUTH_SOURCE_COPILOT,
			Params::AI_ASSISTANT_MCP_AUTH_ID => self::MCP_AUTH_SOURCE_AI_ASSISTANT,
		];
		foreach ($scalarParams as $paramName => $source)
		{
			if (!in_array($source, $allowedScalarSources, true))
			{
				continue;
			}

			$authId = self::normalizeMcpAuthId($params[$paramName] ?? null);
			if ($authId !== null)
			{
				return [
					'mcpAuthIds' => [$authId],
					'mcpAuthId' => $authId,
					self::PARAM_MCP_AUTH_SOURCE => $source,
				];
			}
		}

		return [
			'mcpAuthIds' => [],
			'mcpAuthId' => null,
			self::PARAM_MCP_AUTH_SOURCE => null,
		];
	}

	private static function normalizeMcpAuthId(mixed $value): ?int
	{
		return is_numeric($value) && (int)$value > 0 ? (int)$value : null;
	}

	/**
	 * @return list<int>|null
	 */
	private static function normalizeMcpAuthIds(mixed $value): ?array
	{
		if (is_string($value))
		{
			try
			{
				$value = Json::decode($value);
			}
			catch (\Throwable)
			{
				return null;
			}
		}

		if (
			!is_array($value)
			|| !array_is_list($value)
			|| count($value) > McpSelectionContract::MAX_AUTH_IDS
		)
		{
			return null;
		}

		$result = [];
		$seen = [];
		foreach ($value as $authId)
		{
			if (!is_int($authId) || $authId <= 0)
			{
				return null;
			}

			if (!isset($seen[$authId]))
			{
				$result[] = $authId;
				$seen[$authId] = true;
			}
		}

		return $result;
	}

	/**
	 * A scheduled run publishes its request as the task owner and submits the request itself, so the
	 * bot must stay silent for that message — otherwise the chat gets a second, independent answer.
	 *
	 * The event payload cannot be trusted here: it does not carry the message params, and the
	 * handler does not run inside the publish call either (an in-process guard around the publish
	 * was tried and the bot still answered). The stored params of the message are the only reliable
	 * source, so they are read by id.
	 */
	public static function isScheduledTaskRequest(int $messageId, array $messageFields): bool
	{
		$params = $messageFields['PARAMS'] ?? [];
		if (is_array($params) && (int)($params[self::PARAM_SCHEDULED_TASK_RUN_ID] ?? 0) > 0)
		{
			return true;
		}

		return static::readScheduledTaskRunId($messageId) > 0;
	}

	protected static function readScheduledTaskRunId(int $messageId): int
	{
		if ($messageId <= 0)
		{
			return 0;
		}

		try
		{
			$params = (new V2\Message($messageId))->getParams()->toRestFormat();
		}
		catch (\Throwable)
		{
			return 0;
		}

		return is_array($params) ? (int)($params[self::PARAM_SCHEDULED_TASK_RUN_ID] ?? 0) : 0;
	}

	/**
	 * Reads the repeat attribution stored on a message. The snapshot and its version marker are
	 * trusted only together, because losing the attribution silently would charge the repeat to
	 * whoever pressed the button.
	 *
	 * @throws \UnexpectedValueException when the stored pair is incomplete or unreadable.
	 */
	public static function readRepeatUsageState(int $messageId): RepeatUsageStateDto
	{
		if ($messageId <= 0 || !Loader::includeModule('im'))
		{
			return RepeatUsageStateDto::absent();
		}

		$params = static::readMessageParams($messageId);

		$hasVersion = $params->isSet(self::PARAM_REPEAT_USAGE_CONTEXT_VERSION);
		$hasContext = $params->isSet(self::PARAM_REPEAT_USAGE_CONTEXT);

		if (!$hasVersion && !$hasContext)
		{
			return RepeatUsageStateDto::absent();
		}

		if (!$hasVersion)
		{
			throw new \UnexpectedValueException('Repeat usage context is stored without its version marker');
		}

		// Only the current version is readable, and refusing anything else is deliberate. Raising
		// REPEAT_USAGE_CONTEXT_VERSION must add a read path for the previous one in the same change,
		// otherwise every message already carrying a snapshot becomes unrepeatable.
		if ($params->get(self::PARAM_REPEAT_USAGE_CONTEXT_VERSION)->getValue() !== self::REPEAT_USAGE_CONTEXT_VERSION)
		{
			throw new \UnexpectedValueException('Unsupported repeat usage context version marker');
		}

		if (!$hasContext)
		{
			throw new \UnexpectedValueException('Repeat usage context version marker is stored without a context');
		}

		return RepeatUsageStateDto::trusted(
			RepeatUsageContextDto::fromMessageParamValue(
				$params->get(self::PARAM_REPEAT_USAGE_CONTEXT)->getValue(),
			),
		);
	}

	/**
	 * Stored params, not the REST view: both repeat params are hidden and REST drops them.
	 */
	protected static function readMessageParams(int $messageId): Params
	{
		$params = new Params();
		$params->loadByMessageId($messageId);

		return $params;
	}

	private static function canBotAnswer(array $fields): bool
	{
		$userCount = $fields['CHAT_USER_COUNT'] ?? 0;

		return $userCount === 2;
	}

	private static function markUserMessageAsRead(Chat $chat, int $messageId): void
	{
		$chat
			->withContextUser(self::getBotId())
			->readMessages(new \Bitrix\Im\V2\MessageCollection([$messageId]))
		;
	}

	public static function sendAnswer($dialogId, Message $message): void
	{
		static::addMessage($dialogId, $message);
	}

	/** Preserve native click state only when the complete button identity still matches. */
	public static function preserveDisabledCommandButtons(Keyboard $keyboard, array $persisted): Keyboard
	{
		$result = new Keyboard($keyboard->getArray()[0]['BOT_ID'] ?? 0);
		foreach ($keyboard->getArray() as $index => $button)
		{
			$previous = $persisted[$index] ?? null;
			if (is_array($previous) && self::commandButtonsMatch($button, $previous))
			{
				$button['DISABLED'] = $previous['DISABLED'];
			}
			$result->addButton($button);
		}

		return $result;
	}

	/** Only the native N-to-Y disabled transition may differ after a user click. */
	public static function commandKeyboardsMatch(array $expected, array $persisted): bool
	{
		if (array_keys($expected) !== array_keys($persisted))
		{
			return false;
		}
		foreach ($expected as $index => $button)
		{
			if (!is_array($persisted[$index]) || !self::commandButtonsMatch($button, $persisted[$index]))
			{
				return false;
			}
		}

		return true;
	}

	private static function commandButtonsMatch(array $expected, array $persisted): bool
	{
		if (($persisted['DISABLED'] ?? null) !== ($expected['DISABLED'] ?? null)
			&& !(($expected['DISABLED'] ?? null) === 'N' && ($persisted['DISABLED'] ?? null) === 'Y'))
		{
			return false;
		}
		unset($expected['DISABLED'], $persisted['DISABLED']);

		return self::canonicalCommandButton($expected) === self::canonicalCommandButton($persisted);
	}

	private static function canonicalCommandButton(array $button): array
	{
		if (isset($button['COMMAND_PARAMS']))
		{
			try
			{
				$button['COMMAND_PARAMS'] = Json::decode($button['COMMAND_PARAMS']);
			}
			catch (\Throwable)
			{
				// Invalid payloads cannot match a generated JSON command.
			}
		}
		$normalize = static function (mixed $value) use (&$normalize): mixed {
			if (is_array($value))
			{
				if (!array_is_list($value))
				{
					ksort($value, SORT_STRING);
				}
				foreach ($value as &$entry)
				{
					$entry = $normalize($entry);
				}
				unset($entry);
			}

			return $value;
		};

		return $normalize($button);
	}

	public static function processKeyboard(Message $message, int $senderBotId): ?Bot\Keyboard
	{
		if ($message->getButtons() === null)
		{
			return null;
		}

		$useCopilotStyle = (
			Loader::includeModule('imbot')
			&& $senderBotId === CopilotChatBot::getBotId()
			&& Feature::getInstance()->isBitrixGptV2Available()
		);

		$buttons = [];
		foreach ($message->getButtons()->get() as $button)
		{
			$buttonData = [
				"TEXT" => $button->title,
				"BG_COLOR_TOKEN" => $useCopilotStyle ? ButtonStyle::AiAssistant->value : $button->style->value,
				"DISPLAY" => "LINE",
				"BLOCK" => $button->keepActive ? "N" : "Y",
			];

			if (!empty($button->link))
			{
				$buttonData["LINK"] = $button->link;
			}
			elseif ($button->command !== null)
			{
				$buttonData["COMMAND"] = self::COMMAND_ACTION;
				$buttonData["COMMAND_PARAMS"] = json_encode([$button->text, $button->command, $button->commandData]);
			}
			else
			{
				$buttonData["ACTION"] = $button->action->value;
				$buttonData["ACTION_VALUE"] = $button->text;
			}

			$buttons[] = $buttonData;
		}

		$keyboard = [
			'BOT_ID' => $senderBotId,
			'BUTTONS' => $buttons,
		];

		return Bot\Keyboard::getKeyboardByJson($keyboard, [], ['ENABLE_FUNCTIONS' => 'Y']);
	}

	public static function onBotDelete($botId = null): bool
	{
		if (!is_int($botId) && !(is_string($botId) && preg_match('/^[0-9]+$/D', $botId) === 1))
		{
			return false;
		}
		$botId = (int)$botId;
		if ($botId <= 0)
		{
			return false;
		}

		$success = false;
		try
		{
			$success = self::detachActionCommandsFromBot($botId);
		}
		catch (Throwable $exception)
		{
			self::reportActionCommandFailure('Action command detachment failed: ' . $exception->getMessage());
		}

		try
		{
			if (static::getBotId() === $botId && static::setBotId(0) !== true)
			{
				$success = self::reportActionCommandFailure('Deleted bot option could not be reset');
			}
		}
		catch (Throwable $exception)
		{
			$success = self::reportActionCommandFailure('Deleted bot option reset failed: ' . $exception->getMessage());
		}

		return $success;
	}

	private static function detachActionCommandsFromBot(int $botId): bool
	{
		$mutated = false;
		$success = true;
		try
		{
			foreach (self::getActionCommandRows() as $row)
			{
				if ((int)$row['BOT_ID'] !== $botId)
				{
					continue;
				}
				if (self::getMatchingActionCommandRow($row) === null)
				{
					$success = self::reportActionCommandFailure('Action command changed before detachment');

					continue;
				}

				$mutated = true;
				$result = CommandTable::update((int)$row['ID'], ['BOT_ID' => 0]);
				$updated = CommandTable::getById((int)$row['ID'])->fetch();
				if (
					!$result->isSuccess()
					|| !is_array($updated)
					|| (int)$updated['ID'] !== (int)$row['ID']
					|| $updated['MODULE_ID'] !== self::MODULE_ID
					|| $updated['COMMAND'] !== self::COMMAND_ACTION
					|| !isset($updated['BOT_ID'])
					|| (int)$updated['BOT_ID'] !== 0
				)
				{
					$success = self::reportActionCommandFailure('Action command detachment could not be confirmed');
				}
			}
		}
		finally
		{
			if ($mutated)
			{
				self::clearActionCommandCaches([$botId, 0]);
			}
		}

		return $success;
	}

	public static function unRegister(): bool
	{
		if (!Loader::includeModule('im'))
		{
			return false;
		}

		try
		{
			$botId = self::getValidatedBotId();
			if ($botId <= 0)
			{
				return false;
			}

			// Done before the removal, while the relations of the bot user still exist.
			self::deletePrivateChatParams($botId);
			self::unregisterEvents();

			return Bot::unRegister(['BOT_ID' => $botId]);
		}
		finally
		{
			self::ensureActionCommand();
		}
	}

	/**
	 * The table is shared with the copilot chats of BitrixGPT, so only the private chats of this bot
	 * lose their parameters.
	 */
	private static function deletePrivateChatParams(int $botId): void
	{
		$lastChatId = 0;
		do
		{
			$chatIds = self::getPrivateChatIdsAfter($botId, $lastChatId, static::PRIVATE_CHAT_PARAMS_BATCH_SIZE);
			if ($chatIds === [])
			{
				return;
			}

			MessageParamsTable::deleteByFilter(['@CHAT_ID' => $chatIds]);
			$lastChatId = end($chatIds);
		}
		while (count($chatIds) === static::PRIVATE_CHAT_PARAMS_BATCH_SIZE);
	}

	/**
	 * @return list<int>
	 */
	private static function getPrivateChatIdsAfter(int $botId, int $lastChatId, int $limit): array
	{
		$rows = RelationTable::query()
			->setSelect(['CHAT_ID'])
			->where('USER_ID', $botId)
			->where('MESSAGE_TYPE', Chat::IM_TYPE_PRIVATE)
			->where('CHAT_ID', '>', $lastChatId)
			->setOrder(['CHAT_ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;

		return array_map(static fn(array $row): int => (int)$row['CHAT_ID'], $rows);
	}

	private static function unregisterEvents(): void
	{
		$eventManager = EventManager::getInstance();
		foreach (self::getEventHandlerList() as $handler)
		{
			$eventManager->unRegisterEventHandler(
				$handler['module'],
				$handler['event'],
				self::MODULE_ID,
				$handler['class'] ?? self::class,
				$handler['handler']
			);
		}
	}

	private static function getAiBotService(): AiBot
	{
		static $aiBotService;
		if (empty($aiBotService))
		{
			$aiBotService = ServiceLocator::getInstance()->get(AiBot::class);
		}

		return $aiBotService;
	}

	public static function getMessageById(int $messageId): ?MessageDto
	{
		$messages = static::getMessageCollectionByIds([$messageId]);
		if (!$messages->count())
		{
			return null;
		}

		return static::convertMessageToDto(
			$messages->offsetGet($messageId),
			static::getMessageParamsRepository()->getMessagesParams($messages->getIds())
		);
	}

	/**
	 * Loaded im V2 message entity, unlike getMessageById() which returns a DTO with
	 * the AI-facing text (reply context is already baked into MessageDto::content).
	 */
	public static function getMessageEntityById(int $messageId): ?V2\Message
	{
		$messages = static::getMessageCollectionByIds([$messageId]);
		if (!$messages->count())
		{
			return null;
		}

		return $messages->offsetGet($messageId);
	}

	public static function shouldReplyToParent(int $messageId): bool
	{
		if ($messageId <= 0 || !Loader::includeModule('im'))
		{
			return false;
		}

		$parent = static::getMessageById($messageId);
		if ($parent === null)
		{
			return false;
		}

		return static::isReplyableParent($parent->authorId, $parent->params);
	}

	public static function shouldReplyToParentByIds(array $messageIds): array
	{
		$messageIds = array_values(array_filter(array_unique($messageIds), static fn(int $id) => $id > 0));
		if ($messageIds === [] || !Loader::includeModule('im'))
		{
			return [];
		}

		$collection = static::getMessageCollectionByIds($messageIds);
		if (!$collection->count())
		{
			return [];
		}

		$allParams = static::getMessageParamsRepository()->getMessagesParams($collection->getIds());

		$result = [];
		foreach ($collection as $message)
		{
			$messageId = $message->getId();
			$result[$messageId] = static::isReplyableParent(
				$message->getAuthorId(),
				$allParams[$messageId] ?? [],
			);
		}

		return $result;
	}

	private static function isReplyableParent(int $authorId, array $params): bool
	{
		return (
			$authorId !== 0
			&& $authorId !== static::getBotId()
			&& ChatMode::fromParams($params) === ChatMode::Inline
		);
	}

	public static function getMessagesHistory(int $chatId, int $beforeMessageId, int $limit): MessageCollection
	{
		$messages = \Bitrix\Im\V2\MessageCollection::find(
			['CHAT_ID' => $chatId, 'LAST_ID' => $beforeMessageId],
			['ID' => 'DESC'],
			$limit
		);

		return static::getMessagesDto($messages);
	}

	public static function getMessagesHistoryByFilter(MessageFilter $filter, int $limit): MessageCollection
	{
		$messagesIds = static::getMessageParamsRepository()->getMessagesIdsByFilter($filter, $limit);

		$dtos = static::getMessagesDto(static::getMessageCollectionByIds($messagesIds))->toArray();
		usort($dtos, static fn(MessageDto $a, MessageDto $b) => $b->id <=> $a->id);

		return new MessageCollection(...$dtos);
	}

	private static function getMessageCollectionByIds($messagesIds)
	{
		return new \Bitrix\Im\V2\MessageCollection($messagesIds);
	}

	/**
	 * @param \Bitrix\Im\V2\MessageCollection $messages
	 *
	 * @return MessageCollection
	 */
	public static function getMessagesDto(\Bitrix\Im\V2\MessageCollection $messages): MessageCollection
	{
		$messages->fillFiles();
		$messages->getFiles()->fillTranscriptions();

		$messagesDto = new MessageCollection();
		$messagesMetaParams = static::getMessageParamsRepository()->getMessagesParams($messages->getIds());
		foreach ($messages as $message)
		{
			$messagesDto->add(static::convertMessageToDto($message, $messagesMetaParams));
		}

		return $messagesDto;
	}

	private static function convertMessageToDto(V2\Message $message, ?array $messagesMetaParams = null): MessageDto
	{
		$parameters = $messagesMetaParams[$message->getId()] ?? [];
		$parameters['messageType'] ??= MessageType::Default->value;
		$parameters['userPlatform'] ??= UserPlatform::Web->value;
		$parameters['senderBotId'] ??= static::getBotId();
		$replyMessageId = $message->getReplyId();
		if ($replyMessageId > 0)
		{
			$parameters[Params::REPLY_ID] = $replyMessageId;
		}

		return new MessageDto(
			id: $message->getId(),
			chatId: $message->getChatId(),
			authorId: $message->getAuthorId() === static::getBotId() ? 0 : $message->getAuthorId(),
			type: MessageType::tryFrom($parameters['messageType']) ?? MessageType::Default,
			content: self::buildMessageTextWithReply($message),
			params: $parameters,
			dateCreate: $message->getDateCreate()?->format(\DateTimeInterface::ATOM),
			attachments: self::buildAttachments($message),
		);
	}
	public static function buildAttachments(V2\Message $message): array
	{
		$files = $message->getFiles();

		$attachments = [];
		foreach ($files as $fileItem)
		{
			$diskFile = $fileItem->getDiskFile();
			if (!$diskFile)
			{
				continue;
			}

			$metadataSnapshot = AttachmentMetadataSnapshotBuilder::build($diskFile);

			$transcription = null;
			if ($fileItem->isTranscribable())
			{
				$plainText = $fileItem->getCompletedTranscription()?->getPlainText();
				if ($plainText !== null)
				{
					$transcription = IdPreservingDecoder::defuseResidualTags($plainText);
				}
			}

			// Sender-authored strings rendered verbatim for the agent, whose prompt reads any tag literal
			// of TagRegistry as a confirmed address; defused at the source so every consumer is safe.
			$attachments[] = [
				'disk_file_id' => (int)$fileItem->getDiskFileId(),
				'name' => IdPreservingDecoder::defuseResidualTags((string)$diskFile->getName()),
				'mime' => IdPreservingDecoder::defuseResidualTags((string)$metadataSnapshot['mime']),
				'size' => $metadataSnapshot['size'],
				'source_file_id' => $metadataSnapshot['source_file_id'],
				'content_version' => $metadataSnapshot['content_version'],
				'pixel_width' => $metadataSnapshot['pixel_width'],
				'pixel_height' => $metadataSnapshot['pixel_height'],
				'kind' => (string)$fileItem->getContentType(),
				'is_voice_note' => $fileItem->isVoiceNote(),
				'transcription' => $transcription,
			];
		}

		return $attachments;
	}

	public static function buildMessageTextWithReply(V2\Message $message): string
	{
		$messageText = $message->getMessage();
		if (!$message->hasReply())
		{
			return $messageText;
		}

		try
		{
			$replyMessage = Chat::getInstance($message->getChatId())->getMessage($message->getReplyId());
			if ($replyMessage !== null)
			{
				// AiClient prefers prepared history; this quote supplies its fallback context.
				// Keep URL targets, but never vouch for mentions written by the quoted author.
				$decoder = new IdPreservingDecoder();
				['text' => $text, 'tags' => $tags] = $decoder->liftUrls((string)$replyMessage->getMessage());
				$messageText .=
					"\n\n[User has replied to following message, use it for context]:\n\n"
					. $decoder->restore($text, $tags)
				;
			}
		}
		catch (\Exception $e)
		{
		}

		return $messageText;
	}

	static private function getMessageParamsRepository(): MessageParamsRepository
	{
		return ServiceLocator::getInstance()->get(MessageParamsRepository::class);
	}

	static private function getRequestTemplateParser(): RequestTemplateParser
	{
		return ServiceLocator::getInstance()->get(RequestTemplateParser::class);
	}

	static private function getChatMcpSelectionState(): ChatMcpSelectionState
	{
		return ServiceLocator::getInstance()->get(ChatMcpSelectionState::class);
	}

	/**
	 * Message creation must survive an unavailable selection service, so the lookup is isolated here.
	 *
	 * @return list<int>
	 */
	static private function resolveMcpAuthIds(int $userId, int $chatId): array
	{
		try
		{
			return static::getChatMcpSelectionState()->resolveAuthIds($userId, $chatId);
		}
		catch (\Throwable $e)
		{
			static::getTracedLogger()->warning(
				'MCP selection service is unavailable for a server created message',
				[
					'exceptionClass' => $e::class,
				],
			);

			return [];
		}
	}

	/**
	 * Until the migration registers the type declarations, im coerces the snapshot array to the
	 * string 'Array' and publishes both params; such a message stays broken, so nothing is written.
	 */
	protected static function isRepeatUsageContextTypeDeclared(): bool
	{
		$type = Params::getType(self::PARAM_REPEAT_USAGE_CONTEXT);

		return ($type['className'] ?? null) === RepeatUsageContextParam::class;
	}

	public static function createUserMessage(
		int $userId,
		int $chatId,
		string $content,
		?int $replyId = null,
		?string $generationSource = null,
		?RepeatUsageContextDto $repeatUsageContext = null,
	): int
	{
		$fields = [
			'MESSAGE' => $content,
			'MESSAGE_TYPE' => 'C',
			'FROM_USER_ID' => $userId,
			'DIALOG_ID' => 'chat' . $chatId,
			'SKIP_USER_CHECK' => 'Y',
			'WAIT_FULL_EXECUTION' => 'N',
		];

		$params = [];
		if ($replyId !== null)
		{
			$params['REPLY_ID'] = $replyId;
		}

		if ($generationSource !== null)
		{
			$params[self::PARAM_GENERATION_SOURCE] = $generationSource;
		}

		$mcpAuthIds = static::resolveMcpAuthIds($userId, $chatId);
		if ($mcpAuthIds !== [])
		{
			$params[self::PARAM_COPILOT_MCP_AUTH_IDS] = Json::encode($mcpAuthIds);

			static::getTracedLogger()->debug(
				'MCP selection applied to a server created user message',
				[
					'selectionCount' => count($mcpAuthIds),
				],
			);
		}

		if ($repeatUsageContext !== null)
		{
			if (static::isRepeatUsageContextTypeDeclared())
			{
				$params[self::PARAM_REPEAT_USAGE_CONTEXT_VERSION] = self::REPEAT_USAGE_CONTEXT_VERSION;
				$params[self::PARAM_REPEAT_USAGE_CONTEXT] = $repeatUsageContext->toMessageParamValue();
			}
			else
			{
				static::getTracedLogger()->warning(
					'Repeat usage context is dropped, param type is not declared: chat {chatId}, user {userId}',
					[
						'chatId' => $chatId,
						'userId' => $userId,
					],
				);
			}
		}

		if (!empty($params))
		{
			$fields['PARAMS'] = $params;
		}

		return \CIMMessenger::Add($fields);
	}

	public static function deleteMessage(int $messageId): bool
	{
		try {
			$message = new V2\Message($messageId);

			if (!$message->getId())
			{
				return false;
			}

			$userId = $message->getAuthorId();
			$deleteService = DeleteService::getInstanceByMessage($message);
			$deleteService->setContext((new Context())->setUserId($userId));
			$deleteService->setByEvent(false);
			$deleteService->setMode(DeletionMode::Complete);

			$result = $deleteService->delete();
			$success = $result->isSuccess();

			if ($success)
			{
				static::getMessageParamsRepository()->deleteMessageParams($messageId);
			}

			return $success;

		}
		catch (\Exception $e)
		{
			return false;
		}
	}

	public static function deleteErrorMessage(int $chatId, int $originalMessageId): bool
	{
		try
		{
			$errorMessageIds = static::getMessageParamsRepository()->findErrorMessagesByOriginalMessage($chatId, $originalMessageId, ChatConfig::MAX_ERROR_SEARCH_COUNT);

			$deletedCount = 0;
			foreach ($errorMessageIds as $errorMessageId)
			{
				if (static::deleteMessage($errorMessageId))
				{
					$deletedCount++;
				}
			}

			return $deletedCount > 0;
		}
		catch (\Exception $e)
		{
			return false;
		}
	}

	/**
	 * Returns per user option value.
	 *
	 * @param int $userId
	 * @param string $name
	 * @param bool $value
	 *
	 * @return bool|mixed
	 */
	public static function getBotOption($userId, $name, $value = false)
	{
		$class = self::getClassName();
		if (!$class::BOT_CODE)
		{
			return false;
		}

		return \CUserOptions::GetOption(
			self::MODULE_ID,
			$class::BOT_CODE . '_' . $name, $value, $userId
		);
	}

	/**
	 * Saves option value for certain user.
	 *
	 * @param int $userId
	 * @param string $name
	 * @param mixed $value
	 *
	 * @return bool
	 */
	public static function setBotOption($userId, $name, $value)
	{
		$class = self::getClassName();
		if (!$class::BOT_CODE)
		{
			return false;
		}

		\CUserOptions::SetOption(
			self::MODULE_ID,
			$class::BOT_CODE . '_' . $name,
			$value,
			false,
			$userId
		);

		return true;
	}

	public static function isPlannerMessageDisabled(int $userId): bool
	{
		return self::getBotOption($userId, self::BOT_OPTION_PLANNER_MESSAGE_DISABLED, 'N') === 'Y';
	}

	/**
	 * Batch variant of isPlannerMessageDisabled() for paths that walk whole department lists:
	 * one query for the option rows instead of a read per user. Mirrors the GetOption merge,
	 * where a user row wins over the common one.
	 *
	 * @param int[] $userIds
	 * @return int[] the subset of $userIds with the planner messages turned off
	 */
	public static function getPlannerMessageDisabledUserIds(array $userIds): array
	{
		if ($userIds === [])
		{
			return [];
		}

		// One query bounded by the requested ids plus the common row. The stored value is matched
		// against the serialized flag as a string: it comes from user_options.php under the user's
		// own control, so anything but the expected scalar is refused without an unserialize call.
		$helper = Application::getConnection()->getSqlHelper();
		$optionName = $helper->forSql(
			mb_strtolower(self::BOT_CODE . '_' . self::BOT_OPTION_PLANNER_MESSAGE_DISABLED),
		);
		$category = $helper->forSql(self::MODULE_ID);
		$idList = implode(',', array_map('intval', $userIds));

		$perUser = [];
		$common = false;
		$result = Application::getConnection()->query(
			"SELECT USER_ID, COMMON, VALUE FROM b_user_option
			 WHERE CATEGORY = '{$category}' AND NAME = '{$optionName}'
			   AND (COMMON = 'Y' OR USER_ID IN ({$idList}))",
		);
		while ($row = $result->fetch())
		{
			$isDisabled = $row['VALUE'] === serialize('Y');
			if ($row['COMMON'] === 'Y')
			{
				$common = $isDisabled;
			}
			else
			{
				$perUser[(int)$row['USER_ID']] = $isDisabled;
			}
		}

		return array_values(array_filter(
			$userIds,
			static fn(int $id): bool => $perUser[$id] ?? $common,
		));
	}

	public static function setPlannerMessageDisabled(int $userId, bool $disabled): void
	{
		self::setBotOption(
			$userId,
			self::BOT_OPTION_PLANNER_MESSAGE_DISABLED,
			$disabled ? 'Y' : 'N',
		);
	}
}
