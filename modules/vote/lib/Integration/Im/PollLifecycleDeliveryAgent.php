<?php

declare(strict_types=1);

namespace Bitrix\Vote\Integration\Im;

use Bitrix\Main\Application;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Type\Callback;
use Bitrix\Vote\Model\ImPollOperationTable;
use Bitrix\Vote\Model\ImPollStateTable;
use Bitrix\Vote\Model\PollLifecycleAgentTable;

class PollLifecycleDeliveryAgent
{
	protected const BATCH_SIZE = 50;
	private const MUTEX = 'vote_lifecycle_agent';
	private readonly PollLifecycleDeliveryService $delivery;

	public function __construct(?PollLifecycleDeliveryService $delivery = null)
	{
		$this->delivery = $delivery ?? new PollLifecycleDeliveryService();
	}

	public static function run(): string
	{
		return (new self())->processBatch();
	}

	/** One-time updater bootstrap; its ID is distinct from the persistent worker. */
	public static function setup(): string
	{
		self::ensure();

		return '';
	}

	/** Configuration ensure: a new generation restarts both passes and fences the batch in progress. */
	public static function ensure(): void
	{
		self::register(true);
	}

	private static function register(bool $resetProgress): void
	{
		if (PollStateService::deferWorkerWakeup($resetProgress))
		{
			return;
		}
		self::withMutex(static function () use ($resetProgress): void {
			$metadata = PollLifecycleAgentTable::ensureInitialized();
			$id = null;
			$agents = Application::getConnection()->query(
				"SELECT ID, NAME FROM b_agent WHERE MODULE_ID = 'vote' ORDER BY ID FOR UPDATE",
			);
			while ($agent = $agents->fetch())
			{
				if (Callback::tryFromJson($agent['NAME'])?->getCallback() !== [self::class, 'run'])
				{
					continue;
				}
				if ($id === null)
				{
					$id = (int)$agent['ID'];
					if (!\CAgent::Update($id, ['NAME' => self::callback(), 'ACTIVE' => 'Y']))
					{
						throw new SystemException('Cannot activate the poll lifecycle worker');
					}
				}
				else
				{
					\CAgent::Delete((int)$agent['ID']);
				}
			}
			if ($id === null)
			{
				$id = (int)\CAgent::Add([
					'NAME' => self::callback(), 'MODULE_ID' => 'vote', 'IS_PERIOD' => 'N',
					'AGENT_INTERVAL' => 60, 'ACTIVE' => 'Y', 'SORT' => 100,
				]);
				if ($id <= 0)
				{
					throw new SystemException('Cannot register the poll lifecycle worker');
				}
			}
			if (!$resetProgress && (int)$metadata['AGENT_ID'] === $id)
			{
				return;
			}
			if (!PollLifecycleAgentTable::compareAndSwap((int)$metadata['GENERATION'], $resetProgress ? [
				'GENERATION' => (int)$metadata['GENERATION'] + 1,
				'MODE_CURSOR' => 0,
				'DELIVERY_CURSOR' => null,
				'AGENT_ID' => $id,
			] : ['AGENT_ID' => $id]))
			{
				throw new SystemException('The lifecycle worker generation changed during ensure');
			}
		});
	}

	/**
	 * Ordinary wakeup after a committed pending operation keeps the generation and both cursors: otherwise
	 * a stream of new operations restarts the pass, and a healthy tail starves behind a failing head.
	 */
	public static function wakeAfterCommit(): void
	{
		self::registerAfterCommit(false);
	}

	/**
	 * A committed operation remains applied even when its wakeup cannot be persisted.
	 *
	 * @internal
	 */
	public static function registerAfterCommit(bool $resetProgress): void
	{
		try
		{
			self::register($resetProgress);
		}
		catch (\Throwable $exception)
		{
			try
			{
				\CAgent::AddAgent(new Callback([self::class, 'setup']), 'vote', 'N', 60);
			}
			catch (\Throwable)
			{
				// The durable pending operation is recovered by the next successful ensure.
			}
			try
			{
				Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			}
			catch (\Throwable)
			{
				// Logging cannot change an already committed operation outcome.
			}
		}
	}

