<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\DataProviders\History;

use Bitrix\AiAssistant\Core\Config\ChatConfig;
use Bitrix\AiAssistant\Core\Config\SimpleRuntimeConfig;
use Bitrix\AiAssistant\Core\Helper\AttachmentMetadataSnapshotBuilder;
use Bitrix\AiAssistant\Core\Service\TokenBudgetCounter;
use Bitrix\AiAssistant\DataProviders\Context\ChatContextBuilder;
use Bitrix\AiAssistant\DataProviders\Context\UserNameResolver;
use Bitrix\AiAssistant\DataProviders\History\BbCode\IdPreservingDecoder;
use Bitrix\AiAssistant\DataProviders\History\BbCode\SignatureResolver;
use Bitrix\Disk\File;
use Bitrix\Im\Model\MessageTable;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Entity\File\FileItem;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Im\V2\MessageCollection;
use Bitrix\Im\V2\Public\Provider\MessageHistory\MessageHistoryFilter;
use Bitrix\Im\V2\Public\Provider\MessageHistory\MessageHistoryProvider;
use Bitrix\Main\Loader;

class SimpleContextBuilder
{
	private const HISTORY_PAGE_SIZE = 100;
	private const FORWARD_COMPANION_LOOKAHEAD = 20;

	/** Everything an attachment record may keep once a reason not to hand out the file is known. */
	private const UNRESOLVED_ATTACHMENT_KEYS = [
		'occurrenceId',
		'diskFileId',
		'order',
		'availability',
		'unavailableReason',
	];

	private TokenBudgetCounter $tokenCounter;
	private UserNameResolver $userNameResolver;
	private \Closure $diskFileResolver;
	private \Closure $securityContextResolver;
	private int $historyTokenLimit;
	/** @var array<int, MessageTextConverter> */
	private array $converters = [];

	public function __construct(
		?TokenBudgetCounter $tokenCounter = null,
		?UserNameResolver $userNameResolver = null,
		?callable $diskFileResolver = null,
		?callable $securityContextResolver = null,
		?int $portalHistoryTokenLimit = null,
	)
	{
		$this->tokenCounter = $tokenCounter ?? new TokenBudgetCounter();
		$this->userNameResolver = $userNameResolver ?? new UserNameResolver();
		$this->diskFileResolver = \Closure::fromCallable(
			$diskFileResolver ?? static fn (int $diskFileId): ?File => File::getById($diskFileId),
		);
		$this->securityContextResolver = \Closure::fromCallable(
			$securityContextResolver
				?? static fn (File $diskFile, int $userId): mixed =>
					$diskFile->getStorage()?->getSecurityContext($userId),
		);
		$this->historyTokenLimit = min(
			$portalHistoryTokenLimit ?? ChatConfig::getMaxTokenCount(),
			ChatConfig::MAX_TOKEN_COUNT,
		);
	}

	public function build(
		int $userId,
		int $chatId,
		int $triggerMessageId,
		?int $senderBotId,
		array $legacyHistory,
	): ?array
	{
		$this->resetConverters();

		if (
			$userId <= 0
			|| $chatId <= 0
			|| $triggerMessageId <= 0
			|| !Loader::includeModule('im')
			|| !Loader::includeModule('disk')
		)
		{
			return null;
		}

		$chat = Chat::getInstance($chatId)->withContextUser($userId);
		if (!$chat->checkAccess($userId)->isSuccess())
		{
			return null;
		}

		$systemMessages = $this->extractSystemMessages($legacyHistory);
		if ($systemMessages === null)
		{
			return null;
		}

		$current = $this->loadMessage($triggerMessageId);
		if ($current === null || $current->getChatId() !== $chatId)
		{
			return null;
		}

		// Only the companions that reach the context may spend the decoder's budget.
		$forwards = $this->selectForwardCompanions(
			$this->loadForwardCandidates($chatId, $triggerMessageId),
			$triggerMessageId,
			$current->getAuthorId(),
		);

		$reply = null;
		$replyId = $current->getReplyId();
		if ($replyId > 0 && $replyId >= $chat->getStartId())
		{
			$reply = $this->loadMessage($replyId);
			if ($reply?->getChatId() !== $chatId)
			{
				$reply = null;
			}
		}

		// Ahead of the history: the decoder's budget belongs to the request itself first.
		$this->converter($userId)->warmUpMentions(
			$this->mentionWarmUpTexts([$current, $reply, ...$forwards]),
		);

		$attachmentCache = [];
		[$history, $historyBoundaryState] = $this->loadPrecedingHistory(
			$chatId,
			$triggerMessageId,
			$userId,
			$attachmentCache,
		);

		return $this->assembleContext(
			userId: $userId,
			triggerMessageId: $triggerMessageId,
			senderBotId: $senderBotId,
			systemMessages: $systemMessages,
			historyMessages: $history,
			forwardMessages: $forwards,
			warmUpMentions: false,
			currentMessage: $current,
			replyMessage: $reply,
			attachmentCache: $attachmentCache,
			historyBoundaryState: $historyBoundaryState,
			dialogId: ChatContextBuilder::resolveDialogId($chat),
		);
	}

