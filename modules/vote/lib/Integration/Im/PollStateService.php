<?php

declare(strict_types=1);

namespace Bitrix\Vote\Integration\Im;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\DB\MysqlCommonConnection;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Messenger\Internals\BrokerManager;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Vote\Attach;
use Bitrix\Vote\AttachTable;
use Bitrix\Vote\Attachment\ImMessageConnector;
use Bitrix\Vote\Config\Feature\PollsLifecycleFlag;
use Bitrix\Vote\Model\ImPollOperationTable;
use Bitrix\Vote\Model\ImPollStateTable;
use Bitrix\Vote\Service\AttachedVoteFrontendFormatService;
use Bitrix\Vote\Integration\Pull\VoteChangesSender;

final class PollStateService
{
	public const ERROR_LOCK_BUSY = 762749;
	/** Nine pauses of at most 5, 10, ..., 160 ms and then 250 ms: about 1 s in the worst case. */
	private const IDENTITY_ATTEMPTS = 10;

	/** @var array<int, true> */
	private static array $locks = [];

	/** @var array<int, bool> */
	private static array $ballotOwners = [];
	private static array $ballotFlagValues = [];

	private static int $transactionDepth = 0;

	private static array $ballotContexts = [];
	private static array $preparedBallots = [];
	private static array $ballotRowLocks = [];
	private static array $legacyBallots = [];
	private static array $preparingBallots = [];
	private static array $ballotDeferredEffects = [];
	private static array $rowTransactionStack = [];

	private static int $workerTasks = 0;
	private static array $workerFeatureManagers = [];
	private static bool $workerWakePending = false;
	private static bool $workerResetPending = false;

	/** @var array<int, true> Polls whose current lock has read the flag anew. */
	private static array $flagReadAnew = [];

	private static bool $stateWritten = false;

	/**
	 * Runs the action under the poll lock. A re-entry within the process runs the action without taking it again.
	 *
	 * Call it outside of a transaction of the caller: inside one, the real COMMIT runs after the poll lock is
	 * released, so neither the serialization nor the IS_USED_LOCK check of MySQL before 5.7.5 protects the writes.
	 *
	 * @throws SystemException ERROR_LOCK_BUSY The lock is not acquired in time.
	 */
	public static function withLock(int $voteId, callable $action): mixed
	{
		if (isset(self::$locks[$voteId]))
		{
			return $action();
		}
		if ($voteId <= 0)
		{
			throw new SystemException('Invalid poll ID');
		}

		return self::onMaster(static function () use ($voteId, $action): mixed {
			$connection = Application::getConnection();
			$lockName = self::getLockName($voteId);
			self::prepareAutocloseQueueFor($voteId);
			if (!$connection->lock($lockName, 5))
			{
				throw new SystemException('The poll stop is locked', self::ERROR_LOCK_BUSY);
			}
			self::$locks[$voteId] = true;
			try
			{
				return $action();
			}
			finally
			{
				unset(self::$locks[$voteId], self::$flagReadAnew[$voteId]);
				$connection->unlock($lockName);
				self::flushWorkerWakeup();
			}
		});
	}

	public static function isLocked(int $voteId): bool
	{
		return isset(self::$locks[$voteId]);
	}

	/** @internal A delivery must not inherit a managed transaction or poll/voter owner from its caller. */
	public static function assertDeliveryBoundary(): void
	{
		if (self::$locks !== [] || self::$rowTransactionStack !== [] || self::$transactionDepth > 0
			|| self::$ballotOwners !== [])
		{
			throw new SystemException('Poll delivery requires an unlocked boundary');
		}
	}

	/** @internal Whether the exception reports a poll lock that is busy or no longer owned. */
	public static function isLockBusy(\Throwable $exception): bool
	{
		return $exception instanceof SystemException && $exception->getCode() === self::ERROR_LOCK_BUSY;
	}

	/**
	 * Checks before a commit that the connection still owns every poll lock of the process. MySQL before 5.7.5
	 * releases the named lock of a session when the session asks for another one, and code of other modules
	 * may ask for one under the poll lock. Advisory locks of a PostgreSQL session never release each other.
	 *
	 * @internal
	 * @throws SystemException ERROR_LOCK_BUSY The lock is lost.
	 */
	public static function assertLocksOwned(): void
	{
		$connection = Application::getConnection();
		if (self::$locks === [] || !$connection instanceof MysqlCommonConnection)
		{
			return;
		}
		$helper = $connection->getSqlHelper();
		foreach (array_keys(self::$locks) as $voteId)
		{
			$row = self::onMaster(static fn() => $connection->query(
				"SELECT IS_USED_LOCK('" . $helper->forSql(self::getMysqlLockName($voteId)) . "') AS OWNER_ID,"
				. ' CONNECTION_ID() AS CONNECTION_ID',
			)->fetch());
			if ($row['OWNER_ID'] === null || (string)$row['OWNER_ID'] !== (string)$row['CONNECTION_ID'])
			{
				throw new SystemException('The poll stop is locked', self::ERROR_LOCK_BUSY);
			}
		}
	}

	/**
	 * The poll lock name as Bitrix\Main\DB\MysqlCommonConnection::getLockName() passes it to GET_LOCK.
	 *
	 * @internal
	 */
	public static function getMysqlLockName(int $voteId): string
	{
		return md5(\CMain::GetServerUniqID()) . md5(self::getLockName($voteId));
	}

	/**
	 * Builds the broker of the autoclose queue before a named lock of the poll or its voter is taken: the storage
	 * of the main messenger asks for a named lock of its own when it is built in the process, and MySQL before 5.7.5
	 * would release the lock of the poll then. A failure here is reported by the scheduling itself.
	 *
	 * @internal Called only where a task may be scheduled under the lock.
	 */
	public static function prepareAutocloseQueue(): void
	{
		try
		{
			ServiceLocator::getInstance()->get(BrokerManager::class)->getBroker(
				Autoclose\PollAutocloseService::QUEUE_ID,
			);
		}
		catch (\Throwable)
		{
			// The scheduling under the lock builds the broker again and reports its failure.
		}
	}

