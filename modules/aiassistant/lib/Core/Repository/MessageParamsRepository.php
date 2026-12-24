<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Repository;

use Bitrix\AiAssistant\Analytics\Voice\VoiceAnalyticsContext;
use Bitrix\AiAssistant\Core\Dto\VoiceTranscriptionStateDto;
use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Message\MessageCollection;
use Bitrix\AiAssistant\Core\Message\MessageFilter;
use Bitrix\AiAssistant\Core\Model\MessageParamsTable;
use Bitrix\Im\Model\MessageParamTable;
use Bitrix\Im\Model\MessageTable;
use Bitrix\Im\V2\Message\Params;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Web\Json;
use Exception;
use RuntimeException;

class MessageParamsRepository
{
	public const GROUP_FILE_CONTEXT_ID = 'groupFileContextId';
	public const GROUP_AI_TURN = 'groupAiTurn';
	public const EXTERNAL_MENTION_ANALYTICS = 'copilotExternalMentionAnalytics';
	public const ANALYTICS_SOURCE_SNAPSHOTS = 'analyticsSourceSnapshots';
	public const ANSWER_VERSIONS = 'answerVersions';
	public const ANSWER_VERSION_REF = 'answerVersionRef';
	public const ANSWER_VERSION_CONTINUATION = 'answerVersionContinuation';
	public const ANSWER_VERSION_DELIVERY_READY = 'answerVersionDeliveryReady';
	private const SERVER_OWNED_PARAMS = [
		self::EXTERNAL_MENTION_ANALYTICS,
		self::ANALYTICS_SOURCE_SNAPSHOTS,
		VoiceAnalyticsContext::PARAM_NAME,
		VoiceTranscriptionStateDto::MARKER_PARAM_NAME,
		self::ANSWER_VERSIONS,
		self::ANSWER_VERSION_REF,
		self::ANSWER_VERSION_CONTINUATION,
		self::ANSWER_VERSION_DELIVERY_READY,
	];
	private const CONTEXT_RECOVERY_SEARCH_LIMIT = 100;
	private const PARAMS_LOCK_PREFIX = 'aiassistant_message_params_';
	private const PARAMS_LOCK_TIMEOUT = 5;
	private array $heldMessageParamsLocks = [];

	/** @internal */
	public function tryClaimAnalyticsEvent(int $messageId, string $eventName): bool
	{
		if ($messageId <= 0 || !in_array($eventName, ['copilot_mention', 'copilot_reply'], true))
		{
			return false;
		}

		$reason = 'lock_unavailable';
		try
		{
			$claimed = $this->withMessageParamsLock($messageId, function () use ($messageId, $eventName, &$reason): bool {
				$reason = 'context_unavailable';
				$params = $this->getMessageParamsWithoutCatch($messageId);
				$context = $params[self::EXTERNAL_MENTION_ANALYTICS] ?? null;
				if (!is_array($context) || (int)($context['chatId'] ?? 0) <= 0)
				{
					return false;
				}
				if (($context['claimedEvents'][$eventName] ?? false) === true)
				{
					$reason = 'duplicate_claim';

					return false;
				}

				$reason = 'claim_save_failed';
				$params[self::EXTERNAL_MENTION_ANALYTICS]['claimedEvents'][$eventName] = true;

				return $this->setMessageParamsWithoutLock($messageId, (int)$context['chatId'], $params);
			});
			if ($claimed)
			{
				return true;
			}
		}
		catch (\Throwable)
		{
			$reason = 'claim_persistence_exception';
		}

		try
		{
			ServiceLocator::getInstance()->get(TracedLogger::class)->warning(
				'External mention analytics claim skipped',
				['messageId' => $messageId, 'eventName' => $eventName, 'reason' => $reason],
			);
		}
		catch (\Throwable)
		{
		}

		return false;
	}

	public function setMessageParams(int $messageId, int $chatId, array $params): bool
	{
		return $this->setMessageParamsPreserving($messageId, $chatId, $params, []);
	}

