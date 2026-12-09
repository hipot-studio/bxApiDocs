<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\RunScan;

use Bitrix\Bizproc\Internal\Model\RunScan\RunScanMarkTable;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;
use Bitrix\Bizproc\Internal\Service\RunScan\RunScanSettings;
use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;

/**
 * The marks of the run scanner.
 *
 * A delivery is counted before it is tried: startAttempt() writes outside of the transaction of the firing, so
 * a rollback or a broken hit still leaves the attempt counted and a run that breaks every delivery is tried a
 * limited number of times. Every transition of a delivery mark is a conditional write over the number of the
 * attempt, so of two passes holding the same attempt only one takes it.
 */
final class RunScanMarkRepository
{
	/** The episode is delivered or failed already, or another pass holds its attempt. */
	public const ATTEMPT_CLOSED = 0;
	/** The attempts of the episode ran out: the mark has just been turned into «ошибка». */
	public const ATTEMPT_EXHAUSTED = -1;
	/** The runs whose marks one query reads at most: the IN of the query stays bounded. */
	public const PORTION_RUNS = 1000;

	private const EXCLUSION_CODE_LENGTH = 32;
	private const CLOSING_STATES = [RunScanMarkTable::STATE_DELIVERED, RunScanMarkTable::STATE_FAILED];
	// a concurrent write between the read of a mark and its transition is retried this many times
	private const TRANSITION_TRIES = 3;

	private readonly RunScanSettings $settings;

	public function __construct(?RunScanSettings $settings = null)
	{
		$this->settings = $settings ?? new RunScanSettings();
	}

	/**
	 * Counts a new attempt of the delivery of an episode. Must be called outside of the transaction of the firing.
	 *
	 * @param DateTime|null $now the moment of the pass the first attempt is written at, the current one by default:
	 * the list of retries reads the attempts by it ({@see self::findRetries()})
	 * @return int the number of the attempt, 1 for the first one; ATTEMPT_CLOSED or ATTEMPT_EXHAUSTED
	 */
	public function startAttempt(RunScanMarkKey $key, DateTime $referenceAt, ?DateTime $now = null): int
	{
		$maxAttempts = $this->settings->getDeliveryAttempts();

		for ($try = 0; $try < self::TRANSITION_TRIES; $try++)
		{
			$mark = $this->findDelivery($key);
			if ($mark === null)
			{
				// the row is seeded with no attempt: the attempt itself is taken by the conditional write below
				$this->seedDelivery($key, $referenceAt, $now ?? new DateTime());

				continue;
			}

			if ($mark['STATE'] !== RunScanMarkTable::STATE_ATTEMPT)
			{
				return self::ATTEMPT_CLOSED;
			}

			$attempts = (int)$mark['ATTEMPTS'];
			if ($attempts >= $maxAttempts)
			{
				if ($this->transit($key, $attempts, ['STATE' => RunScanMarkTable::STATE_FAILED]))
				{
					return self::ATTEMPT_EXHAUSTED;
				}

				continue;
			}

			if ($this->transit($key, $attempts, ['ATTEMPTS' => $attempts + 1]))
			{
				return $attempts + 1;
			}
		}

		return self::ATTEMPT_CLOSED;
	}

	/**
	 * Closes the episode as delivered, inside the transaction of the firing.
	 *
	 * @return bool false - the attempt is not the current one any more: another pass took the episode
	 */
	public function confirmDelivered(RunScanMarkKey $key, int $attempt): bool
	{
		return $this->transit($key, $attempt, ['STATE' => RunScanMarkTable::STATE_DELIVERED]);
	}

	/**
	 * Closes the episode as failed after its last attempt.
	 *
	 * @return bool false - the attempt is not the current one any more
	 */
	public function markFailed(RunScanMarkKey $key, int $attempt): bool
	{
		return $this->transit($key, $attempt, ['STATE' => RunScanMarkTable::STATE_FAILED]);
	}

	/**
	 * Takes back an attempt that tried nothing: the first one leaves no mark at all.
	 */
	public function dropAttempt(RunScanMarkKey $key, int $attempt): void
	{
		if ($attempt < 1)
		{
			return;
		}

		if ($attempt === 1)
		{
			RunScanMarkTable::deleteByFilter($this->attemptFilter($key, $attempt));

			return;
		}

		$this->transit($key, $attempt, ['ATTEMPTS' => $attempt - 1]);
	}