	/**
	 * Under the lock, the deadline of the poll is scheduled again only when the flag is on, its deadline waits, and
	 * the poll has no state yet or is switched into on; any other hit builds no broker. The state is read only for
	 * a waiting deadline, unless the caller has read it.
	 */
	private static function prepareAutocloseQueueFor(int $voteId, ?array $state = null, bool $stateRead = false): void
	{
		if (!self::isEnabled() || ($stateRead && $state !== null && $state['PROTOCOL_ENABLED'] === 'Y'))
		{
			return;
		}
		$poll = self::onMaster(static fn(): array|false => \Bitrix\Vote\VoteTable::getByPrimary($voteId, [
			'select' => ['DEADLINE', 'DEADLINE_STOPPED_AT'],
		])->fetch());
		if (!$poll || !$poll['DEADLINE'] instanceof DateTime || $poll['DEADLINE_STOPPED_AT'] !== null)
		{
			return;
		}
		$state = $stateRead ? $state : self::readState($voteId);
		if ($state === null || $state['PROTOCOL_ENABLED'] !== 'Y')
		{
			self::prepareAutocloseQueue();
		}
	}

	private static function getLockName(int $voteId): string
	{
		return 'vote_stop_transition_' . $voteId;
	}

	public static function isEnrolled(int $voteId): bool
	{
		return self::onMaster(static fn(): bool => ImPollStateTable::getByPrimary($voteId)->fetch() !== false);
	}

	/** @internal The protocol state of the poll as the master has it, read without locks. */
	public static function readState(int $voteId): ?array
	{
		return self::onMaster(static fn(): ?array => ImPollStateTable::getByPrimary($voteId)->fetch() ?: null);
	}

	public static function isImVote(int $voteId): bool
	{
		return self::onMaster(static fn(): bool => AttachTable::getList([
			'select' => ['ID'],
			'filter' => [
				'=OBJECT_ID' => $voteId,
				'=MODULE_ID' => 'im',
				'=ENTITY_TYPE' => ImMessageConnector::className(),
				'>ENTITY_ID' => 0,
			],
			'limit' => 1,
		])->fetch() !== false);
	}

	public static function getImAttach(int $voteId): ?Attach
	{
		$row = self::getImAttachRow($voteId);

		return $row ? new Attach((int)$row['ID']) : null;
	}

	public static function getImMessageId(int $voteId): ?int
	{
		$row = self::getImAttachRow($voteId);

		return $row ? (int)$row['ENTITY_ID'] : null;
	}

	private static function getImAttachRow(int $voteId): array|false
	{
		return self::onMaster(static fn() => AttachTable::getList([
			'select' => ['ID', 'ENTITY_ID'],
			'filter' => [
				'=OBJECT_ID' => $voteId, '=VOTE.ID' => $voteId,
				'=MODULE_ID' => 'im', '=ENTITY_TYPE' => ImMessageConnector::className(), '>ENTITY_ID' => 0,
			],
			'limit' => 1,
		])->fetch());
	}

	public static function isBallotWrite(int $voteId): bool
	{
		return array_key_exists($voteId, self::$ballotOwners);
	}

	public static function isBallotProtocolEnabled(int $voteId): bool
	{
		return self::$ballotOwners[$voteId] ?? false;
	}

	public static function isLegacyBallot(int $voteId): bool
	{
		return isset(self::$legacyBallots[$voteId]);
	}

	private static function ballotSnapshot(Result $result, Attach $attach, int $userId): Result
	{
		$attachId = (int)$attach->getAttachId();
		try
		{
			$snapshot = (new AttachedVoteFrontendFormatService())->format(self::readAttach($attachId), $userId);
			$fresh = self::readAttach($attachId);
		}
		catch (SystemException $exception)
		{
			if (AttachTable::getByPrimary($attachId, ['select' => ['ID']])->fetch())
			{
				throw $exception;
			}

			// A poll deleted meanwhile has no card: the ballot outcome is returned as it is.
			return $result->setData($result->getData() + ['snapshot' => []]);
		}
		$result->setData($result->getData() + ['attach' => $fresh, 'snapshot' => $snapshot]);
		$errors = [];
		foreach ($result->getErrors() as $error)
		{
			$errors[] = in_array(
				$error->getCode(),
				['VOTE_FINISHED', 'POLL_CYCLE_CONFLICT', 'POLL_LIFECYCLE_DISABLED'],
				true,
			)
				? new Error($error->getMessage(), $error->getCode(), ['attach' => $snapshot]) : $error;
		}
		$result->getErrorCollection()->clear();
		$result->addErrors($errors);

		return $result;
	}

	/** @internal The nested Vote entry joins the owner without writing or committing a second ballot. */
	public static function stageBallot(
		\Bitrix\Vote\Vote $vote,
		array $data,
		array $params,
		\Bitrix\Vote\User $user,
	): Result
	{
		$voteId = (int)$vote->getId();
		$context = self::$ballotContexts[$voteId] ?? null;
		if ($context === null || $context['userId'] !== (int)$user->getId()
			|| $context['connection'] !== Application::getConnection() || isset(self::$preparedBallots[$voteId])
			|| isset(self::$preparingBallots[$voteId]))
		{
			return self::error('POLL_WRITE_FAILED');
		}
		// The legacy ballot is refused by the core where it was before: after the checks of the ballot service.
		$inactive = empty($params['refreshState']) ? $vote['LAMP'] === 'red' : $vote['LAMP'] !== 'green';
		if (!self::$ballotOwners[$voteId] && $inactive)
		{
			throw new \Bitrix\Main\AccessDeniedException(Loc::getMessage('VOTE_IS_NOT_ACTIVE'));
		}
		self::$preparingBallots[$voteId] = true;
		try
		{
			// Only a permitted ballot adds the voter row, before onBeforeVoting gets its ID.
			$prepared = $vote->prepareBallot($data, $params, $user, static fn(): array => self::resolveVoterIdentity(
				$voteId,
				$user,
				$context['repeatOnDeadlock'] && self::$transactionDepth === 0 && self::$rowTransactionStack === [],
			));
			self::$preparedBallots[$voteId] = $prepared;
		}
		finally
		{
			unset(self::$preparingBallots[$voteId]);
		}

		return (new Result())->addErrors($prepared->getErrors());
	}

