<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Repository;

use Bitrix\AiAssistant\Core\Model\EO_MartaSession_Collection;
use Bitrix\AiAssistant\Core\Model\MartaSessionTable;
use Bitrix\AiAssistant\Core\Dto\SessionOriginDto;
use Bitrix\Main\Config\Option;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;

class SessionRepository
{
	private const MODULE_ID = 'aiassistant';
	public const TERMINAL_OUTCOME_STOPPED = 'stopped';
	public const TERMINAL_OUTCOME_ANSWERING = 'answering';
	public const TERMINAL_OUTCOME_ANSWER = 'answer';

	// Per-portal override; raise for agents that legitimately run longer than the default.
	public const EXPIRATION_MINUTES_OPTION = 'session_expiration_minutes';
	private const DEFAULT_EXPIRATION_MINUTES = 60;
	private const TERMINAL_RETRY_EXPIRATION_MINUTES = 5;

	// Grace after expiry during which the cleanup tick still reports a timeout; one session
	// lifetime wide, so a stalled agent still answers while a long-dead turn stays silent.
	// Measured against the row's stored EXPIRES_AT, so it ignores later option changes.
	public const NOTIFY_AFTER_EXPIRY_MINUTES = 60;

	public const CLEANUP_BATCH_SIZE = 100;

	public function __construct()
	{
	}

	public static function getExpirationMinutes(): int
	{
		$minutes = (int)Option::get(self::MODULE_ID, self::EXPIRATION_MINUTES_OPTION, self::DEFAULT_EXPIRATION_MINUTES);

		return $minutes > 0 ? $minutes : self::DEFAULT_EXPIRATION_MINUTES;
	}

	public function add(
		string $contextId,
		int $chatId,
		int $userId,
		int $messageId,
		?int $botId = null,
		?string $originType = null,
		?int $originId = null,
	): bool
	{
		if (($originType === null) !== ($originId === null))
		{
			return false;
		}

		$expirationMinutes = self::getExpirationMinutes();
		$fields = [
			'CONTEXT_ID' => $contextId,
			'CHAT_ID' => $chatId,
			'USER_ID' => $userId,
			'MESSAGE_ID' => $messageId,
			'CREATED_AT' => new DateTime(),
			'EXPIRES_AT' => (new DateTime())->add('+' . $expirationMinutes . ' minutes'),
		];

		if ($botId !== null)
		{
			$fields['BOT_ID'] = $botId;
		}

		if ($originType !== null)
		{
			$fields['ORIGIN_TYPE'] = $originType;
			$fields['ORIGIN_ID'] = $originId;
		}

		return MartaSessionTable::add($fields)->isSuccess();
	}

	public function deleteSession(?string $contextId): bool
	{
		if ($contextId === null || $contextId === '')
		{
			return false;
		}

		return MartaSessionTable::delete($contextId)->isSuccess();
	}

	public function deleteScheduledSessionByRunId(int $runId): void
	{
		$this->deleteScheduledSessionsByRunIds([$runId]);
	}

	public function deleteScheduledSessionsByRunIds(array $runIds): void
	{
		$runIds = array_values(array_unique(array_filter(
			array_map('intval', $runIds),
			static fn(int $runId): bool => $runId > 0,
		)));
		if ($runIds === [])
		{
			return;
		}

		MartaSessionTable::deleteByFilter([
			'=ORIGIN_TYPE' => SessionOriginDto::TYPE_SCHEDULED_TASK,
			'@ORIGIN_ID' => $runIds,
		]);
	}

	public function setAgentMessageId(string $contextId, int $messageId): bool
	{
		if ($contextId === '')
		{
			return false;
		}

		return MartaSessionTable::update($contextId, ['AGENT_MESSAGE_ID' => $messageId])->isSuccess();
	}

	public function renewExpiration(string $contextId): bool
	{
		if ($contextId === '')
		{
			return false;
		}

		$expiresAt = (new DateTime())->add('+' . self::getExpirationMinutes() . ' minutes');

		return MartaSessionTable::update($contextId, ['EXPIRES_AT' => $expiresAt])->isSuccess();
	}

	public function markStopped(string $contextId): bool
	{
		return $this->setTerminalOutcome(
			$contextId,
			self::TERMINAL_OUTCOME_STOPPED,
			extendForRetry: true,
		);
	}

	public function markAnswer(string $contextId): bool
	{
		return $this->setTerminalOutcome($contextId, self::TERMINAL_OUTCOME_ANSWER);
	}

