<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\MessageFeedback;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Dto\FeedbackScoreDto;
use Bitrix\AiAssistant\Core\Enum\MessageVoteValue;
use Bitrix\AiAssistant\Core\Model\MessageVoteTable;
use Bitrix\AiAssistant\Core\Model\MessageVoteSyncTable;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Repository\MessageVoteSyncRepository;
use Bitrix\AiAssistant\Core\Service\AiClient;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\ExceptionHandler;
use Bitrix\Main\Type\DateTime;

class MessageVoteSyncWorker
{
	private const AGENT_NAME = 'Bitrix\\AiAssistant\\Core\\Service\\MessageFeedback\\MessageVoteSyncWorker::runDueAgent();';
	private const LEGACY_AGENT_NAME = '\\Bitrix\\AiAssistant\\Core\\Service\\MessageFeedback\\MessageVoteSyncWorker::runDueAgent();';
	private const EXTERNAL_OPERATION_RETRY_SECONDS = 1200;
	private const LEASE_SECONDS = 90;
	private const MAX_RECORDED_ATTEMPTS = 50;
	private const MAX_BATCH_SIZE = 20;
	private const MAX_TRACE_RECOVERY_ATTEMPTS = 6;
	private const MAX_DIRTY_VOTES_PER_RUN = 100;
	private const NETWORK_STAGE_BUDGET_SECONDS = 20;
	private const RUN_TIME_LIMIT_SECONDS = 50;
	private readonly \Closure $clock;

	public function __construct(
		private readonly Feature $feature,
		private readonly Connection $connection,
		private readonly MessageVoteSyncRepository $repository,
		private readonly AiClient $client,
		private readonly TracedLogger $logger,
		private readonly ExceptionHandler $exceptionHandler,
		?\Closure $clock = null,
	)
	{
		$this->clock = $clock ?? static fn(): float => microtime(true);
	}

	public static function ensureAgent(): void
	{
		\CAgent::RemoveAgent(self::LEGACY_AGENT_NAME, 'aiassistant');
		if (!\CAgent::GetList([], ['=NAME' => self::AGENT_NAME, 'MODULE_ID' => 'aiassistant'])->Fetch())
		{
			\CAgent::AddAgent(self::AGENT_NAME, 'aiassistant', 'N', 60);
		}
	}

	public static function runDueAgent(): string
	{
		try
		{
			$worker = self::getInstance();
			self::ensureAgent();
			$worker->runDue();
		}
		catch (\Throwable $e)
		{
			if (isset($worker))
			{
				$worker->logException($e);
			}
			else
			{
				Application::getInstance()->getExceptionHandler()->writeToLog($e);
			}
		}

		return self::AGENT_NAME;
	}

	private static function getInstance(): self
	{
		return ServiceLocator::getInstance()->get(self::class);
	}

	public function runDue(): void
	{
		$feedbackEnabled = $this->feature->isMessageVoteFeedbackEnabled();
		$startedAt = $this->now();
		if ($feedbackEnabled)
		{
			$this->recoverDirtyVotes($startedAt);
		}
		$desiredValueCondition = $feedbackEnabled ? '' : ' AND DESIRED_VALUE IS NULL';
		$rows = $this->connection->query(
			"SELECT MESSAGE_ID, USER_ID FROM b_aiassistant_message_vote_sync"
			. " WHERE SYNC_STATUS = 'pending' AND NEXT_ATTEMPT_AT <= NOW()"
			. " AND (LEASE_UNTIL IS NULL OR LEASE_UNTIL <= NOW())"
			. $desiredValueCondition
			. ' ORDER BY NEXT_ATTEMPT_AT LIMIT ' . self::MAX_BATCH_SIZE,
		)->fetchAll();
		if (!$feedbackEnabled && !$rows)
		{
			return;
		}
		$preparedRows = [];
		foreach ($rows as $row)
		{
			if ($this->now() - $startedAt >= self::RUN_TIME_LIMIT_SECONDS)
			{
				break;
			}
			try
			{
				$prepared = $this->claimAndPrepare(
					(int)$row['MESSAGE_ID'],
					(int)$row['USER_ID'],
					!$feedbackEnabled,
				);
				if ($prepared !== null)
				{
					$preparedRows[] = $prepared;
				}
			}
			catch (\Throwable $e)
			{
				$this->logException($e);
			}
		}
		if (!$preparedRows)
		{
			$this->observeLag();

			return;
		}
		if (!$this->hasNetworkStageBudget($startedAt))
		{
			$this->deferPreparedRows($preparedRows);
			$this->observeLag();

			return;
		}
		try
		{
			$states = $this->client->getFeedbackStates(array_map(
				static fn(array $row): array => [
					'traceId' => $row['TRACE_ID'],
					'messageId' => (int)$row['MESSAGE_ID'],
					'userId' => (int)$row['USER_ID'],
					'portalBaseUrl' => $row['PORTAL_BASE_URL'],
				],
				$preparedRows,
			));
		}
		catch (\Throwable $e)
		{
			foreach ($preparedRows as $row)
			{
				$this->failUnexpectedly($row, $e);
			}
			$this->observeLag();

			return;
		}
		if (!$this->hasNetworkStageBudget($startedAt))
		{
			$this->deferPreparedRows($preparedRows);
			$this->observeLag();

			return;
		}
		$operations = [];
		foreach ($preparedRows as $index => $row)
		{
			if (!$this->hasNetworkStageBudget($startedAt))
			{
				$this->deferPreparedRows(array_slice($preparedRows, $index));

				break;
			}
			try
			{
				$operation = $this->processPreparedPair($row, $states[$index] ?? null);
				if ($operation !== null)
				{
					$operations[] = $operation;
				}
			}
			catch (\Throwable $e)
			{
				$this->failUnexpectedly($row, $e);
			}
		}
		if (!$operations)
		{
			$this->observeLag();

			return;
		}
		try
		{
			$statuses = $this->client->sendFeedbackOperations(array_column($operations, 'request'));
		}
		catch (\Throwable $e)
		{
			foreach ($operations as $operation)
			{
				$this->failUnexpectedly($operation, $e);
			}
			$this->observeLag();

			return;
		}
		foreach ($operations as $index => $operation)
		{
			try
			{
				$this->completeOperation($operation, $statuses[$index] ?? null);
			}
			catch (\Throwable $e)
			{
				$this->failUnexpectedly($operation, $e);
			}
		}
		$this->observeLag();
	}