	/**
	 * Adds the voter row of a permitted ballot. Concurrent INSERT ... SELECT MAX(COOKIE_ID) of new voters deadlock on
	 * the gap of the cookie index on MySQL. A lifecycle ballot without a transaction around it adds the row in a short
	 * transaction of its own under the row of the poll, before the callbacks: the new voters of one poll add their
	 * rows in turn. A deadlock with a writer of another poll has rolled back only this transaction, and it is
	 * repeated with an exponential pause and jitter. A known voter takes no lock.
	 */
	private static function resolveVoterIdentity(int $voteId, \Bitrix\Vote\User $user, bool $ownStatement): array
	{
		$found = $user->findVoterIdentity();
		if ($found !== null)
		{
			return $found;
		}
		if (!$ownStatement)
		{
			return $user->addVoterIdentity();
		}
		$connection = Application::getConnection();
		for ($attempt = 1; ; $attempt++)
		{
			try
			{
				return self::transaction(static function () use ($connection, $voteId, $user): array {
					$connection->query('SELECT ID FROM b_vote WHERE ID = ' . $voteId . ' FOR UPDATE')->fetch();

					return $user->addVoterIdentity();
				});
			}
			catch (\Bitrix\Main\DB\SqlQueryException $exception)
			{
				if ($attempt >= self::IDENTITY_ATTEMPTS
					|| !str_starts_with((string)$exception->getDatabaseMessage(), '(1213)'))
				{
					throw $exception;
				}
				usleep(random_int(1000, min(250_000, 5000 * 2 ** ($attempt - 1))));
			}
		}
	}

	/** @internal Recall uses the same transaction, cycle check and voter lock as voting. */
	public static function stageRecall(
		\Bitrix\Vote\Vote $vote,
		\Bitrix\Vote\User $user,
		?callable $beforeDelete,
	): Result
	{
		$voteId = (int)$vote->getId();
		$context = self::$ballotContexts[$voteId] ?? null;
		if ($context === null || $context['userId'] !== (int)$user->getId()
			|| $context['connection'] !== Application::getConnection() || isset(self::$preparedBallots[$voteId])
			|| isset(self::$preparingBallots[$voteId]))
		{
			return self::error('POLL_WRITE_FAILED');
		}
		$prepared = $vote->prepareRecall($user, $beforeDelete);
		self::$preparedBallots[$voteId] = $prepared;

		return (new Result())->addErrors($prepared->getErrors());
	}

