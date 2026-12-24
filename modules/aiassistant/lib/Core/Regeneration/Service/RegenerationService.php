<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Regeneration\Service;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Dto\MessageDto;
use Bitrix\AiAssistant\Core\Dto\GenerationStartOutcome;
use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\AiAssistant\Core\Helper\ChatScenarioHelper;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Regeneration\Enum\RegenerateDecision;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Repository\MessageVoteRepository;
use Bitrix\AiAssistant\Core\Repository\SessionRepository;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\AiAssistant\Core\Service\MessageFeedback\LangfuseTraceId;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Im\V2\Application\Features;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\MessageCollection;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Im\V2\Message\Param\PushService;
use Bitrix\Im\Model\MessageTable;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\UrlManager;
use RuntimeException;
use Throwable;

final class RegenerationService
{
	private const HISTORY_LIMIT = 100;
	private const ANSWER_MODES = ['simple', 'agent'];

	// A notification balloon of the client is a narrow strip, and the contract refuses a longer
	// phrase outright; the same bound is checked here so a refused text never leaves this module.
	private const MAX_ERROR_TEXT_LENGTH = 200;

	public function __construct(
		private readonly AiBot $aiBot,
		private readonly TracedLogger $logger,
		private readonly MessageParamsRepository $messageParamsRepository,
		private readonly MessageVoteRepository $messageVoteRepository,
		private readonly AnalyticsService $analyticsService,
		private ?AnswerVersionService $answerVersions = null,
	)
	{
	}

	/** @return array{item:array,alreadyRunning:bool,decision:string,reason:?string,errorText:?string} */
	public function regenerateVersioned(
		int $userId,
		int $answerId,
		?int $expectedRevision,
		string $clientCapability,
	): array
	{
		if ($clientCapability !== AnswerVersionService::CLIENT_CAPABILITY)
		{
			throw new RuntimeException('CLIENT_UNSUPPORTED');
		}
		$versions = $this->getAnswerVersions();
		$answer = ImBot::getMessageEntityById($answerId);
		if ($answer === null || !$answer->checkAccess($userId)->isSuccess())
		{
			throw new RuntimeException('ACCESS_DENIED');
		}
		$chatId = (int)$answer->getChatId();
		$chat = Chat::getInstance($chatId);
		$triggerId = (int)$answer->getParams()->get(Params::COPILOT_TRIGGER_MESSAGE_ID)->getValue();
		$trigger = $triggerId > 0 ? ImBot::getMessageEntityById($triggerId) : null;
		if ($trigger === null || (int)$trigger->getChatId() !== $chatId
			|| (int)$trigger->getAuthorId() !== $userId || !$trigger->checkAccess($userId)->isSuccess()
			|| (int)$answer->getAuthorId() !== CopilotChatBot::getBotId()
			|| $chat->getType() !== Chat::IM_TYPE_COPILOT)
		{
			throw new RuntimeException('ACCESS_DENIED');
		}
		$source = ImBot::getMessageById($triggerId);
		if ($source === null || $this->isSourceQuestionDead($trigger, $source))
		{
			throw new RuntimeException('NOT_ELIGIBLE');
		}
		$chain = $versions->getChain($triggerId);
		if ($chain === null && $versions->isVersionedMessage($answerId))
		{
			throw new RuntimeException('STATE_UNAVAILABLE');
		}
		$active = in_array($chain['currentAttempt']['state'] ?? null,
			['reserved', 'submitting', 'accepted', 'unknown', 'delivering'], true);
		$candidate = $active ? [
			'answerId' => $chain['v1']['mainMessageId'],
			'fileMessageIds' => array_values(array_diff(
				$chain['v1']['outputMessageIds'], [$chain['v1']['mainMessageId']],
			)),
		] : $this->findVersionedCandidate($chatId, $chain['v1']['mainMessageId'] ?? $answerId,
			$triggerId, !ChatScenarioHelper::isOneToOneCopilot($chat), $chain);
		if ($candidate === null || ($chain !== null && !in_array($answerId, [
			$chain['v1']['mainMessageId'], $chain['v2']['mainMessageId'] ?? null,
		], true)))
		{
			throw new RuntimeException('NOT_ELIGIBLE');
		}
		$reserved = $versions->reserveAttempt($chatId, $triggerId, $userId, $candidate, $expectedRevision);
		$attemptId = $reserved['item']['currentAttempt']['id'];
		$source = $this->prepareRegenerationSource($source, $trigger);
		if ($this->analyticsService->getChatAnalytics($triggerId) === null)
		{
			$this->analyticsService->saveChatAnalytics($triggerId, $chatId,
				$this->analyticsService->createChatAnalytics($source->params, $source));
		}
		$versions->emitAttemptAnalytics(
			$triggerId, $attemptId, $reserved['alreadyRunning'] ? 'activeDuplicate' : 'start',
		);
		if ($reserved['alreadyRunning'])
		{
			return $reserved + self::accepted();
		}
		$source = $this->withReservation($source, $triggerId . ':' . $attemptId);
		try
		{
			ImBot::startWriting('chat' . $chatId, CopilotChatBot::getBotId());
			$outcome = $this->aiBot->handleRegeneration($source);
		}
		catch (Throwable $exception)
		{
			$versions->releaseAttemptIfNotSubmitted($triggerId, $attemptId);
			throw $exception;
		}
		if ($outcome->status === GenerationStartOutcome::STATUS_UNKNOWN)
		{
			$versions->markAttemptUnknown($triggerId, $attemptId, $outcome->contextId ?? '');
			$decision = self::ignored();
		}
		elseif ($outcome->accepted)
		{
			$versions->confirmAttempt($triggerId, $attemptId, $outcome->contextId ?? '');
			$versions->emitAttemptAnalytics($triggerId, $attemptId, 'accepted');
			try
			{
				$versions->removeSuggestions($triggerId);
			}
			catch (Throwable $exception)
			{
				$this->logger->warning('Unable to remove suggestions of a versioned answer', [
					'exception' => $exception,
				]);
			}
			$decision = self::accepted();
		}
		else
		{
			$versions->markAttemptRefused($triggerId, $attemptId);
			$versions->emitAttemptAnalytics($triggerId, $attemptId, 'refused');
			$decision = $outcome->userNotified ? self::ignored() : self::failed();
		}

		return ['item' => $versions->getChain($triggerId), 'alreadyRunning' => false] + $decision;
	}