	private function now(): float
	{
		return ($this->clock)();
	}

	private function hasNetworkStageBudget(float $startedAt): bool
	{
		return $this->now() - $startedAt
			< self::RUN_TIME_LIMIT_SECONDS - self::NETWORK_STAGE_BUDGET_SECONDS
		;
	}

	private function deferPreparedRows(array $rows): void
	{
		foreach ($rows as $row)
		{
			try
			{
				$this->retry(
					(int)$row['MESSAGE_ID'],
					(int)$row['USER_ID'],
					(int)$row['GENERATION'],
					'RUN_TIME_LIMIT',
				);
			}
			catch (\Throwable $e)
			{
				$this->logException($e);
			}
		}
	}

	private function observeLag(): void
	{
		$row = $this->connection->query(
			"SELECT FIRST_PENDING_AT AS OLDEST FROM b_aiassistant_message_vote_sync"
			. " WHERE SYNC_STATUS = 'pending' ORDER BY FIRST_PENDING_AT LIMIT 1",
		)->fetch();
		$oldest = $row['OLDEST'] ?? null;
		$age = 0;
		if ($oldest instanceof DateTime)
		{
			$age = time() - $oldest->getTimestamp();
		}
		elseif ($oldest)
		{
			$age = time() - (new \DateTime($oldest, new \DateTimeZone('UTC')))->getTimestamp();
		}
		$lastAlert = (int)Option::get('aiassistant', 'vote_feedback_sync_alert_at', '0');
		if ($oldest && $age >= 3600 && time() - $lastAlert >= 3600)
		{
			$count = (int)($this->connection->query(
				"SELECT COUNT(*) AS CNT FROM b_aiassistant_message_vote_sync WHERE SYNC_STATUS = 'pending'",
			)->fetch()['CNT'] ?? 0);
			$this->logger->error(
				'VOTE_FEEDBACK_SYNC_LAG pending=' . $count . ' max_age_seconds=' . $age,
			);
			Option::set('aiassistant', 'vote_feedback_sync_alert_at', (string)time());
		}
		elseif ($lastAlert > 0 && (!$oldest || $age < 3600))
		{
			$this->logger->info('VOTE_FEEDBACK_SYNC_RECOVERED');
			Option::set('aiassistant', 'vote_feedback_sync_alert_at', '0');
		}
	}

