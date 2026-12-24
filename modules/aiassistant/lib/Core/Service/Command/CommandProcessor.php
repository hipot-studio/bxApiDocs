<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Command;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Dto\CommandMessageDto;
use Bitrix\AiAssistant\Core\Dto\RepeatUsageContextDto;
use Bitrix\AiAssistant\Core\Enum\LaunchSource;
use Bitrix\AiAssistant\Core\Helper\ChatScenarioHelper;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Integrations\ImBot\SupportService;
use Bitrix\AiAssistant\Trigger\Dto\ChatContextDto;
use Bitrix\AiAssistant\Trigger\Service\Dto\WelcomeAnalyticsContextDto;
use Bitrix\AiAssistant\Trigger\Service\TriggerExecutor;
use Bitrix\AiAssistant\Widget\Service\HintService;
use Bitrix\Im\Chat;
use Bitrix\Im\V2;
use Bitrix\Im\V2\Chat\ChatFactory;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Pull\Event;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;
use CIMMessenger;
use Exception;
use Throwable;

class CommandProcessor
{
	public const COMMAND_SUGGEST_REPLY = 'suggestReply';
	private const GENERATION_SOURCE_SUGGEST_CLICK = 'suggest_click';
	private const WELCOME_ORIGIN = 'welcome';
	private const WELCOME_SUGGEST_IDS = ['1', '2', '3'];

	public function process(CommandMessageDto $commandMessageDto): void
	{
		match ($commandMessageDto->command)
		{
			'createSupportMessage' => $this->createSupportMessage(
				$commandMessageDto->userId,
				$commandMessageDto->chatId,
				$commandMessageDto->commandData['message'] ?? '',
				(int)$commandMessageDto->messageId,
			),
			'createCopilotMessage' => $this->createCopilotMessage(
				$commandMessageDto->userId,
				$commandMessageDto->chatId,
				$commandMessageDto->commandData['originalQuestion'] ?? null,
				$commandMessageDto->commandData['contextSummary'] ?? null,
				(int)$commandMessageDto->messageId,
			),
			'repeatRequest' => $this->repeatRequest(
				$commandMessageDto->userId,
				$commandMessageDto->chatId,
				(int)($commandMessageDto->commandData['repeatMessageId'] ?? 0),
				(int)$commandMessageDto->messageId,
			),
			self::COMMAND_SUGGEST_REPLY => $this->suggestReply(
				$commandMessageDto->userId,
				$commandMessageDto->chatId,
				(int)$commandMessageDto->messageId,
				$commandMessageDto->message,
			),
			'extendLimitRequest' => $this->extendLimitRequest(
				$commandMessageDto->userId
			),
			'sendAnalyticsEvent' => $this->sendAnalyticsEvent(
				$commandMessageDto->userId,
				$commandMessageDto->chatId,
				$commandMessageDto->message,
				$commandMessageDto->commandData['type'] ?? 'unknown',
				(int)$commandMessageDto->messageId,
				$commandMessageDto->commandData,
				$commandMessageDto->platform,
			),
			'runTrigger' => $this->runTrigger(
				$commandMessageDto->userId,
				is_string($commandMessageDto->commandData['triggerCode'] ?? null)
					? $commandMessageDto->commandData['triggerCode']
					: '',
				isset($commandMessageDto->commandData['entityId'])
					? (string)$commandMessageDto->commandData['entityId']
					: '',
				is_array($commandMessageDto->commandData['context'] ?? null)
					? $commandMessageDto->commandData['context']
					: [],
				is_string($commandMessageDto->commandData['userMessage'] ?? null)
					? $commandMessageDto->commandData['userMessage']
					: '',
				(int)$commandMessageDto->messageId,
				$commandMessageDto->chatId,
			),
			default => null,
		};
	}

	private function createSupportMessage(int $userId, int $sourceChatId, string $message, int $sourceMessageId)
	{
		$supportService = ServiceLocator::getInstance()->get(SupportService::class);
		$supportChatId = $supportService->createDialog($userId);
		$supportService->sendQuestion(
			$userId,
			$supportChatId,
			$message ?? '',
			[SupportService::MESSAGE_PARAM_AI_SOURCE => SupportService::AI_SOURCE_VALUE]
		);
		ServiceLocator::getInstance()->get(HintService::class)->showChatById($userId, 'chat' . $supportChatId);
		$chatAnalytics = $this->getChatAnalytics($sourceMessageId);
		$this->getAnalytics()->sendClickSupportEvent($chatAnalytics);
	}