	public function markAnswering(string $contextId): bool
	{
		return $this->setTerminalOutcome(
			$contextId,
			self::TERMINAL_OUTCOME_ANSWERING,
			extendForRetry: true,
		);
	}

	public function clearTerminalOutcome(string $contextId): bool
	{
		return $this->setTerminalOutcome($contextId, null);
	}

	public function getTerminalOutcome(string $contextId): ?string
	{
		if ($contextId === '')
		{
			return null;
		}

		$row = MartaSessionTable::query()
			->setSelect(['TERMINAL_OUTCOME'])
			->where('CONTEXT_ID', $contextId)
			->setLimit(1)
			->fetch()
		;

		$outcome = $row['TERMINAL_OUTCOME'] ?? null;

		return is_string($outcome) && $outcome !== '' ? $outcome : null;
	}

	private function setTerminalOutcome(
		string $contextId,
		?string $outcome,
		bool $extendForRetry = false,
	): bool
	{
		if ($contextId === '')
		{
			return false;
		}

		$fields = ['TERMINAL_OUTCOME' => $outcome];
		if ($extendForRetry)
		{
			$row = MartaSessionTable::query()
				->setSelect(['EXPIRES_AT'])
				->where('CONTEXT_ID', $contextId)
				->setLimit(1)
				->fetch()
			;
			$retryExpiresAt = (new DateTime())->add('+' . self::TERMINAL_RETRY_EXPIRATION_MINUTES . ' minutes');
			$currentExpiresAt = $row['EXPIRES_AT'] ?? null;
			if (
				!$currentExpiresAt instanceof DateTime
				|| $currentExpiresAt->getTimestamp() < $retryExpiresAt->getTimestamp()
			)
			{
				$fields['EXPIRES_AT'] = $retryExpiresAt;
			}
		}

		return MartaSessionTable::update($contextId, $fields)->isSuccess();
	}

	public function existsByContextId(string $contextId): bool
	{
		if ($contextId === '')
		{
			return false;
		}

		$row = MartaSessionTable::query()
			->setSelect(['CONTEXT_ID'])
			->where('CONTEXT_ID', $contextId)
			->setLimit(1)
			->fetch()
		;

		return $row !== false;
	}

	public function isExpiredByContextId(string $contextId): bool
	{
		if ($contextId === '')
		{
			return false;
		}

		$row = MartaSessionTable::query()
			->setSelect(['EXPIRES_AT'])
			->where('CONTEXT_ID', $contextId)
			->setLimit(1)
			->fetch()
		;
		$expiresAt = $row['EXPIRES_AT'] ?? null;

		return $expiresAt instanceof DateTime && $expiresAt->getTimestamp() < time();
	}

	/**
	 * Single-row read for the placeholder create guard: idempotency (AGENT_MESSAGE_ID)
	 * and anti-orphan (row exists) answered in one round-trip.
	 *
	 * @return array{exists: bool, agentMessageId: ?int}
	 */
	public function getPlaceholderGuardState(string $contextId): array
	{
		if ($contextId === '')
		{
			return ['exists' => false, 'agentMessageId' => null];
		}

		$row = MartaSessionTable::query()
			->setSelect(['CONTEXT_ID', 'AGENT_MESSAGE_ID'])
			->where('CONTEXT_ID', $contextId)
			->setLimit(1)
			->fetch()
		;

		if ($row === false)
		{
			return ['exists' => false, 'agentMessageId' => null];
		}

		return [
			'exists' => true,
			'agentMessageId' => $row['AGENT_MESSAGE_ID'] === null ? null : (int)$row['AGENT_MESSAGE_ID'],
		];
	}

	public function getAgentMessageId(string $contextId): ?int
	{
		if ($contextId === '')
		{
			return null;
		}

		$row = MartaSessionTable::query()
			->setSelect(['AGENT_MESSAGE_ID'])
			->where('CONTEXT_ID', $contextId)
			->setLimit(1)
			->fetch()
		;

		if (!$row || $row['AGENT_MESSAGE_ID'] === null)
		{
			return null;
		}

		return (int)$row['AGENT_MESSAGE_ID'];
	}

	public function getSessionData(string $contextId): array
	{
		$data = MartaSessionTable::query()
			->setSelect([
				'CONTEXT_ID',
				'CHAT_ID',
				'USER_ID',
				'MESSAGE_ID',
				'AGENT_MESSAGE_ID',
				'BOT_ID',
				'ORIGIN_TYPE',
				'ORIGIN_ID',
			])
			->where('CONTEXT_ID', $contextId)
			->where('EXPIRES_AT', '>=', new DateTime())
			->setLimit(1)
			->fetch()
		;

		if (empty($data))
		{
			return [];
		}

		return $data;
	}