	/**
	 * The episode of the run waits legally: it is not a candidate of the subscriptions of the source that take the
	 * deferral for the life of a deferral of the source from $now. The deferral is one per run and episode, of no
	 * subscription.
	 */
	public function defer(
		string $triggerType,
		string $workflowId,
		string $episodeKey,
		DateTime $referenceAt,
		DateTime $now,
	): void
	{
		$this->deferAll($triggerType, [new RunScanCandidate($workflowId, 0, $episodeKey, $referenceAt)], $now);
	}

	/**
	 * Defers the episodes of the candidates of a portion by one write: a deferral that is there - it has expired,
	 * or the run would not have been checked - starts its life anew from $now.
	 *
	 * @param list<RunScanCandidate> $candidates
	 */
	public function deferAll(string $triggerType, array $candidates, DateTime $now): void
	{
		$rows = [];
		foreach ($candidates as $candidate)
		{
			$markKey = RunScanMarkKey::hash($triggerType, $candidate->episodeKey);
			// one row of a key a write: a second one would make PostgreSQL update the same row twice
			$rows[$candidate->workflowId . "\n" . $markKey] = [
				'SUBSCRIPTION_ID' => RunScanMarkTable::NO_SUBSCRIPTION,
				'TRIGGER_TYPE' => $triggerType,
				'WORKFLOW_ID' => $candidate->workflowId,
				'EPISODE_KEY' => $candidate->episodeKey,
				'MARK_KEY' => $markKey,
				'REFERENCE_AT' => $candidate->referenceAt,
				'CREATED_AT' => $now,
				'KIND' => RunScanMarkTable::KIND_DEFERRED,
				'STATE' => '',
				'ATTEMPTS' => 0,
				'EXCLUSION_CODE' => null,
			];
		}

		$connection = Application::getConnection();
		foreach (array_chunk(array_values($rows), self::PORTION_RUNS) as $chunk)
		{
			$connection->queryExecute($connection->getSqlHelper()->prepareMergeValues(
				RunScanMarkTable::getTableName(),
				RunScanMarkTable::UNIQUE_KEY,
				$chunk,
				['CREATED_AT'],
			));
		}
	}

	/**
	 * Whether a deferral of the source has expired since a moment: written within its life before it, so alive
	 * then, and expired by now. Such a run is back in the queue behind the cursor.
	 *
	 * The deferrals are read by the index over SUBSCRIPTION_ID, KIND, STATE and CREATED_AT: the range of the
	 * deferrals of every source, the type filtered within it.
	 *
	 * @param int $deferralSeconds the life of a deferral of the source
	 */
	public function hasDeferralExpiredSince(
		string $triggerType,
		DateTime $since,
		DateTime $now,
		int $deferralSeconds,
	): bool
	{
		$row = RunScanMarkTable::query()
			->setSelect(['ID'])
			->where('SUBSCRIPTION_ID', RunScanMarkTable::NO_SUBSCRIPTION)
			->where('KIND', RunScanMarkTable::KIND_DEFERRED)
			->where('STATE', '')
			->where('CREATED_AT', '>', self::getAliveSince($since, $deferralSeconds))
			->where('CREATED_AT', '<=', self::getAliveSince($now, $deferralSeconds))
			->where('TRIGGER_TYPE', $triggerType)
			->setLimit(1)
			->fetch()
		;

		return (bool)$row;
	}

	/**
	 * The list of retries of the subscriptions: the episodes whose delivery failed and is to be tried again, the
	 * attempts started within the period of the retries - two recheck periods. An older attempt is tried again by
	 * a new circle of the queue.
	 *
	 * The marks are read by the index over SUBSCRIPTION_ID, KIND, STATE and CREATED_AT: a range of the recent
	 * attempts of every subscription, no row of another state read.
	 *
	 * @param list<int> $subscriptionIds
	 * @return list<array{subscriptionId: int, workflowId: string, episodeKey: string, referenceAt: DateTime}>
	 */
	public function findRetries(array $subscriptionIds, DateTime $now, int $limit): array
	{
		$subscriptionIds = array_values(array_unique(array_map('intval', $subscriptionIds)));
		if ($subscriptionIds === [] || $limit < 1)
		{
			return [];
		}

		$rows = RunScanMarkTable::query()
			->setSelect(['SUBSCRIPTION_ID', 'WORKFLOW_ID', 'EPISODE_KEY', 'REFERENCE_AT'])
			->whereIn('SUBSCRIPTION_ID', $subscriptionIds)
			->where('KIND', RunScanMarkTable::KIND_DELIVERY)
			->where('STATE', RunScanMarkTable::STATE_ATTEMPT)
			->where(
				'CREATED_AT',
				'>',
				DateTime::createFromTimestamp($now->getTimestamp() - 2 * $this->settings->getRecheckSeconds()),
			)
			->setLimit($limit)
			->fetchAll()
		;

		$retries = [];
		foreach ($rows as $row)
		{
			if (!($row['REFERENCE_AT'] instanceof DateTime))
			{
				continue;
			}

			$retries[] = [
				'subscriptionId' => (int)$row['SUBSCRIPTION_ID'],
				'workflowId' => (string)$row['WORKFLOW_ID'],
				'episodeKey' => (string)$row['EPISODE_KEY'],
				'referenceAt' => $row['REFERENCE_AT'],
			];
		}

		return $retries;
	}