	private function recoverDirtyVotes(float $startedAt): void
	{
		$voteTable = MessageVoteTable::getTableName();
		$rows = $this->connection->query(
			"SELECT MESSAGE_ID, USER_ID FROM {$voteTable}"
			. " WHERE SYNC_REQUIRED = 'Y' ORDER BY UPDATED_AT"
			. ' LIMIT ' . self::MAX_DIRTY_VOTES_PER_RUN,
		)->fetchAll();
		foreach ($rows as $row)
		{
			if ($this->now() - $startedAt >= self::RUN_TIME_LIMIT_SECONDS)
			{
				break;
			}
			$messageId = (int)$row['MESSAGE_ID'];
			$userId = (int)$row['USER_ID'];
			$this->connection->startTransaction();
			try
			{
				$vote = $this->connection->query(
					"SELECT VALUE, TRACE_ID, PORTAL_BASE_URL, SYNC_REQUIRED FROM {$voteTable}"
					. " WHERE MESSAGE_ID = {$messageId} AND USER_ID = {$userId} FOR UPDATE",
				)->fetch();
				if (!$vote || $vote['SYNC_REQUIRED'] !== 'Y')
				{
					$this->connection->commitTransaction();

					continue;
				}
				$locked = $this->repository->lockExistingPair($messageId, $userId);
				if ($locked !== null && (string)$locked['DESIRED_VALUE'] !== (string)$vote['VALUE'])
				{
					$value = MessageVoteValue::from($vote['VALUE']);
					if (!$this->repository->recordChange(
						$messageId,
						$userId,
						$locked,
						$value,
						null,
						(string)($vote['PORTAL_BASE_URL'] ?: $locked['PORTAL_BASE_URL']),
						!empty($locked['DESIRED_VALUE']),
					))
					{
						throw new \RuntimeException('Unable to recover changed vote synchronization state');
					}
				}
				if (!MessageVoteTable::update(
					['MESSAGE_ID' => $messageId, 'USER_ID' => $userId],
					['SYNC_REQUIRED' => 'N'],
				)->isSuccess())
				{
					throw new \RuntimeException('Unable to acknowledge recovered vote state');
				}
				$this->connection->commitTransaction();
			}
			catch (\Throwable $e)
			{
				$this->connection->rollbackTransaction();
				$this->logException($e);
			}
		}
	}

	public function processPair(int $messageId, int $userId): void
	{
		$row = $this->claimAndPrepare($messageId, $userId);
		if ($row === null)
		{
			return;
		}
		try
		{
			$scores = $this->client->getFeedbackState(
				$row['TRACE_ID'],
				(int)$row['MESSAGE_ID'],
				(int)$row['USER_ID'],
				$row['PORTAL_BASE_URL'],
			);
			$operation = $this->processPreparedPair($row, $scores);
			if ($operation !== null)
			{
				$this->completeOperation($operation, $this->sendOperation($operation));
			}
		}
		catch (\Throwable $e)
		{
			$this->failUnexpectedly($row, $e);
		}
	}

	private function claimAndPrepare(int $messageId, int $userId, bool $removalsOnly = false): ?array
	{
		$row = $this->claim($messageId, $userId, $removalsOnly);
		if ($row === null)
		{
			return null;
		}
		try
		{
			return $this->prepareClaimedRow($row);
		}
		catch (\Throwable $e)
		{
			$this->failUnexpectedly($row, $e);

			return null;
		}
	}

	private function prepareClaimedRow(array $row): ?array
	{
		$messageId = (int)$row['MESSAGE_ID'];
		$userId = (int)$row['USER_ID'];
		$generation = (int)$row['GENERATION'];
		$desired = $row['DESIRED_VALUE'] === '' ? null : $row['DESIRED_VALUE'];
		if ($desired !== null && MessageVoteValue::tryFrom($desired) === null)
		{
			$this->retry($messageId, $userId, $generation, 'INVALID_DESIRED_VALUE');

			return null;
		}
		$traceId = (string)$row['TRACE_ID'];
		if (!preg_match('/^[0-9a-f]{32}$/', $traceId))
		{
			$params = ServiceLocator::getInstance()->get(MessageParamsRepository::class)
				->getMessageParams($messageId)
			;
			$traceId = $params[LangfuseTraceId::PARAM_NAME] ?? '';
			if (!is_string($traceId) || !preg_match('/^[0-9a-f]{32}$/', $traceId))
			{
				if ((int)$row['ATTEMPT_COUNT'] + 1 >= self::MAX_TRACE_RECOVERY_ATTEMPTS)
				{
					$this->markNotApplicable($messageId, $userId, $generation, 'TRACE_NOT_AVAILABLE');
				}
				else
				{
					$this->retry($messageId, $userId, $generation, 'TRACE_NOT_AVAILABLE');
				}

				return null;
			}
			if (!$this->rememberTraceId($messageId, $userId, $generation, $traceId))
			{
				return null;
			}
			$row['TRACE_ID'] = $traceId;
		}
		if ((string)$row['PORTAL_BASE_URL'] === '')
		{
			$this->markNotApplicable($messageId, $userId, $generation, 'PORTAL_URL_NOT_AVAILABLE');

			return null;
		}

		return $row;
	}