	public static function writeBallot(
		Attach $attach,
		int $userId,
		?int $expectedCycleVersion,
		callable $write,
		string $actionUuid = '',
	): Result
	{
		$voteId = (int)$attach->getVoteId();
		if (self::isBallotWrite($voteId))
		{
			$context = self::$ballotContexts[$voteId] ?? null;

			return $context !== null && $context['userId'] === $userId
				&& $context['connection'] === Application::getConnection()
				? $write($attach) : self::error('POLL_WRITE_FAILED');
		}
		if ($expectedCycleVersion !== null && $expectedCycleVersion < 0)
		{
			return self::error('POLL_OPERATION_INVALID');
		}

		return self::onMaster(static function () use (
			$attach, $userId, $expectedCycleVersion, $write, $actionUuid, $voteId,
		): Result {
			$connection = Application::getConnection();
			$user = \Bitrix\Vote\User::loadFromId($userId);
			$entryState = ImPollStateTable::getByPrimary($voteId)->fetch() ?: null;
			$entryCycle = $expectedCycleVersion ?? (int)($entryState['CYCLE_VERSION'] ?? 0);
			if ($entryState === null && !self::isEnabled() && $expectedCycleVersion === null)
			{
				self::$ballotOwners[$voteId] = false;
				self::$legacyBallots[$voteId] = true;
				try
				{
					$result = $write(self::rereadAttach((int)$attach->getAttachId(), $attach, false));
				}
				finally
				{
					unset(
						self::$ballotOwners[$voteId],
						self::$legacyBallots[$voteId],
						self::$ballotFlagValues[$voteId],
					);
					self::flushWorkerWakeup();
				}
				self::ballotSnapshot($result, $attach, $userId);
				if ($result->isSuccess() && isset($result->getData()['attach']))
				{
					try
					{
						(new VoteChangesSender())->prepareVotingForUser(
							$result->getData()['attach'],
							$actionUuid,
							$userId,
							null,
						)();
					}
					catch (\Throwable)
					{
						// Delivery does not change the committed legacy result.
					}
				}

				return $result;
			}
			self::prepareAutocloseQueueFor($voteId, $entryState, true);
			if (!$user->lock($voteId))
			{
				return self::busyError();
			}
			self::$ballotOwners[$voteId] = self::isEnabled();
			$result = null;
			$committed = false;
			try
			{
				$state = $entryState;
				$enabled = self::readFlag($voteId, $state);
				if (
					($state === null && $enabled)
					|| ($state !== null && ($state['PROTOCOL_ENABLED'] === 'Y') !== $enabled)
				)
				{
					[$beforeSync, $state] = self::ballotTransaction($voteId, static function () use ($voteId): array {
						$before = self::readCurrentBallotState($voteId);

						return [$before, self::synchronizeMode($voteId)];
					});
					if ($expectedCycleVersion === null && $state !== null
						&& (($beforeSync === null && (int)$state['CYCLE_VERSION'] === 0)
							|| ($beforeSync !== null && (int)$beforeSync['CYCLE_VERSION'] === $entryCycle
								&& (int)$state['CYCLE_VERSION'] === $entryCycle + 1)))
					{
						$entryCycle = (int)$state['CYCLE_VERSION'];
					}
				}
				self::$ballotOwners[$voteId] = $state !== null && $state['PROTOCOL_ENABLED'] === 'Y';
				$fresh = self::rereadAttach((int)$attach->getAttachId(), $attach, false);
				$refusal = self::checkBallotState($fresh, $state, $entryCycle, $expectedCycleVersion);
				if ($refusal !== null)
				{
					return $result = $refusal;
				}
				// The lifecycle ballot keeps the withLock precondition: no transaction of the caller is open.
				self::$ballotContexts[$voteId] = [
					'userId' => $userId, 'connection' => $connection,
					'repeatOnDeadlock' => self::$ballotOwners[$voteId],
				];
				$result = $write($fresh);
				$prepared = self::$preparedBallots[$voteId] ?? null;
				if (!$result->isSuccess() || $prepared === null)
				{
					return $result = $result->isSuccess() ? self::error('POLL_WRITE_FAILED') : $result;
				}
				if (!$user->ownsLock($voteId))
				{
					if (!$user->lock($voteId))
					{
						return $result = self::busyError();
					}
					$result = $prepared->vote->revalidatePreparedBallot($prepared);
					if (!$result->isSuccess())
					{
						return $result;
					}
				}
				for ($attempt = 0; $attempt < 3; $attempt++)
				{
					$prepared->eventResult = null;
					$prepared->pollCounterWritten = false;
					try
					{
						$result = self::ballotTransaction($voteId, static function () use (
							$prepared, $voteId, $entryCycle, $expectedCycleVersion, $attach, $user, &$state,
						): Result {
							if (!$prepared->vote->writePreparedPollCounter($prepared))
							{
								return $result = self::error('POLL_WRITE_FAILED');
							}
							$state = self::synchronizeMode($voteId);
							$fresh = self::readAttach((int)$attach->getAttachId());
							$refusal = self::checkBallotState($fresh, $state, $entryCycle, $expectedCycleVersion);
							if ($refusal !== null)
							{
								return $result = $refusal;
							}
							$result = $prepared->vote->persistPreparedBallot($prepared);
							if ($result->isSuccess() && $state !== null)
							{
								$state = self::advance($voteId, false);
							}
							if (!$user->ownsLock($voteId))
							{
								throw new SystemException('The voter lock is lost', self::ERROR_LOCK_BUSY);
							}

							return $result;
						}, false);

						break;
					}
					catch (\Bitrix\Main\DB\SqlQueryException $exception)
					{
						if ($attempt === 2 || !preg_match(
							'/\b(?:1213|1205|40P01|40001|55P03)\b|deadlock detected|Deadlock found'
							. '|Lock wait timeout exceeded|canceling statement due to lock timeout'
							. '|could not serialize access/i',
							$exception->getDatabaseMessage(),
						))
						{
							throw $exception;
						}
						usleep(random_int(1000, 10000));
					}
				}
				if (!$result->isSuccess())
				{
					\Bitrix\Vote\Vote::clearCacheById($voteId);

					return $result;
				}
				$committed = true;
			}
			catch (\Throwable $exception)
			{
				if (!self::$ballotOwners[$voteId] && !self::isLockBusy($exception))
				{
					throw $exception;
				}
				if (self::isLockBusy($exception))
				{
					return $result = self::busyError();
				}

				return $result = self::error('POLL_WRITE_FAILED');
			}
			finally
			{
				unset(self::$ballotOwners[$voteId], self::$ballotContexts[$voteId], self::$preparedBallots[$voteId],
					self::$ballotFlagValues[$voteId]);
				$user->unlock($voteId);
				self::flushWorkerWakeup();
				if (!$committed && $result instanceof Result)
				{
					self::ballotSnapshot($result, $attach, $userId);
				}
			}
			try
			{
				if (self::isEnabled())
				{
					$prepared->vote->afterCommitBallot($prepared);
				}
				else
				{
					// Legacy off keeps effect timing inside a caller-owned outer transaction.
					$prepared->vote->publishBallotEffects($prepared);
				}
			}
			catch (\Throwable)
			{
				// A failed external effect cannot turn a durable ballot into a refusal.
			}
			$result->setData($result->getData() + ['snapshot' => []]);
			try
			{
				// A committed ballot is formatted as a new read, with versions read before its card data.
				$snapshot = (new AttachedVoteFrontendFormatService())->format(
					self::readAttach((int)$attach->getAttachId()),
					$userId,
				);
				$fresh = self::readAttach((int)$attach->getAttachId());
				$data = $result->getData();
				$data['attach'] = $fresh;
				$data['snapshot'] = $snapshot;
				$result->setData($data);
				try
				{
					(new VoteChangesSender())->prepareVotingForUser($fresh, $actionUuid, $userId, [
						'CYCLE_VERSION' => $snapshot['cycleVersion'] ?? 0,
						'STATE_VERSION' => $snapshot['stateVersion'] ?? 0,
						'PROTOCOL_ENABLED' => ($snapshot['lifecycleEnabled'] ?? false) ? 'Y' : 'N',
					])();
				}
				catch (\Throwable)
				{
					// External delivery cannot roll back a committed ballot.
				}
			}
			catch (\Throwable)
			{
				// A concurrent delete or external delivery failure cannot undo a committed ballot.
			}

			return $result;
		});
	}

	private static function checkBallotState(Attach $attach, ?array $state, int $cycle, ?int $expected): ?Result
	{
		$enabled = $state !== null && $state['PROTOCOL_ENABLED'] === 'Y';
		if ($enabled && ($attach->isFinished() || $attach['LAMP'] !== 'green'
			|| ($attach['DEADLINE'] instanceof DateTime && $attach['DEADLINE']->getTimestamp() <= time())))
		{
			return self::error('VOTE_FINISHED');
		}
		if ($state !== null && (($state['PROTOCOL_ENABLED'] === 'Y') !== self::isEnabled()
			|| $cycle !== (int)$state['CYCLE_VERSION']))
		{
			return self::error('POLL_CYCLE_CONFLICT');
		}
		if ($state === null && $expected !== null)
		{
			return self::error('POLL_LIFECYCLE_DISABLED');
		}

		return null;
	}