	/**
	 * The run is never a candidate of any subscription: a handler, its descendant, a test run or debugging.
	 */
	public function markExcluded(string $workflowId, string $code): void
	{
		RunScanMarkTable::addInsertIgnore(self::exclusionRow($workflowId, $code, new DateTime()));
	}

	/**
	 * The exclusions of a portion of runs, one write a portion ({@see self::PORTION_RUNS} runs at once); a run
	 * excluded before keeps its mark.
	 *
	 * @param array<string, string> $codes the code of exclusion by id of a run
	 */
	public function markExcludedAll(array $codes): void
	{
		$now = new DateTime();
		$rows = [];
		foreach ($codes as $workflowId => $code)
		{
			$rows[] = self::exclusionRow((string)$workflowId, (string)$code, $now);
		}

		foreach (array_chunk($rows, self::PORTION_RUNS) as $chunk)
		{
			RunScanMarkTable::addInsertIgnoreMulti($chunk, true);
		}
	}

	private static function exclusionRow(string $workflowId, string $code, DateTime $now): array
	{
		return [
			'SUBSCRIPTION_ID' => RunScanMarkTable::NO_SUBSCRIPTION,
			'TRIGGER_TYPE' => '',
			'WORKFLOW_ID' => $workflowId,
			'EPISODE_KEY' => '',
			'MARK_KEY' => RunScanMarkKey::hash('', ''),
			'REFERENCE_AT' => null,
			'CREATED_AT' => $now,
			'KIND' => RunScanMarkTable::KIND_EXCLUDED,
			'STATE' => '',
			'ATTEMPTS' => 0,
			'EXCLUSION_CODE' => mb_substr($code, 0, self::EXCLUSION_CODE_LENGTH),
		];
	}

	/**
	 * The marks that close the candidates of a portion of runs for the subscriptions of a source: the runs excluded,
	 * the episodes delivered or failed for a subscription, and the episodes deferred alive at the moment of the pass.
	 * Read by the runs of the portion ({@see self::PORTION_RUNS} at once), so the memory of a portion is its marks
	 * only, and from the index {@see RunScanMarkTable::CLOSING_INDEX} alone: an episode is told by the key of its
	 * mark, the type of the node in it, so a deferral of another source never matches a candidate.
	 *
	 * The query names the runs and the kinds only, the rest is picked here: a list of the subscriptions of a source
	 * in the condition turns into a range of the index for every run, subscription and state, and with hundreds of
	 * subscriptions MySQL spends more on these ranges than on reading every mark of the runs.
	 *
	 * @param list<string> $workflowIds
	 * @param list<int> $subscriptionIds
	 * @param bool $readsDeferrals whether a subscription takes the deferrals
	 * @param int $deferralSeconds the life of a deferral of the source
	 * @param int $maxRows the marks a portion may read; more of them - null, the portion is to be split
	 */
	public function findClosing(
		array $workflowIds,
		array $subscriptionIds,
		bool $readsDeferrals,
		DateTime $now,
		int $deferralSeconds,
		int $maxRows,
	): ?RunScanClosingMarks
	{
		return $this->readClosing($workflowIds, $subscriptionIds, $readsDeferrals, $now, $deferralSeconds, $maxRows);
	}