	private function processPreparedPair(array $row, ?array $scores): ?array
	{
		$messageId = (int)$row['MESSAGE_ID'];
		$userId = (int)$row['USER_ID'];
		$generation = (int)$row['GENERATION'];
		$traceId = $row['TRACE_ID'];
		$portalBaseUrl = $row['PORTAL_BASE_URL'];
		$desired = $row['DESIRED_VALUE'] === '' ? null : $row['DESIRED_VALUE'];
		$vote = $desired === null ? null : MessageVoteValue::from($desired);
		$waitForCurrentScore = (bool)$row['WRITE_REQUESTED_AT'];
		$writeWasRequested = $waitForCurrentScore;
		$deleteWasRequested = (bool)$row['DELETE_REQUESTED_AT'];
		if ($scores === null)
		{
			$this->retry($messageId, $userId, $generation, 'STATE_UNAVAILABLE');

			return null;
		}
		$writeScoreTimestamp = $row['WRITE_SCORE_TIMESTAMP'] ?? $row['SCORE_TIMESTAMP'];
		$expectedScoreTimestamp = $writeScoreTimestamp instanceof DateTime
			? gmdate('Y-m-d\TH:i:s\Z', $writeScoreTimestamp->getTimestamp())
			: null;
		$isCurrentWriteVisible = $waitForCurrentScore
			&& $expectedScoreTimestamp !== null
			&& in_array($expectedScoreTimestamp, array_column($scores, 'score_timestamp'), true);
		if ($row['WRITE_REQUESTED_AT'])
		{
			$writeAge = time() - $row['WRITE_REQUESTED_AT']->getTimestamp();
			if ($writeAge < self::EXTERNAL_OPERATION_RETRY_SECONDS && !$isCurrentWriteVisible)
			{
				$this->retry($messageId, $userId, $generation, 'WRITE_PENDING');

				return null;
			}
			if (
				($desired !== null || !$isCurrentWriteVisible)
				&& !$this->clearOperationMarker($messageId, $userId, $generation, 'WRITE_REQUESTED_AT')
			)
			{
				return null;
			}
			if ($desired === null && !$isCurrentWriteVisible)
			{
				$waitForCurrentScore = false;
				$writeScoreTimestamp = null;
			}
		}
		if ($row['DELETE_REQUESTED_AT'])
		{
			// DELETE is queued by score ID. An empty read does not confirm that a delayed
			// deletion or its retry has finished; it could still remove a replacement vote.
			$deleteAge = time() - $row['DELETE_REQUESTED_AT']->getTimestamp();
			if ($deleteAge < self::EXTERNAL_OPERATION_RETRY_SECONDS)
			{
				$this->retry($messageId, $userId, $generation, 'DELETE_PENDING');

				return null;
			}
			if (!$this->clearOperationMarker($messageId, $userId, $generation, 'DELETE_REQUESTED_AT'))
			{
				return null;
			}
		}

		if ($desired !== null && !$row['SCORE_TIMESTAMP'])
		{
			$row['SCORE_TIMESTAMP'] = $this->rememberTimestamp($messageId, $userId, $generation, $scores);
			if (!$row['SCORE_TIMESTAMP'])
			{
				$this->retry($messageId, $userId, $generation, 'SUPERSEDED');

				return null;
			}
		}
		if ($desired === null)
		{
			$deletionTimestamp = $waitForCurrentScore
				? $writeScoreTimestamp
				: $this->visibleScoreTimestamp($scores);
			$unsentFirstVote = $scores === []
				&& !$waitForCurrentScore
				&& !$writeWasRequested
				&& !$deleteWasRequested
				&& (int)$row['ACK_GENERATION'] === 0
				&& $row['SCORE_TIMESTAMP'] !== null;
			if ($unsentFirstVote)
			{
				self::acknowledge($messageId, $userId, $generation);

				return null;
			}
			if ($scores !== [] || $waitForCurrentScore || !$deleteWasRequested)
			{
				return $this->prepareDeletion(
					$traceId,
					$messageId,
					$userId,
					$generation,
					$portalBaseUrl,
					$waitForCurrentScore,
					$deletionTimestamp,
				);
			}
		}
		else
		{
			if (!$this->isExpectedVoteVisible($scores, $vote, $row['SCORE_TIMESTAMP']))
			{
				if ($scores !== [])
				{
					$visibleScoreTimestamp = $this->visibleScoreTimestamp($scores);

					return $this->prepareDeletion(
						$traceId,
						$messageId,
						$userId,
						$generation,
						$portalBaseUrl,
						false,
						$visibleScoreTimestamp,
					);
				}
				$writeState = $this->prepareOperation($messageId, $userId, $generation, 'WRITE_REQUESTED_AT');
				if ($writeState === 'superseded')
				{
					return null;
				}
				if ($writeState === 'pending')
				{
					$this->retry($messageId, $userId, $generation, 'WRITE_PENDING');

					return null;
				}
				$timestamp = gmdate('Y-m-d\TH:i:s\Z', $row['SCORE_TIMESTAMP']->getTimestamp());

				return [
					'kind' => 'write',
					'messageId' => $messageId,
					'userId' => $userId,
					'generation' => $generation,
					'request' => [
						'kind' => 'write',
						'userId' => $userId,
						'portalBaseUrl' => $portalBaseUrl,
						'dto' => FeedbackScoreDto::forVote(
							$traceId,
							$messageId,
							$vote,
							$userId,
							$timestamp,
						),
					],
				];
			}
		}

		$confirmed = $scores;
		$matches = $desired === null
			? $confirmed === []
			: $this->isExpectedVoteVisible($confirmed, $vote, $row['SCORE_TIMESTAMP']);
		if ($matches)
		{
			$this->acknowledge($messageId, $userId, $generation);
		}
		else
		{
			$this->retry($messageId, $userId, $generation, 'STATE_NOT_VISIBLE');
		}

		return null;
	}