	private static function ballotTransaction(int $voteId, callable $action, bool $lockRow = true): mixed
	{
		$connection = Application::getConnection();
		self::$ballotDeferredEffects[$voteId] = [];
		try
		{
			self::$rowTransactionStack[] = ['voteId' => $voteId, 'connection' => $connection];
			try
			{
				$result = self::transaction(static function () use ($voteId, $action, $lockRow, $connection): mixed {
					if ($lockRow)
					{
						$connection->query('SELECT ID FROM b_vote WHERE ID = ' . $voteId . ' FOR UPDATE')->fetch();
					}
					self::$ballotRowLocks[$voteId] = true;
					try
					{
						return $action();
					}
					finally
					{
						unset(self::$ballotRowLocks[$voteId]);
					}
				});
			}
			finally
			{
				array_pop(self::$rowTransactionStack);
				self::flushWorkerWakeup();
			}
			if (!($result instanceof Result) || $result->isSuccess())
			{
				$parent = self::$rowTransactionStack === []
					? null
					: self::$rowTransactionStack[array_key_last(self::$rowTransactionStack)];
				if ($parent !== null && $parent['connection'] === $connection)
				{
					self::$ballotDeferredEffects[$parent['voteId']] = array_merge(
						self::$ballotDeferredEffects[$parent['voteId']], self::$ballotDeferredEffects[$voteId],
					);
				}
				else
				{
					$firstFailure = null;
					foreach (self::$ballotDeferredEffects[$voteId] as $effect)
					{
						try
						{
							$effect['callback']();
						}
						catch (\Throwable $exception)
						{
							if ($effect['propagateFailure'])
							{
								$firstFailure ??= $exception;
							}
						}
					}
					if ($firstFailure !== null)
					{
						throw $firstFailure;
					}
				}
			}

			return $result;
		}
		finally
		{
			unset(self::$ballotDeferredEffects[$voteId]);
		}
	}

	/**
	 * The poll is busy with another write: nothing is written, and the client may repeat the ballot.
	 */
	private static function busyError(): Result
	{
		Loc::loadMessages(__DIR__ . '/../../vote.php');

		return (new Result())->addError(new Error((string)Loc::getMessage('VOTE_IS_OCCUPIED'), self::ERROR_LOCK_BUSY));
	}

	public static function error(string $code, ?Attach $attach = null, ?array $state = null): Result
	{
		Loc::loadMessages(__FILE__);
		if ($code === 'VOTE_FINISHED')
		{
			Loc::loadMessages(__DIR__ . '/../../Service/AttachedVoteBallotService.php');
			$message = Loc::getMessage('VOTE_ERROR_FINISHED');
		}
		else
		{
			$message = Loc::getMessage('VOTE_IM_LIFECYCLE_' . $code);
		}

		$customData = null;
		if ($attach !== null)
		{
			$userId = (int)\Bitrix\Vote\User::getCurrent()->getId();
			$format = new AttachedVoteFrontendFormatService();
			// Under the poll lock the attachment and the state are the ones the lock has read.
			$customData = [
				'attach' => self::isLocked((int)$attach->getVoteId())
					? $format->formatLocked($attach, $userId, $state)
					: $format->format($attach, $userId),
			];
		}

		return (new Result())->addError(new Error($message ?? $code, $code, $customData));
	}

	/**
	 * The value of the flag the process has read: a read of a card or an entry check needs no newer one.
	 */
	public static function isEnabled(): bool
	{
		$owner = array_key_last(self::$ballotOwners);
		if ($owner !== null && array_key_exists($owner, self::$ballotFlagValues))
		{
			return self::$ballotFlagValues[$owner];
		}
		if (self::$workerTasks > 0)
		{
			self::$workerFeatureManagers[self::$workerTasks] ??= self::newFeatureManager();

			return self::$workerFeatureManagers[self::$workerTasks]->isEnabled(PollsLifecycleFlag::class);
		}

		return Feature::isEnabled(PollsLifecycleFlag::class);
	}

	/** @internal A worker mutex must never replace the MySQL 5.6 voter lock. */
	public static function deferWorkerWakeup(bool $resetProgress = false): bool
	{
		if (self::$ballotOwners !== [] || self::$locks !== [] || self::$transactionDepth > 0)
		{
			self::$workerWakePending = true;
			self::$workerResetPending = self::$workerResetPending || $resetProgress;

			return true;
		}
		if (self::$rowTransactionStack === [])
		{
			return false;
		}
		$owner = self::$rowTransactionStack[array_key_last(self::$rowTransactionStack)];
		self::afterRowCommit(
			$owner['voteId'],
			static fn() => PollLifecycleDeliveryAgent::registerAfterCommit($resetProgress),
		);

		return true;
	}

	private static function flushWorkerWakeup(): void
	{
		if (!self::$workerWakePending || self::$ballotOwners !== [] || self::$locks !== []
			|| self::$transactionDepth > 0 || self::$rowTransactionStack !== [])
		{
			return;
		}
		$resetProgress = self::$workerResetPending;
		self::$workerWakePending = false;
		self::$workerResetPending = false;
		PollLifecycleDeliveryAgent::registerAfterCommit($resetProgress);
	}

	/**
	 * Reads the flag anew: the process keeps the flag values it has read, and a worker process may live long.
	 *
	 * @internal
	 */
	public static function isEnabledAnew(): bool
	{
		$manager = self::newFeatureManager();
		if (self::$workerTasks > 0)
		{
			self::$workerFeatureManagers[self::$workerTasks] = $manager;
		}

		$enabled = $manager->isEnabled(PollsLifecycleFlag::class);
		$owner = array_key_last(self::$ballotOwners);
		if ($owner !== null)
		{
			self::$ballotFlagValues[$owner] = $enabled;
		}

		return $enabled;
	}