	private function createCopilotMessage(
		int $userId,
		int $sourceChatId,
		string $originalQuestion,
		?string $contextSummary,
		int $sourceMessageId,
	)
	{
		if (!Loader::includeModule('imbot'))
		{
			return;
		}
		
		if (!CopilotChatBot::isEnabled())
		{
			return;
		}

		$copilotBotId = CopilotChatBot::getBotId();
		if (!$copilotBotId)
		{
			return;
		}

		$chatId = $this->createCopilotChat($userId, $copilotBotId);
		if (!$chatId)
		{
			return;
		}

		$chat = Chat::getById($chatId);
		if (!$chat)
		{
			return;
		}

		$message = $this->buildCopilotMessage($originalQuestion, $contextSummary);
		$copilotName = Loc::getMessage('AIASSISTANT_COPILOT_NAME');
		$messageWithMention = "[USER={$copilotBotId}]{$copilotName}[/USER] {$message}";

		try
		{
			CIMMessenger::add([
				'CHAT_ID' => $chatId,
				'MESSAGE' => $messageWithMention,
				'FROM_USER_ID' => $userId,
				'URL_PREVIEW' => 'N',
			]);
		}
		catch (Exception $e)
		{
			return;
		}

		try
		{
			ServiceLocator::getInstance()->get(HintService::class)->showChatById($userId, 'chat' . $chatId);
		}
		catch (Exception $e)
		{
			return;
		}
		
		$chatAnalytics = $this->getChatAnalytics($sourceMessageId);
		$this->getAnalytics()->sendClickCopilotEvent($chatAnalytics);
	}

	private function buildCopilotMessage(string $originalQuestion, ?string $contextSummary = null): string
	{
		if ($contextSummary)
		{
			return "{$contextSummary}\n\n {$originalQuestion}";
		}
		
		return $originalQuestion;
	}

	private function repeatRequest(int $userId, int $chatId, int $repeatMessageId, int $errorMessageId = 0): void
	{
		if ($repeatMessageId <= 0 || $chatId <= 0)
		{
			return;
		}

		$message = ImBot::getMessageEntityById($repeatMessageId);
		if ($message === null)
		{
			return;
		}

		// The id comes from the client payload: only the chat that owns the button may be repeated.
		if ((int)$message->getChatId() !== $chatId)
		{
			return;
		}
		if ($errorMessageId > 0)
		{
			$errorMessage = ImBot::getMessageEntityById($errorMessageId);
			if ($errorMessage === null || !$this->isMatchingRetryError($errorMessage, $chatId, $repeatMessageId))
			{
				$this->getLogger()->warning(
					'repeatRequest: retry error does not match the requested message'
					. ' chatId={chatId}, errorMessageId={errorMessageId},'
					. ' repeatMessageId={repeatMessageId}, authorId={authorId}',
					[
						'chatId' => $chatId,
						'errorMessageId' => $errorMessageId,
						'repeatMessageId' => $repeatMessageId,
						'authorId' => (int)($errorMessage?->getAuthorId() ?? 0),
					],
				);

				return;
			}
		}

		// A snapshot is worth carrying, never worth refusing the repeat over: without one the turn
		// is charged the way every turn was charged before snapshots existed.
		$repeatUsageContext = null;
		try
		{
			$state = ImBot::readRepeatUsageState($repeatMessageId);
			if ($state->hasTrustedRepeatMarker !== ($state->context !== null))
			{
				throw new \UnexpectedValueException('Repeat usage state is not a complete pair');
			}

			if ($state->hasTrustedRepeatMarker)
			{
				// A chain of repeats keeps the snapshot of the very first turn, including Chat.
				$repeatUsageContext = $state->context;
			}
			else
			{
				// An answer of the bot is charged to nobody: the bot holds no quota of its own.
				$authorId = (int)$message->getAuthorId();
				if ($this->isBotAuthor($authorId))
				{
					$authorId = 0;
				}

				if ($authorId > 0)
				{
					$paramsById = ServiceLocator::getInstance()
						->get(MessageParamsRepository::class)
						->getMessagesParams([$repeatMessageId])
					;
					$repeatUsageContext = new RepeatUsageContextDto(
						LaunchSource::fromParams($paramsById[$repeatMessageId] ?? []),
						$authorId,
					);
				}
			}
		}
		catch (Throwable $e)
		{
			$repeatUsageContext = null;
			$this->getLogger()->warning(
				'repeatRequest: repeat usage context is unreadable, repeating without a snapshot',
				[
					'messageId' => $repeatMessageId,
					'error' => $e::class . ': ' . $e->getMessage(),
				],
			);
		}

		$cleanText = (string)$message->getMessage();
		$replyId = $message->hasReply() ? $message->getReplyId() : null;

		ImBot::deleteMessage($repeatMessageId);
		if ($errorMessageId > 0)
		{
			ImBot::deleteMessage($errorMessageId);
		}
		ImBot::deleteErrorMessage($chatId, $repeatMessageId);
		$this->createUserMessage(
			$userId,
			$chatId,
			$cleanText,
			$replyId,
			ImBot::GENERATION_SOURCE_REGENERATE,
			$repeatUsageContext,
		);
	}

