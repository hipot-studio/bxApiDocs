<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\DataProviders;

use Bitrix\AI\Context;
use Bitrix\AI\Engine;
use Bitrix\AI\Payload\Text;
use Bitrix\AI\Prompt\Role;
use Bitrix\AiAssistant\Context\Contract\AbstractDataProvider;
use Bitrix\AiAssistant\Core\Config\ChatConfig;
use Bitrix\AiAssistant\Core\Config\SimpleRuntimeConfig;
use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\AiAssistant\Core\Helper\ChatScenarioHelper;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Message\MessageFilter;
use Bitrix\AiAssistant\Core\Repository\MessageRepository;
use Bitrix\AiAssistant\Core\Service\MessageParser;
use Bitrix\AiAssistant\DataProviders\History\MessageTextConverter;
use Bitrix\AiAssistant\DataProviders\History\ExplicitUrlExtractor;
use Bitrix\AiAssistant\DataProviders\History\BbCode\IdPreservingDecoder;
use Bitrix\AiAssistant\DataProviders\History\BbCode\SignatureResolver;
use Bitrix\AiAssistant\Core\Service\TokenBudgetCounter;
use Bitrix\AiAssistant\Core\Service\UntrustedWrapper;
use Bitrix\AiAssistant\DataProviders\Context\ChatContextBuilder;
use Bitrix\AiAssistant\DataProviders\Context\UserNameResolver;
use Bitrix\Im\V2;
use Bitrix\Im\V2\Integration\AI\RoleManager;
use Bitrix\Im\V2\Public\Dto\MessageHistory\FileItem;
use Bitrix\Im\V2\Public\Dto\MessageHistory\MessageItem;
use Bitrix\Im\V2\Public\Provider\MessageHistory\MessageHistoryFilter;
use Bitrix\Im\V2\Public\Provider\MessageHistory\MessageHistoryProvider;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\MimeType;

class ChatHistoryProvider extends AbstractDataProvider
{
	protected string $moduleId = 'imbot';

	protected int $maxMessageCount = ChatConfig::MAX_MESSAGE_COUNT;

	protected int $maxMessageCountHardCeiling = ChatConfig::MAX_MESSAGE_COUNT_HARD_CEILING;

	protected int $maxTokenCount;

	/**
	 * Chunk size for the F1 raw-message fetch. $allIds combines message ids and
	 * reply ids, so it can reach ~2 * MAX_MESSAGE_COUNT_HARD_CEILING; the load is
	 * split to keep each WHERE IN(...) (both b_im_message and b_im_message_param) bounded.
	 */
	private const RAW_FETCH_CHUNK_SIZE = 500;

	/**
	 * How far past the trigger to look for forward-companions. Forward-with-comment (im
	 * Chat\Message::sendAction) creates the comment first and the forwarded message(s) right
	 * after it, so a small lookahead covers the whole batch. {@see self::fetchForwardCompanions}.
	 */
	private const FORWARD_COMPANION_LOOKAHEAD = 20;
	private const ANSWER_VERSION_WINDOW_LIMIT = 100;

	public function __construct()
	{
		parent::__construct();
		$this->maxTokenCount = ChatConfig::getMaxTokenCount();
	}

	/** @return list<int> Accessible native IDs; one window and one level of reply/forward references. */
	public function getAnswerVersionMessageIds(
		int $chatId,
		int $turnId,
		?int $senderBotId,
		int $viewerUserId,
	): array
	{
		if ($chatId <= 0 || $turnId <= 0 || $viewerUserId <= 0 || !Loader::includeModule('im'))
		{
			return [];
		}
		$chat = V2\Chat::getInstance($chatId)->withContextUser($viewerUserId);
		if ($chat->getRelationByUserId($viewerUserId) === null || !$chat->checkAccess($viewerUserId)->isSuccess())
		{
			return [];
		}
		$canRead = static fn(V2\Message $message): bool => $message->getId() > 0
			&& $message->getChatId() === $chatId
			&& !$message->getParams()->isSet(V2\Message\Params::IS_DELETED)
			&& $message->checkAccess($viewerUserId)->isSuccess();
		$trigger = new V2\Message($turnId);
		if (!$canRead($trigger))
		{
			return [];
		}
		$window = V2\MessageCollection::find([
			'CHAT_ID' => $chatId, 'LAST_ID' => $turnId + 1, 'START_ID' => $chat->getStartId($viewerUserId),
		], ['ID' => 'DESC'], self::ANSWER_VERSION_WINDOW_LIMIT);
		$window->fillParams();
		$sources = [];
		foreach ($window as $message)
		{
			$sources[] = $message;
		}
		$sources = [...$sources, ...$this->fetchForwardCompanionsRaw($chatId, $turnId, $trigger->getAuthorId())];
		$ids = [];
		$companionIds = [];
		foreach ($sources as $message)
		{
			if (!$canRead($message))
			{
				continue;
			}
			$ids[$message->getId()] = true;
			$replyId = (int)$message->getReplyId();
			$forwardId = (int)$message->getParams()->get(V2\Message\Params::FORWARD_ID)->getValue();
			foreach ([$replyId, $forwardId] as $id)
			{
				if ($id > 0 && !isset($ids[$id]))
				{
					$companionIds[$id] = true;
				}
			}
		}
		if ($companionIds !== [])
		{
			$companions = new V2\MessageCollection(array_keys($companionIds));
			$companions->fillParams();
			foreach ($companions as $message)
			{
				if ($canRead($message))
				{
					$ids[$message->getId()] = true;
				}
			}
		}

		return array_keys($ids);
	}