	private function sendOperation(array $operation): ?bool
	{
		$request = $operation['request'];
		if ($operation['kind'] === 'write')
		{
			return $this->client->sendFeedbackWithDeliveryStatus(
				$request['dto'],
				$request['portalBaseUrl'],
			);
		}

		return $this->client->removeFeedback(
			$request['traceId'],
			$request['messageId'],
			$request['userId'],
			$request['expectedScoreTimestamp'],
			$request['portalBaseUrl'],
		);
	}

	private function completeOperation(array $operation, ?bool $deliveryStatus): void
	{
		$messageId = $operation['messageId'];
		$userId = $operation['userId'];
		$generation = $operation['generation'];
		if ($operation['kind'] === 'write')
		{
			if ($deliveryStatus !== true)
			{
				if (
					$deliveryStatus === false
					&& !$this->clearOperationMarker($messageId, $userId, $generation, 'WRITE_REQUESTED_AT')
				)
				{
					return;
				}
				$this->retry($messageId, $userId, $generation, 'WRITE_FAILED');

				return;
			}
			$this->retry($messageId, $userId, $generation, 'WRITE_PENDING');

			return;
		}

		if (
			$deliveryStatus === false
			&& !$this->clearOperationMarker($messageId, $userId, $generation, 'DELETE_REQUESTED_AT')
		)
		{
			return;
		}
		if (
			$deliveryStatus === true
			&& $operation['waitForCurrentScore']
			&& !$this->clearOperationMarker($messageId, $userId, $generation, 'WRITE_REQUESTED_AT')
		)
		{
			return;
		}
		$this->retry(
			$messageId,
			$userId,
			$generation,
			$deliveryStatus === false ? 'REMOVE_UNCONFIRMED' : 'DELETE_PENDING',
		);
	}

	private function failUnexpectedly(array $row, \Throwable $exception): void
	{
		$this->logException($exception);
		$this->retry(
			(int)($row['messageId'] ?? $row['MESSAGE_ID']),
			(int)($row['userId'] ?? $row['USER_ID']),
			(int)($row['generation'] ?? $row['GENERATION']),
			'UNEXPECTED_ERROR',
		);
	}

	private function prepareDeletion(
		string $traceId,
		int $messageId,
		int $userId,
		int $generation,
		string $portalBaseUrl,
		bool $waitForCurrentScore = false,
		?DateTime $scoreTimestamp = null,
	): ?array
	{
		$state = $this->prepareOperation($messageId, $userId, $generation, 'DELETE_REQUESTED_AT');
		if ($state === 'superseded')
		{
			return null;
		}
		if ($state === 'pending')
		{
			$this->retry($messageId, $userId, $generation, 'DELETE_PENDING');

			return null;
		}
		$expectedScoreTimestamp = $scoreTimestamp === null
			? null
			: gmdate('Y-m-d\TH:i:s\Z', $scoreTimestamp->getTimestamp());
		if ($waitForCurrentScore && $expectedScoreTimestamp === null)
		{
			$this->retry($messageId, $userId, $generation, 'SUPERSEDED');

			return null;
		}

		return [
			'kind' => 'delete',
			'messageId' => $messageId,
			'userId' => $userId,
			'generation' => $generation,
			'waitForCurrentScore' => $waitForCurrentScore,
			'request' => [
				'kind' => 'delete',
				'userId' => $userId,
				'portalBaseUrl' => $portalBaseUrl,
				'traceId' => $traceId,
				'messageId' => $messageId,
				'expectedScoreTimestamp' => $expectedScoreTimestamp,
			],
		];
	}

