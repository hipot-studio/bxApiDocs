<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Bot;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Dto\ChatContextDto;
use Bitrix\AiAssistant\Core\Enum\ButtonAction;
use Bitrix\AiAssistant\Core\Enum\ButtonStyle;
use Bitrix\AiAssistant\Core\Helper\CopilotMentionHelper;
use Bitrix\AiAssistant\Core\Helper\GuestUserHelper;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Message\DefaultMessage;
use Bitrix\AiAssistant\Core\Service\Command\CommandProcessor;
use Bitrix\AiAssistant\Trigger\Service\TriggerExecutor;
use Bitrix\Im\Bot\Keyboard;
use Bitrix\Im\V2\Chat;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\Web\Uri;

class SuggestionKeyboardBuilder
{
	/**
	 * Entry of the AI sites generation the chat can link to.
	 */
	private const AI_SITES_ENTRY_PATH = '/sites/ai/';

	/**
	 * Wire contract of the landing funnel analytics: Bitrix\Landing\Metrika\Sections::URL_PARAM
	 * and its `chat` case. aiassistant must not depend on the landing module, so the names are kept
	 * as literals - the same way the landing frontend keeps them next to the enum.
	 */
	private const AI_SITES_SOURCE_PARAM = 'st_section';
	private const AI_SITES_SOURCE_CHAT = 'chat';

	public function __construct(
		private readonly SuggestionLinkSanitizer $linkSanitizer,
		private readonly TriggerExecutor $triggerExecutor,
	)
	{
	}

	public function attachButtons(
		DefaultMessage $message,
		array $responseBody,
		ChatContextDto $chatContext
	): void
	{
		if (!Feature::getInstance()->isContextualSuggestsEnabled())
		{
			return;
		}

		$contextualSuggestions = $responseBody['contextual_suggestions'] ?? null;
		if (!is_array($contextualSuggestions))
		{
			return;
		}

		// suggestions offer portal actions a chat guest cannot perform, so it gets no chips at all;
		// fail-closed, an undetermined user type is treated as a guest here
		if ($this->isChatGuest($chatContext->userId) !== false)
		{
			return;
		}

		$replyCommand = $this->shouldUseReplyCommand($chatContext) ? CommandProcessor::COMMAND_SUGGEST_REPLY : null;

		foreach (array_slice($contextualSuggestions, 0, 3) as $suggestion)
		{
			if (!is_array($suggestion) || empty($suggestion['text']) || !is_string($suggestion['text']))
			{
				continue;
			}

			$kind = is_string($suggestion['kind'] ?? null) ? strtolower($suggestion['kind']) : null;
			if ($kind === null && (isset($suggestion['trigger_code']) || isset($suggestion['triggerCode'])))
			{
				// Legacy AI service shape: {text, triggerCode[, entityId]} without an explicit `kind`.
				$kind = 'trigger';
			}
			$kind ??= 'text';

			try
			{
				match ($kind)
				{
					'link' => $this->addLinkButton($message, $suggestion),
					'trigger' => $this->addTriggerButton($message, $suggestion, $chatContext),
					'put' => $this->addPutButton($message, $suggestion, $chatContext),
					'text' => $this->addTextButton($message, $suggestion, $replyCommand),
					// An unknown kind means the service is ahead of the portal: skip the
					// suggestion instead of degrading it into sending its own label.
					default => null,
				};
			}
			catch (\Throwable)
			{
				// A broken suggestion must not abort delivery of the whole assistant answer.
				continue;
			}
		}
	}

	public function buildKeyboard(array $responseBody, ChatContextDto $chatContext, int $authorId): ?Keyboard
	{
		$carrier = new DefaultMessage('');
		$this->attachButtons($carrier, $responseBody, $chatContext);

		return ImBot::processKeyboard($carrier, $authorId);
	}

	protected function isChatGuest(int $userId): ?bool
	{
		return GuestUserHelper::isChatGuest($userId);
	}

	private function addLinkButton(DefaultMessage $message, array $suggestion): void
	{
		$rawLink = is_string($suggestion['link'] ?? null) ? $suggestion['link'] : '';
		$url = $this->linkSanitizer->sanitize($rawLink);
		if ($url === null)
		{
			return;
		}

		$url = $this->tagAiSitesChatSource($url);

		$message->addButton(
			title: $suggestion['text'],
			text: $suggestion['text'],
			link: $url,
			buttonStyle: ButtonStyle::Base,
			keepActive: true,
		);
	}

	/**
	 * Marks a jump to the AI sites generation made from the chat with its funnel source, so the
	 * landing analytics tells it apart from the market or the sites page. The mark rides only in the
	 * target of the link - the chat shows the button by its text, not by its address - and a source
	 * already set by the link author is kept.
	 */
	private function tagAiSitesChatSource(string $url): string
	{
		$path = (string)parse_url($url, PHP_URL_PATH);
		if (rtrim($path, '/') !== rtrim(self::AI_SITES_ENTRY_PATH, '/'))
		{
			return $url;
		}

		$query = [];
		parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
		if (array_key_exists(self::AI_SITES_SOURCE_PARAM, $query))
		{
			return $url;
		}

		return (new Uri($url))
			->addParams([self::AI_SITES_SOURCE_PARAM => self::AI_SITES_SOURCE_CHAT])
			->getUri()
		;
	}