	public function getData(int $userId, string $entityId, array $keys): array
	{
		$this->requireModules();

		$beforeMessageId = isset($keys['beforeMessageId']) ? (int)$keys['beforeMessageId'] : null;
		$senderBotId = isset($keys['senderBotId']) ? (int)$keys['senderBotId'] : null;
		if ($beforeMessageId !== null && $senderBotId !== null)
		{
			return $this->getDirectImHistory((int)$entityId, $beforeMessageId, $senderBotId, $userId);
		}

		$messageRepository = $this->getMessageRepository();
		$messageParser = $this->getMessageParser();
		$tokenCounter = $this->getTokenBudgetCounter();
		// No bb-code stripper runs on this branch, so lift/restore is here only to check an addressed
		// tag against its record: what the resolver cannot confirm still leaves defused.
		$bbCodeDecoder = new IdPreservingDecoder(new SignatureResolver($userId));

		$return = [];
		$tokensSoFar = 0;
		$cursor = PHP_INT_MAX;

		while (count($return) < $this->maxMessageCountHardCeiling)
		{
			$pageSize = min(
				$this->maxMessageCount,
				$this->maxMessageCountHardCeiling - count($return),
			);

			$messageFilter = new MessageFilter((int)$entityId, $cursor, [
				MessageType::Default,
				MessageType::ErrorMessage,
			]);
			$collection = $messageRepository->getMessagesHistoryWithoutErrorResponse(
				$messageFilter,
				$userId,
				$pageSize,
			);

			$itemsInPage = 0;
			$minIdInPage = PHP_INT_MAX;

			foreach ($collection as $message)
			{
				$itemsInPage++;
				if ($message->id < $minIdInPage)
				{
					$minIdInPage = $message->id;
				}

				if ($message->type->shouldSkipContext())
				{
					continue;
				}

				$parsedMessage = $messageParser->parseMessage($message);
				// convertMessageToDto() reports this module's own bot as author 0, which the resolver
				// reads as "nobody" and refuses to let vouch for the chat the bot itself named.
				$authorId = $message->authorId ?: ImBot::getBotId();
				['text' => $lifted, 'tags' => $tags] = $bbCodeDecoder->lift($parsedMessage->content, $authorId);
				$content = $bbCodeDecoder->restore($lifted, $tags);

				$return[] = [
					'role' => $message->authorId === $userId ? 'user' : 'assistant',
					'content' => $content,
					'params' => $message->params,
					'__explicitUrls' => ExplicitUrlExtractor::extract($content),
				];
				$tokensSoFar += $tokenCounter->count((string)$content);
			}

			if ($itemsInPage === 0)
			{
				break;
			}

			if ($tokensSoFar >= $this->maxTokenCount)
			{
				break;
			}

			$cursor = $minIdInPage;
		}

		$kept = $tokenCounter->trimToBudget($return, $this->maxTokenCount, newestIsLast: false);

		return array_reverse($kept);
	}

