<?php

namespace Bitrix\Imbot\Bot;

use Bitrix\AI;
use Bitrix\AI\Integration\Imbot\AiCopilotChatBot;
use Bitrix\AiAssistant\Core\Im\ImBot as AiAssistantImBot;
use Bitrix\Im;
use Bitrix\ImBot;
use Bitrix\Main\Error;
use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

/**
 * Proxy class: all logic delegated to \Bitrix\AI\Integration\Imbot\AiCopilotChatBot.
 * Kept for backward compatibility.
 * @internal
 */
class CopilotChatBot extends Base
{
	public const BOT_CODE = 'copilot';

	public const
		CONTEXT_MODULE = 'im',
		CONTEXT_ID = 'copilot_chat',
		CONTEXT_SUMMARY = 'copilot_chat_summary',
		SUMMARY_PROMPT_ID = 'set_ai_session_name',
		ASSISTANT_ROLE_ID = 'copilot_assistant_chat'
	;

	public const
		OPTION_CONTEXT_AMOUNT = 'copilot_context_amount',
		CONTEXT_AMOUNT_DEFAULT = 25,
		OPTION_MENTION_CONTEXT_AMOUNT = 'copilot_mention_context_amount',
		EXTERNAL_MENTION_CONTEXT_AMOUNT = 50
	;

	public const
		OPTION_MODE = 'copilot_mode',
		MODE_LONG_PULLING = 'long_pulling',
		MODE_ASYNC_QUEUE = 'async_queue'
	;

	public const
		MESSAGE_COMPONENT_ID = 'CopilotMessage',
		MESSAGE_COMPONENT_START = 'ChatCopilotCreationMessage',
		MESSAGE_COMPONENT_COLLECTIVE = 'ChatCopilotAddedUsersMessage',
		MESSAGE_PARAMS_ERROR = 'COPILOT_ERROR',
		MESSAGE_PARAMS_MORE = 'COPILOT_HAS_MORE',
		// Mirrors aiassistant \Bitrix\AiAssistant\Core\Im\ImBot::PARAM_SCHEDULED_TASK_RUN_ID as a
		// literal on purpose: on a portal without that module, or with a version that predates the
		// marker, this name is the whole contract there is to read, and the marker is read on every
		// incoming copilot message.
		MESSAGE_PARAMS_SCHEDULED_TASK_RUN_ID = 'SCHEDULED_TASK_RUN_ID'
	;

	public const ALL_COPILOT_MESSAGE_COMPONENTS = [
		self::MESSAGE_COMPONENT_ID,
		self::MESSAGE_COMPONENT_START,
		self::MESSAGE_COMPONENT_COLLECTIVE,
	];

	public const
		ERROR_SYSTEM = 'SYSTEM_ERROR',
		ERROR_AGREEMENT = 'AGREEMENT_ERROR',
		ERROR_TARIFF = 'TARIFF_ERROR',
		ERROR_NETWORK = 'NETWORK',
		AI_ENGINE_ERROR_PROVIDER = 'AI_ENGINE_ERROR_PROVIDER',
		LIMIT_IS_EXCEEDED_DAILY = 'LIMIT_IS_EXCEEDED_DAILY',
		LIMIT_IS_EXCEEDED_MONTHLY = 'LIMIT_IS_EXCEEDED_MONTHLY',
		LIMIT_IS_EXCEEDED_BAAS = 'LIMIT_IS_EXCEEDED_BAAS'
	;

	// A portal may carry an ai module that predates the handler: loading the module is not enough.
	// Remembered because the gate stands on the message list hit path, while a negative class_exists()
	// walks the autoloader anew on every call.
	private static ?bool $aiHandlerAvailable = null;

	private static function isAiHandlerAvailable(): bool
	{
		self::$aiHandlerAvailable ??= Loader::includeModule('ai') && class_exists(AiCopilotChatBot::class);

		return self::$aiHandlerAvailable;
	}

	public static function register(array $params = []): int
	{

		if (!self::isAiHandlerAvailable())
		{
			self::addError(new ImBot\Error(
					__METHOD__,
					self::ERROR_SYSTEM,
					Loc::getMessage('IMBOT_COPILOT_UNAVAILABLE') ?? 'Module AI is unavailable'
				));

			return -1;
		}

		return AiCopilotChatBot::register($params);
	}

	public static function getEventHandlerList(): array
	{
		return self::isAiHandlerAvailable() ? AiCopilotChatBot::getEventHandlerList() : [];
	}