	public static function invalidateWorkerFlag(): void
	{
		self::$ballotFlagValues = [];
		foreach (self::$workerFeatureManagers as $task => $_)
		{
			self::$workerFeatureManagers[$task] = null;
		}
	}

	private static function newFeatureManager(): \Bitrix\Main\Config\Feature\FeatureManager
	{
		return new \Bitrix\Main\Config\Feature\FeatureManager(
			\Bitrix\Main\DI\ServiceLocator::getInstance()->get(\Bitrix\Main\Config\Feature\Factory::class),
			(new \Bitrix\Main\Diag\LoggerFactory())->createById('main.config.feature'),
		);
	}

	/**
	 * Runs a task of a worker: the first synchronization of the mode under each poll lock taken within reads
	 * the flag anew.
	 *
	 * @internal
	 */
	public static function runWorkerTask(callable $task): mixed
	{
		self::$workerTasks++;
		self::$workerFeatureManagers[self::$workerTasks] = null;
		try
		{
			return $task();
		}
		finally
		{
			unset(self::$workerFeatureManagers[self::$workerTasks]);
			self::$workerTasks--;
		}
	}

	/**
	 * Whether the process has written a poll state. Its later reads of the states go to the master then, so the
	 * data read with the versions is to come from there as well.
	 *
	 * @internal
	 */
	public static function isStateWritten(): bool
	{
		return self::$stateWritten;
	}

	/**
	 * The flag for the mode of the poll under its lock. The value the process has read is enough while it agrees
	 * with the mode: before a switch it is read anew, so a value read before another process has switched
	 * the mode never switches it back. A task of a worker reads it anew once per lock.
	 */
	private static function readFlag(int $voteId, ?array $state): bool
	{
		$enabled = self::isEnabled();
		$workerTask = self::$workerTasks > 0 && !isset(self::$flagReadAnew[$voteId]);
		if ($workerTask || ($state !== null && ($state['PROTOCOL_ENABLED'] === 'Y') !== $enabled))
		{
			$enabled = self::isEnabledAnew();
			self::$flagReadAnew[$voteId] = true;
		}

		return $enabled;
	}

	public static function synchronizeMode(int $voteId): ?array
	{
		if (isset(self::$ballotRowLocks[$voteId]))
		{
			return self::synchronizeModeUnderLock($voteId);
		}
		$synchronize = static fn() => self::ballotTransaction(
			$voteId, static fn() => self::synchronizeModeUnderLock($voteId),
		);

		if (self::isEnabled() || self::isLocked($voteId))
		{
			return self::withLock($voteId, $synchronize);
		}
		// With the flag off, the row of the poll alone orders the barrier: a card read, a delivery or a task in off
		// never waits for the poll lock and never fails on it.
		try
		{
			return self::onMaster($synchronize);
		}
		finally
		{
			// A task of a worker reads the flag anew once per barrier, as once per poll lock.
			unset(self::$flagReadAnew[$voteId]);
		}
	}

	private static function readCurrentBallotState(int $voteId): ?array
	{
		$connection = Application::getConnection();
		if (!isset(self::$preparedBallots[$voteId]) && self::readFlag($voteId, null) && self::isImVote($voteId))
		{
			// Insert first: locking a missing key takes a gap lock shared by unrelated new polls.
			$fields = ['VOTE_ID' => $voteId, 'CYCLE_VERSION' => 0, 'STATE_VERSION' => 0, 'PROTOCOL_ENABLED' => 'Y'];
			$helper = $connection->getSqlHelper();
			[$columns, $values] = $helper->prepareInsert(ImPollStateTable::getTableName(), $fields);
			$connection->queryExecute($helper->getInsertIgnore(
				ImPollStateTable::getTableName(), ' (' . $columns . ')', ' VALUES (' . $values . ')',
			));
			if ($connection->getAffectedRowsCount() > 0)
			{
				self::$stateWritten = true;
				self::rescheduleDeadline($voteId, 0);
			}
		}
		$query = ImPollStateTable::query()->setSelect(['*'])->where('VOTE_ID', $voteId);

		return $connection->query($query->getQuery() . ' FOR UPDATE')->fetch() ?: null;
	}

	private static function synchronizeModeUnderLock(int $voteId): ?array
	{
		$state = self::readCurrentBallotState($voteId);
		$enabled = self::readFlag($voteId, $state);
		if ($state === null)
		{
			return null;
		}
		if (($state['PROTOCOL_ENABLED'] === 'Y') !== $enabled)
		{
			if (isset(self::$preparedBallots[$voteId]))
			{
				return $state;
			}

			if ($enabled)
			{
				self::rescheduleDeadline($voteId, (int)$state['CYCLE_VERSION'] + 1);
			}
			self::cancelPending($voteId);
			self::$stateWritten = true;
			self::assertSuccess(ImPollStateTable::update($voteId, [
				'PROTOCOL_ENABLED' => $enabled ? 'Y' : 'N',
				'CYCLE_VERSION' => (int)$state['CYCLE_VERSION'] + 1,
				'STATE_VERSION' => (int)$state['STATE_VERSION'] + 1,
			]));

			$query = ImPollStateTable::query()->setSelect(['*'])->where('VOTE_ID', $voteId);

			return Application::getConnection()->query($query->getQuery() . ' FOR UPDATE')->fetch();
		}

		return $state;
	}