	/**
	 * @param array<int, array> $systemMessages Canonical SimpleMessage system entries.
	 * @param Message[] $historyMessages
	 * @param Message[] $forwardMessages
	 * @param array<int, array> $attachmentCache Request-local resolved attachment metadata.
	 */
	public function buildFromSnapshot(
		int $userId,
		int $triggerMessageId,
		?int $senderBotId,
		array $systemMessages,
		array $historyMessages,
		array $forwardMessages,
		Message $currentMessage,
		?Message $replyMessage = null,
		array &$attachmentCache = [],
		?array $historyBoundaryState = null,
		string $dialogId = '',
	): ?array
	{
		$this->resetConverters();

		return $this->assembleContext(
			userId: $userId,
			triggerMessageId: $triggerMessageId,
			senderBotId: $senderBotId,
			systemMessages: $systemMessages,
			historyMessages: $historyMessages,
			forwardMessages: $forwardMessages,
			warmUpMentions: true,
			currentMessage: $currentMessage,
			replyMessage: $replyMessage,
			attachmentCache: $attachmentCache,
			historyBoundaryState: $historyBoundaryState,
			dialogId: $dialogId,
		);
	}

	/**
	 * Assembly proper, without the reset: build() has already opened the converter lifetime and
	 * warmed its cache while estimating history tokens, and must not lose it half-way.
	 *
	 * @param array<int, array> $systemMessages Canonical SimpleMessage system entries.
	 * @param Message[] $historyMessages
	 * @param Message[] $forwardMessages
	 * @param bool $warmUpMentions False when the caller has already warmed the converter in priority order.
	 * @param array<int, array> $attachmentCache Request-local resolved attachment metadata.
	 */
	private function assembleContext(
		int $userId,
		int $triggerMessageId,
		?int $senderBotId,
		array $systemMessages,
		array $historyMessages,
		array $forwardMessages,
		bool $warmUpMentions,
		Message $currentMessage,
		?Message $replyMessage = null,
		array &$attachmentCache = [],
		?array $historyBoundaryState = null,
		string $dialogId = '',
	): ?array
	{
		$forwardMessages = $this->selectForwardCompanions(
			$forwardMessages,
			$triggerMessageId,
			$currentMessage->getAuthorId(),
		);

		if ($warmUpMentions)
		{
			$this->converter($userId)->warmUpMentions($this->mentionWarmUpTexts([
				$currentMessage,
				$replyMessage,
				...$forwardMessages,
				...array_reverse($historyMessages),
			]));
		}

		$authorIds = [];
		foreach ([...$historyMessages, ...$forwardMessages, $currentMessage, $replyMessage] as $message)
		{
			if (!$message instanceof Message)
			{
				continue;
			}

			$authorId = $this->resolveMessageAuthorId($message, $senderBotId);
			if ($authorId !== null && $authorId > 0)
			{
				$authorIds[$authorId] = true;
			}
		}
		$authorNames = $this->userNameResolver->resolve(array_keys($authorIds));

		$historicalCandidates = [];
		foreach ($historyMessages as $message)
		{
			if (!$message instanceof Message || $message->getId() >= $triggerMessageId)
			{
				continue;
			}

			$historicalMessage = $this->buildMessage(
				$message,
				'history',
				$senderBotId,
				$authorNames,
				$userId,
				$attachmentCache,
			);
			if ($historicalMessage !== null)
			{
				$historicalCandidates[] = $historicalMessage;
			}
		}
		foreach ($forwardMessages as $message)
		{
			$forwardMessage = $this->buildMessage(
				$message,
				'forward',
				$senderBotId,
				$authorNames,
				$userId,
				$attachmentCache,
			);
			if ($forwardMessage !== null)
			{
				$historicalCandidates[] = $forwardMessage;
			}
		}

		[$historicalMessages, $historyEstimatedTokens] =
			$this->trimHistoricalCandidates($historicalCandidates);

		$messages = [...$systemMessages, ...$historicalMessages];
		$knownOccurrences = [];
		foreach ($messages as $message)
		{
			if (isset($message['occurrenceId']))
			{
				$knownOccurrences[(string)$message['occurrenceId']] = true;
			}
		}

		if ($replyMessage !== null)
		{
			$replyOccurrenceId = $this->messageOccurrenceId($replyMessage->getId());
			if (!isset($knownOccurrences[$replyOccurrenceId]))
			{
				$reply = $this->buildMessage(
					$replyMessage,
					'reply',
					$senderBotId,
					$authorNames,
					$userId,
					$attachmentCache,
				);
				if ($reply !== null)
				{
					$messages[] = $reply;
					$knownOccurrences[$replyOccurrenceId] = true;
				}
			}
		}

		$current = $this->buildMessage(
			$currentMessage,
			'current',
			$senderBotId,
			$authorNames,
			$userId,
			$attachmentCache,
		);
		if ($current === null)
		{
			return null;
		}
		$currentOccurrenceId = $current['occurrenceId'];
		if (isset($knownOccurrences[$currentOccurrenceId]))
		{
			$messages = array_values(array_filter(
				$messages,
				static fn (array $message): bool =>
					($message['occurrenceId'] ?? null) !== $currentOccurrenceId,
			));
		}
		$messages[] = $current;

		$messages = $this->deduplicateMessages($messages);
		$messages = $this->restateHistoryBoundary(
			$messages,
			$this->resolveWindowBoundaryReason($historicalCandidates, $historicalMessages, $historyBoundaryState),
			$dialogId,
		);

		// The summary reports what the builder resolved, the transcript only what it may publish.
		$summary = $this->buildSummary($messages, $historyEstimatedTokens);

		return [
			'version' => SimpleRuntimeConfig::VERSION,
			'triggerMessageId' => $triggerMessageId,
			'profileVersion' => SimpleRuntimeConfig::PROFILE_VERSION,
			'searchProfileVersion' => SimpleRuntimeConfig::SEARCH_PROFILE_VERSION,
			'messages' => $this->redactUnresolvedAttachments($messages),
			'summary' => $summary,
		];
	}