	private function getDirectImHistory(
		int $chatId,
		int $beforeMessageId,
		int $senderBotId,
		int $viewerUserId,
	): array
	{
		$chat = V2\Chat::getInstance($chatId);
		$isPrivateChat = ChatScenarioHelper::isOneToOneCopilot($chat) && $chat->getRelationByUserId($senderBotId) !== null;
		$tokenCounter = $this->getTokenBudgetCounter();

		$rawItems = [];
		$tokensSoFar = 0;
		$cursor = $beforeMessageId + 1;
		$hasOlderMessages = false;
		$visibilityFloor = false;

		while (count($rawItems) < $this->maxMessageCountHardCeiling)
		{
			$pageSize = min(
				$this->maxMessageCount,
				$this->maxMessageCountHardCeiling - count($rawItems),
			);

			$filter = new MessageHistoryFilter(
				chatId: $chatId,
				targetMessageId: $beforeMessageId,
				limit: $pageSize,
				beforeMessageId: $cursor,
				includeSystem: true,
			);
			$result = (new MessageHistoryProvider())->getList($filter);
			if (!$result->isSuccess())
			{
				// A failed read proves nothing about what lies below, so the window counts as cut.
				$hasOlderMessages = true;

				break;
			}

			// Read both flags before inspecting the page: a page emptied by shouldSkip() still carries
			// the floor, which belongs to the reader rather than to the page.
			$hasOlderMessages = $result->hasMore();
			$visibilityFloor = $result->isTruncated();

			$items = $result->getMessages();
			if (empty($items))
			{
				// No reset is needed: hasMore() is reported only once a page has filled the limit.
				break;
			}

			// Items within a page are chronological (oldest first, newest last).
			// Subsequent pages are older overall — prepend so the buffer stays globally chronological.
			$rawItems = array_merge($items, $rawItems);

			foreach ($items as $item)
			{
				$tokensSoFar += $this->countMessageItemTokens($tokenCounter, $item);
			}

			$cursor = $items[0]->id;

			if (!$hasOlderMessages)
			{
				break;
			}

			if ($tokensSoFar >= $this->maxTokenCount)
			{
				break;
			}
		}

		// NB: do NOT early-return on empty $rawItems. The triggering message may have been dropped
		// by shouldSkip() (e.g. a mention of another user in an otherwise-empty chat); the Inv-2
		// trigger guard below re-injects it. Every step in between is null-safe on empty input.
		$converter = new MessageTextConverter(
			$this->getMessageParser(),
			new IdPreservingDecoder(new SignatureResolver($viewerUserId)),
		);

		// F1: batch-fetch raw Message objects to recover attribution that MessageHistoryProvider strips
		// (forward params and old-style quotes). Reply originals outside the window are not fetched.
		$messageIds = array_map(static fn($item) => $item->id, $rawItems);
		$allIds = array_values(array_unique($messageIds));

		// Chunked so each WHERE IN(...) stays bounded — see RAW_FETCH_CHUNK_SIZE.
		$rawById = [];
		foreach (array_chunk($allIds, self::RAW_FETCH_CHUNK_SIZE) as $idsChunk)
		{
			$rawChunk = new V2\MessageCollection($idsChunk);
			$rawChunk->fillParams();
			$rawChunk->fillFiles();
			$rawChunk->getFiles()->fillTranscriptions();
			foreach ($rawChunk as $rawMsg)
			{
				$rawById[$rawMsg->getId()] = $rawMsg;
			}
		}

		// The trigger may have been dropped from the window by shouldSkip(), so it is fetched here and
		// warmed first: a context that exhausts the decoder's mention budget then degrades its oldest
		// mentions and never the triggering message.
		$triggerRaw = $rawById[$beforeMessageId] ?? $this->loadRawMessage($beforeMessageId);
		$warmUpSource = $rawById;
		if ($triggerRaw !== null)
		{
			$warmUpSource[$beforeMessageId] = $triggerRaw;
		}

		// Forward-companions belong to the current send, so they are warmed before the history window.
		$triggerAuthorId = $triggerRaw?->getAuthorId() ?? 0;
		$companionsRaw = $triggerAuthorId > 0
			? $this->fetchForwardCompanionsRaw($chatId, $beforeMessageId, $triggerAuthorId)
			: [];
		$converter->warmUpMentions(
			$this->warmUpTexts($beforeMessageId, $messageIds, $warmUpSource, $companionsRaw),
		);

		// Collect author ids from messages, replies and forwards for a single batched name lookup.
		$authorIds = [];
		foreach ($rawItems as $item)
		{
			if ($item->authorId > 0 && $item->authorId !== $senderBotId)
			{
				$authorIds[$item->authorId] = true;
			}
			if ($item->reply !== null && $item->reply->authorId > 0 && $item->reply->authorId !== $senderBotId)
			{
				$authorIds[$item->reply->authorId] = true;
			}
		}
		foreach ($rawById as $rawMsg)
		{
			if (!$rawMsg->getParams()->isSet(V2\Message\Params::FORWARD_USER_ID))
			{
				continue;
			}
			$forwardAuthorId = (int)$rawMsg->getParams()
				->get(V2\Message\Params::FORWARD_USER_ID)
				->getValue();
			if ($forwardAuthorId > 0 && $forwardAuthorId !== $senderBotId)
			{
				$authorIds[$forwardAuthorId] = true;
			}
		}
		$userNames = (new UserNameResolver())->resolve(array_keys($authorIds));

		// Build items keyed by source message id (enables __messageId tagging + the Inv-2 trigger guard).
		$built = [];
		foreach ($rawItems as $item)
		{
			$historyItem = $this->buildHistoryItem(
				$item,
				$rawById[$item->id] ?? null,
				$senderBotId,
				$isPrivateChat,
				$userNames,
				$rawById,
				$converter,
			);
			if ($historyItem !== null)
			{
				$historyItem['__messageId'] = $item->id;
				$built[$item->id] = $historyItem;
			}
		}

		// Inv-2 guard: the triggering message MUST be the last history item. MessageHistoryProvider's
		// shouldSkip() can drop it (e.g. CopilotChat + a mention of another user), which would otherwise
		// shift the derived userMessage to the previous message. Re-inject it from the raw trigger.
		if (!isset($built[$beforeMessageId]) && $triggerRaw !== null && !$triggerRaw->isSystem())
		{
			// The boundary dates itself from $rawById, and a re-injected trigger can be the only
			// entry left once the budget has eaten the history before it.
			$rawById[$beforeMessageId] = $triggerRaw;
			$targetItem = $this->buildHistoryItemFromRaw(
				$triggerRaw,
				$senderBotId,
				$isPrivateChat,
				$userNames,
				$converter,
			);
			if ($targetItem !== null)
			{
				$targetItem['__messageId'] = $beforeMessageId;
				$built[$beforeMessageId] = $targetItem;
			}
		}

		// Forward-with-comment surfaces the forwarded message(s) as context just before the trigger.
		$triggerItem = $built[$beforeMessageId] ?? null;
		$companions = ($triggerItem !== null && $companionsRaw !== [])
			? $this->buildForwardCompanions(
				$companionsRaw,
				$triggerAuthorId,
				$isPrivateChat,
				$senderBotId,
				$converter,
			)
			: [];

		if ($companions !== [])
		{
			unset($built[$beforeMessageId]);
			$return = [...array_values($built), ...$companions, $triggerItem];
		}
		else
		{
			$return = array_values($built);
		}
		// A private chat resolves its dialog id against the context user, and this lane may run
		// without one — the marker and the chat link would then address two different dialogs.
		$scopedChat = $chat->withContextUser($viewerUserId);

		$precedingBeforeTrim = self::countPrecedingHistory($return, $beforeMessageId);
		$return = $this->trimHistoryToBudget($return, $this->maxTokenCount, $tokenCounter);
		$return = $this->prependHistoryBoundary(
			$return,
			$rawById,
			ChatContextBuilder::resolveBoundaryReason(
				self::countPrecedingHistory($return, $beforeMessageId) < $precedingBeforeTrim
					|| $hasOlderMessages,
				$visibilityFloor,
			),
			ChatContextBuilder::resolveDialogId($scopedChat),
			$beforeMessageId,
		);

		$contextBuilder = new ChatContextBuilder();
		$contextMessage = $contextBuilder->build($scopedChat, $senderBotId);
		if ($contextMessage !== null)
		{
			$contextMessage[SimpleRuntimeConfig::LEGACY_SYSTEM_TYPE_TAG] =
				SimpleRuntimeConfig::SYSTEM_TYPE_CHAT_CONTEXT;
			array_unshift($return, $contextMessage);
		}

		$roleSystemMessage = $this->buildRoleSystemMessage($chatId);
		if ($roleSystemMessage !== null)
		{
			$roleSystemMessage[SimpleRuntimeConfig::LEGACY_SYSTEM_TYPE_TAG] =
				SimpleRuntimeConfig::SYSTEM_TYPE_ACTIVE_ROLE;
			array_unshift($return, $roleSystemMessage);
		}

		// Spotlighting preamble: if any transcript element contains UNTRUSTED blocks but the
		// context message did not already prepend the preamble, inject it as a system message.
		$contextHasPreamble = $contextMessage !== null
			&& str_contains((string)($contextMessage['content'] ?? ''), UntrustedWrapper::MARKER_PREFIX);
		if (!$contextHasPreamble)
		{
			$transcriptHasUntrusted = false;
			foreach ($return as $element)
			{
				if (str_contains((string)($element['content'] ?? ''), UntrustedWrapper::MARKER_PREFIX))
				{
					$transcriptHasUntrusted = true;
					break;
				}
			}
			if ($transcriptHasUntrusted)
			{
				$preambleMessage = [
					'role' => 'system',
					'content' => $contextBuilder->getSpotlightingPreamble(),
					'params' => (object)[],
					SimpleRuntimeConfig::LEGACY_SYSTEM_TYPE_TAG =>
						SimpleRuntimeConfig::SYSTEM_TYPE_SPOTLIGHTING_PREAMBLE,
				];
				array_unshift($return, $preambleMessage);
			}
		}

		return $return;
	}

