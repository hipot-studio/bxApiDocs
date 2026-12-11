<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Access\Duplicate\DuplicateSearchAvailability;
use Bitrix\Crm\V2\Internal\Access\Duplicate\SearchAccess;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunPhase;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunIterationState;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\CleanupState;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunStatus;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\SearchRule;
use Bitrix\Crm\V2\Internal\Integration\Im\RunCompletionNotifier;
use Bitrix\Crm\V2\Internal\Integration\Pull\RunNotifier;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\ExclusionRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchBucketRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchGroupRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchKeyRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchRunRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchRunRepositoryInterface;
use Bitrix\Crm\V2\Internal\Service\Duplicate\AutoMergeGroups;
use Bitrix\Crm\V2\Internal\Service\Duplicate\Notification\RunFinishedNotifier;
use Bitrix\Crm\V2\Internal\Service\Duplicate\Notification\RunFinishedNotifiers;
use Bitrix\Crm\V2\Internal\Service\Duplicate\Selection\ItemSelectorFactory;
use Bitrix\Crm\V2\Internal\Service\Duplicate\Selection\SelectionSnapshot;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;

/**
 * One pass of one run. `runPass()` takes the next waiting or deferred run, advances it by one
 * portion of whichever phase it is in, and returns. A portion is bounded by both an item count and
 * a time budget: the cost of one record depends on the number of rule fields and is predictable
 * only by time, and the agent scheduler is shared with every other module, so a long pass delays
 * everyone else's agents.
 *
 * The named per-run lock ({@see RunLock::buildPassLockName()}) closes the one race the status
 * column alone cannot: two overlapping calls both reading the same waiting run before either has
 * written anything back. A pass that neither finishes nor gets deferred returns the run to
 * `Waiting` so the next call can resume it — `SearchRunRepository::takeNextForProcessing()` looks
 * at `Waiting`, `Deferred` and `Stopping` only.
 */
final class SearchRunner
{
	private const LOGGER_ID = 'DuplicateSearch';
	private const PASS_LOCK_TIMEOUT = 5;
	private const MAX_VALUE_LENGTH = 1000;

	/**
	 * Same values and the same reasoning as the repeat-sale queue executor
	 * ({@see \Bitrix\Crm\RepeatSale\Queue\Executor}): a run that has not touched its UPDATED_AT in
	 * an hour is considered stalled, and it gets three attempts to resume before it is failed.
	 * A shorter timeout would reclaim a live but slow pass.
	 */
	private const STALLED_TIMEOUT = 3600;
	private const MAX_RETRY_COUNT = 3;

	/**
	 * A deferred run (permissions lost) and a stalled pass (hung or crashed) used to share
	 * RETRY_COUNT under one three-attempt budget at a 60-second agent period — about three
	 * minutes total, which a routine permissions hiccup regularly outlasts and a search that had
	 * been running for hours would then lose. The two are different failures — an external
	 * condition versus a repeating internal one — and are budgeted separately now: a deferral is
	 * cut off by elapsed wall-clock time, continuous from the moment access was first lost, not by
	 * a count of retries. Twenty-four hours, not the full thirty-day result retention, because a
	 * deferred run still holds the personal data of its keys — the value as entered on the record
	 * for an `exact` condition, normalized for the other three — and those may not outlive
	 * {@see \Bitrix\Crm\Agent\Duplicate\Search\SearchKeyCleanerAgent::KEY_TTL} (two days).
	 */
	private const DEFERRED_TIMEOUT = 86400;

	/** A generic, short code for a pass that threw — as opposed to `STALLED`, which the retry interceptor writes on its own branch. */
	private const ERROR_CODE_PASS_FAILED = 'PASS_FAILED';

	/**
	 * Re-measured after Б2/С2 closed the two flaws the original 100 was derived under.
	 *
	 * С2: a deadline check now runs after every bucket, not only after every bucketPortion-sized
	 * batch (buildGroups()), so the worst case that must fit is a single maxBucketSize bucket
	 * running past the deadline — not bucketPortion of them. The old formula's dominant factor,
	 * `bucketPortion * comparisons`, no longer applies; the bound is just `comparisons` now.
	 *
	 * Б2: `IX_B_CRM_DUP_SEARCH_KEY_1 (RUN_ID, ENTITY_ID)` makes the candidate reads
	 * (`SearchKeyRepository::getValuesByEntities()`, `SearchGroupRepository::findGroupIds()`,
	 * `ExclusionRepository::findExcluded()`) index-backed. Measured together against a run
	 * holding 1M key rows: low single-digit milliseconds even at cap=300 (e.g. ~8.6ms total at
	 * cap=300 vs. ~4.6s of comparisons) — negligible next to comparisons, so they still don't need
	 * their own term, but for the opposite reason the original estimate assumed (index, not slack).
	 *
	 */
	private const MAX_BUCKET_SIZE = 200;

	public function __construct(
		private readonly int $passItemLimit = 5000,
		private readonly int $portionSize = 500,
		private readonly int $passTimeBudget = 25,
		private readonly int $bucketPortion = 50,
		private readonly int $bucketPassLimit = PHP_INT_MAX,
		private readonly int $maxBucketSize = self::MAX_BUCKET_SIZE,
		private readonly GroupBuilder $groupBuilder = new GroupBuilder(),
		private readonly SearchAccess $access = new SearchAccess(),
		private readonly DuplicateSearchAvailability $availability = new DuplicateSearchAvailability(),
		private readonly RunFinishedNotifier $notifier = new RunNotifier(),
		private readonly RunFinishedNotifier $personalNotifier = new RunCompletionNotifier(),
		private readonly SearchRunRepositoryInterface $runs = new SearchRunRepository(),
		private readonly SearchKeyRepository $keys = new SearchKeyRepository(),
		private readonly SearchGroupRepository $groups = new SearchGroupRepository(),
		private readonly FieldCatalog $fields = new FieldCatalog(),
		private readonly ItemSelectorFactory $selectors = new ItemSelectorFactory(),
		private readonly ItemCounter $counter = new ItemCounter(),
		private readonly RunLock $lock = new RunLock(),
		private readonly SearchBucketStorage|SearchBucketStorageInterface $bucketStorage = new SearchBucketStorage(),
		private readonly SearchBucketRepository $buckets = new SearchBucketRepository(),
		private readonly ExclusionRepository $exclusions = new ExclusionRepository(),
		private readonly AutoMergeGroups $autoMergeGroups = new AutoMergeGroups(),
		private readonly SearchStorageSchemaInterface $schema = new SearchStorageSchema(),
		private readonly ?Connection $connection = null,
		private readonly SearchValueReader $valueReader = new SearchValueReader(),
		private readonly EntityProgress $entityProgress = new EntityProgress(),
	)
	{
	}