	private static function rescheduleDeadline(int $voteId, int $cycleVersion): void
	{
		$poll = \Bitrix\Vote\VoteTable::getByPrimary($voteId)->fetch();
		if (!$poll || !$poll['DEADLINE'] instanceof DateTime || $poll['DEADLINE_STOPPED_AT'] !== null
			|| $poll['DATE_END']->getTimestamp() !== $poll['DEADLINE']->getTimestamp())
		{
			return;
		}
		$messageId = self::getImMessageId($voteId);
		if ($messageId !== null)
		{
			self::assertSuccess((new Autoclose\PollAutocloseService())->scheduleWithCycle(
				$voteId, $messageId, $poll['DEADLINE'], $cycleVersion,
			));
		}
	}

	public static function advance(int $voteId, bool $transition): array
	{
		self::requireLock($voteId);
		$query = ImPollStateTable::query()->setSelect(['*'])->where('VOTE_ID', $voteId);
		$state = Application::getConnection()->query($query->getQuery() . ' FOR UPDATE')->fetch();
		if (!$state)
		{
			throw new SystemException('The poll is not enrolled');
		}
		if ($transition)
		{
			self::cancelPending($voteId);
		}
		$fields = [
			'CYCLE_VERSION' => (int)$state['CYCLE_VERSION'] + (int)$transition,
			'STATE_VERSION' => (int)$state['STATE_VERSION'] + 1,
		];
		self::$stateWritten = true;
		self::assertSuccess(ImPollStateTable::update($voteId, $fields));

		return array_merge($state, $fields);
	}

	/** @internal Reuses the row owner when a transition or deletion re-enters the same poll. */
	public static function isRowLocked(int $voteId): bool
	{
		return isset(self::$ballotRowLocks[$voteId]);
	}

	/** @internal A short b_vote-first transaction; never introduces a named lock by itself. */
	public static function withRowTransaction(int $voteId, callable $action, bool $rollbackOnFalse = false): mixed
	{
		if (self::isRowLocked($voteId))
		{
			return $action();
		}
		$failed = false;
		$result = self::onMaster(static function () use ($voteId, $action, $rollbackOnFalse, &$failed): mixed {
			return self::ballotTransaction($voteId,
			static function () use ($action, $rollbackOnFalse, &$failed): mixed {
				$result = $action();
				if ($rollbackOnFalse && $result === false)
				{
					$failed = true;

					return (new Result())->addError(new Error('The poll write was refused'));
				}

				return $result;
			},
			);
		});

		return $failed ? false : $result;
	}

	/** @internal Serializes lifecycle transitions with each other and with the ballot row owner. */
	public static function withTransition(int $voteId, callable $action): mixed
	{
		if (self::isRowLocked($voteId))
		{
			return $action();
		}

		$write = static fn() => self::withRowTransaction($voteId, $action);

		return self::isEnabled() ? self::withLock($voteId, $write) : $write();
	}

	/** @internal Defers irreversible deletion effects until the current row owner succeeds. */
	public static function afterRowCommit(int $voteId, callable $effect, bool $propagateFailure = false): void
	{
		if (self::isRowLocked($voteId))
		{
			self::$ballotDeferredEffects[$voteId][] = ['callback' => $effect, 'propagateFailure' => $propagateFailure];

			return;
		}
		$effect();
	}

	public static function mutate(int $voteId, callable $action, bool $transition = false): mixed
	{
		return self::onMaster(static function () use ($voteId, $action, $transition): mixed {
			if (self::isRowLocked($voteId))
			{
				$state = self::synchronizeMode($voteId);
				$result = $action();
				if ($state !== null && $result !== false && !($result instanceof Result && !$result->isSuccess()))
				{
					self::advance($voteId, $transition);
				}

				return $result;
			}
			if (!self::isImVote($voteId))
			{
				return $action();
			}
			if (!self::isEnabled())
			{
				if (!self::isEnrolled($voteId))
				{
					return $action();
				}

				return self::transaction(static function () use ($voteId, $action, $transition): mixed {
					$result = $action();
					if ($result === false || ($result instanceof Result && !$result->isSuccess()))
					{
						return $result;
					}
					// The natural legacy UPDATE has acquired b_vote before the protocol state.
					self::$ballotRowLocks[$voteId] = true;
					try
					{
						if (self::synchronizeMode($voteId) !== null)
						{
							self::advance($voteId, $transition);
						}
					}
					finally
					{
						unset(self::$ballotRowLocks[$voteId]);
					}

					return $result;
				});
			}

			return self::withTransition($voteId, static function () use ($voteId, $action, $transition): mixed {
				$state = self::synchronizeMode($voteId);
				$result = $action();
				if ($state !== null && $result !== false && !($result instanceof Result && !$result->isSuccess()))
				{
					self::advance($voteId, $transition);
				}

				return $result;
			});
		});
	}

	/**
	 * The outermost transaction commits only while the poll locks are owned, otherwise it is rolled back.
	 *
	 * @throws SystemException ERROR_LOCK_BUSY A poll lock is lost.
	 */
	public static function transaction(callable $action): mixed
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		self::$transactionDepth++;
		try
		{
			$result = $action();
		}
		catch (\Throwable $exception)
		{
			self::$transactionDepth--;
			self::rollback($exception);
			self::flushWorkerWakeup();

			throw $exception;
		}
		self::$transactionDepth--;
		if ($result instanceof Result && !$result->isSuccess())
		{
			self::rollback();
		}
		elseif (self::$transactionDepth === 0)
		{
			self::commit();
		}
		else
		{
			$connection->commitTransaction();
		}

		self::flushWorkerWakeup();