	private function getAnswerVersions(): AnswerVersionService
	{
		return $this->answerVersions ??= ServiceLocator::getInstance()->get(AnswerVersionService::class);
	}

	/** One bounded window must prove both the latest eligible answer and ownership of its file tail. */
	private function findVersionedCandidate(
		int $chatId, int $answerId, int $triggerId, bool $isGroup, ?array $chain = null,
	): ?array
	{
		$history = MessageCollection::find(['CHAT_ID' => $chatId], ['ID' => 'DESC'], self::HISTORY_LIMIT,
			select: ['ID', 'AUTHOR_ID', 'MESSAGE']);
		$history->fillParams();
		$paramsById = $this->messageParamsRepository->getMessagesParams($history->getIds());
		$files = [];
		foreach ($history as $message)
		{
			$id = (int)$message->getId();
			$params = $paramsById[$id] ?? [];
			if ($id < $answerId)
			{
				return null;
			}
			$ref = $params[MessageParamsRepository::ANSWER_VERSION_REF] ?? null;
			if ($chain !== null && $id !== $answerId && is_array($ref)
				&& ($ref['triggerMessageId'] ?? null) === $triggerId)
			{
				continue;
			}
			$type = MessageType::tryFrom($params['messageType'] ?? '') ?? MessageType::Default;
			if ($message->isSystem() || $type->isTransparentForRegeneration())
			{
				continue;
			}
			$marker = GroupAiTurnMarker::markerFromParams($params);
			if ($type === MessageType::PendingResponse
				|| in_array($marker['status'] ?? null, ['pending', 'active'], true))
			{
				return null;
			}
			if ($this->isFileOnlyBotMessage($message))
			{
				$files[$id] = $params[MessageParamsRepository::GROUP_FILE_CONTEXT_ID] ?? null;

				continue;
			}
			if ((int)$message->getAuthorId() !== CopilotChatBot::getBotId())
			{
				if (!$isGroup)
				{
					return null;
				}

				continue;
			}
			if (!self::canRegenerate(true, (string)$message->getMessage(), $params['aiResponseMode'] ?? null,
				(int)($params[Params::COPILOT_TRIGGER_MESSAGE_ID] ?? 0)))
			{
				continue;
			}
			if ($id !== $answerId || (int)($params[Params::COPILOT_TRIGGER_MESSAGE_ID] ?? 0) !== $triggerId
				|| $message->getParams()->get(Params::IS_DELETED)->getValue() === true)
			{
				return null;
			}
			if ($this->messageParamsRepository->isAnswerVersionDeliveryReady($answerId) === false)
			{
				return null;
			}
			if ($chain !== null)
			{
				return ['answerId' => $answerId, 'fileMessageIds' => array_values(
					array_diff($chain['v1']['outputMessageIds'], [$answerId]))];
			}
			$contextId = $params['contextId']
				?? $message->getParams()->get(ImBot::PARAM_TERMINAL_CONTEXT_ID)->getValue();
			if (is_string($contextId) && $contextId !== ''
				&& (new SessionRepository())->existsByContextId($contextId))
			{
				return null;
			}
			if ($files !== [])
			{
				if (!is_string($contextId) || $contextId === '' || in_array(null, $files, true))
				{
					return null;
				}
				$files = array_filter($files, static fn($owner) => $owner === $contextId);
			}

			return ['answerId' => $answerId, 'fileMessageIds' => array_keys($files)];
		}

		return null;
	}