	/**
	 * Pulls forward-companions of the trigger: forwarded message(s) created by the same send action.
	 *
	 * im Chat\Message::sendAction adds the comment (the bot trigger) FIRST and the forwarded
	 * message(s) right after it (higher ids); bot dispatch is deferred to a background job, so by
	 * the time history is built both rows exist. The backward history window (ids <= trigger) misses
	 * those forwards, so take the leading run of same-author forwarded messages right after the
	 * trigger; {@see self::buildForwardCompanions} turns them into chat_history items (oldest first)
	 * to be placed before the trigger.
	 *
	 * @return array<int, V2\Message>
	 */
	private function fetchForwardCompanionsRaw(
		int $chatId,
		int $triggerMessageId,
		int $triggerAuthorId,
	): array
	{
		$ids = \Bitrix\Im\Model\MessageTable::query()
			->setSelect(['ID'])
			->where('CHAT_ID', $chatId)
			->where('ID', '>', $triggerMessageId)
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::FORWARD_COMPANION_LOOKAHEAD)
			->fetchCollection()
			->getIdList()
		;
		if ($ids === [])
		{
			return [];
		}

		$collection = new V2\MessageCollection($ids);
		$collection->fillParams();
		$collection->fillFiles();
		$collection->getFiles()->fillTranscriptions();

		// MessageCollection does not guarantee select order — sort by id to walk chronologically.
		$byId = [];
		foreach ($collection as $msg)
		{
			$byId[$msg->getId()] = $msg;
		}
		ksort($byId);

		// Leading contiguous run of same-author forwarded messages; stop at the first message that
		// is not (same author AND a forward) — e.g. the bot reply or another user's message.
		$companionsRaw = [];
		foreach ($byId as $msg)
		{
			if (
				$msg->getAuthorId() !== $triggerAuthorId
				|| !$msg->getParams()->isSet(V2\Message\Params::FORWARD_CONTEXT_ID)
			)
			{
				break;
			}

			$companionsRaw[] = $msg;
		}