	public static function unRegister(): bool
	{
		if (self::isAiHandlerAvailable())
		{
			return AiCopilotChatBot::unRegister();
		}

		if (!Loader::includeModule('im'))
		{
			return false;
		}

		$eventManager = EventManager::getInstance();
		foreach ([
			['module' => 'ai', 'event' => 'onQueueJobExecute', 'handler' => 'onQueueJobMessage'],
			['module' => 'ai', 'event' => 'onQueueJobFail', 'handler' => 'onQueueJobFail'],
			['module' => 'ai', 'event' => 'onContextGetMessages', 'handler' => 'onGetContextMessages'],
		] as $handler)
		{
			$eventManager->unRegisterEventHandler(
				$handler['module'],
				$handler['event'],
				self::MODULE_ID,
				self::class,
				$handler['handler']
			);
		}

		return Im\Bot::unRegister(['BOT_ID' => self::getBotId()]);
	}


	public static function isEnabled(): bool
	{
		return self::isAiHandlerAvailable() && AiCopilotChatBot::isEnabled();
	}

	public static function refreshAgent(bool $regular = false): string
	{
		if (self::isAiHandlerAvailable())
		{
			return AiCopilotChatBot::refreshAgent($regular);
		}

		// An empty result is a command to drop the agent record, not a neutral value: the agent has to
		// reschedule itself under the name it is registered with and retry once ai catches up. The two
		// agents are registered under different spellings of the same call, and the kernel looks an
		// existing record up by NAME as written - see imbot/dev/updates/current/updater/index.php.
		return $regular
			? '\\' . self::class . '::refreshAgent(true);'
			: self::class . '::refreshAgent();'
		;
	}

	public static function updateBotProperties(): bool
	{
		return self::isAiHandlerAvailable() && AiCopilotChatBot::updateBotProperties();
	}

	public static function uploadAvatar($lang = LANGUAGE_ID): array|bool|string
	{
		return self::isAiHandlerAvailable() ? AiCopilotChatBot::uploadAvatar($lang) : parent::uploadAvatar($lang);
	}

	public static function onMessageAdd($messageId, $messageFields): bool
	{
		if (self::isAiHandlerAvailable())
		{
			return AiCopilotChatBot::onMessageAdd($messageId, $messageFields);
		}

		self::sendHandlerUnavailableNotice((int)$messageId, $messageFields);

		return false;
	}

	public static function getMessageRoute(Im\V2\Message $message): ?string
	{
		return self::isAiHandlerAvailable() && method_exists(AiCopilotChatBot::class, 'getMessageRoute')
			? AiCopilotChatBot::getMessageRoute($message) : null;
	}

	// Stays silent without the handler on purpose: copilot is a guest in a foreign chat here.
	public static function onExternalMention(int $messageId, array $messageFields): bool
	{
		return self::isAiHandlerAvailable()
			&& !(Im\V2\Chat::getInstance((int)$messageFields['TO_CHAT_ID']) instanceof Im\V2\Chat\OpenLineChat)
			&& AiCopilotChatBot::onExternalMention($messageId, $messageFields)
		;
	}

	public static function onMessageUpdate($messageId, $messageFields): bool
	{
		return self::isAiHandlerAvailable() && AiCopilotChatBot::onMessageUpdate($messageId, $messageFields);
	}

	public static function onMessageDelete($messageId, $messageFields): bool
	{
		return self::isAiHandlerAvailable() && AiCopilotChatBot::onMessageDelete($messageId, $messageFields);
	}

	public static function onGetContextMessages($moduleId, $contextId, $parameters = [], $nextStep = null): array
	{
		return
			self::isAiHandlerAvailable()
				? AiCopilotChatBot::onGetContextMessages($moduleId, $contextId, $parameters, $nextStep)
				: []
			;
	}

	public static function onQueueJobMessage(string $hash, AI\Engine\IEngine $engine, AI\Result $result, ?Error $error): void
	{
		if (self::isAiHandlerAvailable())
		{
			AiCopilotChatBot::onQueueJobMessage($hash, $engine, $result, $error);
		}
	}

	public static function onQueueJobFail(string $hash, AI\Engine\IEngine $engine, AI\Result $result, ?Error $error): void
	{
		if (self::isAiHandlerAvailable())
		{
			AiCopilotChatBot::onQueueJobFail($hash, $engine, $result, $error);
		}
	}

	public static function getEngineByChat(Im\V2\Chat $chat, ?AI\Context $context = null): ?AI\Engine
	{
		return self::isAiHandlerAvailable() ? AiCopilotChatBot::getEngineByChat($chat, $context) : null;
	}

	public static function getDialogMeaning(array $messageFields, Im\V2\Chat $chat): void
	{
		if (self::isAiHandlerAvailable())
		{
			AiCopilotChatBot::getDialogMeaning($messageFields, $chat);
		}
	}

	public static function onChatStart($dialogId, $joinFields)
	{
		return self::isAiHandlerAvailable() ? AiCopilotChatBot::onChatStart($dialogId, $joinFields) : false;
	}