	/**
	 * Whether one published answer may be asked for again. Takes plain facts, not a loaded message
	 * or a container: a publication path marks the answer before the message entity exists.
	 * Whether the chat is a Copilot chat is up to the caller.
	 *
	 * The class and method names are a cross-module contract: im checks them to learn whether the
	 * repeat button may follow the message flag (Features::isAiAssistantRegenerateSignalsReady()),
	 * so a rename silently turns that button off.
	 */
	public static function canRegenerate(
		bool $isBotAuthor,
		string $content,
		?string $answerMode,
		int $triggerMessageId,
	): bool
	{
		return $isBotAuthor
			&& trim($content) !== ''
			&& in_array($answerMode, self::ANSWER_MODES, true)
			&& $triggerMessageId > 0;
	}

	/**
	 * @return array{canRegenerate: bool, triggerAuthorId: ?int}
	 */
	public static function getPublishedGroupAnswerInfo(
		Chat $chat,
		bool $isBotAuthor,
		string $content,
		?string $answerMode,
		int $triggerMessageId,
		?int $expectedAuthorId = null,
	): array
	{
		$triggerAuthorId =
			ChatScenarioHelper::isGroupCopilot($chat)
			&& self::canRegenerate($isBotAuthor, $content, $answerMode, $triggerMessageId)
				? self::resolveConfirmedTriggerAuthorId($chat, $triggerMessageId, $expectedAuthorId)
				: null
		;

		return [
			'canRegenerate' => $triggerAuthorId !== null && self::hasFreeRepeatSlot($triggerMessageId),
			'triggerAuthorId' => $triggerAuthorId,
		];
	}

	private static function resolveConfirmedTriggerAuthorId(
		Chat $chat,
		int $triggerMessageId,
		?int $expectedAuthorId,
	): ?int
	{
		try
		{
			$source = ImBot::getMessageEntityById($triggerMessageId);
			if ($source === null)
			{
				return null;
			}

			$authorId = (int)$source->getAuthorId();
			if (
				(int)$source->getChatId() !== (int)$chat->getChatId()
				|| $authorId <= 0
				|| $authorId === CopilotChatBot::getBotId()
				|| ($expectedAuthorId !== null && $authorId !== $expectedAuthorId)
				|| $source->getParams()->get(Params::IS_DELETED)->getValue() === true
				|| $source->isCompletelyEmpty()
			)
			{
				return null;
			}

			return $authorId;
		}
		catch (Throwable)
		{
			return null;
		}
	}

	private static function hasFreeRepeatSlot(int $triggerMessageId): bool
	{
		try
		{
			return (new GroupRegenerationQuota(new MessageParamsRepository()))
				->hasAvailableSlot($triggerMessageId)
			;
		}
		catch (Throwable)
		{
			return false;
		}
	}

	/**
	 * Whether the flag of a repeatable answer may be written in this chat at all. A Copilot chat
	 * may be personal or have more participants; in either case the answer uses the same flag.
	 * An im that does not declare the param would keep the value in a shape no client can read -
	 * until it catches up the answer goes without the flag. Both publication paths ask this one
	 * method: two copies of the rule would drift apart silently, and a silent drift between the
	 * rules of showing and of writing is the very defect this contract exists to close.
	 *
	 * The chat is asked separately from canRegenerate() because the answer knows nothing about who
	 * else is in the chat - and it cannot be asked after the facts of the answer either: it is what
	 * tells "no param at all" from an explicit denial, and a publication path needs both outcomes.
	 */
	public static function isRegenerateSignalWritable(Chat $chat): bool
	{
		return defined(Params::class . '::COPILOT_CAN_REGENERATE')
			&& $chat->getType() === Chat::IM_TYPE_COPILOT;
	}