	/** @return bool whether a run was found to work on; the agent uses this to pick its next period. */
	public function runPass(): bool
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $this->runPassFromMaster();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function runPassFromMaster(): bool
	{
		$this->reclaimStalledRun();

		$candidate = $this->runs->takeNextForProcessing();
		if ($candidate === null)
		{
			return false;
		}

		if ($candidate['PHASE'] === RunPhase::Preparing->value
			&& $candidate['STATUS'] === RunStatus::Waiting->value
		)
		{
			$oldRuns = $this->runs->finishedRunIdsByUserAndType(
				(int)$candidate['USER_ID'],
				(int)$candidate['ENTITY_TYPE_ID'],
			);
			if ($oldRuns !== [])
			{
				$this->bucketStorage->cleanupPage((int)$oldRuns[0], 'replacement', 0, true);
				$this->runs->touchPreparation((int)$candidate['ID']);
			}
		}

		$runId = (int)$candidate['ID'];
		$connection = $this->connection ?? Application::getConnection();
		$lockName = $this->lock->buildPassLockName($runId);

		if (!$connection->lock($lockName, self::PASS_LOCK_TIMEOUT))
		{
			// Another call is already advancing this very run; the queue as a whole is not empty.
			return true;
		}

		$phase = null;
		$phaseStartedAt = null;
		$passDeadline = microtime(true) + $this->passTimeBudget;

		try
		{
			// Re-read under the lock: a call that waited on it may have queued behind a pass that
			// already finished this very run. Acting on the pre-lock snapshot would resurrect a
			// Done/Failed run to Running and send a second completion notification (С1).
			$run = $this->getByIdFromMaster($runId);
			if ($run === null || !RunStatus::from((string)$run['STATUS'])->isActive())
			{
				return true;
			}
			$this->requireStorage($run);

			if (!$this->guardInitiator($run))
			{
				return true;
			}
			$this->requireStorage($run);
			if ($this->stopIfRequested($run))
			{
				return true;
			}

			if (!$this->availability->isEnabled())
			{
				$this->requireStorage($run);
				$this->finishRun($runId, RunStatus::Stopped);

				return true;
			}

			if (!$this->guardAccess($run))
			{
				$this->requireStorage($run);

				return true;
			}

			$this->requireStorage($run);
			$this->runs->startIfActive($runId);
			$run = $this->getByIdFromMaster($runId);
			if ($run === null || $run['STATUS'] !== RunStatus::Running->value)
			{
				return true;
			}
			$this->requireStorage($run);

			if ($run['ERROR_CODE'] !== null)
			{
				// STATUS and ERROR_CODE have separate owners (С5): changeStatus() never touches
				// ERROR_CODE, so a fresh attempt explicitly retires the previous attempt's failure
				// breadcrumb here. A run that has actually reached Failed never comes back through
				// this line — Failed is not an active status, so the guard above already returned.
				$this->requireStorage($run);
				$this->runs->updateFields($runId, ['ERROR_CODE' => null]);
			}

			$snapshot = new SelectionSnapshot(
				(int)$run['ENTITY_TYPE_ID'],
				(string)$run['GRID_ID'],
				$this->unpackFilter((string)$run['FILTER']),
			);

			$phase = RunPhase::from((string)$run['PHASE']);
			$phaseStartedAt = microtime(true);
			$iteration = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);

			if ($iteration->stage === RunIterationState::STAGE_RESETTING)
			{
				while (microtime(true) < $passDeadline)
				{
					$run = $this->runs->getById($runId);
					if ($run === null)
					{
						break;
					}

					$this->requireStorage($run);
					if ($this->stopIfRequested($run) || !$this->mayContinuePass($run) || !$this->guardAccess($run))
					{
						break;
					}

					$this->requireStorage($run);
					$run = $this->bucketStorage->restartIterationPage($runId);
					$iteration = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
					if ($iteration->stage !== RunIterationState::STAGE_RESETTING)
					{
						break;
					}
				}
			}
			elseif ($iteration->stage === RunIterationState::STAGE_PROGRESS_INIT)
			{
				while (microtime(true) < $passDeadline)
				{
					$run = $this->runs->getById($runId);
					if ($run === null)
					{
						break;
					}

					$this->requireStorage($run);
					if ($this->stopIfRequested($run) || !$this->mayContinuePass($run) || !$this->guardAccess($run))
					{
						break;
					}

					$this->requireStorage($run);
					$run = $this->entityProgress->initializePage($run);
					$iteration = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
					if ($iteration->stage !== RunIterationState::STAGE_PROGRESS_INIT)
					{
						break;
					}
				}
			}
			elseif ($phase === RunPhase::Preparing)
			{
				$this->runs->updateFields($runId, ['PHASE' => RunPhase::Counting->value]);
			}
			elseif ($phase === RunPhase::Counting)
			{
				$this->countItems($run, $snapshot);
			}
			elseif ($phase === RunPhase::Keys || $phase === RunPhase::Groups)
			{
				$rule = SearchRule::fromJson((string)$run['RULE']);
				if ($phase === RunPhase::Groups)
				{
					$readyForGroups = false;
					while (microtime(true) < $passDeadline && !$readyForGroups)
					{
						$this->requireStorage($run);
						if ($this->stopIfRequested($run))
						{
							break;
						}

						$verification = $this->ensureBucketPage($run);
						$run = $verification['run'];
						$readyForGroups = $verification['readyForGroups'];
					}

					if ($readyForGroups && microtime(true) < $passDeadline)
					{
						$this->requireStorage($run);
						if (!$this->stopIfRequested($run))
						{
							$this->buildGroups($run, $rule, $passDeadline);
						}
					}
				}
				elseif ($run['BUCKET_STATE'] !== 'ready')
				{
					while (microtime(true) < $passDeadline && $run['BUCKET_STATE'] !== 'ready')
					{
						$this->requireStorage($run);
						if ($this->stopIfRequested($run))
						{
							break;
						}

						$verification = $this->ensureBucketPage($run);
						$run = $verification['run'];
					}

					if (
						$run['BUCKET_STATE'] === 'ready'
						&& $run['PHASE'] === $phase->value
						&& $this->mayContinuePass($run)
						&& microtime(true) < $passDeadline
					)
					{
						$this->requireStorage($run);
						$this->collectKeys($run, $snapshot, $rule, $passDeadline);
					}
				}
				else
				{
					if (microtime(true) < $passDeadline)
					{
						$this->requireStorage($run);
						$this->collectKeys($run, $snapshot, $rule, $passDeadline);
					}
				}
			}
			elseif ($phase === RunPhase::AutoMerge)
			{
				$this->mergeGroups($run, $passDeadline);
			}

			$this->requireStorage($run);
			$this->logPhase($runId, $phase, $this->phaseStatus($runId, $phase), $phaseStartedAt);

			// A pass that neither finished nor got deferred goes back to Waiting so the next
			// call can resume it.
			$current = $this->runs->getById($runId);
			if ($current !== null && $current['STATUS'] === RunStatus::Running->value)
			{
				$this->requireStorage($current);
				$this->runs->deferIfRunning($runId);
			}
		}
		catch (SearchRunnerStorageUnavailableException)
		{
			return true;
		}
		catch (\Throwable $exception)
		{
			try
			{
				$currentRun = $this->runs->getById($runId);
				if ($currentRun === null || !$this->storageAvailable($currentRun))
				{
					return true;
				}
			}
			catch (\Throwable $availabilityFailure)
			{
				$this->logPassFailure($runId, $availabilityFailure);
			}

			if ($phase !== null && $phaseStartedAt !== null)
			{
				$this->logPhase($runId, $phase, 'error', $phaseStartedAt);
			}
			// Covers the whole locked section (С1), not only the phase work below the guards: an
			// unknown STATUS value RunStatus::from() rejects, or a transient failure inside
			// guardInitiator()/guardAccess(), used to escape uncaught.
			//
			// The retry budget is spent here rather than left to the stalled-run interceptor. That
			// interceptor exists for a pass that died without saying so — killed process, lost
			// connection — and it can only notice by waiting out STALLED_TIMEOUT. A throw is the
			// opposite case: the failure is known this instant, and parking the run for an hour to
			// rediscover it cost the user three hours of a type they could neither use nor restart
			// (findActiveByUserAndType() keeps answering RUN_ALREADY_ACTIVE all the while).
			//
			// Back to Waiting rather than pinned to Running: the run has to be reachable by
			// takeNextForProcessing() for the retry to happen at all. The queue does hand a
			// repeatedly failing run out first — Waiting is ordered by CREATED_AT, which never
			// changes — but now it leaves after MAX_RETRY_COUNT passes instead of sitting there,
			// so the most it can hold up the queue is that many agent periods.
			$this->logPassFailure($runId, $exception);
			try
			{
				$run = $this->runs->getById($runId);
				if ($run === null || !$this->mayRecoverFailure($run))
				{
					return true;
				}

				$diagnostics = SearchRunDiagnostics::current();
				$operationStartedAt = $diagnostics ? hrtime(true) : 0;
				$run = $this->bucketStorage->recoverLocked($runId, $exception);
				$diagnostics?->recordBucketStorage('recoverAfterFailure', $operationStartedAt);
				if (!$this->mayRecoverFailure($run))
				{
					return true;
				}

				$targetRetry = (int)$run['RETRY_COUNT'] + 1;
				$saved = $this->saveRetryTarget($runId, $run, $targetRetry, self::ERROR_CODE_PASS_FAILED);
				if ($saved !== null && $saved['STATUS'] === RunStatus::Failed->value)
				{
					$this->notifyFinished($runId);
				}
			}
			catch (\Throwable $recoveryFailure)
			{
				$this->logPassFailure($runId, $recoveryFailure);
			}
		}
		finally
		{
			$connection->unlock($lockName);
		}