	/** A repeated incoming voice message must keep the original request parameters. */
	public function setIncomingMessageParams(int $messageId, int $chatId, array $params): bool
	{
		return $this->withMessageParamsLock(
			$messageId,
			function () use ($messageId, $chatId, $params): bool {
				$currentParams = $this->getMessageParamsWithoutCatch($messageId);
				if (
					array_key_exists(VoiceAnalyticsContext::PARAM_NAME, $currentParams)
					|| array_key_exists(VoiceTranscriptionStateDto::MARKER_PARAM_NAME, $currentParams)
				)
				{
					return true;
				}

				return $this->setMessageParamsPreserving($messageId, $chatId, $params, []);
			},
		);
	}

	/** @internal */
	public function saveExternalMentionEnvelope(int $messageId, int $chatId, array $params): bool
	{
		return $this->withMessageParamsLock(
			$messageId,
			function () use ($messageId, $chatId, $params): bool {
				$currentParams = $this->getMessageParamsWithoutCatch($messageId);
				foreach (['classifier', self::EXTERNAL_MENTION_ANALYTICS] as $name)
				{
					if (array_key_exists($name, $currentParams))
					{
						$params[$name] = $currentParams[$name];
					}
				}

				foreach (self::SERVER_OWNED_PARAMS as $name)
				{
					if ($name === self::EXTERNAL_MENTION_ANALYTICS)
					{
						continue;
					}
					unset($params[$name]);
					if (array_key_exists($name, $currentParams))
					{
						$params[$name] = $currentParams[$name];
					}
				}

				return $this->setMessageParamsWithoutLock($messageId, $chatId, $params);
			},
		);
	}

	/**
	 * Replaces the public params while retaining internal values written by a concurrent turn start.
	 *
	 * @param list<string> $preservedParamNames
	 */
	public function setMessageParamsPreserving(
		int $messageId,
		int $chatId,
		array $params,
		array $preservedParamNames,
	): bool
	{
		return $this->withMessageParamsLock(
			$messageId,
			function () use ($messageId, $chatId, $params, $preservedParamNames): bool {
				$currentParams = $this->getMessageParamsWithoutCatch($messageId);
				foreach ($preservedParamNames as $name)
				{
					if (!array_key_exists($name, $params) && array_key_exists($name, $currentParams))
					{
						$params[$name] = $currentParams[$name];
					}
				}
				foreach (self::SERVER_OWNED_PARAMS as $name)
				{
					unset($params[$name]);
					if (array_key_exists($name, $currentParams))
					{
						$params[$name] = $currentParams[$name];
					}
				}

				return $this->setMessageParamsWithoutLock($messageId, $chatId, $params);
			},
		);
	}

	/** @internal protected only as a persistence test seam. */
	protected function setMessageParamsWithoutLock(int $messageId, int $chatId, array $params): bool
	{
		$messageParams = MessageParamsTable::query()->where('ID', $messageId)->fetchObject();
		$hasType = !empty($params['messageType']);
		if (!$messageParams)
		{
			$messageParams = MessageParamsTable::createObject()
				->setId($messageId)
				->setChatId($chatId)
				->setType($hasType ? $params['messageType'] : MessageType::Default->value)
			;
		}
		elseif ($hasType)
		{
			$messageParams->setType($params['messageType']);
		}

		$messageParams->setParams($params);
		$saveResult = $messageParams->save();

		return $saveResult->isSuccess();
	}

	/** Distinguishes a missing row from a failed read for server-side ownership claims. */
	public function getMessageParamsStrict(int $messageId): array
	{
		return $this->getMessageParamsWithoutCatch($messageId);
	}

	public function getMessageParams(int $messageId): array
	{
		try
		{
			$messageParams = MessageParamsTable::query()
				->where('ID', $messageId)
				->fetchObject();

			if (!$messageParams)
			{
				return [];
			}

			return $messageParams->getParams();
		}
		catch (Exception)
		{
			return [];
		}
	}