	/**
	 * Whether the author of the source request may be attributed on a published answer. An im that
	 * does not declare the param would keep the value in a shape no client can read - until it
	 * catches up the answer goes without the attribution and a group repeat stays disabled for
	 * everyone. Both publication paths ask this one method for the same reason the flag above has
	 * one: two copies of the rule drift apart silently.
	 */
	public static function isTriggerAuthorWritable(): bool
	{
		return defined(Params::class . '::COPILOT_TRIGGER_AUTHOR_ID');
	}

	/**
	 * A group repeat is accepted only for the newest answer to its author, so a newer repeatable
	 * answer takes the button away from the older ones of the same author.
	 */
	public static function revokeOlderGroupAnswersOfAuthor(int $chatId, int $triggerAuthorId, int $newAnswerId): void
	{
		if (!self::isTriggerAuthorWritable())
		{
			return;
		}

		try
		{
			$answerIds = (new MessageParamsRepository())
				->findRegeneratableAnswerIdsOfTriggerAuthor($chatId, $triggerAuthorId, $newAnswerId)
			;
			foreach ($answerIds as $answerId)
			{
				$answer = new Message($answerId);
				$answer->addParam(Params::COPILOT_CAN_REGENERATE, false);
				if ($answer->getParams()->save()->isSuccess())
				{
					(new PushService())->sendPull($answer, [Params::COPILOT_CAN_REGENERATE]);
				}
			}
		}
		catch (Throwable $exception)
		{
			ServiceLocator::getInstance()->get(TracedLogger::class)->warning(
				'Unable to revoke the repeat of older group answers in chat {chatId}',
				['chatId' => $chatId, 'exception' => $exception],
			);
		}
	}

	/**
	 * Verdict on one repeat attempt, in the flat shape the event of im reads. Every path answers:
	 * without a verdict the client keeps the button it blocked.
	 *
	 * @return array{decision: string, reason: ?string, errorText: ?string}
	 */
	public function regenerate(mixed $chat, mixed $answer, mixed $triggerMessage, mixed $userId): array
	{
		try
		{
			$quota = new GroupRegenerationQuota($this->messageParamsRepository);
			if (($answer instanceof Message && $quota->isVersionedMessage((int)$answer->getId()))
				|| ($triggerMessage instanceof Message && $quota->isVersionedMessage((int)$triggerMessage->getId())))
			{
				return ['decision' => 'ignored', 'reason' => 'CLIENT_UNSUPPORTED', 'errorText' => null];
			}

			return $this->decide($chat, $answer, $triggerMessage, $userId);
		}
		catch (Throwable $exception)
		{
			$this->logger->warning('Unable to regenerate the accepted answer', [
				'exception' => $exception,
			]);

			return self::failed();
		}
	}