	/**
	 * The edge state travels upward raw because only the trim in buildFromSnapshot knows whether this
	 * lane cut the history on its own.
	 *
	 * @return array{0: Message[], 1: array} Loaded messages and the raw edge state of the paging loop.
	 */
	private function loadPrecedingHistory(
		int $chatId,
		int $triggerMessageId,
		int $userId,
		array &$attachmentCache,
	): array
	{
		$messages = [];
		$cursor = $triggerMessageId;
		$fetchedCount = 0;
		$estimatedTokens = 0;
		$hasOlderMessages = false;
		$visibilityFloor = false;

		while ($fetchedCount < ChatConfig::MAX_MESSAGE_COUNT_HARD_CEILING)
		{
			$pageSize = min(
				self::HISTORY_PAGE_SIZE,
				ChatConfig::MAX_MESSAGE_COUNT_HARD_CEILING - $fetchedCount,
			);
			$result = (new MessageHistoryProvider())->getList(new MessageHistoryFilter(
				chatId: $chatId,
				targetMessageId: $triggerMessageId,
				limit: $pageSize,
				beforeMessageId: $cursor,
				includeSystem: true,
			));
			if (!$result->isSuccess())
			{
				// A failed read proves nothing about what lies below, so the window counts as cut.
				$hasOlderMessages = true;

				break;
			}
			$hasOlderMessages = $result->hasMore();
			$visibilityFloor = $result->isTruncated();

			// No reset is needed: hasMore() is reported only once a page has filled the limit.
			$items = array_values(array_filter(
				$result->getMessages(),
				static fn ($item): bool => $item->id < $triggerMessageId,
			));
			if ($items === [])
			{
				break;
			}

			$page = $this->loadMessages(array_map(static fn ($item): int => $item->id, $items));
			$messages = [...$page, ...$messages];
			$fetchedCount += count($items);
			$cursor = $items[0]->id;

			// Pages walk backwards while items inside one are chronological: reversing each page
			// keeps the warm-up globally newest-first.
			$this->converter($userId)->warmUpMentions(
				$this->mentionWarmUpTexts(array_reverse($page)),
			);

			foreach ($page as $message)
			{
				$estimatedTokens += $this->estimateHistoricalMessageTokens(
					$message,
					$userId,
					$attachmentCache,
				);
			}
			if (
				$estimatedTokens >= $this->historyTokenLimit
				|| !$hasOlderMessages
			)
			{
				break;
			}
		}

		return [
			$messages,
			[
				'hasOlderMessages' => $hasOlderMessages,
				'visibilityFloor' => $visibilityFloor,
			],
		];
	}