	public function setGroupFileOwnerContextId(int $messageId, int $chatId, string $contextId): bool
	{
		return $messageId > 0
			&& $chatId > 0
			&& $contextId !== ''
			&& $this->setParam($messageId, $chatId, self::GROUP_FILE_CONTEXT_ID, $contextId)
		;
	}

	public function getGroupFileOwnerContextId(int $messageId): ?string
	{
		$contextId = $this->getMessageParams($messageId)[self::GROUP_FILE_CONTEXT_ID] ?? null;

		return is_string($contextId) && $contextId !== '' ? $contextId : null;
	}

	public function setAnswerVersionDeliveryReady(int $messageId, int $chatId, bool $ready): void
	{
		$this->withMessageParamsLocks([$messageId], function () use ($messageId, $chatId, $ready): void {
			$row = MessageTable::getRowById($messageId);
			if (!$row || (int)$row['CHAT_ID'] !== $chatId || $this->transitionParam(
				$messageId, $chatId, self::ANSWER_VERSION_DELIVERY_READY,
				static fn() => ['value' => $ready, 'result' => true],
			) !== true)
			{
				throw new RuntimeException('Cannot save answer delivery readiness');
			}
		});
	}

	public function isAnswerVersionDeliveryReady(int $messageId): ?bool
	{
		$params = $this->getMessageParamsWithoutCatch($messageId);
		if (!array_key_exists(self::ANSWER_VERSION_DELIVERY_READY, $params))
		{
			return null;
		}
		if (!is_bool($params[self::ANSWER_VERSION_DELIVERY_READY]))
		{
			throw new RuntimeException('Invalid answer delivery readiness');
		}

		return $params[self::ANSWER_VERSION_DELIVERY_READY];
	}

	/** A corrupt or orphaned server-owned marker must never enable destructive legacy cleanup. */
	public function hasAnswerVersionState(int $messageId): bool
	{
		$params = $this->getMessageParamsWithoutCatch($messageId);

		return array_key_exists(self::ANSWER_VERSIONS, $params) || array_key_exists(self::ANSWER_VERSION_REF, $params);
	}

	public function getMessagesParams(array $messagesIds): array
	{
		if ($messagesIds === [])
		{
			return [];
		}

		$messagesMetaParams = [];
		$messagesParams = MessageParamsTable::query()
			->whereIn('ID', $messagesIds)
			->fetchCollection()
		;
		foreach ($messagesParams as $messageParams)
		{
			$messagesMetaParams[$messageParams->getId()] = $messageParams->getParams();
		}

		return $messagesMetaParams;
	}

	/**
	 * @return list<int>
	 */
	public function findRegeneratableAnswerIdsOfTriggerAuthor(
		int $chatId,
		int $triggerAuthorId,
		int $beforeMessageId,
	): array
	{
		$rows = MessageParamTable::query()
			->setSelect(['MESSAGE_ID'])
			->registerRuntimeField(new Reference(
				'CAN_REGENERATE',
				MessageParamTable::class,
				Join::on('this.MESSAGE_ID', 'ref.MESSAGE_ID')
					->where('ref.PARAM_NAME', Params::COPILOT_CAN_REGENERATE),
				['join_type' => Join::TYPE_INNER],
			))
			->where('PARAM_NAME', Params::COPILOT_TRIGGER_AUTHOR_ID)
			->where('PARAM_VALUE', (string)$triggerAuthorId)
			->where('MESSAGE.CHAT_ID', $chatId)
			->where('MESSAGE_ID', '<', $beforeMessageId)
			->where('CAN_REGENERATE.PARAM_VALUE', 'Y')
			->fetchAll()
		;

		return array_map('intval', array_column($rows, 'MESSAGE_ID'));
	}