	/**
	 * @return array{decision: string, reason: ?string, errorText: ?string}
	 */
	private function decide(mixed $chat, mixed $answer, mixed $triggerMessage, mixed $userId): array
	{
		if (
			!$chat instanceof Chat
			|| !$answer instanceof Message
			|| !$triggerMessage instanceof Message
			|| !is_int($userId)
			|| $userId <= 0
			|| !Features::isAiAssistantRegenerateAvailable()
			|| $chat->getType() !== Chat::IM_TYPE_COPILOT
		)
		{
			return self::ignored();
		}

		$chatId = (int)$chat->getChatId();
		if (
			$chatId <= 0
			|| (int)$answer->getChatId() !== $chatId
			|| (int)$triggerMessage->getChatId() !== $chatId
			|| (int)$answer->getAuthorId() !== CopilotChatBot::getBotId()
			|| (int)$triggerMessage->getAuthorId() !== $userId
			|| !$answer->checkAccess($userId)->isSuccess()
			|| !$triggerMessage->checkAccess($userId)->isSuccess()
		)
		{
			return self::ignored();
		}

		$triggerId = (int)$answer->getParams()->get(Params::COPILOT_TRIGGER_MESSAGE_ID)->getValue();
		if ($triggerId <= 0 || $triggerId !== (int)$triggerMessage->getId())
		{
			return self::ignored();
		}

		$isGroup = ChatScenarioHelper::isGroupCopilot($chat);
		$quota = $isGroup ? new GroupRegenerationQuota($this->messageParamsRepository) : null;
		if ($quota !== null && !$quota->hasAvailableSlot($triggerId))
		{
			return self::ignored();
		}
		$source = null;
		if ($isGroup)
		{
			$source = ImBot::getMessageById($triggerId);
			if ($source === null || $source->chatId !== $chatId || $source->authorId !== $userId)
			{
				return self::failed();
			}
			if ($this->isSourceQuestionDead($triggerMessage, $source))
			{
				return self::failed();
			}
		}
		$reservationId = null;
		if ($isGroup)
		{
			$reservationId = $quota->reserve($chatId, $triggerId);
			if ($reservationId === null)
			{
				return self::ignored();
			}
		}
		$readyForSubmission = false;
		try
		{
			if ($isGroup && $this->hasNewerOwnAiTurn($chatId, $userId, (int)$answer->getId()))
			{
				return self::ignored();
			}
			$candidate = $isGroup
				? $this->findLatestGroupCandidate($chatId, $userId, (int)$answer->getId())
				: $this->findLatestCandidate($chatId);
			if ($candidate === null || $candidate['answerId'] !== (int)$answer->getId())
			{
				return self::ignored();
			}

			if (!$isGroup)
			{
				$source = ImBot::getMessageById($triggerId);
				if ($source === null || $source->chatId !== $chatId || $source->authorId !== $userId)
				{
					return self::failed();
				}
				if ($this->isSourceQuestionDead($triggerMessage, $source))
				{
					return self::failed();
				}
			}

			$source = $this->prepareRegenerationSource($source, $triggerMessage);
			$readyForSubmission = true;
		}
		finally
		{
			if (!$readyForSubmission && $quota !== null && $reservationId !== null)
			{
				try
				{
					$quota->releaseIfNotSubmitted($reservationId);
				}
				catch (Throwable)
				{
					// A storage failure must not replace the original pre-submission result.
				}
			}
		}

		try
		{
			if ($quota !== null && $reservationId !== null)
			{
				if (!$quota->bindCandidate($reservationId, $candidate['answerId'], $candidate['fileMessageIds']))
				{
					$quota->release($reservationId);

					return self::failed();
				}
				$source = $this->withReservation($source, $reservationId);
			}
			ImBot::startWriting('chat' . $chatId, CopilotChatBot::getBotId());
			$outcome = $this->aiBot->handleRegeneration($source);
		}
		catch (Throwable $exception)
		{
			if ($quota !== null && $reservationId !== null)
			{
				try
				{
					$quota->releaseIfNotSubmitted($reservationId);
				}
				catch (Throwable)
				{
					// Retain the original exception; an uncertain submission keeps its reservation.
				}
			}

			throw $exception;
		}
		if ($isGroup && $quota !== null && $reservationId !== null)
		{
			if ($outcome->status === GenerationStartOutcome::STATUS_UNKNOWN)
			{
				return self::ignored();
			}
			if ($outcome->status === GenerationStartOutcome::STATUS_REFUSED)
			{
				$quota->release($reservationId);
			}
			elseif ($quota->confirm($reservationId) !== 1)
			{
				$this->logger->warning('Unable to confirm accepted group regeneration quota', [
					'triggerMessageId' => $triggerId,
					'contextId' => $outcome->contextId,
				]);

				// The queue accepted the turn. Keep the reservation and old version until the
				// callback confirms persistence and completes cleanup.
				return self::accepted();
			}
		}
		if (!$outcome->accepted)
		{
			// A refusal already published in the chat must not be announced a second time by the
			// client; one nobody published reaches the user as an error whatever caused it.
			return $outcome->userNotified ? self::ignored() : self::failed();
		}

		if ($isGroup && $quota !== null)
		{
			$cleanup = new GroupRegenerationCleanup(
				$quota,
				$this->messageParamsRepository,
				$this->messageVoteRepository,
				$this->logger,
			);
			if ($outcome->contextId !== null)
			{
				try
				{
					(new GroupRegenerationAnalytics(
						$quota,
						$this->analyticsService,
					))->sendForConfirmedContext($triggerId, $outcome->contextId, $source);
				}
				catch (Throwable)
				{
					// Analytics must not change the accepted regeneration decision.
				}
				$cleanup->cleanupForContext($chatId, $triggerId, $outcome->contextId);
			}
			else
			{
				$cleanup->cleanupCandidate($chatId, $candidate);
			}

			return self::accepted();
		}

		if ((new GroupRegenerationQuota($this->messageParamsRepository))->isVersionedMessage($candidate['answerId']))
		{
			return self::accepted();
		}

		$synchronizeFeedback = Feature::getInstance()->isMessageVoteFeedbackEnabled();
		[$traceId, $portalBaseUrl] = $synchronizeFeedback
			? $this->messageVoteFeedbackContext($candidate['answerId'])
			: [null, null];
		foreach ([$candidate['answerId'], ...$candidate['fileMessageIds']] as $messageId)
		{
			if (!ImBot::deleteMessage($messageId))
			{
				$this->logger->warning('Unable to delete accepted regeneration message {messageId}', [
					'messageId' => $messageId,
				]);

				continue;
			}

			if ($messageId === $candidate['answerId'])
			{
				$this->deleteMessageVotes($messageId, $synchronizeFeedback, $traceId, $portalBaseUrl);
			}
		}

		return self::accepted();
	}