	/**
	 * The closing marks of a portion that is not split any more, with no cap: only the marks of the current episodes
	 * of its runs and their exclusions are kept. The marks of the episodes before the current ones close nothing, so
	 * what is held stays the runs times the subscriptions however many of them are left to the cleanup. The keys are
	 * a condition of the query, and as the key of an episode of one run may be the key of the current episode of
	 * another (a source may key an episode by a moment), the pair of the run and the key is checked for each mark
	 * read, one by one, with no fetch of them all.
	 *
	 * @param list<string> $workflowIds
	 * @param list<int> $subscriptionIds
	 * @param array<string, list<string>> $episodes the keys of the marks of the current episodes by id of a run
	 * ({@see RunScanMarkKey::hash()})
	 */
	public function findClosingOfEpisodes(
		array $workflowIds,
		array $subscriptionIds,
		bool $readsDeferrals,
		DateTime $now,
		int $deferralSeconds,
		array $episodes,
	): RunScanClosingMarks
	{
		return $this->readClosing(
			$workflowIds,
			$subscriptionIds,
			$readsDeferrals,
			$now,
			$deferralSeconds,
			null,
			$episodes,
		);
	}

	/**
	 * @param list<string> $workflowIds
	 * @param list<int> $subscriptionIds
	 * @param int|null $maxRows the cap of the marks read, null - none
	 * @param array<string, list<string>>|null $episodes the keys of the marks to keep by id of a run, null - all
	 */
	private function readClosing(
		array $workflowIds,
		array $subscriptionIds,
		bool $readsDeferrals,
		DateTime $now,
		int $deferralSeconds,
		?int $maxRows,
		?array $episodes = null,
	): ?RunScanClosingMarks
	{
		$workflowIds = array_values(array_unique(array_map('strval', $workflowIds)));
		$subscriptions = array_fill_keys(array_map('intval', $subscriptionIds), true);
		unset($subscriptions[RunScanMarkTable::NO_SUBSCRIPTION]);
		$kinds = [RunScanMarkTable::KIND_EXCLUDED];
		if ($readsDeferrals)
		{
			$kinds[] = RunScanMarkTable::KIND_DEFERRED;
		}
		if ($subscriptions !== [])
		{
			$kinds[] = RunScanMarkTable::KIND_DELIVERY;
		}
		$aliveSince = self::getAliveSince($now, $deferralSeconds)->getTimestamp();
		$closing = new RunScanClosingMarks();
		$rowsLeft = $maxRows === null ? null : max(1, $maxRows);
		$connection = Application::getConnection();
		$exclusionKey = RunScanMarkKey::hash('', '');

		foreach (array_chunk($workflowIds, self::PORTION_RUNS) as $chunk)
		{
			$query = RunScanMarkTable::query()
				->setSelect(RunScanMarkTable::CLOSING_INDEX)
				->whereIn('WORKFLOW_ID', $chunk)
				->whereIn('KIND', $kinds)
			;
			$wanted = null;
			if ($episodes !== null)
			{
				// the pairs of a run and the keys of its episodes, not two lists: a key of an episode of one run may
				// be the key of the current episode of another, and the result of the query is held whole; a row
				// value list, as an OR of the pairs makes MySQL check each of them for every mark of the range
				$wanted = [];
				$helper = $connection->getSqlHelper();
				$values = [];
				foreach ($chunk as $workflowId)
				{
					foreach (array_unique([...($episodes[$workflowId] ?? []), $exclusionKey]) as $markKey)
					{
						$wanted[$workflowId . "\n" . $markKey] = true;
						$values[] = '(' . $helper->convertToDbString($workflowId) . ', '
							. $helper->convertToDbString($markKey) . ')'
						;
					}
				}
				// the values are quoted, and a percent sign in them must not be read as an argument of the expression
				$query->whereExpr(
					'(%s, %s) IN (' . str_replace('%', '%%', implode(', ', $values)) . ')',
					['WORKFLOW_ID', 'MARK_KEY'],
				);
			}
			if ($rowsLeft !== null)
			{
				$query->setLimit($rowsLeft + 1);
			}
			// the query itself, not the fetch of objects: that adds the primary key, which is out of the index;
			// the moments stay text, only the ones of the deferrals are compared ({@see self::closes()})
			$result = $connection->query($query->getQuery());
			$result->setConverters([]);
			if ($wanted !== null)
			{
				while ($row = $result->fetch())
				{
					$row = array_change_key_case($row, CASE_UPPER);
					if (isset($wanted[$row['WORKFLOW_ID'] . "\n" . $row['MARK_KEY']]))
					{
						$this->addClosing($closing, $row, $subscriptions, $aliveSince);
					}
				}

				continue;
			}

			$rows = $result->fetchAll();
			if ($rowsLeft !== null)
			{
				if (count($rows) > $rowsLeft)
				{
					return null;
				}

				$rowsLeft -= count($rows);
			}
			foreach ($rows as $row)
			{
				$this->addClosing($closing, array_change_key_case($row, CASE_UPPER), $subscriptions, $aliveSince);
			}
		}

		return $closing;
	}