	public static function onGetInputActionStatusMessages()
	{
		return self::isAiHandlerAvailable() ? AiCopilotChatBot::onGetInputActionStatusMessages() : [];
	}

	public static function getMode(): string
	{
		return self::isAiHandlerAvailable() ? AiCopilotChatBot::getMode() : self::MODE_LONG_PULLING;
	}

	public static function getContextAmount(): int
	{
		return self::isAiHandlerAvailable() ? AiCopilotChatBot::getContextAmount() : self::CONTEXT_AMOUNT_DEFAULT;
	}

	public static function isMemoryContextEnabled(): bool
	{
		return self::isAiHandlerAvailable() && AiCopilotChatBot::isMemoryContextEnabled();
	}

	/**
	 * Tells the chat that copilot cannot answer. Runs on a portal that is already incomplete, so it
	 * keeps to the plain message transport and never throws.
	 */
	private static function sendHandlerUnavailableNotice(int $messageId, array $messageFields): void
	{
		$botId = self::getBotId();
		if ($botId <= 0)
		{
			return;
		}

		if (!self::deservesUnavailableNotice($messageId, $messageFields, $botId))
		{
			return;
		}

		$chatId = (int)($messageFields['TO_CHAT_ID'] ?? 0);
		if ($chatId <= 0)
		{
			return;
		}

		if (!Loader::includeModule('im'))
		{
			return;
		}

		\CIMMessenger::add([
			'FROM_USER_ID' => $botId,
			'CHAT_ID' => $chatId,
			'MESSAGE_TYPE' => IM_MESSAGE_CHAT,
			'URL_PREVIEW' => 'N',
			'MESSAGE' => Loc::getMessage('IMBOT_COPILOT_UNAVAILABLE') ?? 'Module AI is unavailable',
		]);
	}

	/**
	 * The handler that knows the answer rules is the one that is missing, so the proxy decides a
	 * single question of its own: is this payload something a person is waiting for an answer to.
	 * Only the checks the full path runs before it reacts at all are repeated - see
	 * checkMessageRestriction() and the early exits of processMessageAdd() in AiCopilotChatBot.
	 */
	private static function deservesUnavailableNotice(int $messageId, array $messageFields, int $botId): bool
	{
		// The notice arrives in onMessageAdd() as well, and answering it would loop the bot.
		if ((int)($messageFields['FROM_USER_ID'] ?? 0) === $botId)
		{
			return false;
		}

		if (isset($messageFields['SYSTEM']) && $messageFields['SYSTEM'] == 'Y')
		{
			return false;
		}

		// The params as the messenger published them with the event: the same array the full path
		// preloads its message from, and the one its own forwarded-message check reads.
		$params = $messageFields['PARAMS'] ?? [];
		if (!is_array($params))
		{
			$params = [];
		}

		// A forwarded message carries someone else's text and was never a question to the bot.
		if (isset($params['FORWARD_CONTEXT_ID']))
		{
			return false;
		}

		// Nothing was asked: a payload with neither text nor files never reached the answer path. Stands
		// before the marker of the scheduled run, the one check that loads a module to decide.
		if (empty($messageFields['MESSAGE']) && empty($messageFields['FILES']))
		{
			return false;
		}

		// A scheduled task run publishes its request as the task owner and submits that request to
		// the service itself, so the answer is on its way whatever happens here: the notice would
		// deny an answer the chat is about to get.
		return !self::isScheduledTaskRequest($messageId, $messageFields, $params);
	}

	/**
	 * Asks the owner of the scenario, aiassistant, whether this message is the request of a scheduled
	 * task run. It is asked rather than answered here because the payload of the event does not
	 * guarantee the params: when the marker is missing from the payload, the owner reads the stored
	 * params of the message by its id - see isScheduledTaskRequest() in Core\Im\ImBot there.
	 *
	 * The gate repeats the reason the handler in ai gates the same module with: aiassistant is
	 * installed and updated on its own schedule, and is_callable() answers the question that matters,
	 * whether this class may call the method, while method_exists() says yes to a private one too.
	 */
	private static function isScheduledTaskRequest(int $messageId, array $messageFields, array $params): bool
	{
		if (
			Loader::includeModule('aiassistant')
			&& is_callable([AiAssistantImBot::class, 'isScheduledTaskRequest'])
		)
		{
			try
			{
				return AiAssistantImBot::isScheduledTaskRequest($messageId, $messageFields);
			}
			catch (\Throwable)
			{
				// is_callable() says nothing about the arity: a signature of the owner that drifted apart
				// costs the stored params and nothing more, instead of a fatal error on every message of
				// the messenger. What is left is the marker the payload carries on the publishing path.
			}
		}

		return (int)($params[self::MESSAGE_PARAMS_SCHEDULED_TASK_RUN_ID] ?? 0) > 0;
	}
}