	private function prepareOperation(int $messageId, int $userId, int $generation, string $field): string
	{
		$this->connection->startTransaction();
		try
		{
			$locked = $this->repository->lockSyncPair($messageId, $userId);
			if (!$locked || (int)$locked['GENERATION'] !== $generation)
			{
				$this->connection->commitTransaction();

				return 'superseded';
			}
			$requestedAt = $locked[$field]
				? (new \DateTime($locked[$field], new \DateTimeZone('UTC')))->getTimestamp()
				: null;
			if ($requestedAt !== null && time() - $requestedAt < self::EXTERNAL_OPERATION_RETRY_SECONDS)
			{
				$this->connection->commitTransaction();

				return 'pending';
			}
			$fields = [$field => DateTime::createFromPhp(new \DateTime('now', new \DateTimeZone('UTC')))];
			if ($field === 'WRITE_REQUESTED_AT')
			{
				$fields['WRITE_SCORE_TIMESTAMP'] = DateTime::createFromPhp(
					new \DateTime($locked['SCORE_TIMESTAMP'], new \DateTimeZone('UTC')),
				);
			}
			$this->updateSync(
				['MESSAGE_ID' => $messageId, 'USER_ID' => $userId],
				$fields,
			);
			$this->connection->commitTransaction();

			return 'requested';
		}
		catch (\Throwable $e)
		{
			$this->connection->rollbackTransaction();
			throw $e;
		}
	}

	private function clearOperationMarker(int $messageId, int $userId, int $generation, string $field): bool
	{
		$this->connection->startTransaction();
		try
		{
			$locked = $this->repository->lockSyncPair($messageId, $userId);
			if (!$locked || (int)$locked['GENERATION'] !== $generation)
			{
				$this->connection->commitTransaction();

				return false;
			}
			$fields = [$field => null];
			if ($field === 'WRITE_REQUESTED_AT')
			{
				$fields['WRITE_SCORE_TIMESTAMP'] = null;
			}
			$this->updateSync(['MESSAGE_ID' => $messageId, 'USER_ID' => $userId], $fields);
			$this->connection->commitTransaction();

			return true;
		}
		catch (\Throwable $e)
		{
			$this->connection->rollbackTransaction();
			throw $e;
		}
	}

	private function claim(int $messageId, int $userId, bool $removalsOnly = false): ?array
	{
		$this->connection->startTransaction();
		try
		{
			$vote = $this->connection->query(
				'SELECT VALUE, SYNC_REQUIRED FROM ' . MessageVoteTable::getTableName()
				. ' WHERE MESSAGE_ID = ' . $messageId . ' AND USER_ID = ' . $userId . ' FOR UPDATE',
			)->fetch();
			$locked = $this->repository->lockSyncPair($messageId, $userId);
			$row = $locked ? MessageVoteSyncTable::getByPrimary(['MESSAGE_ID' => $messageId, 'USER_ID' => $userId])->fetch() : null;
			$now = time();
			if (!$row || $row['SYNC_STATUS'] !== 'pending'
				|| $row['NEXT_ATTEMPT_AT']?->getTimestamp() > $now
				|| ($row['LEASE_UNTIL'] && $row['LEASE_UNTIL']->getTimestamp() > $now))
			{
				$this->connection->commitTransaction();

				return null;
			}
			if ($vote && (string)$row['DESIRED_VALUE'] !== (string)$vote['VALUE'])
			{
				if (!$this->repository->recordChange(
					$messageId,
					$userId,
					$locked,
					MessageVoteValue::from($vote['VALUE']),
					null,
					(string)$locked['PORTAL_BASE_URL'],
					!empty($locked['DESIRED_VALUE']),
				))
				{
					throw new \RuntimeException('Unable to reconcile changed vote synchronization state');
				}
				$this->clearVoteSyncRequired($messageId, $userId);
				$this->connection->commitTransaction();

				return null;
			}
			if ($removalsOnly && $row['DESIRED_VALUE'] !== null && $row['DESIRED_VALUE'] !== '')
			{
				$this->connection->commitTransaction();

				return null;
			}
			if ($vote && $vote['SYNC_REQUIRED'] === 'Y')
			{
				$this->clearVoteSyncRequired($messageId, $userId);
			}
			$lease = DateTime::createFromPhp(
				new \DateTime('+' . self::LEASE_SECONDS . ' seconds', new \DateTimeZone('UTC')),
			);
			$this->updateSync(
				['MESSAGE_ID' => $messageId, 'USER_ID' => $userId],
				[
					'LEASE_UNTIL' => $lease,
					'ATTEMPT_COUNT' => min((int)$row['ATTEMPT_COUNT'] + 1, self::MAX_RECORDED_ATTEMPTS),
				],
			);
			$this->connection->commitTransaction();

			return $row;
		}
		catch (\Throwable $e)
		{
			$this->connection->rollbackTransaction();
			throw $e;
		}
	}

	private function clearVoteSyncRequired(int $messageId, int $userId): void
	{
		if (!MessageVoteTable::update(
			['MESSAGE_ID' => $messageId, 'USER_ID' => $userId],
			['SYNC_REQUIRED' => 'N'],
		)->isSuccess())
		{
			throw new \RuntimeException('Unable to acknowledge queued vote state');
		}
	}