	private function isMatchingRetryError(V2\Message $errorMessage, int $chatId, int $repeatMessageId): bool
	{
		$params = $errorMessage->getParams();
		$authorId = (int)$errorMessage->getAuthorId();

		if (
			(int)$errorMessage->getChatId() !== $chatId
			|| $authorId <= 0
			|| !V2\Entity\User\Data\BotData::getInstance($authorId)->exists()
			|| $params->get(V2\Message\Params::COMPONENT_ID)->getValue() !== 'ErrorMessage'
		)
		{
			return false;
		}
		if ($params->isSet(V2\Message\Params::COPILOT_TRIGGER_MESSAGE_ID))
		{
			return (int)$params->get(V2\Message\Params::COPILOT_TRIGGER_MESSAGE_ID)->getValue() === $repeatMessageId;
		}

		$buttons = $params->get(V2\Message\Params::KEYBOARD)->getValue();
		foreach (is_array($buttons) ? $buttons : [] as $button)
		{
			if (
				!is_array($button)
				|| ($button['COMMAND'] ?? null) !== ImBot::COMMAND_ACTION
				|| !is_string($button['COMMAND_PARAMS'] ?? null)
			)
			{
				continue;
			}

			$command = json_decode($button['COMMAND_PARAMS'], true);
			if (
				is_array($command)
				&& ($command[1] ?? null) === 'repeatRequest'
				&& (int)($command[2]['repeatMessageId'] ?? 0) === $repeatMessageId
			)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Two bots answer on this path: the assistant bot of the module and the BitrixGPT bot of imbot,
	 * the one a mention is answered by. Neither holds a quota, so neither can own a usage snapshot.
	 */
	private function isBotAuthor(int $authorId): bool
	{
		if ($authorId <= 0)
		{
			return false;
		}

		if ($authorId === ImBot::getBotId())
		{
			return true;
		}

		if (!Loader::includeModule('imbot') || !CopilotChatBot::isEnabled())
		{
			return false;
		}

		return $authorId === CopilotChatBot::getBotId();
	}

	private function suggestReply(int $userId, int $chatId, int $botMessageId, string $text): void
	{
		if ($text === '' || $botMessageId <= 0)
		{
			return;
		}

		$replyId = $this->shouldReplyToMessage($chatId, $botMessageId) ? $botMessageId : null;
		ImBot::createUserMessage(
			$userId,
			$chatId,
			$text,
			$replyId,
			self::GENERATION_SOURCE_SUGGEST_CLICK,
		);
		$chatAnalytics = $this->getChatAnalytics($botMessageId);
		$this->getAnalytics()->sendClickSuggestEvent('reply', $chatAnalytics);
	}

	private function shouldReplyToMessage(int $chatId, int $botMessageId): bool
	{
		$chat = V2\Chat::getInstance($chatId);

		// Group chats and multi-user copilot chats always post a reply: to re-trigger
		// the bot (group, where a plain message is ignored without a mention/reply) and
		// to anchor attribution among several participants.
		if (!ChatScenarioHelper::isOneToOneCopilot($chat))
		{
			return true;
		}

		// In a one-to-one copilot chat the bot answers every message, so a reply only
		// helps to anchor context for an older answer: reply only when a newer message
		// already exists. Replying to the last message would be visual noise.
		return $chat->getLastMessageId() > $botMessageId;
	}

	private function createCopilotChat(int $userId, int $copilotBotId): ?int
	{
		try
		{
			$result = ChatFactory::getInstance()->addChat([
				'TYPE' => V2\Chat::IM_TYPE_COPILOT,
				'TITLE' => Loc::getMessage('AIASSISTANT_COPILOT_CHAT_TITLE'),
				'AUTHOR_ID' => $userId,
				'USERS' => [$userId, $copilotBotId]
			]);

			if ($result->isSuccess() && $result->hasResult())
			{
				$chatId = $result->getChatId();
				return (int)$chatId;
			}

			return null;
		}
		catch (Exception $e)
		{
			return null;
		}
	}

	private function extendLimitRequest(int $userId)
	{
		$supportService = ServiceLocator::getInstance()->get(SupportService::class);
		$supportChatId = $supportService->createDialog($userId);
		$messageCode = 'AIASSISTANT_EXTEND_LIMIT_SUPPORT_REQUEST';
		$replacements = [];
		if (Feature::getInstance()->isBitrixGptV2Available() && Loader::includeModule('ui'))
		{
			$messageCode .= '_BITRIX_GPT';
			$replacements['#COPILOT_NAME#'] = (new CopilotNameService())->getCopilotName();
		}
		$supportService->sendQuestion($userId, $supportChatId, Loc::getMessage($messageCode, $replacements));
		ServiceLocator::getInstance()->get(HintService::class)->showChatById($userId, 'chat' . $supportChatId);
	}

	protected function sendAnalyticsEvent(
		int $userId,
		int $chatId,
		string $message,
		string $type,
		int $sourceMessageId,
		array $commandData,
		string $platform,
	): void
	{
		if ($chatId <= 0)
		{
			$this->getLogger()->error(sprintf(
				'sendAnalyticsEvent: chat is not resolved, chatId=%d type=%s',
				$chatId,
				$type,
			));

			return;
		}

		$messageId = $this->createUserMessage(
			$userId,
			$chatId,
			$message,
			null,
			self::GENERATION_SOURCE_SUGGEST_CLICK,
		);
		$chatAnalytics = $this->getChatAnalytics($sourceMessageId);
		$this->getAnalytics()->sendClickSuggestEvent($type, $chatAnalytics);

		$suggestId = $commandData['suggestId'] ?? null;
		if (
			($commandData['origin'] ?? null) !== self::WELCOME_ORIGIN
			|| !is_string($suggestId)
			|| !in_array($suggestId, self::WELCOME_SUGGEST_IDS, true)
		)
		{
			return;
		}

		try
		{
			$this->getAnalytics()->sendWelcomeSuggestClickEvent(
				WelcomeAnalyticsContextDto::fromCommandData($commandData, $platform),
				$chatId,
				$suggestId,
				$messageId > 0,
				$userId,
			);
		}
		catch (Throwable)
		{
		}
	}

	protected function createUserMessage(
		int $userId,
		int $chatId,
		string $message,
		?int $replyId,
		?string $generationSource,
		?RepeatUsageContextDto $repeatUsageContext = null,
	): int
	{
		return ImBot::createUserMessage(
			$userId,
			$chatId,
			$message,
			$replyId,
			$generationSource,
			$repeatUsageContext,
		);
	}

	private function runTrigger(
		int $userId,
		string $triggerCode,
		string $entityId,
		array $context,
		string $userMessage,
		int $sourceMessageId,
		int $sourceChatId,
	): void
	{
		if ($triggerCode === '')
		{
			$this->getLogger()->error('runTrigger: invalid payload, empty triggerCode');

			return;
		}

		$entityId = ($entityId === '') ? null : $entityId;

		$executor = ServiceLocator::getInstance()->get(TriggerExecutor::class);

		try
		{
			if (!isset($context['initialMessage']) || ((string)$context['initialMessage'] === ''))
			{
				$intro = $executor->resolveActionByCode($triggerCode)->getMessage();
				if ($intro !== '')
				{
					$context['initialMessage'] = $intro;
				}
			}

			$result = $executor->execute(
				$triggerCode,
				$userId,
				$entityId,
				ChatContextDto::fromArray($context),
			);
		}
		catch (Throwable $e)
		{
			$this->getLogger()->error(sprintf(
				'runTrigger failed for %s: %s',
				$triggerCode,
				$e->getMessage(),
			));

			return;
		}

		if ($userMessage !== '')
		{
			ImBot::createUserMessage(
				$userId,
				$result->chatId,
				$userMessage,
				null,
				self::GENERATION_SOURCE_SUGGEST_CLICK,
			);
		}

		$this->sendTriggerChatOpenEvent($userId, $result->chatId, $result->isNew);

		$chatAnalytics = $this->getChatAnalytics($sourceMessageId);
		$this->getAnalytics()->sendClickSuggestEvent('trigger:' . $triggerCode, $chatAnalytics);
	}

	protected function getLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	protected function getAnalytics(): AnalyticsService
	{
		return ServiceLocator::getInstance()->get(AnalyticsService::class);
	}

	private function getChatAnalytics(int $messageId): ?array
	{
		return $this->getAnalytics()->getChatAnalytics($messageId);
	}

	private function sendTriggerChatOpenEvent(int $userId, int $chatId, bool $isNew): void
	{
		if (!Loader::includeModule('pull'))
		{
			return;
		}

		Event::add($userId, [
			'module_id' => 'aiassistant',
			'command' => 'triggerChatOpen',
			'params' => [
				'chatId' => $chatId,
				'isNew' => $isNew,
			],
		]);
		Event::send();
	}
}