	private function withReservation(MessageDto $source, string $reservationId): MessageDto
	{
		return new MessageDto(
			id: $source->id,
			chatId: $source->chatId,
			authorId: $source->authorId,
			type: $source->type,
			content: $source->content,
			params: [...$source->params, GroupRegenerationQuota::RESERVATION_DTO_PARAM => $reservationId],
			dateCreate: $source->dateCreate,
			attachments: $source->attachments,
		);
	}

	/**
	 * A soft delete keeps the row in the history: it stores the IS_DELETED param, replaces the text
	 * with the "message deleted" phrase and drops the attachments. Without this check the repeat
	 * would go to the queue carrying that phrase, or an empty question.
	 *
	 * A question can carry no text at all: the files of a message live apart from its content, so
	 * an image sent without a caption is an ordinary question, and the generation reads it from the
	 * attachments. Empty means empty of both.
	 */
	private function isSourceQuestionDead(Message $triggerMessage, MessageDto $source): bool
	{
		if ($triggerMessage->getParams()->get(Params::IS_DELETED)->getValue() === true)
		{
			return true;
		}

		return trim((string)$source->content) === '' && $source->attachments === [];
	}

	/** @return array{decision: string, reason: ?string, errorText: ?string} */
	private static function accepted(): array
	{
		return self::decision(RegenerateDecision::Accepted);
	}

	/** @return array{decision: string, reason: ?string, errorText: ?string} */
	private static function ignored(): array
	{
		return self::decision(RegenerateDecision::Ignored);
	}

	/**
	 * A failure nobody has told the user about, so the phrase travels with the verdict in the
	 * language of the user; im only shows it.
	 *
	 * @return array{decision: string, reason: ?string, errorText: ?string}
	 */
	private static function failed(): array
	{
		return self::decision(RegenerateDecision::Error, self::resolveErrorText());
	}

	/**
	 * The cause is never named: the only code the contract knows is the limit, and the client stays
	 * silent about it.
	 *
	 * @return array{decision: string, reason: ?string, errorText: ?string}
	 */
	private static function decision(RegenerateDecision $decision, ?string $errorText = null): array
	{
		return [
			'decision' => $decision->value,
			'reason' => null,
			'errorText' => $errorText,
		];
	}

	/**
	 * A text longer than the contract allows is dropped on the other side silently, so the length
	 * is checked here.
	 */
	private static function resolveErrorText(): ?string
	{
		// Loaded here and not at the file level: the publication path reaches this class for the
		// eligibility predicate alone and has no phrase to show.
		Loc::loadMessages(__FILE__);
		$text = trim((string)Loc::getMessage('AIASSISTANT_REGENERATION_FAILED'));

		return $text !== '' && mb_strlen($text) <= self::MAX_ERROR_TEXT_LENGTH ? $text : null;
	}

	/**
	 * @return array{answerId: int, fileMessageIds: list<int>}|null
	 */
	private function findLatestCandidate(int $chatId): ?array
	{
		$history = MessageCollection::find(
			['CHAT_ID' => $chatId],
			['ID' => 'DESC'],
			self::HISTORY_LIMIT,
			select: ['ID', 'AUTHOR_ID', 'MESSAGE'],
		);
		if ($history->isEmpty())
		{
			return null;
		}
		$history->fillParams();

		$messagesParams = $this->messageParamsRepository->getMessagesParams($history->getIds());
		$fileMessageIds = [];
		foreach ($history as $message)
		{
			$params = $messagesParams[$message->getId()] ?? [];
			$type = MessageType::tryFrom($params['messageType'] ?? '') ?? MessageType::Default;
			if ($type->isTransparentForRegeneration() || $message->isSystem())
			{
				continue;
			}
			if ($this->isFileOnlyBotMessage($message))
			{
				$fileMessageIds[] = (int)$message->getId();

				continue;
			}

			if ($type === MessageType::PendingResponse)
			{
				// A generation is running right now, so the answer above it is not up for a repeat.
				// The refusal here is the point: unlike the records below, this one is a wall.
				return null;
			}

			$isBotAuthor = $message->getAuthorId() === CopilotChatBot::getBotId();
			if (!$isBotAuthor)
			{
				// A turn of anyone but the assistant closes the walk: the answer above it belongs to
				// an earlier question.
				return null;
			}

			$answerMode = $params['aiResponseMode'] ?? null;
			if (!self::canRegenerate(
				$isBotAuthor,
				(string)$message->getMessage(),
				is_string($answerMode) ? $answerMode : null,
				(int)($params[Params::COPILOT_TRIGGER_MESSAGE_ID] ?? 0),
			))
			{
				// Not an answer of the assistant but its own record - a support hint published right
				// after the answer, for one. The client walks through such a message and offers the
				// answer above it, so stopping here would leave a button that does nothing.
				continue;
			}

			return [
				'answerId' => (int)$message->getId(),
				'fileMessageIds' => $fileMessageIds,
			];
		}

		return null;
	}