	public function findDefaultMessageIdByContextId(
		int $chatId,
		string $contextId,
		int $triggerMessageId,
	): ?int
	{
		if ($chatId <= 0 || $contextId === '')
		{
			return null;
		}

		$exactMatch = MessageParamTable::query()
			->setSelect(['MESSAGE_ID'])
			->where('PARAM_NAME', ImBot::PARAM_TERMINAL_CONTEXT_ID)
			->where('PARAM_VALUE', $contextId)
			->where('MESSAGE.CHAT_ID', $chatId)
			->setOrder(['MESSAGE_ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;
		if ($exactMatch !== false)
		{
			return (int)$exactMatch['MESSAGE_ID'];
		}
		if ($triggerMessageId <= 0)
		{
			return null;
		}

		$candidateMessageIds = array_column(
			MessageParamTable::query()
				->setSelect(['MESSAGE_ID'])
				->where('PARAM_NAME', Params::COPILOT_TRIGGER_MESSAGE_ID)
				->where('PARAM_VALUE', (string)$triggerMessageId)
				->where('MESSAGE.CHAT_ID', $chatId)
				->setOrder(['MESSAGE_ID' => 'DESC'])
				->setLimit(self::CONTEXT_RECOVERY_SEARCH_LIMIT)
				->fetchAll(),
			'MESSAGE_ID',
		);
		if ($candidateMessageIds === [])
		{
			return null;
		}

		$messagesParams = MessageParamsTable::query()
			->setSelect(['ID', 'PARAMS'])
			->whereIn('ID', $candidateMessageIds)
			->where('TYPE', MessageType::Default->value)
			->fetchCollection()
		;

		$messagesParamsById = [];
		foreach ($messagesParams as $messageParams)
		{
			$messagesParamsById[$messageParams->getId()] = $messageParams;
		}
		foreach ($candidateMessageIds as $candidateMessageId)
		{
			$messageParams = $messagesParamsById[$candidateMessageId] ?? null;
			if ($messageParams === null)
			{
				continue;
			}

			if (($messageParams->getParams()['contextId'] ?? null) === $contextId)
			{
				return (int)$candidateMessageId;
			}
		}

		$nativeParams = MessageParamTable::query()
			->setSelect(['MESSAGE_ID', 'PARAM_JSON'])
			->whereIn('MESSAGE_ID', $candidateMessageIds)
			->where('PARAM_NAME', Params::COMPONENT_PARAMS)
			->fetchAll()
		;

		$nativeParamsByMessageId = array_column($nativeParams, null, 'MESSAGE_ID');
		foreach ($candidateMessageIds as $candidateMessageId)
		{
			$nativeParam = $nativeParamsByMessageId[$candidateMessageId] ?? null;
			if ($nativeParam === null)
			{
				continue;
			}

			try
			{
				$params = Json::decode((string)($nativeParam['PARAM_JSON'] ?? ''));
			}
			catch (Exception)
			{
				continue;
			}
			if (
				is_array($params)
				&& ($params[ImBot::PARAM_TERMINAL_CONTEXT_ID] ?? null) === $contextId
			)
			{
				return (int)$candidateMessageId;
			}
		}
		if (count($candidateMessageIds) === self::CONTEXT_RECOVERY_SEARCH_LIMIT)
		{
			throw new RuntimeException('Published answer recovery search limit reached');
		}

		return null;
	}

	public function setParam(int $messageId, int $chatId, string $name, array|string|bool $value): bool
	{
		return $this->withMessageParamsLock(
			$messageId,
			fn(): bool => $this->setParamWithoutLock($messageId, $chatId, $name, $value),
		);
	}

	/**
	 * Changes one internal parameter under the same per-message lock as setParam(). The transition
	 * returns null to refuse a change, or a result with an optional new value. A transition without
	 * a value is a read-only/idempotent success. Null is also returned when persistence fails.
	 *
	 * @param callable(mixed): ?array{result: mixed, value?: array} $transition
	 */
	public function transitionParam(
		int $messageId,
		?int $chatId,
		string $name,
		callable $transition,
	): mixed
	{
		if ($messageId <= 0 || ($chatId !== null && $chatId <= 0))
		{
			return null;
		}

		$lockName = self::PARAMS_LOCK_PREFIX . $messageId;
		if (!$this->enterMessageParamsLock($lockName))
		{
			return null;
		}

		try
		{
			$messageParams = MessageParamsTable::query()->where('ID', $messageId)->fetchObject();
			if ($messageParams && $chatId !== null && $messageParams->getChatId() !== $chatId)
			{
				return null;
			}
			if (!$messageParams)
			{
				if ($chatId === null || MessageTable::getList([
					'select' => ['ID'],
					'filter' => ['=ID' => $messageId, '=CHAT_ID' => $chatId],
					'limit' => 1,
				])->fetch() === false)
				{
					return null;
				}

				$messageParams = MessageParamsTable::createObject()
					->setId($messageId)
					->setChatId($chatId)
					->setType(MessageType::Default->value)
				;
			}

			$params = $messageParams->getParams();
			$mutation = $transition($params[$name] ?? null);
			if ($mutation === null)
			{
				return null;
			}
			if (array_key_exists('value', $mutation))
			{
				$params[$name] = $mutation['value'];
				$messageParams->setParams($params);
				if (!$messageParams->save()->isSuccess())
				{
					return null;
				}
			}

			return $mutation['result'];
		}
		finally
		{
			$this->leaveMessageParamsLock($lockName);
		}
	}

	private function setParamWithoutLock(
		int $messageId,
		int $chatId,
		string $name,
		array|string|bool $value,
	): bool
	{
		$messageParams = MessageParamsTable::query()->where('ID', $messageId)->fetchObject();
		if (!$messageParams)
		{
			$messageParams = MessageParamsTable::createObject()
				->setId($messageId)
				->setChatId($chatId)
				->setType(MessageType::Default->value)
			;
			$params = [];
		}
		else
		{
			$params = $messageParams->getParams();
		}
		if ($name === self::EXTERNAL_MENTION_ANALYTICS && array_key_exists($name, $params))
		{
			return true;
		}

		$params[$name] = $value;
		$messageParams->setParams($params);
		$saveResult = $messageParams->save();

		return $saveResult->isSuccess();
	}

	public function unsetParam(int $messageId, string $name): bool
	{
		return $this->withMessageParamsLock(
			$messageId,
			function () use ($messageId, $name): bool {
				$messageParams = MessageParamsTable::query()->where('ID', $messageId)->fetchObject();
				if (!$messageParams)
				{
					return true;
				}

				$params = $messageParams->getParams();
				if (!array_key_exists($name, $params))
				{
					return true;
				}

				unset($params[$name]);
				$messageParams->setParams($params);

				return $messageParams->save()->isSuccess();
			},
		);
	}

	/** @internal protected only as a persistence test seam. */
	protected function getMessageParamsWithoutCatch(int $messageId): array
	{
		$messageParams = MessageParamsTable::query()->where('ID', $messageId)->fetchObject();

		return $messageParams?->getParams() ?? [];
	}

	private function withMessageParamsLock(int $messageId, callable $callback): bool
	{
		$lockName = self::PARAMS_LOCK_PREFIX . $messageId;
		if (!$this->enterMessageParamsLock($lockName))
		{
			return false;
		}

		try
		{
			return $callback() === true;
		}
		finally
		{
			$this->leaveMessageParamsLock($lockName);
		}
	}

	/** @param list<int> $messageIds */
	public function withMessageParamsLocks(array $messageIds, callable $callback): mixed
	{
		$messageIds = array_values(array_unique($messageIds));
		sort($messageIds, SORT_NUMERIC);
		$locked = [];
		try
		{
			foreach ($messageIds as $messageId)
			{
				if (!is_int($messageId) || $messageId <= 0)
				{
					throw new RuntimeException('Invalid message lock identifier');
				}
				$lockName = self::PARAMS_LOCK_PREFIX . $messageId;
				if (!$this->enterMessageParamsLock($lockName))
				{
					throw new RuntimeException('Message parameters are locked');
				}
				$locked[] = $lockName;
			}

			return $callback();
		}
		finally
		{
			foreach (array_reverse($locked) as $lockName)
			{
				$this->leaveMessageParamsLock($lockName);
			}
		}
	}

	private function enterMessageParamsLock(string $lockName): bool
	{
		if (isset($this->heldMessageParamsLocks[$lockName]))
		{
			$this->heldMessageParamsLocks[$lockName]++;

			return true;
		}
		if (!$this->acquireMessageParamsLock($lockName))
		{
			return false;
		}
		$this->heldMessageParamsLocks[$lockName] = 1;

		return true;
	}

	private function leaveMessageParamsLock(string $lockName): void
	{
		if (--$this->heldMessageParamsLocks[$lockName] === 0)
		{
			unset($this->heldMessageParamsLocks[$lockName]);
			$this->releaseMessageParamsLock($lockName);
		}
	}

	protected function acquireMessageParamsLock(string $lockName): bool
	{
		return Application::getConnection()->lock($lockName, self::PARAMS_LOCK_TIMEOUT);
	}

	protected function releaseMessageParamsLock(string $lockName): void
	{
		Application::getConnection()->unlock($lockName);
	}

	public function getMessagesIdsByFilter(MessageFilter $messageFilter, int $limit)
	{
		return MessageParamsTable::query()
			->setSelect(['ID'])
			->where($messageFilter->getConditionTree())
			->setLimit($limit)
			->setOrder(['ID' => 'DESC'])
			->fetchCollection()
			->getIdList()
		;
	}

	public function getMessagesWithoutErrorResponse(MessageFilter $filter, int $userId, int $limit): MessageCollection
	{
		$allMessages = ImBot::getMessagesHistoryByFilter($filter, $limit);

		$repliedIds = [];
		foreach ($allMessages as $message)
		{
			if (
				$message->type->value === MessageType::ErrorMessage->value
				&& isset($message->params['buttons'][0]['commandData']['repeatMessageId'])
			)
			{
				$replyId = $message->params['buttons'][0]['commandData']['repeatMessageId'];
				if (is_int($replyId))
				{
					$repliedIds[] = $replyId;
				}
			}
		}

		$filtered = array_filter(
			$allMessages->toArray(),
			function ($message) use ($userId, $repliedIds) {
				if ($message->authorId === $userId && !in_array($message->id, $repliedIds, true))
				{
					return true;
				}
				if ($message->authorId !== $userId && $message->type->value !== MessageType::ErrorMessage->value)
				{
					return true;
				}

				return false;
			}
		);

		return new MessageCollection(...$filtered);
	}

	public function deleteMessageParams(int $messageId): bool
	{
		$messageParams = MessageParamsTable::query()
			->where('ID', $messageId)
			->fetchObject();

		if ($messageParams)
		{
			$messageParams->delete();

			return true;
		}

		return false;
	}

	public function findErrorMessagesByOriginalMessage(int $chatId, int $originalMessageId, int $limit): array
	{
		$errorMessageIds = $this->getMessagesIdsByFilter(
			new MessageFilter($chatId, PHP_INT_MAX, [MessageType::ErrorMessage]),
			$limit
		);
		if ($errorMessageIds === [])
		{
			return [];
		}

		try
		{
			$messagesParams = $this->getMessagesParams($errorMessageIds);
		}
		catch (Exception)
		{
			return [];
		}

		$result = [];
		foreach ($errorMessageIds as $errorMessageId)
		{
			$params = $messagesParams[$errorMessageId] ?? [];

			if (isset($params['buttons']) && is_array($params['buttons']))
			{
				foreach ($params['buttons'] as $button)
				{
					if (
						isset($button['commandData']['repeatMessageId']) &&
						$button['commandData']['repeatMessageId'] == $originalMessageId
					)
					{
						$result[] = $errorMessageId;
						break;
					}
				}
			}
		}

		return $result;
	}
}