	private function rememberTimestamp(int $messageId, int $userId, int $generation, array $scores): ?DateTime
	{
		$timestamp = time();
		foreach ($scores as $score)
		{
			$scoreTimestamp = $score['score_timestamp'] ?? null;
			if (is_string($scoreTimestamp) && $scoreTimestamp !== '')
			{
				$visibleTimestamp = (new \DateTime($scoreTimestamp, new \DateTimeZone('UTC')))->getTimestamp();
				$timestamp = max($timestamp, $visibleTimestamp + 1);
			}
		}
		$timestamp = DateTime::createFromTimestamp($timestamp);
		$this->connection->startTransaction();
		try
		{
			$locked = $this->repository->lockSyncPair($messageId, $userId);
			if (!$locked || (int)$locked['GENERATION'] !== $generation)
			{
				$this->connection->commitTransaction();

				return null;
			}
			$this->updateSync(
				['MESSAGE_ID' => $messageId, 'USER_ID' => $userId],
				['SCORE_TIMESTAMP' => $timestamp],
			);
			$this->connection->commitTransaction();

			return $timestamp;
		}
		catch (\Throwable $e)
		{
			$this->connection->rollbackTransaction();
			throw $e;
		}
	}

	private function visibleScoreTimestamp(array $scores): ?DateTime
	{
		foreach ($scores as $score)
		{
			$timestamp = $score['score_timestamp'] ?? null;
			if (is_string($timestamp) && $timestamp !== '')
			{
				return DateTime::createFromPhp(new \DateTime($timestamp, new \DateTimeZone('UTC')));
			}
		}

		return null;
	}

	private function isExpectedVoteVisible(
		array $scores,
		MessageVoteValue $vote,
		?DateTime $scoreTimestamp,
	): bool
	{
		if (count($scores) !== 1 || $scoreTimestamp === null)
		{
			return false;
		}

		$expectedValue = $vote === MessageVoteValue::Like ? 1 : 0;
		$expectedTimestamp = gmdate('Y-m-d\TH:i:s\Z', $scoreTimestamp->getTimestamp());

		return (int)$scores[0]['value'] === $expectedValue
			&& ($scores[0]['score_timestamp'] ?? null) === $expectedTimestamp;
	}

	private function rememberTraceId(int $messageId, int $userId, int $generation, string $traceId): bool
	{
		$this->connection->startTransaction();
		try
		{
			$locked = $this->repository->lockSyncPair($messageId, $userId);
			if (!$locked || (int)$locked['GENERATION'] !== $generation)
			{
				$this->connection->commitTransaction();

				return false;
			}
			$this->updateSync(
				['MESSAGE_ID' => $messageId, 'USER_ID' => $userId],
				['TRACE_ID' => $traceId],
			);
			$this->connection->commitTransaction();

			return true;
		}
		catch (\Throwable $e)
		{
			$this->connection->rollbackTransaction();
			throw $e;
		}
	}

	private function acknowledge(int $messageId, int $userId, int $generation): void
	{
		$this->finish($messageId, $userId, $generation, true, null);
	}

	private function markNotApplicable(int $messageId, int $userId, int $generation, string $errorCode): void
	{
		$dropped = false;
		$this->connection->startTransaction();
		try
		{
			$locked = $this->repository->lockSyncPair($messageId, $userId);
			$row = $locked ? MessageVoteSyncTable::getByPrimary(['MESSAGE_ID' => $messageId, 'USER_ID' => $userId])->fetch() : null;
			if ($row && (int)$row['GENERATION'] === $generation)
			{
				if (!MessageVoteSyncTable::delete(['MESSAGE_ID' => $messageId, 'USER_ID' => $userId])->isSuccess())
				{
					throw new \RuntimeException('Unable to delete terminal vote synchronization state');
				}
				$dropped = true;
			}
			$this->connection->commitTransaction();
		}
		catch (\Throwable $e)
		{
			$this->connection->rollbackTransaction();
			throw $e;
		}
		if ($dropped)
		{
			$this->logger->warning(
				'VOTE_FEEDBACK_SYNC_DROPPED message_id=' . $messageId
					. ' user_id=' . $userId
					. ' generation=' . $generation
					. ' error=' . $errorCode,
			);
		}
	}

	private function retry(int $messageId, int $userId, int $generation, string $errorCode): void
	{
		$this->finish($messageId, $userId, $generation, false, $errorCode);
	}