	/** An indexed author-only check rejects stale answers before walking foreign chat traffic. */
	private function hasNewerOwnAiTurn(int $chatId, int $userId, int $answerId): bool
	{
		$cursor = null;
		do
		{
			$query = MessageTable::query()
				->setSelect(['ID'])
				->where('CHAT_ID', $chatId)
				->where('AUTHOR_ID', $userId)
				->where('ID', '>', $answerId)
				->setOrder(['ID' => 'DESC'])
				->setLimit(self::HISTORY_LIMIT)
			;
			if ($cursor !== null)
			{
				$query->where('ID', '<', $cursor);
			}
			$messageIds = array_map('intval', array_column($query->fetchAll(), 'ID'));
			if ($messageIds === [])
			{
				return false;
			}
			$paramsById = $this->messageParamsRepository->getMessagesParams($messageIds);
			foreach ($messageIds as $messageId)
			{
				$params = $paramsById[$messageId] ?? [];
				$type = MessageType::tryFrom($params['messageType'] ?? '') ?? MessageType::Default;
				if ($type->isTransparentForRegeneration())
				{
					continue;
				}
				$marker = GroupAiTurnMarker::markerFromParams($params);
				if (($marker['authorId'] ?? null) === $userId
					&& in_array($marker['status'] ?? null, ['pending', 'active'], true))
				{
					return true;
				}
			}
			$cursor = end($messageIds);
		}
		while (count($messageIds) === self::HISTORY_LIMIT);

		return false;
	}