	private function addTriggerButton(DefaultMessage $message, array $suggestion, ChatContextDto $chatContext): void
	{
		$triggerCode = is_string($suggestion['trigger_code'] ?? null)
			? $suggestion['trigger_code']
			: (is_string($suggestion['triggerCode'] ?? null) ? $suggestion['triggerCode'] : '')
		;
		if ($triggerCode === '')
		{
			return;
		}

		$action = $this->triggerExecutor->resolveRenderableAction($triggerCode, $chatContext->userId);
		if ($action === null)
		{
			return;
		}

		$userMessage = is_string($suggestion['user_message'] ?? null) ? trim($suggestion['user_message']) : '';

		$commandData = ['triggerCode' => $triggerCode];
		if ($userMessage !== '')
		{
			$commandData['userMessage'] = $userMessage;
		}

		// Allow-list keeps LLM-provided keys like `entityId` out of the forwarded payload:
		// the entity may come only from the server-side chat binding.
		if (is_array($suggestion['context'] ?? null))
		{
			$context = array_intersect_key(
				$suggestion['context'],
				array_flip(['contextData', 'suggestedTitle', 'initialMessage']),
			);
			if ($context !== [])
			{
				$commandData['context'] = $context;
			}
		}

		if (!$action->isEntityBound())
		{
			$message->addButton(
				title: $suggestion['text'],
				text: $suggestion['text'],
				link: null,
				command: 'runTrigger',
				commandData: $commandData,
				buttonStyle: ButtonStyle::Base,
			);

			return;
		}

		$entity = $this->resolveChatEntity($chatContext->chatId);
		if ($entity === null)
		{
			return;
		}

		$supportedType = $action->supportedEntityType();
		if (($supportedType !== null) && ($supportedType !== $entity['type']))
		{
			return;
		}

		$commandData['entityId'] = $entity['id'];
		$message->addButton(
			title: $suggestion['text'],
			text: $suggestion['text'],
			link: null,
			command: 'runTrigger',
			commandData: $commandData,
			buttonStyle: ButtonStyle::Base,
		);
	}

	/**
	 * @return array{type:string,id:string}|null null when the chat has no entity binding.
	 */
	protected function resolveChatEntity(int $chatId): ?array
	{
		if ($chatId <= 0)
		{
			return null;
		}

		$chat = Chat::getInstance($chatId);
		$type = (string)$chat->getEntityType();
		$id = (string)$chat->getEntityId();
		if (($type === '') || ($id === ''))
		{
			return null;
		}

		return ['type' => $type, 'id' => $id];
	}

	private function addTextButton(DefaultMessage $message, array $suggestion, ?string $replyCommand): void
	{
		$message->addButton(
			title: $suggestion['text'],
			text: $suggestion['text'],
			link: null,
			command: $replyCommand,
			buttonStyle: ButtonStyle::Base,
			// Command chips stay active (BLOCK='N') so a click does not optimistically lock the
			// whole keyboard; the clicked chip is disabled server-side via onCommandAdd. Plain
			// SEND chips (no command) have no server-side disable, so keep BLOCK='Y' to lock
			// them on click and avoid duplicate sends.
			keepActive: $replyCommand !== null,
		);
	}

	private function addPutButton(
		DefaultMessage $message,
		array $suggestion,
		ChatContextDto $chatContext,
	): void
	{
		$inputDraft = is_string($suggestion['input_draft'] ?? null) ? $suggestion['input_draft'] : '';
		if (trim($inputDraft) === '')
		{
			return;
		}

		$inputDraft = CopilotMentionHelper::buildPrefix($chatContext) . $inputDraft;

		$message->addButton(
			title: $suggestion['text'],
			// Preserve the draft's trailing space so the caret stays after the last word.
			text: $inputDraft,
			link: null,
			buttonStyle: ButtonStyle::Base,
			// The button stays clickable so the draft can be restored once the input is cleared again.
			// A click inserts at the caret rather than replacing the input, so clicking a second time
			// over the draft still standing in the field duplicates it.
			keepActive: true,
			action: ButtonAction::Put,
		);
	}

	private function shouldUseReplyCommand(ChatContextDto $chatContext): bool
	{
		// The reply command re-triggers the copilot bot specifically (its checkBotReply
		// gate matches the copilot bot id), so emit it only when the copilot bot is the
		// responder; other bots keep the plain SEND button. The chat is guaranteed to
		// exist here — the bot is answering inside it — so no existence check is needed.
		$copilotBotId = CopilotChatBot::getBotId();

		return $copilotBotId > 0
			&& $chatContext->botId === $copilotBotId
			&& $chatContext->chatId > 0;
	}
}