	/**
	 * @param array<string, mixed> $row a mark of the index {@see RunScanMarkTable::CLOSING_INDEX}, upper case keys
	 * @param array<int, true> $subscriptions
	 */
	private function addClosing(RunScanClosingMarks $closing, array $row, array $subscriptions, int $aliveSince): void
	{
		if ($this->closes($row, $subscriptions, $aliveSince))
		{
			$closing->add(
				(int)$row['SUBSCRIPTION_ID'],
				(string)$row['WORKFLOW_ID'],
				(string)$row['MARK_KEY'],
				(string)$row['KIND'],
			);
		}
	}

	/**
	 * @param array<string, mixed> $row a mark of the index {@see RunScanMarkTable::CLOSING_INDEX}
	 * @param array<int, true> $subscriptions
	 */
	private function closes(array $row, array $subscriptions, int $aliveSince): bool
	{
		$subscriptionId = (int)$row['SUBSCRIPTION_ID'];

		return match ((string)$row['KIND'])
		{
			RunScanMarkTable::KIND_EXCLUDED => $subscriptionId === RunScanMarkTable::NO_SUBSCRIPTION,
			RunScanMarkTable::KIND_DEFERRED => $subscriptionId === RunScanMarkTable::NO_SUBSCRIPTION
				&& $this->getTimestamp($row['CREATED_AT']) > $aliveSince,
			RunScanMarkTable::KIND_DELIVERY => isset($subscriptions[$subscriptionId])
				&& in_array((string)$row['STATE'], self::CLOSING_STATES, true),
			default => false,
		};
	}

	private function getTimestamp(mixed $value): int
	{
		if (!$value instanceof DateTime)
		{
			$value = Application::getConnection()->getSqlHelper()->convertFromDbDateTime((string)$value);
		}

		return $value instanceof DateTime ? $value->getTimestamp() : 0;
	}

	/**
	 * Deferrals written after this moment are alive at $now: a deferral as old as its life has expired.
	 */
	private static function getAliveSince(DateTime $now, int $deferralSeconds): DateTime
	{
		return DateTime::createFromTimestamp($now->getTimestamp() - max(1, $deferralSeconds));
	}

	private function findDelivery(RunScanMarkKey $key): ?array
	{
		$row = RunScanMarkTable::query()
			->setSelect(['ID', 'STATE', 'ATTEMPTS'])
			->setFilter($key->toFilter(RunScanMarkTable::KIND_DELIVERY))
			->setLimit(1)
			->fetch()
		;

		return $row ?: null;
	}

	private function seedDelivery(RunScanMarkKey $key, DateTime $referenceAt, DateTime $createdAt): void
	{
		RunScanMarkTable::addInsertIgnore([
			'SUBSCRIPTION_ID' => $key->subscriptionId,
			'TRIGGER_TYPE' => $key->triggerType,
			'WORKFLOW_ID' => $key->workflowId,
			'EPISODE_KEY' => $key->episodeKey,
			'MARK_KEY' => $key->getMarkKey(),
			'REFERENCE_AT' => $referenceAt,
			'CREATED_AT' => $createdAt,
			'KIND' => RunScanMarkTable::KIND_DELIVERY,
			'STATE' => RunScanMarkTable::STATE_ATTEMPT,
			'ATTEMPTS' => 0,
			'EXCLUSION_CODE' => null,
		]);
	}

	private function transit(RunScanMarkKey $key, int $attempt, array $fields): bool
	{
		return RunScanMarkTable::updateByFilter($this->attemptFilter($key, $attempt), $fields) === 1;
	}

	private function attemptFilter(RunScanMarkKey $key, int $attempt): array
	{
		return $key->toFilter(RunScanMarkTable::KIND_DELIVERY) + [
			'=STATE' => RunScanMarkTable::STATE_ATTEMPT,
			'=ATTEMPTS' => $attempt,
		];
	}
}