	private function finish(int $messageId, int $userId, int $generation, bool $acknowledged, ?string $errorCode): void
	{
		$failed = false;
		$attempts = 0;
		$this->connection->startTransaction();
		try
		{
			$vote = $this->connection->query(
				'SELECT VALUE, SYNC_REQUIRED FROM ' . MessageVoteTable::getTableName()
				. ' WHERE MESSAGE_ID = ' . $messageId . ' AND USER_ID = ' . $userId . ' FOR UPDATE',
			)->fetch();
			$locked = $this->repository->lockSyncPair($messageId, $userId);
			$row = $locked ? MessageVoteSyncTable::getByPrimary(['MESSAGE_ID' => $messageId, 'USER_ID' => $userId])->fetch() : null;
			if (!$row || (int)$row['GENERATION'] !== $generation)
			{
				$this->connection->commitTransaction();

				return;
			}
			if ($vote && (
				(string)$row['DESIRED_VALUE'] !== (string)$vote['VALUE']
				|| $vote['SYNC_REQUIRED'] === 'Y'
			))
			{
				if (!$this->repository->recordChange(
					$messageId,
					$userId,
					$locked,
					MessageVoteValue::from($vote['VALUE']),
					null,
					(string)$locked['PORTAL_BASE_URL'],
					!empty($locked['DESIRED_VALUE']),
				))
				{
					throw new \RuntimeException('Unable to reconcile vote changed during synchronization');
				}
				$this->clearVoteSyncRequired($messageId, $userId);
				$this->connection->commitTransaction();

				return;
			}
			if ($acknowledged)
			{
				if ($row['DESIRED_VALUE'] !== null && $row['DESIRED_VALUE'] !== '')
				{
					$result = MessageVoteTable::update(
						['MESSAGE_ID' => $messageId, 'USER_ID' => $userId],
						[
							'TRACE_ID' => $row['TRACE_ID'],
							'PORTAL_BASE_URL' => $row['PORTAL_BASE_URL'],
							'SCORE_TIMESTAMP' => $row['SCORE_TIMESTAMP'],
							'SYNC_REQUIRED' => 'N',
						],
					);
					if (!$result->isSuccess())
					{
						throw new \RuntimeException('Unable to preserve synchronized vote state');
					}
				}
				if (!MessageVoteSyncTable::delete(['MESSAGE_ID' => $messageId, 'USER_ID' => $userId])->isSuccess())
				{
					throw new \RuntimeException('Unable to delete completed vote synchronization state');
				}
				$this->connection->commitTransaction();

				return;
			}
			$attempts = (int)$row['ATTEMPT_COUNT'];
			$failed = $errorCode === 'INVALID_DESIRED_VALUE';
			if ($failed)
			{
				if (!MessageVoteSyncTable::delete(['MESSAGE_ID' => $messageId, 'USER_ID' => $userId])->isSuccess())
				{
					throw new \RuntimeException('Unable to delete failed vote synchronization state');
				}
			}
			else
			{
				$delays = [10, 30, 120, 300, 900, 1800];
				$delay = $delays[min($attempts - 1, count($delays) - 1)];
				if (in_array($errorCode, ['REMOVE_FAILED', 'REPLACE_REMOVE_FAILED', 'WRITE_FAILED'], true))
				{
					$delay = max($delay, 30);
				}
				$pendingField = match ($errorCode)
				{
					'WRITE_PENDING' => 'WRITE_REQUESTED_AT',
					'DELETE_PENDING' => 'DELETE_REQUESTED_AT',
					default => null,
				};
				if ($pendingField !== null && $row[$pendingField])
				{
					$delay = max(10, self::EXTERNAL_OPERATION_RETRY_SECONDS - (time() - $row[$pendingField]->getTimestamp()));
				}
				$next = DateTime::createFromPhp(
					new \DateTime('+' . $delay . ' seconds', new \DateTimeZone('UTC')),
				);
				$this->updateSync(
					['MESSAGE_ID' => $messageId, 'USER_ID' => $userId],
					[
						'SYNC_STATUS' => 'pending',
						'ACK_GENERATION' => (int)$row['ACK_GENERATION'],
						'NEXT_ATTEMPT_AT' => $next,
						'LEASE_UNTIL' => null,
						'LAST_ERROR_CODE' => $errorCode,
					],
				);
			}
			$this->connection->commitTransaction();
		}
		catch (\Throwable $e)
		{
			$this->connection->rollbackTransaction();
			throw $e;
		}
		if ($failed)
		{
			$this->logger->error(
				'VOTE_FEEDBACK_SYNC_FAILED message_id=' . $messageId
					. ' user_id=' . $userId
					. ' generation=' . $generation
					. ' error=' . $errorCode
					. ' attempts=' . $attempts,
			);
		}
	}

	private function updateSync(array $primary, array $fields): void
	{
		if (!MessageVoteSyncTable::update($primary, $fields)->isSuccess())
		{
			throw new \RuntimeException('Unable to update vote synchronization state');
		}
	}

	private function logException(\Throwable $exception): void
	{
		$this->exceptionHandler->writeToLog($exception);
	}
}