		return $result;
	}

	/**
	 * Commits a transaction opened under the poll lock, or rolls it back when the lock is lost.
	 *
	 * @internal
	 * @throws SystemException ERROR_LOCK_BUSY A poll lock is lost.
	 */
	public static function commit(): void
	{
		try
		{
			self::assertLocksOwned();
		}
		catch (\Throwable $exception)
		{
			self::rollback($exception);

			throw $exception;
		}
		Application::getConnection()->commitTransaction();
	}

	public static function freshAttach(int $attachId, ?Attach $prototype = null): Attach
	{
		return self::rereadAttach($attachId, $prototype, true);
	}

	/**
	 * Rereads the attachment and its poll without their process caches and without the poll lock, for a card read.
	 *
	 * @internal
	 */
	public static function readAttach(int $attachId): Attach
	{
		return self::rereadAttach($attachId, null, false);
	}

	/**
	 * Rereads the attachments and their polls like readAttach, with one query for all of them.
	 *
	 * @internal
	 * @param Attach[] $attaches
	 * @return Attach[] by the attachment ID; an attachment no longer found is reread alone, as readAttach does
	 */
	public static function readAttaches(array $attaches): array
	{
		$voteIds = [];
		foreach ($attaches as $attach)
		{
			$attachId = (int)$attach->getAttachId();
			$voteIds[$attachId] = (int)$attach->getVoteId();
			unset(Attach::$storage[$attachId]);
			\Bitrix\Vote\Vote::clearCacheById($voteIds[$attachId]);
		}
		if (empty($voteIds))
		{
			return [];
		}
		// The query fills the process storages of the attachments and polls the constructors read below.
		Attach::getData(['ID' => array_keys($voteIds)]);
		$fresh = [];
		foreach ($voteIds as $attachId => $voteId)
		{
			if (empty(Attach::$storage[$attachId]))
			{
				$fresh[$attachId] = self::readAttach($attachId);

				continue;
			}
			$fresh[$attachId] = new Attach($attachId);
			$fresh[$attachId]->setVote(new \Bitrix\Vote\Vote($voteId));
		}

		return $fresh;
	}

	private static function rereadAttach(int $attachId, ?Attach $prototype, bool $locked): Attach
	{
		$rows = AttachTable::getList(['filter' => ['=ID' => $attachId], 'limit' => 1])->fetch();
		if (!$rows)
		{
			throw new SystemException('Poll attachment not found');
		}
		if ($locked)
		{
			self::requireLock((int)$rows['OBJECT_ID']);
		}
		unset(Attach::$storage[$attachId]);
		\Bitrix\Vote\Vote::clearCacheById((int)$rows['OBJECT_ID']);
		$attach = $prototype === null ? new Attach($attachId) : $prototype->copyForPollWrite();
		$attach->setVote(new \Bitrix\Vote\Vote((int)$rows['OBJECT_ID']));

		return $attach;
	}

	/** @internal Called in the legacy delete transaction after its natural b_vote DELETE. */
	public static function deleteStateAfterLegacyDelete(int $voteId): void
	{
		self::onMaster(static function () use ($voteId): void {
			if (\Bitrix\Vote\VoteTable::getByPrimary($voteId, ['select' => ['ID']])->fetch())
			{
				throw new SystemException('The poll row must be deleted before its legacy state');
			}
			$wasOwned = self::isRowLocked($voteId);
			self::$ballotRowLocks[$voteId] = true;
			try
			{
				self::deleteState($voteId);
			}
			finally
			{
				if (!$wasOwned)
				{
					unset(self::$ballotRowLocks[$voteId]);
				}
			}
		});
	}

	public static function deleteState(int $voteId): void
	{
		self::requireLock($voteId);
		$query = ImPollStateTable::query()->setSelect(['VOTE_ID'])->where('VOTE_ID', $voteId);
		Application::getConnection()->query($query->getQuery() . ' FOR UPDATE')->fetch();
		$query = ImPollOperationTable::query()->setSelect(['VOTE_ID', 'OPERATION_ID'])->where('VOTE_ID', $voteId);
		$operations = Application::getConnection()->query($query->getQuery() . ' FOR UPDATE');
		while ($operation = $operations->fetch())
		{
			self::assertSuccess(ImPollOperationTable::delete($operation));
		}
		self::$stateWritten = true;
		self::assertSuccess(ImPollStateTable::delete($voteId));
	}

	public static function assertSuccess(Result $result): void
	{
		if (!$result->isSuccess())
		{
			throw new SystemException(implode('; ', $result->getErrorMessages()));
		}
	}

	private static function cancelPending(int $voteId): void
	{
		$query = ImPollOperationTable::query()->setSelect(['VOTE_ID', 'OPERATION_ID'])
			->where('VOTE_ID', $voteId)
			->whereIn('DELIVERY_STATUS', [
				ImPollOperationTable::DELIVERY_PENDING,
				ImPollOperationTable::DELIVERY_CLAIMED,
			])
		;
		$operations = Application::getConnection()->query($query->getQuery() . ' FOR UPDATE');
		while ($operation = $operations->fetch())
		{
			self::assertSuccess(ImPollOperationTable::update($operation, [
				'DELIVERY_STATUS' => ImPollOperationTable::DELIVERY_CANCELLED,
				'NEXT_ATTEMPT' => null,
				'CLAIM_TOKEN' => null,
				'CLAIM_UNTIL' => null,
			]));
		}
	}

	private static function requireLock(int $voteId): void
	{
		if (!self::isLocked($voteId) && !isset(self::$ballotRowLocks[$voteId]))
		{
			throw new SystemException('The poll lock is required');
		}
	}

	/** @internal Runs a bounded agent read on the same master connection as poll writes. */
	public static function onMaster(callable $action): mixed
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $action();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private static function rollback(?\Throwable $cause = null): void
	{
		try
		{
			Application::getConnection()->rollbackTransaction();
		}
		catch (\Bitrix\Main\DB\SqlQueryException $exception)
		{
			if (!$cause instanceof \Bitrix\Main\DB\SqlQueryException
				|| !preg_match('/\b(?:1213|1205)\b/', $cause->getDatabaseMessage())
				|| !preg_match('/\b1305\b.*SAVEPOINT.*does not exist/is', $exception->getDatabaseMessage()))
			{
				throw $exception;
			}
		}
		catch (TransactionException $exception)
		{
			// MySQL has already rolled back the savepoint before reporting a nested rollback.
			if ($exception->getMessage() !== 'Nested rollbacks are unsupported.')
			{
				throw $exception;
			}
		}
	}
}