		return $companionsRaw;
	}

	/**
	 * Renders the forward-companions of {@see self::fetchForwardCompanionsRaw} as chat_history items.
	 *
	 * @param array<int, V2\Message> $companionsRaw
	 * @return array<int, array>
	 */
	private function buildForwardCompanions(
		array $companionsRaw,
		int $triggerAuthorId,
		bool $isPrivateChat,
		int $senderBotId,
		MessageTextConverter $converter,
	): array
	{
		$nameIdsToResolve = [$triggerAuthorId => true];
		foreach ($companionsRaw as $msg)
		{
			if (!$msg->getParams()->isSet(V2\Message\Params::FORWARD_USER_ID))
			{
				continue;
			}

			$forwardAuthorId = (int)$msg->getParams()
				->get(V2\Message\Params::FORWARD_USER_ID)
				->getValue();
			if ($forwardAuthorId > 0 && $forwardAuthorId !== $senderBotId)
			{
				$nameIdsToResolve[$forwardAuthorId] = true;
			}
		}

		$userNames = (new UserNameResolver())->resolve(array_keys($nameIdsToResolve));

		$items = [];
		foreach ($companionsRaw as $msg)
		{
			$item = $this->buildHistoryItemFromRaw(
				$msg,
				$senderBotId,
				$isPrivateChat,
				$userNames,
				$converter,
			);
			if ($item !== null)
			{
				$items[] = $item;
			}
		}

		return $items;
	}

	/**
	 * Builds a single chat_history item from a MessageHistory DTO + its raw Message.
	 * Returns null when there is no usable content (matches the legacy "skip empty" behaviour).
	 */
	private function buildHistoryItem(
		MessageItem $item,
		?V2\Message $rawMsg,
		int $senderBotId,
		bool $isPrivateChat,
		array $userNames,
		array $rawById,
		MessageTextConverter $converter,
	): ?array
	{
		if ($rawMsg === null)
		{
			return null;
		}

		// Shared head: classify, short-circuit SYSTEM/EMPTY, compute attachments.
		$prepared = $this->prepareHistoryItem($rawMsg, $converter);
		if ($prepared['terminal'])
		{
			return $prepared['result'];
		}
		$content = $prepared['content'];
		$attachments = $prepared['attachments'];
		$explicitUrls = ExplicitUrlExtractor::extract($content);

		// Use the visible quote; identify system attribution from available history.
		if ($item->reply !== null)
		{
			$replyIsSystem = $item->reply->authorId === 0
				|| ($rawById[$item->reply->messageId] ?? null)?->isSystem() === true;
			$quoteText = $this->resolveReplyQuoteText($item->reply->text);
			$explicitUrls = array_merge($explicitUrls, ExplicitUrlExtractor::extract($quoteText));
			$content = $this->appendReplyAttribution(
				$content,
				$item->reply->authorId,
				$quoteText,
				$replyIsSystem,
				$senderBotId,
				$userNames,
			);
		}

		// Shared tail: forward attribution, empty guard, per-mode format, attachments.
		return $this->finalizeHistoryItem(
			$content,
			$attachments,
			$rawMsg,
			$item->authorId,
			$item->dateCreate,
			$senderBotId,
			$isPrivateChat,
			$userNames,
			$explicitUrls,
		);
	}

	/**
	 * Shared head of buildHistoryItem/buildHistoryItemFromRaw: single-pass classify+render,
	 * short-circuit for SYSTEM (role=user + UNTRUSTED wrapper) and EMPTY-without-attachments,
	 * and compute attachments once.
	 *
	 * When 'terminal' is true the caller must return 'result' verbatim (a fully built system item,
	 * or null for empty-with-no-attachments). Otherwise use 'content' + 'attachments' and continue
	 * with the source-specific reply attribution before {@see self::finalizeHistoryItem}.
	 *
	 * @return array{terminal: bool, result: ?array, content: string, attachments: array}
	 */
	private function prepareHistoryItem(
		\Bitrix\Im\V2\Message $rawMsg,
		MessageTextConverter $converter,
	): array
	{
		['category' => $category, 'text' => $content] = $converter->convertWithCategory($rawMsg);

		// System messages are emitted as role=user with UNTRUSTED wrapper; skip attribution pipeline.
		if ($category === MessageTextConverter::CATEGORY_SYSTEM)
		{
			$historyItem = [
				'role' => 'user',
				'content' => (string)$content,
				'params' => (object)[],
			];
			$historyItem = $this->appendAttachments($historyItem, ImBot::buildAttachments($rawMsg));

			return ['terminal' => true, 'result' => $historyItem, 'content' => '', 'attachments' => []];
		}

		// Compute attachments once; reused for EMPTY guard and final item assembly.
		$attachments = ImBot::buildAttachments($rawMsg);

		if ($category === MessageTextConverter::CATEGORY_EMPTY)
		{
			if ($attachments === [])
			{
				return ['terminal' => true, 'result' => null, 'content' => '', 'attachments' => []];
			}
			$content = '';
		}

		return [
			'terminal' => false,
			'result' => null,
			'content' => (string)$content,
			'attachments' => $attachments,
		];
	}

	/**
	 * Shared tail of buildHistoryItem/buildHistoryItemFromRaw: forward attribution, empty guard
	 * (null unless attachments exist), per-mode formatting and attachment assembly. Kept separate
	 * from the head so each caller can splice in its own reply-attribution source in between.
	 */
	private function finalizeHistoryItem(
		string $content,
		array $attachments,
		\Bitrix\Im\V2\Message $rawMsg,
		int $authorId,
		?\Bitrix\Main\Type\DateTime $dateCreate,
		int $senderBotId,
		bool $isPrivateChat,
		array $userNames,
		array $explicitUrls,
	): ?array
	{
		// D2: forward attribution from raw params.
		$content = $this->prependForwardAttribution($content, $rawMsg, $userNames + [$senderBotId => 'BitrixGPT']);

		// Q-2 (revised, task 710174): duplicate completed transcriptions into the item content. The model
		// reads chat_history[].attachments only as opaque file references, so a transcription kept solely
		// in the attachments channel never reaches it; surfacing it here is what makes "find the
		// transcription of a video note in history" work. Untrusted free text -> UNTRUSTED wrapper.
		$content = $this->appendTranscriptions($content, $attachments, (int)$rawMsg->getId());

		if (trim($content) === '' && $attachments === [])
		{
			return null;
		}

		$historyItem = $this->applyAttributionAndFormat(
			$content,
			$authorId,
			$dateCreate,
			$senderBotId,
			$isPrivateChat,
			$userNames,
		);
		$historyItem['__explicitUrls'] = array_values(array_unique($explicitUrls));
		$historyItem['__sourceUrls'] = $this->collectAnswerSourceUrls($rawMsg, $senderBotId);

		return $this->appendAttachments($historyItem, $attachments);
	}

	/** Published answer sources grant permission without changing model-facing history text. */
	private function collectAnswerSourceUrls(V2\Message $message, int $senderBotId): array
	{
		if (
			$message->getAuthorId() !== $senderBotId
			|| $message->isSystem()
			|| $message->getParams()->isSet(V2\Message\Params::IS_DELETED)
		)
		{
			return [];
		}

		$payload = $message->getBlocksBuilder()?->toArray();
		$urls = [];
		foreach ($payload['elements'] ?? [] as $block)
		{
			if (($block['type'] ?? null) !== 'text')
			{
				continue;
			}
			foreach ($block['sources'] ?? [] as $source)
			{
				$url = $source['url'] ?? null;
				if (is_string($url) && preg_match('~^https?://[^\s<>"\\x00-\\x1f]+$~iu', $url))
				{
					$urls[] = $url;
				}
			}
		}

		return array_values(array_unique($urls));
	}

	/**
	 * Append UNTRUSTED-wrapped completed transcriptions from $attachments to $content.
	 *
	 * Transcriptions live in the structured attachments channel (see Q-2 in the SDD), which the model
	 * treats as opaque file references; duplicating them into the content is what lets the model
	 * retrieve a note's transcription when browsing chat history rather than replying to it.
	 */
	private function appendTranscriptions(string $content, array $attachments, int $messageId): string
	{
		foreach ($attachments as $attachment)
		{
			$transcription = $attachment['transcription'] ?? null;
			if ($transcription === null || $transcription === '')
			{
				continue;
			}

			// The wrapper fences off instructions, not a [USER=…] literal the prompt reads as a confirmed id.
			$defused = IdPreservingDecoder::defuseResidualTags((string)$transcription);
			$wrapped = UntrustedWrapper::wrap($defused, 'transcription', $messageId);
			$content = $content === '' ? $wrapped : $content . "\n" . $wrapped;
		}

		return $content;
	}

	/**
	 * Builds a chat_history item directly from a raw Message (no MessageHistory DTO available),
	 * used by the Inv-2 trigger guard when shouldSkip() dropped the triggering message.
	 */
	private function buildHistoryItemFromRaw(
		V2\Message $rawMsg,
		int $senderBotId,
		bool $isPrivateChat,
		array $userNames,
		MessageTextConverter $converter,
	): ?array
	{
		// Shared head: classify, short-circuit SYSTEM/EMPTY, compute attachments.
		$prepared = $this->prepareHistoryItem($rawMsg, $converter);
		if ($prepared['terminal'])
		{
			return $prepared['result'];
		}
		$content = $prepared['content'];
		$attachments = $prepared['attachments'];
		$explicitUrls = ExplicitUrlExtractor::extract($content);

		// Shared tail: forward attribution, empty guard, per-mode format, attachments.
		return $this->finalizeHistoryItem(
			$content,
			$attachments,
			$rawMsg,
			$rawMsg->getAuthorId(),
			$rawMsg->getDateCreate(),
			$senderBotId,
			$isPrivateChat,
			$userNames,
			$explicitUrls,
		);
	}

	private function appendAttachments(array $historyItem, array $attachments): array
	{
		if ($attachments !== [])
		{
			$historyItem['attachments'] = $attachments;
		}

		return $historyItem;
	}

	private function loadRawMessage(int $messageId): ?V2\Message
	{
		$collection = new V2\MessageCollection([$messageId]);
		$collection->fillParams();
		$collection->fillFiles();
		$collection->getFiles()->fillTranscriptions();

		return $collection[$messageId] ?? null;
	}

	/**
	 * Order the bodies the mention decoder warms up on: the trigger first, then the forward-companions
	 * of the same send, then the window from the newest message down. System messages are rendered
	 * without decoding and would only spend budget.
	 *
	 * @param int[] $messageIds Window ids, oldest first.
	 * @param array<int, V2\Message> $rawById
	 * @param array<int, V2\Message> $forwardCompanions
	 * @return string[]
	 */
	private function warmUpTexts(
		int $triggerMessageId,
		array $messageIds,
		array $rawById,
		array $forwardCompanions,
	): array
	{
		$ordered = [$rawById[$triggerMessageId] ?? null, ...$forwardCompanions];
		foreach (array_reverse($messageIds) as $messageId)
		{
			$ordered[] = $rawById[$messageId] ?? null;
		}

		$texts = [];
		$seen = [];
		foreach ($ordered as $raw)
		{
			if ($raw === null || isset($seen[$raw->getId()]) || $raw->isSystem())
			{
				continue;
			}

			$seen[$raw->getId()] = true;
			$texts[] = $raw->getMessage() ?? '';
		}

		return $texts;
	}

	/** Use the quote delivered with history; never expand it from the original message. */
	private function resolveReplyQuoteText(?string $dtoText): string
	{
		return $dtoText === Loc::getMessage('IM_MESSAGE_DELETE')
			? ''
			: IdPreservingDecoder::defuseResidualTags($dtoText ?? '');
	}

	private function appendReplyAttribution(
		string $content,
		int $replyAuthorId,
		string $replyText,
		bool $replyIsSystem,
		int $senderBotId,
		array $userNames,
	): string
	{
		$replyAuthor = $userNames[$replyAuthorId]
			?? ($replyAuthorId === $senderBotId ? 'BitrixGPT' : "User_{$replyAuthorId}");
		$systemMarker = $replyIsSystem ? '[System] ' : '';

		return $content
			. "\n\n[User has replied to {$replyAuthor}'s message]:\n\n"
			. $systemMarker . $replyText;
	}

	private function prependForwardAttribution(
		string $content,
		V2\Message $rawMsg,
		array $userNames,
	): string
	{
		if (!$rawMsg->getParams()->isSet(V2\Message\Params::FORWARD_USER_ID))
		{
			return $content;
		}

		$forwardAuthorId = (int)$rawMsg->getParams()
			->get(V2\Message\Params::FORWARD_USER_ID)
			->getValue();

		// ForwardService writes FORWARD_USER_ID = 0 for forwarded system messages (no real author).
		if ($forwardAuthorId === 0)
		{
			return "[Forwarded system message]:\n\n{$content}";
		}

		$forwardAuthor = $userNames[$forwardAuthorId] ?? "User_{$forwardAuthorId}";

		return "[Forwarded from {$forwardAuthor}]:\n\n{$content}";
	}

	/**
	 * Shared tail: derive role from author, apply the per-mode prefix and assemble the item array.
	 */
	private function applyAttributionAndFormat(
		string $content,
		int $authorId,
		?\Bitrix\Main\Type\DateTime $dateCreate,
		int $senderBotId,
		bool $isPrivateChat,
		array $userNames,
	): array
	{
		$isBot = ($authorId === 0) || ($authorId === $senderBotId);
		$role = $isBot ? 'assistant' : 'user';

		if ($isPrivateChat)
		{
			$formattedContent = $content;
		}
		else
		{
			$dateStr = $dateCreate !== null ? $dateCreate->format('Y-m-d H:i') : '';
			if ($isBot)
			{
				$formattedContent = "[{$dateStr}]: {$content}";
			}
			else
			{
				$nameId = $userNames[$authorId] ?? "User_{$authorId}";
				$formattedContent = "[{$nameId} | {$dateStr}]: {$content}";
			}
		}

		return [
			'role'    => $role,
			'content' => trim($formattedContent),
			'params'  => (object)[],
		];
	}

	/**
	 * @param FileItem[] $files
	 */
	private function buildAttachmentsFromFileItems(array $files): array
	{
		$attachments = [];
		foreach ($files as $file)
		{
			$attachments[] = [
				'disk_file_id' => $file->diskId,
				'name' => $file->name,
				'mime' => MimeType::getByFilename($file->name),
				'size' => $file->size,
				'kind' => $file->type,
				'is_voice_note' => $file->transcriptionText !== null,
				'transcription' => $file->transcriptionText,
			];
		}

		return $attachments;
	}

	private function countMessageItemTokens(TokenBudgetCounter $tokenCounter, MessageItem $item): int
	{
		$tokens = $tokenCounter->count((string)$item->text);
		if ($item->reply !== null)
		{
			$tokens += $tokenCounter->count($item->reply->text);
		}

		foreach ($this->buildAttachmentsFromFileItems($item->files) as $attachment)
		{
			$tokens += $this->countAttachmentTokens($tokenCounter, $attachment);
		}

		return $tokens;
	}

	private function trimHistoryToBudget(array $items, int $tokenLimit, TokenBudgetCounter $tokenCounter): array
	{
		if ($items === [] || $tokenLimit <= 0)
		{
			return [];
		}

		$newestUserIndex = null;
		for ($i = count($items) - 1; $i >= 0; $i--)
		{
			if (($items[$i]['role'] ?? null) === 'user')
			{
				$newestUserIndex = $i;
				break;
			}
		}

		if ($newestUserIndex === null || $newestUserIndex !== count($items) - 1)
		{
			return $this->trimHistoryToBudgetLegacy($items, $tokenLimit, $tokenCounter);
		}

		$currentTokens = $this->countHistoryItemTokens($tokenCounter, $items[$newestUserIndex]);
		if ($currentTokens > $tokenLimit)
		{
			return [];
		}

		$trimmedHistorical = $this->trimHistoryToBudgetLegacy(
			array_slice($items, 0, -1),
			$tokenLimit - $currentTokens,
			$tokenCounter,
		);

		return [...$trimmedHistorical, $items[$newestUserIndex]];
	}

	private function trimHistoryToBudgetLegacy(array $items, int $tokenLimit, TokenBudgetCounter $tokenCounter): array
	{
		$total = 0;
		$count = count($items);
		$kept = 0;

		for ($i = $count - 1; $i >= 0; $i--)
		{
			$tokens = $this->countHistoryItemTokens($tokenCounter, $items[$i]);
			if ($total + $tokens > $tokenLimit)
			{
				break;
			}

			$total += $tokens;
			$kept++;
		}

		if ($kept === $count)
		{
			return $items;
		}

		if ($kept === 0)
		{
			return [];
		}

		return array_slice($items, $count - $kept);
	}

	/** Forward companions are created after the trigger, so only ids below it prove lost history. */
	private static function countPrecedingHistory(array $items, int $triggerMessageId): int
	{
		return count(self::historyIdsUpTo($items, $triggerMessageId - 1));
	}

	/** History stays chronological, so the first id returned is also the oldest one. */
	private static function historyIdsUpTo(array $items, int $lastMessageId): array
	{
		$ids = [];
		foreach ($items as $item)
		{
			$messageId = (int)($item['__messageId'] ?? 0);
			if ($messageId > 0 && $messageId <= $lastMessageId)
			{
				$ids[] = $messageId;
			}
		}

		return $ids;
	}

	private function prependHistoryBoundary(
		array $history,
		array $rawById,
		?string $reason,
		string $dialogId,
		int $triggerMessageId,
	): array
	{
		if ($reason === null)
		{
			return $history;
		}

		// A count of 0 is the worst case, not a reason to stay silent: an oversized trigger can push
		// the whole preceding history out, leaving the model with no transcript and no idea one existed.
		$windowIds = self::historyIdsUpTo($history, $triggerMessageId);
		$oldestId = $windowIds[0] ?? 0;
		$marker = [
			'role' => 'system',
			'content' => ChatContextBuilder::buildHistoryBoundary(
				count($windowIds),
				($rawById[$oldestId] ?? null)?->getDateCreate()?->format('Y-m-d'),
				$dialogId,
				$reason,
			),
			'params' => (object)[],
			SimpleRuntimeConfig::LEGACY_SYSTEM_TYPE_TAG => SimpleRuntimeConfig::SYSTEM_TYPE_HISTORY_BOUNDARY,
		];

		return [$marker, ...$history];
	}

	private function countHistoryItemTokens(TokenBudgetCounter $tokenCounter, array $item): int
	{
		$tokens = $tokenCounter->count((string)($item['content'] ?? ''));
		foreach (($item['attachments'] ?? []) as $attachment)
		{
			$tokens += $this->countAttachmentTokens($tokenCounter, $attachment);
		}

		return $tokens;
	}

	private function countAttachmentTokens(TokenBudgetCounter $tokenCounter, array $attachment): int
	{
		$text = implode("\n", array_filter([
			(string)($attachment['name'] ?? ''),
			(string)($attachment['mime'] ?? ''),
			(string)($attachment['size'] ?? ''),
			(string)($attachment['transcription'] ?? ''),
		]));

		return $text === '' ? 0 : $tokenCounter->count($text);
	}

	private function buildRoleSystemMessage(int $chatId): ?array
	{
		$roleManager = new RoleManager();
		$role = Role::get($roleManager->getMainRole($chatId));

		if (($role === null) || ($role->getCode() === 'copilot_assistant'))
		{
			return null;
		}

		$instruction = trim($role->getInstruction());
		if ($instruction === '')
		{
			return null;
		}
		$engine = Engine::getByCategory(
			Engine::CATEGORIES['text'],
			Context::getFake()
		);
		if ($engine === null)
		{
			return null;
		}

		$payload = new Text($instruction);
		$engine->setPayload($payload);

		return [
			'role'    => 'system',
			'content' => $payload->getData(),
			'params'  => (object)[],
		];
	}

	private function getMessageRepository(): MessageRepository
	{
		return ServiceLocator::getInstance()->get(MessageRepository::class);
	}

	private function getMessageParser(): MessageParser
	{
		return ServiceLocator::getInstance()->get(MessageParser::class);
	}

	private function getTokenBudgetCounter(): TokenBudgetCounter
	{
		return ServiceLocator::getInstance()->get(TokenBudgetCounter::class);
	}

	private function requireModules(): void
	{
		Loader::requireModule('im');
		Loader::requireModule('imbot');
		Loader::requireModule('ai');
	}

	public function getEntityType(): string
	{
		return 'CHAT_HISTORY';
	}
}