	/** @return array{answerId: int, fileMessageIds: list<int>, triggerId: int}|null */
	private function findLatestGroupCandidate(int $chatId, int $userId, int $answerId): ?array
	{
		$cursor = null;
		$fileOwners = [];
		$turnMarker = new GroupAiTurnMarker($this->messageParamsRepository);
		$sessionRepository = new SessionRepository();
		$triggerAuthors = [];
		while (true)
		{
			$filter = ['CHAT_ID' => $chatId, 'START_ID' => $answerId];
			if ($cursor !== null)
			{
				$filter['LAST_ID'] = $cursor;
			}
			$history = MessageCollection::find(
				$filter,
				['ID' => 'DESC'],
				self::HISTORY_LIMIT,
				null,
				['ID', 'AUTHOR_ID', 'MESSAGE'],
			);
			if ($history->isEmpty())
			{
				return null;
			}
			$history->fillParams();
			$paramsById = $this->messageParamsRepository->getMessagesParams($history->getIds());
			$previousCursor = $cursor;
			foreach ($history as $message)
			{
				$messageId = (int)$message->getId();
				$cursor = $messageId;
				if ($messageId < $answerId)
				{
					return null;
				}
				$params = $paramsById[$messageId] ?? [];
				$type = MessageType::tryFrom($params['messageType'] ?? '') ?? MessageType::Default;
				if ($message->isSystem() || $type->isTransparentForRegeneration())
				{
					continue;
				}
				if ($type === MessageType::PendingResponse)
				{
					$contextId = $params[SendContextualStatus::CONTEXT_ID_KEY] ?? null;
					$session = is_string($contextId) && $contextId !== ''
						? $sessionRepository->getSessionData($contextId) : [];
					$pendingTriggerId = (int)($session['MESSAGE_ID'] ?? 0);
					$pendingAuthorId = (int)($session['USER_ID'] ?? 0);
					$marker = isset($paramsById[$pendingTriggerId])
						? GroupAiTurnMarker::markerFromParams($paramsById[$pendingTriggerId])
						: $turnMarker->markerOf($pendingTriggerId);
					if (
						(int)($session['CHAT_ID'] ?? 0) !== $chatId
						|| (int)($session['AGENT_MESSAGE_ID'] ?? 0) !== $messageId
						|| $pendingAuthorId <= 0
						|| ($marker['authorId'] ?? null) !== $pendingAuthorId
						|| !in_array($marker['status'] ?? null, ['pending', 'active'], true)
					)
					{
						return null;
					}
					if ($pendingAuthorId === $userId)
					{
						return null;
					}

					continue;
				}
				if ($this->isFileOnlyBotMessage($message))
				{
					$owner = $params[MessageParamsRepository::GROUP_FILE_CONTEXT_ID] ?? null;
					if (is_string($owner) && $owner !== '')
					{
						$fileOwners[$messageId] = $owner;
					}

					continue;
				}
				if ((int)$message->getAuthorId() !== CopilotChatBot::getBotId())
				{
					$marker = GroupAiTurnMarker::markerFromParams($params);
					if (($marker['authorId'] ?? null) === $userId
						&& in_array($marker['status'] ?? null, ['pending', 'active'], true))
					{
						return null;
					}

					continue;
				}
				$triggerId = (int)($params[Params::COPILOT_TRIGGER_MESSAGE_ID] ?? 0);
				$mode = $params['aiResponseMode'] ?? null;
				if (!self::canRegenerate(true, (string)$message->getMessage(), is_string($mode) ? $mode : null, $triggerId))
				{
					continue;
				}
				if (!array_key_exists($triggerId, $triggerAuthors))
				{
					$trigger = MessageTable::getRow([
						'select' => ['AUTHOR_ID', 'CHAT_ID'],
						'filter' => ['=ID' => $triggerId],
					]);
					$triggerAuthors[$triggerId] = (int)($trigger['CHAT_ID'] ?? 0) === $chatId
						? (int)$trigger['AUTHOR_ID'] : 0;
				}
				if ($triggerAuthors[$triggerId] !== $userId)
				{
					continue;
				}
				if ($messageId !== $answerId)
				{
					return null;
				}
				$contextId = $params['contextId'] ?? $message->getParams()->get(ImBot::PARAM_TERMINAL_CONTEXT_ID)->getValue();
				$ownedFileIds = [];
				if (is_string($contextId) && $contextId !== '')
				{
					foreach ($fileOwners as $fileId => $owner)
					{
						if ($owner === $contextId)
						{
							$ownedFileIds[] = $fileId;
						}
					}
				}

				return ['answerId' => $messageId, 'fileMessageIds' => $ownedFileIds, 'triggerId' => $triggerId];
			}
			if ($cursor === null || $cursor === $previousCursor)
			{
				return null;
			}
		}
	}

	private function isFileOnlyBotMessage(Message $message): bool
	{
		// The tail is recognized by the FILE_ID param, not by the files of the message: gallery files
		// live inside the block and never reach that param, so an answer with a gallery is not a tail.
		$params = $message->getParams(true);

		return $message->getAuthorId() === CopilotChatBot::getBotId()
			&& trim((string)$message->getMessage()) === ''
			&& $params->isSet(Params::FILE_ID)
			&& $params->get(Params::FILE_ID)->getValue() !== [];
	}

	private function prepareRegenerationSource(MessageDto $source, Message $triggerMessage): MessageDto
	{
		$params = $source->params;
		$params['generationSource'] = 'regenerate';
		$params['agentMode'] = true;
		$pageContext = $triggerMessage->getParams()->get(Params::COPILOT_PAGE_CONTEXT)->getValue();
		if (is_array($pageContext))
		{
			$params['pageContext'] = $pageContext;
		}

		return new MessageDto(
			id: $source->id,
			chatId: $source->chatId,
			authorId: $source->authorId,
			type: $source->type,
			content: $source->content,
			params: $params,
			dateCreate: $source->dateCreate,
			attachments: $source->attachments,
		);
	}

	private function deleteMessageVotes(
		int $messageId,
		bool $synchronizeFeedback,
		?string $traceId,
		?string $portalBaseUrl,
	): void
	{
		try
		{
			$this->messageVoteRepository->deleteByMessageId(
				$messageId,
				$synchronizeFeedback,
				$traceId,
				$portalBaseUrl,
			);
		}
		catch (Throwable $exception)
		{
			$this->logger->warning('Unable to delete votes for regenerated message {messageId}', [
				'messageId' => $messageId,
				'exception' => $exception,
			]);
		}
	}

	/** @return array{?string, string} */
	private function messageVoteFeedbackContext(int $messageId): array
	{
		$traceId = $this->messageParamsRepository->getMessageParams($messageId)[LangfuseTraceId::PARAM_NAME] ?? null;

		return [
			LangfuseTraceId::isValid($traceId) ? $traceId : null,
			UrlManager::getInstance()->getHostUrl(),
		];
	}
}