	public function getScheduledSessionData(string $contextId): array
	{
		if ($contextId === '')
		{
			return [];
		}

		$data = MartaSessionTable::query()
			->setSelect([
				'CONTEXT_ID',
				'CHAT_ID',
				'USER_ID',
				'MESSAGE_ID',
				'AGENT_MESSAGE_ID',
				'BOT_ID',
				'ORIGIN_TYPE',
				'ORIGIN_ID',
			])
			->where('CONTEXT_ID', $contextId)
			->where('ORIGIN_TYPE', SessionOriginDto::TYPE_SCHEDULED_TASK)
			->setLimit(1)
			->fetch()
		;

		return is_array($data) ? $data : [];
	}

	public function getScheduledSessionByRunId(int $runId): array
	{
		if ($runId < 1)
		{
			return [];
		}

		$data = MartaSessionTable::query()
			->setSelect([
				'CONTEXT_ID',
				'CHAT_ID',
				'USER_ID',
				'MESSAGE_ID',
				'AGENT_MESSAGE_ID',
				'BOT_ID',
				'ORIGIN_TYPE',
				'ORIGIN_ID',
			])
			->where('ORIGIN_TYPE', SessionOriginDto::TYPE_SCHEDULED_TASK)
			->where('ORIGIN_ID', $runId)
			->setLimit(1)
			->fetch()
		;

		return is_array($data) ? $data : [];
	}

	/**
	 * Freshest non-expired session of the chat — the single source for
	 * "generation is active" and its initiator (chat-load field, stop endpoint).
	 */
	public function findActiveByChatId(int $chatId): ?array
	{
		if ($chatId <= 0)
		{
			return null;
		}

		$row = MartaSessionTable::query()
			->setSelect(['CONTEXT_ID', 'CHAT_ID', 'USER_ID', 'MESSAGE_ID', 'AGENT_MESSAGE_ID', 'BOT_ID'])
			->where('CHAT_ID', $chatId)
			->where('EXPIRES_AT', '>=', new DateTime())
			// CREATED_AT is a plain DATETIME: two turns started in the same second share it, and the
			// tie has to be broken by something monotonic or "freshest" is not an order. MESSAGE_ID is
			// the id of the message that triggered the turn, so the later turn always carries the
			// larger one; the primary key is a uuid and cannot serve here.
			->setOrder(['CREATED_AT' => 'DESC', 'MESSAGE_ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : $row;
	}

	public function findActiveByAgentMessageId(int $agentMessageId): ?array
	{
		if ($agentMessageId <= 0)
		{
			return null;
		}

		$row = MartaSessionTable::query()
			->setSelect(['CONTEXT_ID', 'CHAT_ID', 'USER_ID', 'MESSAGE_ID', 'AGENT_MESSAGE_ID', 'BOT_ID'])
			->where('AGENT_MESSAGE_ID', $agentMessageId)
			->where('EXPIRES_AT', '>=', new DateTime())
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : $row;
	}

	public function findActiveByChatAndAgentMessageId(int $chatId, int $agentMessageId): ?array
	{
		if ($chatId <= 0 || $agentMessageId <= 0)
		{
			return null;
		}

		$row = MartaSessionTable::query()
			->setSelect(['CONTEXT_ID', 'CHAT_ID', 'USER_ID', 'MESSAGE_ID', 'AGENT_MESSAGE_ID', 'BOT_ID'])
			->where('CHAT_ID', $chatId)
			->where('AGENT_MESSAGE_ID', $agentMessageId)
			->where('EXPIRES_AT', '>=', new DateTime())
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : $row;
	}

	public function getExpiredSessions(): EO_MartaSession_Collection
	{
		$date = new DateTime();
		$ordinarySessionFilter = Query::filter()
			->logic('or')
			->whereNull('ORIGIN_TYPE')
			->whereNot('ORIGIN_TYPE', SessionOriginDto::TYPE_SCHEDULED_TASK)
		;

		return MartaSessionTable::query()
			->setSelect([
				'CONTEXT_ID',
				'CHAT_ID',
				'USER_ID',
				'MESSAGE_ID',
				'AGENT_MESSAGE_ID',
				'BOT_ID',
				'EXPIRES_AT',
			])
			->where('EXPIRES_AT', '<', $date)
			->where($ordinarySessionFilter)
			->setOrder(['EXPIRES_AT' => 'ASC'])
			->setLimit(self::CLEANUP_BATCH_SIZE)
			->fetchCollection()
		;
	}
}