	/** A dropped forward companion is newer than the trigger, so only history rows prove a cut. */
	private function resolveWindowBoundaryReason(array $candidates, array $kept, ?array $edgeState): ?string
	{
		$trimCutHistory = self::countHistoryRelation($kept) < self::countHistoryRelation($candidates);

		return ChatContextBuilder::resolveBoundaryReason(
			$trimCutHistory || ($edgeState['hasOlderMessages'] ?? false),
			$edgeState['visibilityFloor'] ?? false,
		);
	}

	private static function countHistoryRelation(array $messages): int
	{
		return count(array_filter(
			$messages,
			static fn (array $message): bool => ($message['relation'] ?? null) === 'history',
		));
	}

	/**
	 * @return Message[]
	 */
	private function loadForwardCandidates(int $chatId, int $triggerMessageId): array
	{
		$messageIds = MessageTable::query()
			->setSelect(['ID'])
			->where('CHAT_ID', $chatId)
			->where('ID', '>', $triggerMessageId)
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::FORWARD_COMPANION_LOOKAHEAD)
			->fetchCollection()
			->getIdList()
		;

		return $this->loadMessages($messageIds);
	}

	/**
	 * @param Message[] $messages
	 * @return Message[]
	 */
	private function selectForwardCompanions(
		array $messages,
		int $triggerMessageId,
		int $triggerAuthorId,
	): array
	{
		if ($triggerAuthorId <= 0)
		{
			return [];
		}

		$candidates = [];
		foreach ($messages as $message)
		{
			if ($message instanceof Message && $message->getId() > $triggerMessageId)
			{
				$candidates[$message->getId()] = $message;
			}
		}
		ksort($candidates);
		$candidates = array_slice($candidates, 0, self::FORWARD_COMPANION_LOOKAHEAD, true);

		$companions = [];
		foreach ($candidates as $message)
		{
			if (
				$message->getAuthorId() !== $triggerAuthorId
				|| !$message->getParams()->isSet(Params::FORWARD_CONTEXT_ID)
			)
			{
				break;
			}

			$companions[] = $message;
		}

		return $companions;
	}

	private function loadMessage(int $messageId): ?Message
	{
		$messages = $this->loadMessages([$messageId]);

		return $messages[0] ?? null;
	}

	/**
	 * @param int[] $messageIds
	 * @return Message[]
	 */
	private function loadMessages(array $messageIds): array
	{
		$messageIds = array_values(array_unique(array_filter(array_map('intval', $messageIds))));
		if ($messageIds === [])
		{
			return [];
		}

		$collection = new MessageCollection($messageIds);
		$collection->fillParams();
		$collection->fillFiles();
		// Transcriptions are read per attachment record, so they are batched here the same way
		// ChatHistoryProvider does it; without this every file costs a query of its own.
		$collection->getFiles()->fillTranscriptions();

		$byId = [];
		foreach ($collection as $message)
		{
			$byId[$message->getId()] = $message;
		}

		$result = [];
		foreach ($messageIds as $messageId)
		{
			if (isset($byId[$messageId]))
			{
				$result[] = $byId[$messageId];
			}
		}

		return $result;
	}

	/**
	 * One converter per viewer for a single build: the decoder behind it caches its lookups and
	 * holds the per-context budget, both lost if every message gets a converter of its own.
	 */
	private function converter(int $userId): MessageTextConverter
	{
		return $this->converters[$userId] ??= new MessageTextConverter(
			bbCodeDecoder: new IdPreservingDecoder(new SignatureResolver($userId)),
		);
	}

	/**
	 * The builder outlives one build — ContextProvider keeps it for the whole request. Carrying
	 * converters over would hand the next context a budget someone else already spent, and serve
	 * signatures and access decisions resolved before that context existed.
	 */
	private function resetConverters(): void
	{
		$this->converters = [];
	}

	/**
	 * System messages are rendered without mention decoding, so warming them would only spend slots
	 * of the decoder's budget.
	 *
	 * @param array<Message|null> $messages Most relevant first.
	 * @return string[]
	 */
	private function mentionWarmUpTexts(array $messages): array
	{
		$texts = [];
		foreach ($messages as $message)
		{
			if ($message instanceof Message && !$message->isSystem())
			{
				$texts[] = $message->getMessage() ?? '';
			}
		}

		return $texts;
	}

	private function estimateHistoricalMessageTokens(
		Message $message,
		int $userId,
		array &$attachmentCache,
	): int
	{
		$converted = $this->converter($userId)->convertWithCategory($message);
		$tokens = $this->tokenCounter->count((string)($converted['text'] ?? ''));
		$attachments = $this->buildAttachments($message, $userId, $attachmentCache);

		return $tokens
			+ ($this->countImages($attachments) * SimpleRuntimeConfig::HISTORICAL_IMAGE_TOKEN_COST)
			+ $this->countAttachmentTokens($attachments)
		;
	}

	private function buildMessage(
		Message $message,
		string $relation,
		?int $senderBotId,
		array $authorNames,
		int $userId,
		array &$attachmentCache,
	): ?array
	{
		$converted = $this->converter($userId)->convertWithCategory($message);
		$attachments = $this->buildAttachments($message, $userId, $attachmentCache);
		if (
			($converted['category'] ?? null) === MessageTextConverter::CATEGORY_EMPTY
			&& $attachments === []
		)
		{
			return null;
		}

		$authorId = $this->resolveMessageAuthorId($message, $senderBotId);
		$isRawSystem = ($converted['category'] ?? null) === MessageTextConverter::CATEGORY_SYSTEM;
		$messageAuthorId = $message->getAuthorId();
		$isMessageAuthorBot = $messageAuthorId === 0
			|| ($senderBotId !== null && $messageAuthorId === $senderBotId)
		;
		$role = $isRawSystem || !$isMessageAuthorBot ? 'user' : 'assistant';

		return [
			'occurrenceId' => $this->messageOccurrenceId($message->getId()),
			'messageId' => $message->getId(),
			'relation' => $relation,
			'role' => $role,
			'authorId' => $authorId,
			'authorName' => $authorId === 0
				? 'BitrixGPT'
				: ($authorId !== null ? ($authorNames[$authorId] ?? null) : null),
			'createdAt' => $message->getDateCreate()?->format(\DateTimeInterface::ATOM),
			'content' => (string)($converted['text'] ?? ''),
			'replyToMessageId' => $message->getReplyId() > 0 ? $message->getReplyId() : null,
			'attachments' => $attachments,
		];
	}

	private function resolveMessageAuthorId(Message $message, ?int $senderBotId): ?int
	{
		$authorId = $message->getAuthorId();
		if ($message->getParams()->isSet(Params::FORWARD_USER_ID))
		{
			$authorId = (int)$message->getParams()->get(Params::FORWARD_USER_ID)->getValue();
		}

		if ($message->isSystem() && $authorId <= 0)
		{
			return null;
		}

		return $authorId === 0 || ($senderBotId !== null && $authorId === $senderBotId)
			? 0
			: $authorId
		;
	}

	private function buildAttachments(
		Message $message,
		int $userId,
		array &$resolutionCache,
	): array
	{
		$fileItems = [];
		foreach ($message->getFiles() as $fileItem)
		{
			$fileItems[$fileItem->getDiskFileId()] = $fileItem;
		}

		$attachments = [];
		foreach (array_values($message->getFileIds()) as $order => $rawDiskFileId)
		{
			$diskFileId = is_numeric($rawDiskFileId) ? (int)$rawDiskFileId : 0;
			$fileItem = $fileItems[$diskFileId] ?? null;
			$resolved = $this->resolveAttachment($diskFileId, $fileItem, $userId, $resolutionCache);
			$attachments[] = [
				'occurrenceId' => $this->messageOccurrenceId($message->getId()) . ':attachment:' . $order,
				'diskFileId' => $diskFileId,
				'order' => $order,
				'name' => $resolved['name'],
				'mime' => $resolved['mime'],
				'size' => $resolved['size'],
				'kind' => $resolved['kind'],
				'sourceFileId' => $resolved['sourceFileId'],
				'contentVersion' => $resolved['contentVersion'],
				'pixelWidth' => $resolved['pixelWidth'],
				'pixelHeight' => $resolved['pixelHeight'],
				'isVoiceNote' => $resolved['isVoiceNote'],
				'transcription' => $resolved['transcription'],
				'availability' => $resolved['unavailableReason'] === null ? 'available' : 'unresolved',
				'unavailableReason' => $resolved['unavailableReason'],
			];
		}

		return $attachments;
	}

	private function resolveAttachment(
		int $diskFileId,
		?FileItem $fileItem,
		int $userId,
		array &$resolutionCache,
	): array
	{
		if ($diskFileId <= 0)
		{
			return $this->unresolvedAttachment('metadata_missing');
		}

		if (!isset($resolutionCache[$diskFileId]))
		{
			try
			{
				$diskFile = $fileItem?->getDiskFile()
					?? ($this->diskFileResolver)($diskFileId)
				;
			}
			catch (\Throwable)
			{
				$diskFile = null;
			}

			if (!$diskFile instanceof File)
			{
				$resolutionCache[$diskFileId] = $this->unresolvedAttachment('file_missing');
			}
			else
			{
				try
				{
					$metadata = AttachmentMetadataSnapshotBuilder::build($diskFile);
					// The file name is rendered verbatim into the agent's attachment block, where the
					// prompt reads any tag literal of TagRegistry as a confirmed address.
					$name = IdPreservingDecoder::defuseResidualTags(trim((string)$diskFile->getName()));
					$mime = IdPreservingDecoder::defuseResidualTags(trim((string)($metadata['mime'] ?? '')));
					$size = isset($metadata['size']) && is_numeric($metadata['size'])
						? (int)$metadata['size']
						: null
					;
					$sourceFileId = $metadata['source_file_id'] ?? null;
					$contentVersion = $metadata['content_version'] ?? null;
					$pixelWidth = $metadata['pixel_width'] ?? null;
					$pixelHeight = $metadata['pixel_height'] ?? null;
				}
				catch (\Throwable)
				{
					$name = '';
					$mime = '';
					$size = null;
					$sourceFileId = null;
					$contentVersion = null;
					$pixelWidth = null;
					$pixelHeight = null;
				}

				$unavailableReason = null;
				if (
					$name === ''
					|| $mime === ''
					|| $size === null
					|| $size < 0
					|| !is_numeric($sourceFileId)
					|| (int)$sourceFileId <= 0
					|| !is_numeric($contentVersion)
					|| (int)$contentVersion < 0
				)
				{
					$unavailableReason = 'metadata_missing';
				}
				else
				{
					try
					{
						$securityContext = ($this->securityContextResolver)($diskFile, $userId);
						if (
							$securityContext === null
							|| $securityContext === false
							|| !$diskFile->canRead($securityContext)
						)
						{
							$unavailableReason = 'access_denied';
						}
					}
					catch (\Throwable)
					{
						$unavailableReason = 'access_denied';
					}
				}

				$resolutionCache[$diskFileId] = [
					'name' => $name !== '' ? $name : null,
					'mime' => $mime !== '' ? $mime : null,
					'size' => $size,
					'kind' => null,
					'sourceFileId' => is_numeric($sourceFileId) ? (int)$sourceFileId : null,
					'contentVersion' => is_numeric($contentVersion) ? (int)$contentVersion : null,
					'pixelWidth' => $this->pixelDimension($pixelWidth),
					'pixelHeight' => $this->pixelDimension($pixelHeight),
					'isVoiceNote' => false,
					'transcription' => null,
					'unavailableReason' => $unavailableReason,
				];
			}
		}

		// The cache entry may have been built for an occurrence that carried no FileItem, with the
		// disk file resolved by id alone, so the fields that need one are filled after the cache read.
		$result = $resolutionCache[$diskFileId];
		if ($fileItem !== null)
		{
			try
			{
				$result['kind'] = $fileItem->getContentType();
			}
			catch (\Throwable)
			{
				$result['kind'] = null;
			}

			$result['isVoiceNote'] = $this->isVoiceNote($fileItem);
			$result['transcription'] = $this->resolveTranscription($fileItem);
		}
		if ($result['kind'] === null)
		{
			$result['kind'] = $this->deriveKind($result['mime']);
		}

		return $result;
	}

	private function unresolvedAttachment(string $reason): array
	{
		return [
			'name' => null,
			'mime' => null,
			'size' => null,
			'kind' => null,
			'sourceFileId' => null,
			'contentVersion' => null,
			'pixelWidth' => null,
			'pixelHeight' => null,
			'isVoiceNote' => false,
			'transcription' => null,
			'unavailableReason' => $reason,
		];
	}

	/** A file that is not an image declares no dimensions, and a zero side is not a dimension. */
	private function pixelDimension(mixed $value): ?int
	{
		return is_numeric($value) && (int)$value > 0 ? (int)$value : null;
	}

	private function isVoiceNote(FileItem $fileItem): bool
	{
		try
		{
			return $fileItem->isVoiceNote();
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function resolveTranscription(FileItem $fileItem): ?string
	{
		try
		{
			$plainText = $fileItem->isTranscribable()
				? $fileItem->getCompletedTranscription()?->getPlainText()
				: null
			;
		}
		catch (\Throwable)
		{
			return null;
		}

		// Transcribed speech reaches the agent verbatim, and its prompt reads any tag literal of
		// TagRegistry as a confirmed address.
		return $plainText === null ? null : IdPreservingDecoder::defuseResidualTags($plainText);
	}

	private function deriveKind(?string $mime): ?string
	{
		if ($mime === null || !str_contains($mime, '/'))
		{
			return null;
		}

		$group = strstr($mime, '/', true);

		return in_array($group, ['image', 'video', 'audio'], true) ? $group : 'file';
	}

	/**
	 * This lane rebuilds its own window, so a boundary claim inherited from the legacy history
	 * describes a different one and is dropped whether or not a replacement is emitted.
	 */
	private function restateHistoryBoundary(array $messages, ?string $reason, string $dialogId): array
	{
		$boundaryOccurrenceId = 'system:' . SimpleRuntimeConfig::SYSTEM_TYPE_HISTORY_BOUNDARY;
		$messages = array_values(array_filter(
			$messages,
			static fn (array $message): bool =>
				($message['occurrenceId'] ?? null) !== $boundaryOccurrenceId,
		));

		if ($reason === null)
		{
			return $messages;
		}

		$system = array_values(array_filter(
			$messages,
			static fn (array $message): bool => ($message['relation'] ?? null) === 'system',
		));
		$transcript = array_values(array_filter(
			$messages,
			static fn (array $message): bool => ($message['relation'] ?? null) !== 'system',
		));
		if ($transcript === [])
		{
			return $messages;
		}

		// Count and date describe the contiguous window only: a reply or a forward companion is
		// pulled in out of order, so counting them would call a gapped set "the last N messages".
		$window = array_values(array_filter(
			$transcript,
			static fn (array $message): bool =>
				in_array($message['relation'] ?? null, ['history', 'current'], true),
		));
		$oldest = (string)($window[0]['createdAt'] ?? '');
		$boundary = [
			'occurrenceId' => $boundaryOccurrenceId,
			'messageId' => null,
			'relation' => 'system',
			'role' => 'system',
			'authorId' => null,
			'authorName' => null,
			'createdAt' => null,
			'content' => ChatContextBuilder::buildHistoryBoundary(
				count($window),
				$oldest === '' ? null : substr($oldest, 0, 10),
				$dialogId,
				$reason,
			),
			'replyToMessageId' => null,
			'attachments' => [],
		];

		return [...$system, $boundary, ...$transcript];
	}

	/**
	 * @return array{0: array<int, array>, 1: int}
	 */
	private function trimHistoricalCandidates(array $candidates): array
	{
		$total = 0;
		$kept = [];
		for ($index = count($candidates) - 1; $index >= 0; $index--)
		{
			$message = $candidates[$index];
			$cost = $this->tokenCounter->count((string)$message['content'])
				+ ($this->countImages($message['attachments'])
					* SimpleRuntimeConfig::HISTORICAL_IMAGE_TOKEN_COST)
				+ $this->countAttachmentTokens($message['attachments'])
			;
			if ($total + $cost > $this->historyTokenLimit)
			{
				break;
			}

			$total += $cost;
			$kept[] = $message;
		}

		return [array_reverse($kept), $total];
	}

	/**
	 * A reason not to hand out the file withholds everything that describes it: name, mime, size,
	 * kind, the metadata snapshot fields and the transcription alike. One pass over the whole
	 * transcript, whitelist based, so a field added to the record later is withheld by default.
	 */
	private function redactUnresolvedAttachments(array $messages): array
	{
		$publishedKeys = array_flip(self::UNRESOLVED_ATTACHMENT_KEYS);

		return array_map(
			static function (array $message) use ($publishedKeys): array {
				if (($message['attachments'] ?? []) === [])
				{
					return $message;
				}

				$message['attachments'] = array_map(
					static fn (array $attachment): array => self::isUnresolved($attachment)
						? array_intersect_key($attachment, $publishedKeys)
						: $attachment,
					$message['attachments'],
				);

				return $message;
			},
			$messages,
		);
	}

	private static function isUnresolved(array $attachment): bool
	{
		return ($attachment['unavailableReason'] ?? null) !== null;
	}

	private function buildSummary(array $messages, int $historyEstimatedTokens): array
	{
		$historicalImageCount = 0;
		$imageCount = 0;
		$imageDeclaredBytes = 0;
		$unresolvedImageCount = 0;
		$unsupportedAttachmentCount = 0;
		$attachmentOccurrences = [];

		foreach ($messages as $message)
		{
			foreach (($message['attachments'] ?? []) as $attachment)
			{
				$occurrenceId = (string)($attachment['occurrenceId'] ?? '');
				if ($occurrenceId === '' || isset($attachmentOccurrences[$occurrenceId]))
				{
					continue;
				}
				$attachmentOccurrences[$occurrenceId] = true;

				$isImage = $this->isImage($attachment);
				if ($isImage)
				{
					$imageCount++;
					if (in_array($message['relation'], ['history', 'forward'], true))
					{
						$historicalImageCount++;
					}
					// An unresolved attachment publishes no size to the model,
					// so its size must not reach the summary either.
					if ($attachment['availability'] === 'unresolved')
					{
						$unresolvedImageCount++;
					}
					elseif (is_int($attachment['size']) && $attachment['size'] >= 0)
					{
						$imageDeclaredBytes += $attachment['size'];
					}
				}

				if (!$this->isSupportedImage($attachment))
				{
					$unsupportedAttachmentCount++;
				}
			}
		}

		return [
			'historyEstimatedTokens' => $historyEstimatedTokens,
			'historicalImageCount' => $historicalImageCount,
			'imageCount' => $imageCount,
			'imageDeclaredBytes' => $imageDeclaredBytes,
			'unresolvedImageCount' => $unresolvedImageCount,
			'unsupportedAttachmentCount' => $unsupportedAttachmentCount,
		];
	}

	/**
	 * An attachment record costs the budget what its text costs, exactly as in ChatHistoryProvider.
	 * A transcription has no length limit, so leaving it out lets one voice note outgrow the budget.
	 * An unresolved record reaches the model stripped to its addressing keys, so its text is free:
	 * charging it would let a file nobody may read push real history out of the window.
	 */
	private function countAttachmentTokens(array $attachments): int
	{
		$tokens = 0;
		foreach ($attachments as $attachment)
		{
			if (self::isUnresolved($attachment))
			{
				continue;
			}

			$text = implode("\n", array_filter([
				(string)($attachment['name'] ?? ''),
				(string)($attachment['mime'] ?? ''),
				(string)($attachment['size'] ?? ''),
				(string)($attachment['transcription'] ?? ''),
			]));
			if ($text !== '')
			{
				$tokens += $this->tokenCounter->count($text);
			}
		}

		return $tokens;
	}

	private function countImages(array $attachments): int
	{
		$count = 0;
		foreach ($attachments as $attachment)
		{
			if ($this->isImage($attachment))
			{
				$count++;
			}
		}

		return $count;
	}

	private function isImage(array $attachment): bool
	{
		return ($attachment['kind'] ?? null) === 'image'
			|| str_starts_with((string)($attachment['mime'] ?? ''), 'image/');
	}

	private function isSupportedImage(array $attachment): bool
	{
		return $this->isImage($attachment)
			&& in_array(
				strtolower((string)($attachment['mime'] ?? '')),
				SimpleRuntimeConfig::SUPPORTED_IMAGE_MIME_TYPES,
				true,
			);
	}

	private function deduplicateMessages(array $messages): array
	{
		$result = [];
		$seen = [];
		foreach ($messages as $message)
		{
			$occurrenceId = (string)($message['occurrenceId'] ?? '');
			if ($occurrenceId === '' || isset($seen[$occurrenceId]))
			{
				continue;
			}
			$seen[$occurrenceId] = true;
			$result[] = $message;
		}

		return $result;
	}

	private function extractSystemMessages(array $legacyHistory): ?array
	{
		$result = [];
		$seenTypes = [];

		foreach ($legacyHistory as $message)
		{
			if (($message['role'] ?? null) !== 'system')
			{
				break;
			}

			$type = $message[SimpleRuntimeConfig::LEGACY_SYSTEM_TYPE_TAG] ?? null;
			if (
				!is_string($type)
				|| !in_array($type, SimpleRuntimeConfig::SYSTEM_TYPES, true)
				|| isset($seenTypes[$type])
			)
			{
				return null;
			}
			$seenTypes[$type] = true;

			$content = (string)($message['content'] ?? '');
			$result[] = [
				'occurrenceId' => "system:{$type}",
				'messageId' => null,
				'relation' => 'system',
				'role' => 'system',
				'authorId' => null,
				'authorName' => null,
				'createdAt' => null,
				'content' => $content,
				'replyToMessageId' => null,
				'attachments' => [],
			];
		}

		return $this->deduplicateMessages($result);
	}

	private function messageOccurrenceId(int $messageId): string
	{
		return "message:{$messageId}";
	}
}