		return true;
	}

	private function countItems(array $run, SelectionSnapshot $snapshot): void
	{
		$total = $this->counter->count($snapshot, (int)$run['USER_ID']);
		$this->requireStorage($run);
		$this->runs->finishCounting(
			(int)$run['ID'],
			$total,
		);
	}

	private function countCurrentSelection(array $run): int
	{
		$snapshot = new SelectionSnapshot(
			(int)$run['ENTITY_TYPE_ID'],
			(string)$run['GRID_ID'],
			$this->unpackFilter((string)$run['FILTER']),
		);

		return $this->counter->count($snapshot, (int)$run['USER_ID']);
	}

	/** @return array{run: array, readyForGroups: bool} */
	private function ensureBucketPage(array $run): array
	{
		$this->requireStorage($run);

		$diagnostics = SearchRunDiagnostics::current();
		if ($diagnostics === null)
		{
			return $this->bucketStorage->ensureVerifiedPage($run);
		}

		$operation = in_array((string)$run['BUCKET_STATE'], ['pending', 'rebuilding'], true)
			? 'bucketRestore'
			: 'bucketVerify';

		return $diagnostics->scopedOperation(
			$operation,
			fn() => $this->bucketStorage->ensureVerifiedPage($run),
		);
	}

	private function phaseStatus(int $runId, RunPhase $phase): string
	{
		$run = $this->runs->getById($runId);
		if ($run === null)
		{
			return 'error';
		}

		if ($run['STATUS'] === RunStatus::Done->value || $run['STATUS'] === RunStatus::Stopped->value || $run['STATUS'] === RunStatus::Failed->value)
		{
			return 'success';
		}

		return $run['PHASE'] !== $phase->value ? 'success' : 'in_progress';
	}

	private function logPhase(int $runId, RunPhase $phase, string $status, float $startedAt): void
	{
		$finishedAt = microtime(true);
		Container::getInstance()->getLogger(self::LOGGER_ID)->info(
			'EVENT-01 duplicate search phase',
			[
				'event' => 'EVENT-01',
				'runId' => $runId,
				'phase' => $phase->value,
				'startedAt' => self::formatTimestamp($startedAt),
				'finishedAt' => self::formatTimestamp($finishedAt),
				'durationMs' => (int)round(($finishedAt - $startedAt) * 1000),
				'status' => $status,
			],
		);
	}

	private static function formatTimestamp(float $timestamp): string
	{
		$date = \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $timestamp));

		return $date === false ? '' : $date->format('Y-m-d\\TH:i:s.u\\Z');
	}

	private function collectKeys(array $run, SelectionSnapshot $snapshot, SearchRule $rule, float $deadline): void
	{
		if (\CCrmOwnerType::isUseDynamicTypeBasedApproach($snapshot->entityTypeId)
			|| in_array($snapshot->entityTypeId, [\CCrmOwnerType::Deal, \CCrmOwnerType::Quote], true)
		)
		{
			$this->collectBoundedKeys($run, $snapshot, $rule, $deadline);

			return;
		}

		$runId = (int)$run['ID'];
		$entityTypeId = $snapshot->entityTypeId;
		$selector = $this->selectors->create($entityTypeId, $this->fields->selectFor($entityTypeId, $rule));
		$cursorId = (int)$run['CURSOR_ID'];
		$startedAt = (int)$run['PROCESSED_ITEMS'];
		$processed = $startedAt;
		$diagnostics = SearchRunDiagnostics::current();

		while (microtime(true) < $deadline && $processed - $startedAt < $this->passItemLimit)
		{
			// A portion never reaches past the pass's own item budget: portionSize is an upper
			// bound per round-trip, not a promise that a whole portion is always affordable.
			$remaining = $this->passItemLimit - ($processed - $startedAt);
			$operationStartedAt = $diagnostics ? hrtime(true) : 0;
			$page = $selector->getPortion(
				$snapshot,
				(int)$run['USER_ID'],
				$cursorId,
				min($this->portionSize, $remaining),
			);
			$diagnostics?->record('getPortion', $operationStartedAt, count($page->ids));
			if ($page->isExhausted())
			{
				// Exhaustion is decided by the id page ($page->ids), not by how many of those ids
				// still resolved to an item — a batch delete of the whole page between the id
				// lookup and the item load on the legacy path must not look like the end of the
				// selection (Б3).
				$this->requireStorage($run);
				$operationStartedAt = $diagnostics ? hrtime(true) : 0;
				$run = $this->bucketStorage->savePortion($runId, [], $cursorId, $processed);
				$diagnostics?->recordBucketStorage('savePortion', $operationStartedAt);
				if ($this->mayContinuePass($run))
				{
					$pool = Application::getInstance()->getConnectionPool();
					$pool->useMasterOnly(true);
					try
					{
						$this->requireStorage($run);
						$this->entityProgress->initializePage($run);
					}
					finally
					{
						$pool->useMasterOnly(false);
					}
				}

				return;
			}

			$excludedIds = $this->exclusions->findExcluded($entityTypeId, $page->ids);
			$itemsToRead = array_diff_key($page->itemsById, $excludedIds);

			// Requisites are the one field family the catalog cannot read off the item itself. Asked
			// for the whole portion here, they cost a couple of reads instead of one per record.
			$operationStartedAt = $diagnostics ? hrtime(true) : 0;
			$this->fields->prefetchRequisites($rule, $itemsToRead);
			$diagnostics?->record('prefetchRequisites', $operationStartedAt, count($page->itemsById));

			$operationStartedAt = $diagnostics ? hrtime(true) : 0;
			$rows = [];
			foreach ($page->ids as $id)
			{
				$cursorId = $id;
				++$processed;
				if (isset($excludedIds[$id]))
				{
					continue;
				}

				$item = $page->itemsById[$id] ?? null;
				if ($item !== null)
				{
					foreach ($rule->getConditions() as $condition)
					{
						// FieldCatalog is the only place that knows what stands behind a rule field
						// identifier; here a value is just an original/normalized pair.
						foreach ($this->fields->valuesOf($item, $condition->fieldId, self::MAX_VALUE_LENGTH) as $pair)
						{
							if (
								mb_strlen($pair->original, 'UTF-8') > self::MAX_VALUE_LENGTH
								|| mb_strlen($pair->normalized, 'UTF-8') > self::MAX_VALUE_LENGTH
							)
							{
								continue;
							}

							$bucketingValue = $condition->strictness->valueToCompare($pair);
							foreach (BlockingKeyBuilder::build($bucketingValue, $condition->strictness) as $key)
							{
								$key = $pair->keyScope === '' ? $key : $pair->keyScope . "\0" . $key;

								$rows[] = [
									'FIELD_ID' => $condition->fieldId,
									'KEY_HASH' => BlockingKeyBuilder::fingerprint($key),
									'ENTITY_ID' => $item->getId(),
									'ORIGINAL_VALUE' => $pair->original,
									'NORMALIZED_VALUE' => $pair->normalized,
								];
							}
						}
					}
				}
				// $item === null: the record vanished between the id page and the item load. There
				// is nothing to key, but the cursor still advances past it (С2/Б3) — the id has
				// already been "seen" and must not be looked up again next portion.

				if (microtime(true) >= $deadline)
				{
					// Stop mid-portion instead of letting a whole up-to-portionSize page run
					// unchecked past the time budget (С2).
					break;
				}
			}

			$diagnostics?->record('buildKeys', $operationStartedAt, count($rows));
			$this->requireStorage($run);
			$operationStartedAt = $diagnostics ? hrtime(true) : 0;
			$run = $this->bucketStorage->savePortion($runId, $rows, $cursorId, $processed);
			$diagnostics?->recordBucketStorage('savePortion', $operationStartedAt, count($rows));
			$cursorId = (int)$run['CURSOR_ID'];
			$processed = (int)$run['PROCESSED_ITEMS'];
			if (!$this->mayContinuePass($run))
			{
				return;
			}
		}
	}

	private function buildScalarKeyRows(
		int $entityId,
		\Bitrix\Crm\V2\Internal\Entity\Duplicate\RuleCondition $condition,
		mixed $value,
	): array
	{
		$rows = [];
		foreach ($this->fields->pairFromScalar($value, self::MAX_VALUE_LENGTH) as $pair)
		{
			if (mb_strlen($pair->normalized, 'UTF-8') > self::MAX_VALUE_LENGTH)
			{
				continue;
			}
			foreach (BlockingKeyBuilder::build($condition->strictness->valueToCompare($pair), $condition->strictness) as $key)
			{
				$rows[] = [
					'FIELD_ID' => $condition->fieldId,
					'KEY_HASH' => BlockingKeyBuilder::fingerprint($key),
					'ENTITY_ID' => $entityId,
					'ORIGINAL_VALUE' => $pair->original,
					'NORMALIZED_VALUE' => $pair->normalized,
				];
			}
		}

		return $rows;
	}

	private function startCollectedGroups(array $run): void
	{
		$runId = (int)$run['ID'];
		$this->requireStorage($run);
		$run = $this->bucketStorage->savePortion($runId, [], (int)$run['CURSOR_ID'], (int)$run['PROCESSED_ITEMS']);
		if (!$this->mayContinuePass($run))
		{
			return;
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$this->requireStorage($run);
			$this->entityProgress->initializePage($run);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function collectBoundedKeys(array $run, SelectionSnapshot $snapshot, SearchRule $rule, float $deadline): void
	{
		$runId = (int)$run['ID'];
		$selector = $this->selectors->create($snapshot->entityTypeId, ['ID']);
		$conditions = $rule->getConditions();
		$startedAt = (int)$run['PROCESSED_ITEMS'];
		$cursor = explode(':', (string)$run['CURSOR_KEY']);
		$partialId = count($cursor) === 4 && $cursor[0] === 'keys' ? (int)$cursor[1] : 0;
		$fieldIndex = $partialId > 0 ? (int)$cursor[2] : 0;
		$offset = $partialId > 0 ? (int)$cursor[3] : 0;

		while (microtime(true) < $deadline && (int)$run['PROCESSED_ITEMS'] - $startedAt < $this->passItemLimit)
		{
			if ($partialId === 0)
			{
				$remaining = $this->passItemLimit - ((int)$run['PROCESSED_ITEMS'] - $startedAt);
				$page = $selector->getPortion(
					$snapshot, (int)$run['USER_ID'], (int)$run['CURSOR_ID'], min(64, $this->portionSize, $remaining),
				);
				if ($page->isExhausted())
				{
					$this->startCollectedGroups($run);

					return;
				}
				$excluded = $this->exclusions->findExcluded($snapshot->entityTypeId, $page->ids);
				$ids = array_values(array_diff($page->ids, array_keys($excluded)));
				$values = $this->valueReader->readBatch(
					$snapshot->entityTypeId, $ids, array_map(static fn($condition): string => $condition->fieldId, $conditions),
				);
				$rows = [];
				$completed = 0;
				$cursorId = (int)$run['CURSOR_ID'];
				foreach ($page->ids as $id)
				{
					if (!isset($excluded[$id]) && in_array(null, $values[$id] ?? [], true))
					{
						$partialId = $id;
						$fieldIndex = 0;
						$offset = 0;

						break;
					}
					if (!isset($excluded[$id]))
					{
						foreach ($conditions as $condition)
						{
							foreach ($values[$id][$condition->fieldId] ?? [] as $value)
							{
								array_push($rows, ...$this->buildScalarKeyRows($id, $condition, $value));
							}
						}
					}
					++$completed;
					$cursorId = $id;
					if (microtime(true) >= $deadline)
					{
						break;
					}
				}
				if ($completed > 0)
				{
					$this->requireStorage($run);
					$run = $this->bucketStorage->savePortion(
						$runId, $rows, $cursorId, (int)$run['PROCESSED_ITEMS'] + $completed,
					);
					if (!$this->mayContinuePass($run) || microtime(true) >= $deadline)
					{
						return;
					}
				}
				if ($partialId === 0)
				{
					continue;
				}
			}

			$this->requireStorage($run);
			$page = $selector->getPortion($snapshot, (int)$run['USER_ID'], (int)$run['CURSOR_ID'], 1);
			if ($page->isExhausted())
			{
				$this->startCollectedGroups($run);

				return;
			}
			$id = (int)$page->ids[0];
			if ($partialId !== $id)
			{
				$fieldIndex = 0;
				$offset = 0;
			}
			$partialId = $id;
			$excluded = $this->exclusions->findExcluded($snapshot->entityTypeId, [$id]);
			if (isset($excluded[$id]))
			{
				$fieldIndex = count($conditions);
			}
			while ($fieldIndex < count($conditions))
			{
				$condition = $conditions[$fieldIndex];
				$values = $this->valueReader->readPage($snapshot->entityTypeId, $id, $condition->fieldId, $offset);
				$rows = [];
				foreach ($values as $value)
				{
					array_push($rows, ...$this->buildScalarKeyRows($id, $condition, $value));
				}

				$offset += count($values);
				if (count($values) < $this->valueReader->pageSize)
				{
					++$fieldIndex;
					$offset = 0;
				}
				$complete = $fieldIndex >= count($conditions);
				$this->requireStorage($run);
				$run = $this->bucketStorage->savePortion(
					$runId,
					$rows,
					$complete ? $id : (int)$run['CURSOR_ID'],
					(int)$run['PROCESSED_ITEMS'] + ($complete ? 1 : 0),
					$complete ? '' : "keys:{$id}:{$fieldIndex}:{$offset}",
				);
				if (!$this->mayContinuePass($run) || microtime(true) >= $deadline)
				{
					return;
				}
			}
			if (isset($excluded[$id]))
			{
				$run = $this->bucketStorage->savePortion($runId, [], $id, (int)$run['PROCESSED_ITEMS'] + 1);
				if (!$this->mayContinuePass($run))
				{
					return;
				}
			}
			$partialId = 0;
		}
	}

	private function buildGroups(array $run, SearchRule $rule, float $deadline): void
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$this->buildGroupsFromMaster($run, $rule, $deadline);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function buildGroupsFromMaster(array $run, SearchRule $rule, float $deadline): void
	{
		$runId = (int)$run['ID'];
		$userId = (int)$run['USER_ID'];
		$entityTypeId = (int)$run['ENTITY_TYPE_ID'];
		$cursorKey = (string)$run['CURSOR_KEY'];
		$pairCursor = (int)$run['CURSOR_ID'];
		$pairState = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null)->getGrouping() ?? [];
		$skipped = (int)$run['SKIPPED_BUCKETS'];
		$processed = (int)$run['PROCESSED_ITEMS'];
		$bucketLimit = max(1, min(self::MAX_BUCKET_SIZE, $this->maxBucketSize));
		$bucketsTaken = 0;
		$diagnostics = SearchRunDiagnostics::current();

		while (microtime(true) < $deadline && $bucketsTaken < $this->bucketPassLimit)
		{
			$this->requireStorageForType($entityTypeId);
			$buckets = $diagnostics
				? $diagnostics->scopedOperation(
					'getBuckets',
					fn() => $this->buckets->getBuckets($runId, $cursorKey, $this->bucketPortion),
					static fn(mixed $result): int => is_array($result) ? count($result) : 0,
				)
				: $this->buckets->getBuckets($runId, $cursorKey, $this->bucketPortion);
			if ($buckets === [])
			{
				if ($this->finishGroupsPass($runId, $entityTypeId, $cursorKey, $skipped, $processed, true))
				{
					$this->requireStorageForType($entityTypeId);
					$this->groups->initializeGroupOrderIds($runId);

					if (($run['AUTO_MERGE'] ?? 'N') === 'Y')
					{
						$currentRun = $this->runs->getById($runId);
						$iteration = RunIterationState::fromJson($currentRun['AUTO_MERGE_PICK_STATE'] ?? null);
						if ($currentRun !== null && $currentRun['STATUS'] === RunStatus::Running->value
							&& $skipped > 0 && $iteration->selectionSizeBeforeMerge === null)
						{
							$iteration->selectionSizeBeforeMerge = $this->countCurrentSelection($currentRun);
							$this->runs->advanceProgress($runId, ['AUTO_MERGE_PICK_STATE' => $iteration->toJson()]);
						}
						$this->requireStorageForType($entityTypeId);
						$pool = Application::getInstance()->getConnectionPool();
						$pool->useMasterOnly(true);
						try
						{
							$totalGroups = $this->groups->countGroups($runId);
						}
						finally
						{
							$pool->useMasterOnly(false);
						}

						if ($this->runs->startAutoMergeIfRunning($runId, $totalGroups))
						{
							return;
						}
					}
					else
					{
						$this->requireStorageForType($entityTypeId);
						if ($this->runs->completeIfRunning($runId))
						{
							$this->notifyFinished($runId);

							return;
						}
					}

					$currentRun = $this->runs->getById($runId);
					if ($currentRun !== null && $currentRun['STATUS'] === RunStatus::Stopping->value)
					{
						$this->requireStorageForType($entityTypeId);
						$this->finishRun($runId, RunStatus::Stopped, true);
					}
				}

				return;
			}

			// A slow read must still allow one bucket to advance the persisted cursor.
			if ($bucketsTaken > 0 && microtime(true) >= $deadline)
			{
				break;
			}

			$index = 0;
			$bucketCount = count($buckets);
			while ($index < $bucketCount)
			{
				$batch = [];
				$rowCount = 0;
				while ($index < $bucketCount && count($batch) < $this->bucketPassLimit - $bucketsTaken)
				{
					$bucket = $buckets[$index];
					$count = (int)$bucket['CNT'];
					if ($count > $bucketLimit || ($batch !== [] && $rowCount + $count > self::MAX_BUCKET_SIZE))
					{
						break;
					}

					$batch[] = $bucket;
					$rowCount += $count;
					++$index;
				}

				if ($batch === [])
				{
					$bucket = $buckets[$index++];
					$nextCursorKey = SearchKeyRepository::buildCursor($bucket['FIELD_ID'], $bucket['KEY_HASH']);
					$diagnostics?->observeBucket((int)$bucket['CNT']);
					$operationStartedAt = $diagnostics ? hrtime(true) : 0;
					$this->requireStorageForType($entityTypeId);
					$bucketRows = $this->keys->getBucketRowsPortion(
						$runId, $bucket['FIELD_ID'], $bucket['KEY_HASH'], $bucketLimit,
					);
					$diagnostics?->record('getBucketRows', $operationStartedAt, count($bucketRows));
					if ($bucketsTaken > 0 && microtime(true) >= $deadline)
					{
						break 2;
					}
					$context = $this->groupBuilder->prepareBatch(
						$runId, $userId, $entityTypeId, array_column($bucketRows, 'ENTITY_ID'),
					);
					$operationStartedAt = $diagnostics ? hrtime(true) : 0;
					$complete = $this->groupBuilder->absorbBucket(
						$runId, $userId, $entityTypeId, $rule, $bucketRows, $context, $deadline, $pairCursor,
						$nextCursorKey, $pairState,
					);
					if (!$complete)
					{
						break 2;
					}
					$pairCursor = 0;
					$pairState = [];
					$cursorKey = $nextCursorKey;
					++$bucketsTaken;
					++$skipped;
					++$processed;
					$checkpoint = $this->checkpointBuckets(
						$run,
						array_column($bucketRows, 'ENTITY_ID'),
						$cursorKey,
						$skipped,
						$processed,
						$context,
						(int)$bucket['CNT'] > self::MAX_BUCKET_SIZE,
					);
					$cursorKey = (string)$checkpoint['CURSOR_KEY'];
					$skipped = (int)$checkpoint['SKIPPED_BUCKETS'];
					$processed = (int)$checkpoint['PROCESSED_ITEMS'];
					unset($context);
					$diagnostics?->record('absorbBucket', $operationStartedAt, count($bucketRows));
				}
				else
				{
					$operationStartedAt = $diagnostics ? hrtime(true) : 0;
					$this->requireStorageForType($entityTypeId);
					$rowsByBucket = $this->keys->getBucketRowsForBuckets($runId, $batch);
					$diagnostics?->record('getBucketRows', $operationStartedAt, $rowCount);
					if ($bucketsTaken > 0 && microtime(true) >= $deadline)
					{
						break 2;
					}
					$entityIds = [];
					foreach ($rowsByBucket as $bucketRows)
					{
						foreach ($bucketRows as $row)
						{
							$entityIds[(int)$row['ENTITY_ID']] = (int)$row['ENTITY_ID'];
						}
					}
					$context = $this->groupBuilder->prepareBatch(
						$runId, $userId, $entityTypeId, array_values($entityIds),
					);
					$checkpointEntityIds = [];

					foreach ($batch as $bucket)
					{
						if ($bucketsTaken > 0 && microtime(true) >= $deadline)
						{
							break;
						}

						$nextCursorKey = SearchKeyRepository::buildCursor($bucket['FIELD_ID'], $bucket['KEY_HASH']);
						$diagnostics?->observeBucket((int)$bucket['CNT']);
						$bucketRows = $rowsByBucket[$nextCursorKey] ?? [];
						$operationStartedAt = $diagnostics ? hrtime(true) : 0;
						$complete = $this->groupBuilder->absorbBucket(
							$runId, $userId, $entityTypeId, $rule, $bucketRows, $context, $deadline, $pairCursor,
							$nextCursorKey, $pairState,
						);
						if (!$complete)
						{
							if ($checkpointEntityIds !== [])
							{
								$checkpoint = $this->checkpointBuckets(
									$run, array_values($checkpointEntityIds), $cursorKey, $skipped, $processed, $context,
								);
								$cursorKey = (string)$checkpoint['CURSOR_KEY'];
								$skipped = (int)$checkpoint['SKIPPED_BUCKETS'];
								$processed = (int)$checkpoint['PROCESSED_ITEMS'];
							}
							break 3;
						}
						$pairCursor = 0;
						$pairState = [];
						$cursorKey = $nextCursorKey;
						++$bucketsTaken;
						++$processed;
						foreach ($bucketRows as $row)
						{
							$checkpointEntityIds[(int)$row['ENTITY_ID']] = (int)$row['ENTITY_ID'];
						}
						$diagnostics?->record('absorbBucket', $operationStartedAt, count($bucketRows));

						if (microtime(true) >= $deadline || $bucketsTaken >= $this->bucketPassLimit)
						{
							break;
						}
					}
					$checkpoint = $this->checkpointBuckets(
						$run, array_values($checkpointEntityIds), $cursorKey, $skipped, $processed, $context,
					);
					$cursorKey = (string)$checkpoint['CURSOR_KEY'];
					$skipped = (int)$checkpoint['SKIPPED_BUCKETS'];
					$processed = (int)$checkpoint['PROCESSED_ITEMS'];
					unset($context);
				}

				if (microtime(true) >= $deadline || $bucketsTaken >= $this->bucketPassLimit)
				{
					break;
				}
			}
		}

		$this->finishGroupsPass($runId, $entityTypeId, $cursorKey, $skipped, $processed, false, $deadline);
	}

	private function checkpointBuckets(
		array $run,
		array $entityIds,
		string $cursor,
		int $skipped,
		int $processed,
		GroupBatchContext $context,
		bool $skipProgressDelta = false,
	): array
	{
		$runId = (int)$run['ID'];
		$current = $this->runs->getById($runId);
		if ($current === null)
		{
			throw new \RuntimeException('Duplicate search run no longer exists');
		}
		$state = RunIterationState::fromJson($current['AUTO_MERGE_PICK_STATE'] ?? null);
		$source = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
		if ($processed <= (int)$current['PROCESSED_ITEMS'] || $state->iteration !== $source->iteration)
		{
			return $current;
		}
		$delta = $skipProgressDelta
			? 0
			: $this->entityProgress->completedAfterBuckets($current, $entityIds, $cursor, $context);
		if ($state->unresolvedEntities !== null)
		{
			$state->unresolvedEntities = max(0, $state->unresolvedEntities - $delta);
		}
		$this->runs->advanceProgress($runId, [
			'CURSOR_KEY' => $cursor,
			'SKIPPED_BUCKETS' => $skipped,
			'PROCESSED_ITEMS' => $processed,
			'AUTO_MERGE_PICK_STATE' => $state->toJson(),
		]);
		$current['CURSOR_KEY'] = $cursor;
		$current['SKIPPED_BUCKETS'] = $skipped;
		$current['PROCESSED_ITEMS'] = $processed;
		$current['AUTO_MERGE_PICK_STATE'] = $state->toJson();

		return $current;
	}

	/** Reconcile the public counter at a pass boundary; each committed group mutation already updates it. */
	private function finishGroupsPass(
		int $runId,
		int $entityTypeId,
		string $cursorKey,
		int $skipped,
		int $processed,
		bool $complete,
		?float $deadline = null,
	): bool
	{
		if (!$complete && $deadline !== null && microtime(true) >= $deadline)
		{
			$this->requireStorageForType($entityTypeId);
			$foundGroups = $this->groups->countGroups($runId);
			$this->requireStorageForType($entityTypeId);
			$this->runs->advanceProgress($runId, [
				'CURSOR_KEY' => $cursorKey,
				'SKIPPED_BUCKETS' => $skipped,
				'PROCESSED_ITEMS' => $processed,
				'FOUND_GROUPS' => $foundGroups,
			]);

			return false;
		}

		$diagnostics = SearchRunDiagnostics::current();
		$this->requireStorageForType($entityTypeId);
		$operationStartedAt = $diagnostics ? hrtime(true) : 0;
		$foundGroups = $this->groups->countGroups($runId);
		$diagnostics?->record('countGroups', $operationStartedAt);
		$this->requireStorageForType($entityTypeId);
		$this->runs->advanceProgress($runId, [
			'CURSOR_KEY' => $cursorKey,
			'SKIPPED_BUCKETS' => $skipped,
			'PROCESSED_ITEMS' => $processed,
			'FOUND_GROUPS' => $foundGroups,
		]);

		return $complete || $deadline === null || microtime(true) < $deadline;
	}

	/**
	 * `Deferred` has no exit of its own (Б2): nothing but a recovered `canRead()` ever moves a run
	 * out of it, and a check that never recovers — a ghost initiator `SearchAccess` rejects by
	 * construction, a role or department that stays broken — would otherwise hold the run there
	 * forever. `Deferred` counts as active ({@see RunStatus::activeValues()}), so a run stuck this
	 * way would never age out of either cleanup sweep, would keep blocking a fresh run for the same
	 * user and type, and would keep the queue-level "work exists" flag permanently true.
	 *
	 * Cut off by elapsed time, not a count of retries (see {@see DEFERRED_TIMEOUT}): DEFERRED_AT
	 * records when the run *first* entered this state in the current unbroken streak. It is
	 * stamped once per streak and left untouched by every further deferral, so a permission loss
	 * that flaps quickly — deferred, retried, still deferred, many times within an hour — is judged
	 * by how long access has been missing, not by how many passes happened to observe that. A
	 * recovered `canRead()` clears it below, so the next loss starts a fresh streak.
	 */
	private function guardAccess(array $run): bool
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $this->guardAccessFromMaster($run);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function guardAccessFromMaster(array $run): bool
	{
		$userId = (int)$run['USER_ID'];
		$runId = (int)$run['ID'];

		$canRead = $this->access->canRead($userId, (int)$run['ENTITY_TYPE_ID']);
		if ($canRead)
		{
			try
			{
				$rule = SearchRule::fromJson((string)$run['RULE']);
				$canRead = !$this->fields->hasInaccessibleFields((int)$run['ENTITY_TYPE_ID'], $rule, $userId);
			}
			catch (\Bitrix\Main\ArgumentException)
			{
				$canRead = false;
			}
		}

		if ($canRead)
		{
			if ($run['STATUS'] === RunStatus::Deferred->value)
			{
				return $this->runs->resumeIfDeferred($runId);
			}
			if ($run['DEFERRED_AT'] !== null)
			{
				$this->runs->updateFields($runId, ['DEFERRED_AT' => null]);
			}

			return true;
		}

		/** @var DateTime|null $deferredSince */
		$deferredSince = $run['DEFERRED_AT'];

		if ($deferredSince !== null && time() - $deferredSince->getTimestamp() >= self::DEFERRED_TIMEOUT)
		{
			// Failed means "the search did not finish", not "there was no search": whatever the
			// run has already found stays readable.
			if ($this->runs->saveAccessFailureIfCurrent(
				$runId,
				RunStatus::from($run['STATUS']),
				RunStatus::Failed,
				$deferredSince,
			))
			{
				$this->notifyFinished($runId);
			}

			return false;
		}

		// Permissions are lost temporarily far more often than for good — a department is being
		// rebuilt, a role is being edited. The phase, the cursor and everything collected stay.
		$this->runs->saveAccessFailureIfCurrent(
			$runId,
			RunStatus::from($run['STATUS']),
			RunStatus::Deferred,
			$deferredSince ?? new DateTime(),
		);

		return false;
	}

	/**
	 * The initiator has to still be an active employee for the pass to proceed at all: the agent
	 * has no session of its own and works strictly under the identity stored on the run row.
	 */
	private function guardInitiator(array $run): bool
	{
		if ($this->isInitiatorActive((int)$run['USER_ID']))
		{
			return true;
		}

		// Continuing under a departed employee's permissions is wrong, and an abandoned run would
		// leave its intermediate personal data ownerless. Cancelled sends no notification — there
		// is nobody left to notify — so the row is simply removed together with its data.
		$this->runs->updateFields((int)$run['ID'], [
			'STATUS' => RunStatus::Cancelled->value,
			'CLEANUP_STATE' => CleanupState::All->value,
		]);

		return false;
	}

	private function isInitiatorActive(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		$row = UserTable::getRowById($userId, ['select' => ['ID', 'ACTIVE']]);
		if ($row === null)
		{
			// A run's USER_ID always comes from a real portal user at enqueue time
			// (RunQueue::enqueue() rejects userId <= 0 up front), so a missing row is not the
			// "fired or blocked" signal this guard looks for — a user row does not disappear on
			// its own, it gets ACTIVE='N'. Treating "not found" as "cancel and delete" would make
			// this guard fire on a transient read hiccup, which SearchAccess::canRead() already
			// handles more gently by deferring the run instead of destroying it.
			return true;
		}

		return $row['ACTIVE'] === 'Y';
	}

	/** Cooperative stop: a run the user asked to stop is only actually stopped at the beginning of the next pass it is taken for. */
	private function stopIfRequested(array $run): bool
	{
		if ($run['STATUS'] !== RunStatus::Stopping->value)
		{
			return false;
		}

		$this->finishRun((int)$run['ID'], RunStatus::Stopped);

		return true;
	}

	/**
	 * Intercepts a run that stopped renewing its UPDATED_AT — hung mid-pass, or crashed the
	 * process it ran in — or a `Stopping` run that never got its turn because the queue stayed
	 * busy with another run long enough for its own UPDATED_AT to go stale. Runs the same values
	 * and the same reasoning as the repeat-sale queue executor: three attempts to resume before
	 * the run is given up on.
	 *
	 * Written through `updateFields()`, not `advanceProgress()`: this touches STATUS and
	 * RETRY_COUNT, the run's state, not its progress, and must not incidentally declare a run that
	 * is not actually being worked on right now as alive.
	 *
	 * Guarded by the very same per-run pass lock `runPass()` itself takes (С4): without it, a run
	 * another executor is genuinely, actively advancing right now — its UPDATED_AT stale only
	 * because a single query inside that pass is taking a while — could be reclaimed out from
	 * under it. The agent scheduler's own global lock happens to make that unreachable today, but
	 * nothing here should depend on a platform side effect that a second caller of `runPass()`
	 * would remove.
	 */
	private function reclaimStalledRun(): void
	{
		$run = $this->runs->findStalled(self::STALLED_TIMEOUT);
		if ($run === null)
		{
			return;
		}

		$runId = (int)$run['ID'];
		$connection = $this->connection ?? Application::getConnection();
		$lockName = $this->lock->buildPassLockName($runId);

		if (!$connection->lock($lockName, self::PASS_LOCK_TIMEOUT))
		{
			// Another call is already advancing this very run — it only looks abandoned from here.
			// A run that is genuinely stuck is found again by the next call to this method.
			return;
		}

		try
		{
			// Re-read under the lock: the run may have moved on — finished, or resumed and
			// progressed far enough to no longer be stalled — between findStalled()'s read and
			// this lock being granted.
			$run = $this->getByIdFromMaster($runId);
			if ($run === null || !RunStatus::from((string)$run['STATUS'])->isActive())
			{
				return;
			}
			if (!$this->storageAvailable($run))
			{
				return;
			}

			if ($run['STATUS'] === RunStatus::Stopping->value)
			{
				// A Stopping run is never actually mid-pass: stopIfRequested() finishes it before
				// any work starts, so it has no progress to resume. Resetting it to Waiting here
				// (Б1) would silently drop the user's stop request and let the search run to
				// completion; honor the stop right now instead, exactly as the next ordinary pass
				// would have.
				$this->requireStorage($run);
				$this->finishRun($runId, RunStatus::Stopped);

				return;
			}
			if (
				$run['STATUS'] !== RunStatus::Running->value
				|| !($run['UPDATED_AT'] instanceof DateTime)
				|| $run['UPDATED_AT']->getTimestamp() >= time() - self::STALLED_TIMEOUT
			)
			{
				return;
			}
			$this->requireStorage($run);

			$diagnostics = SearchRunDiagnostics::current();
			$operationStartedAt = $diagnostics ? hrtime(true) : 0;
			$run = $this->bucketStorage->recoverLocked(
				$runId,
				new \RuntimeException('Stalled duplicate search pass recovery'),
			);
			$diagnostics?->recordBucketStorage('recoverStalled', $operationStartedAt);
			if ($run['STATUS'] !== RunStatus::Running->value)
			{
				return;
			}

			$saved = $this->saveRetryTarget($runId, $run, (int)$run['RETRY_COUNT'] + 1, 'STALLED');
			if ($saved !== null && $saved['STATUS'] === RunStatus::Failed->value)
			{
				$this->notifyFinished($runId);
			}
		}
		catch (SearchRunnerStorageUnavailableException)
		{
			return;
		}
		catch (\Throwable $recoveryFailure)
		{
			$this->logPassFailure($runId, $recoveryFailure);
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	private function mayRecoverFailure(array $run): bool
	{
		return RunStatus::from((string)$run['STATUS'])->isActive()
			&& $run['STATUS'] !== RunStatus::Stopping->value;
	}

	private function getByIdFromMaster(int $runId): ?array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $this->runs->getById($runId);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function storageAvailable(array $run): bool
	{
		$typeId = (int)$run['ENTITY_TYPE_ID'];

		return $this->schema->isTypeAvailable($typeId) && $this->schema->exists($typeId);
	}

	private function requireStorage(array $run): void
	{
		$this->requireStorageForType((int)$run['ENTITY_TYPE_ID']);
	}

	private function requireStorageForType(int $typeId): void
	{
		if (!$this->schema->isTypeAvailable($typeId) || !$this->schema->exists($typeId))
		{
			throw new SearchRunnerStorageUnavailableException();
		}
	}

	private function mayContinuePass(array $run): bool
	{
		return RunStatus::from((string)$run['STATUS'])->isActive()
			&& $run['STATUS'] === RunStatus::Running->value;
	}

	private function mergeGroups(array $run, float $deadline): void
	{
		$runId = (int)$run['ID'];
		$entityTypeId = (int)$run['ENTITY_TYPE_ID'];
		if (($run['AUTO_MERGE'] ?? 'N') !== 'Y')
		{
			if ($this->runs->completeIfRunning($runId))
			{
				$this->notifyFinished($runId);
			}

			return;
		}
		while (microtime(true) < $deadline && $this->mayContinuePass($run))
		{
			$this->requireStorageForType($entityTypeId);
			if ($this->stopIfRequested($run) || !$this->guardAccess($run))
			{
				return;
			}

			$this->requireStorageForType($entityTypeId);
			if ($this->autoMergeGroups->processNext($run))
			{
				$run = $this->runs->getById($runId);
				if ($run === null || $run['STATUS'] !== RunStatus::Running->value)
				{
					return;
				}
				$iteration = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
				if ((int)$run['SKIPPED_BUCKETS'] > 0 && $iteration->mergeSucceeded
					&& $iteration->selectionSizeBeforeMerge !== null && $iteration->selectionSizeBeforeMerge > 0)
				{
					$currentSize = $this->countCurrentSelection($run);
					if ($this->runs->startNextIterationIfRunning($runId, $currentSize))
					{
						return;
					}
				}
				$this->requireStorageForType($entityTypeId);
				if ($this->runs->completeAutoMergeIfRunning($runId))
				{
					$this->notifyFinished($runId);
				}

				return;
			}

			$run = $this->runs->getById($runId);
			if ($run === null)
			{
				return;
			}
		}
	}

	/** @return array|null Fresh row after an idempotent retry/status save; null if the run vanished. */
	private function saveRetryTarget(int $runId, array $run, int $targetRetry, string $errorCode): ?array
	{
		if (!$this->mayRecoverFailure($run))
		{
			return $run;
		}

		$targetStatus = $targetRetry <= self::MAX_RETRY_COUNT
			? RunStatus::Waiting->value
			: RunStatus::Failed->value;
		try
		{
			if (!$this->saveRetryTargetIfCurrent($runId, $run, $targetStatus, $targetRetry, $errorCode))
			{
				return $this->getByIdFromMaster($runId);
			}
		}
		catch (\Throwable $fault)
		{
			$diagnostics = SearchRunDiagnostics::current();
			$operationStartedAt = $diagnostics ? hrtime(true) : 0;
			$run = $this->bucketStorage->recoverLocked($runId, $fault);
			$diagnostics?->recordBucketStorage('recoverRetrySave', $operationStartedAt);
			if ($run === null || !$this->mayRecoverFailure($run))
			{
				return $run;
			}
			if (
				(int)$run['RETRY_COUNT'] === $targetRetry
				&& $run['STATUS'] === $targetStatus
				&& $run['ERROR_CODE'] === $errorCode
			)
			{
				return $run;
			}

			if (!$this->saveRetryTargetIfCurrent($runId, $run, $targetStatus, $targetRetry, $errorCode))
			{
				return $this->getByIdFromMaster($runId);
			}
		}

		return $this->runs->getById($runId);
	}

	private function saveRetryTargetIfCurrent(
		int $runId,
		array $run,
		string $targetStatus,
		int $targetRetry,
		string $errorCode,
	): bool
	{
		return $this->runs->saveRetryTargetIfCurrent(
			$runId,
			RunStatus::from((string)$run['STATUS']),
			RunStatus::from($targetStatus),
			$targetRetry,
			$errorCode,
		);
	}

	private function finishRun(
		int $runId,
		RunStatus $status = RunStatus::Done,
		bool $foundGroupsAreFresh = false,
	): void
	{
		if ($status === RunStatus::Stopped)
		{
			$run = $this->runs->getById($runId);
			if ($run !== null)
			{
				if ($run['PHASE'] === RunPhase::Groups->value && !$foundGroupsAreFresh)
				{
					$this->runs->advanceProgress($runId, [
						'FOUND_GROUPS' => $this->groups->countGroups($runId),
					]);
				}

				$this->logPhase(
					$runId,
					RunPhase::from((string)$run['PHASE']),
					'stopped',
					microtime(true),
				);
			}
		}

		$this->runs->changeStatus($runId, $status);
		$this->notifyFinished($runId);
	}

	/** Order matters: the user must not learn a run is over before its result is readable, so this is always called after the final state is already saved. */
	private function notifyFinished(int $runId): void
	{
		$run = $this->runs->getById($runId);
		if ($run === null)
		{
			return;
		}

		// Each layer is isolated from the other's failure (С2): see RunFinishedNotifiers.
		RunFinishedNotifiers::notifyBoth(
			$this->notifier,
			$this->personalNotifier,
			(int)$run['USER_ID'],
			$runId,
			(int)$run['ENTITY_TYPE_ID'],
			RunStatus::from((string)$run['STATUS']),
			(int)$run['FOUND_GROUPS'],
		);
	}

	private function logPassFailure(int $runId, \Throwable $exception): void
	{
		// The context array ends up cloned by the ORM on its way into the log table
		// (Bitrix\Main\Type\Collection::clone()), and Throwable::__clone() is private: passing the
		// exception object itself here would crash the very code meant to report the failure.
		Container::getInstance()->getLogger('Agent')->error(
			'duplicate search run {runId} pass failed: {message}',
			['runId' => $runId, 'message' => $exception->getMessage()],
		);
	}

	private function unpackFilter(string $serialized): array
	{
		if ($serialized === '')
		{
			return [];
		}

		$filter = unserialize($serialized, ['allowed_classes' => false]);

		return is_array($filter) ? $filter : [];
	}
}

final class SearchRunnerStorageUnavailableException extends \RuntimeException
{
}