	public function processBatch(): string
	{
		return PollStateService::runWorkerTask(fn(): string => PollStateService::onMaster(function (): string {
			$metadata = self::withMutex(static fn(): array => PollLifecycleAgentTable::ensureInitialized());
			$generation = (int)$metadata['GENERATION'];
			$modeCursor = (int)$metadata['MODE_CURSOR'];
			$enabled = PollStateService::isEnabledAnew();
			$modeBudget = min(25, static::BATCH_SIZE);
			$rows = $this->getModeQuery($enabled, $modeCursor)->setLimit($modeBudget)->exec()->fetchAll();
			foreach ($rows as $row)
			{
				$modeCursor = (int)$row['VOTE_ID'];
				try
				{
					PollStateService::synchronizeMode($modeCursor);
				}
				catch (\Throwable)
				{
					// Advance past an unavailable poll before retrying it on the next pass.
				}
			}
			if (count($rows) < $modeBudget)
			{
				$modeCursor = 0;
			}
			$pendingQuery = $this->getPendingQuery()->setOrder(['VOTE_ID' => 'ASC', 'OPERATION_ID' => 'ASC']);
			$cursor = self::decodeCursor($metadata['DELIVERY_CURSOR']);
			if ($cursor !== null)
			{
				$pendingQuery->where(Query::filter()->logic('or')->where('VOTE_ID', '>', $cursor[0])
					->where(Query::filter()->where('VOTE_ID', $cursor[0])->where('OPERATION_ID', '>', $cursor[1])));
			}
			$deliveryBudget = static::BATCH_SIZE - count($rows);
			$pending = $deliveryBudget > 0 ? $pendingQuery->setLimit($deliveryBudget)->exec()->fetchAll() : [];
			$deliveryCursor = $metadata['DELIVERY_CURSOR'];
			foreach ($pending as $row)
			{
				$deliveryCursor = (int)$row['VOTE_ID'] . ':' . $row['OPERATION_ID'];
				try
				{
					$this->delivery->deliver((int)$row['VOTE_ID'], $row['OPERATION_ID']);
				}
				catch (\Throwable)
				{
					// A failed retry write must not pin the cursor to the same operation.
				}
			}
			if (count($pending) < $deliveryBudget)
			{
				$deliveryCursor = null;
			}
			self::withMutex(static function () use ($generation, $modeCursor, $deliveryCursor): void {
				if (!PollLifecycleAgentTable::compareAndSwap($generation, [
					'MODE_CURSOR' => $modeCursor, 'DELIVERY_CURSOR' => $deliveryCursor,
				]))
				{
					return;
				}
				$metadata = PollLifecycleAgentTable::ensureInitialized();
				if (!PollStateService::isEnabledAnew() && !static::hasWork()
					&& (int)$metadata['GENERATION'] === $generation)
				{
					$id = (int)$metadata['AGENT_ID'];
					if ($id > 0)
					{
						\CAgent::Delete($id);
					}
					// A worker recreated by a later wakeup starts both passes from the beginning.
					PollLifecycleAgentTable::compareAndSwap($generation, [
						'AGENT_ID' => null, 'MODE_CURSOR' => 0, 'DELIVERY_CURSOR' => null,
					]);
				}
			});

			return self::callback();
		}));
	}

	private static function callback(): string
	{
		return (new Callback([self::class, 'run']))->toJson();
	}

	private static function decodeCursor(?string $cursor): ?array
	{
		if ($cursor === null || !preg_match('/^([1-9][0-9]*):(.+)$/D', $cursor, $matches))
		{
			return null;
		}

		return [(int)$matches[1], $matches[2]];
	}

	protected static function hasWork(): bool
	{
		$connection = Application::getConnection();

		return
			$connection->query(
				"SELECT VOTE_ID FROM b_vote_im_state WHERE PROTOCOL_ENABLED = 'Y' LIMIT 1 FOR UPDATE",
			)->fetch() !== false
			|| $connection->query(
				"SELECT VOTE_ID FROM b_vote_im_operation WHERE DELIVERY_STATUS IN ('pending','claimed')"
				. " LIMIT 1 FOR UPDATE",
			)->fetch() !== false;
	}

	private static function withMutex(callable $action): mixed
	{
		return PollStateService::onMaster(static function () use ($action): mixed {
			$connection = Application::getConnection();
			if (!$connection->lock(self::MUTEX, 5))
			{
				throw new SystemException('The poll lifecycle worker is busy');
			}
			try
			{
				return $action();
			}
			finally
			{
				$connection->unlock(self::MUTEX);
			}
		});
	}

	protected function getPendingQuery(): Query
	{
		return ImPollOperationTable::query()
			->setSelect(['VOTE_ID', 'OPERATION_ID'])
			->where(Query::filter()->logic('or')
				->where(Query::filter()->where('DELIVERY_STATUS', ImPollOperationTable::DELIVERY_PENDING)
					->where(Query::filter()->logic('or')->whereNull('NEXT_ATTEMPT')
						->where('NEXT_ATTEMPT', '<=', new DateTime())))
				->where(Query::filter()->where('DELIVERY_STATUS', ImPollOperationTable::DELIVERY_CLAIMED)
					->where(Query::filter()->logic('or')->whereNull('CLAIM_TOKEN')->whereNull('CLAIM_UNTIL')
						->where('CLAIM_UNTIL', '<=', new DateTime()))),
			)
			->setOrder(['VOTE_ID' => 'ASC', 'OPERATION_ID' => 'ASC'])
			->setLimit(static::BATCH_SIZE)
		;
	}

	protected function getModeQuery(bool $enabled, int $lastVoteId): Query
	{
		return ImPollStateTable::query()->setSelect(['VOTE_ID'])
			->where('PROTOCOL_ENABLED', $enabled ? 'N' : 'Y')->where('VOTE_ID', '>', $lastVoteId)
			->setOrder(['VOTE_ID' => 'ASC'])->setLimit(static::BATCH_SIZE)
		;
	}
}
