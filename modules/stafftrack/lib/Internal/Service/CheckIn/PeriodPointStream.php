<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\CheckIn;

use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Repository\CheckInRepository;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\LocalPeriod;
use Bitrix\StaffTrack\Service\CheckIn\CheckInGeoCleanupService;

class PeriodPointStream
{
	public const USERS_CHUNK_FIRST = 100;
	public const USERS_CHUNK_MAX = 500;
	public const FOLDED_BATCH_MAX = 100;
	// Employee-days of one read of folded days: the module reads heavy days in such small sets,
	// as DailyStatsReader::USERS_PER_READING employees of one day.
	public const FOLDED_READ_USER_DAYS = 25;

	private const STEP_SEC = 86400;
	private const DAY_FORMAT = 'Y-m-d';

	private readonly CheckInRepository $repository;

	public function __construct(?CheckInRepository $repository = null)
	{
		$this->repository = $repository ?? new CheckInRepository();
	}

	/**
	 * @return \Generator<int, array>
	 */
	public function iterate(int $userId, LocalPeriod $period, bool $coordinatesOnly = false): \Generator
	{
		[$windowStart] = CheckInDayRowsReader::getWideDayBoundaries($period->from);
		[, $windowEnd] = CheckInDayRowsReader::getWideDayBoundaries($period->to);
		$windowEndTs = $windowEnd->getTimestamp();
		$firstDay = (string)$period->from->format(self::DAY_FORMAT);
		$lastDay = (string)$period->to->format(self::DAY_FORMAT);
		$retentionCutoff = $this->isGeoRetentionLimited() ? $this->geoRetentionCutoff() : null;
		$windowStartTs = $windowStart->getTimestamp();
		$pendingFolded = [];

		for ($stepStart = $windowStartTs; $stepStart <= $windowEndTs; $stepStart += self::STEP_SEC)
		{
			$stepEnd = min($stepStart + self::STEP_SEC - 1, $windowEndTs);
			$dayStartFrom = $stepStart === $windowStartTs
				? $windowStartTs - CheckInRepository::AGGREGATED_DAY_MAX_LENGTH_SEC
				: $stepStart;
			$pendingFolded = [
				...$pendingFolded,
				...$this->readFolded($userId, $dayStartFrom, $stepEnd, $windowStart, $windowEndTs),
			];
			[$foldedOfStep, $pendingFolded] = self::splitByTime($pendingFolded, $stepEnd);
			$seenIds = [];

			foreach ($this->readStep($userId, $stepStart, $stepEnd, $foldedOfStep, $coordinatesOnly) as $row)
			{
				if ($row['ID'] > 0)
				{
					if (isset($seenIds[$row['ID']]))
					{
						continue;
					}

					$seenIds[$row['ID']] = true;
				}

				$timestamp = $row['DATE_CREATE']->getTimestamp();
				$localDate = date(self::DAY_FORMAT, $timestamp + (int)($row['USER_TIMEZONE'] ?? 0));
				if ($localDate < $firstDay || $localDate > $lastDay)
				{
					continue;
				}

				$row['LOCAL_DATE'] = $localDate;
				$row['GEO_REMOVED'] = $retentionCutoff !== null
					&& $timestamp <= $retentionCutoff
					&& !self::hasGeo($row);

				yield $row;
			}
		}
	}

	/**
	 * Checks users lazily in chunks growing from USERS_CHUNK_FIRST to USERS_CHUNK_MAX:
	 * the next chunk is queried only after the consumer has read the previous one.
	 *
	 * @param int[] $userIds
	 * @return \Generator<int, int>
	 */
	public function iterateUsersWithPoints(array $userIds, LocalPeriod $period): \Generator
	{
		foreach ($this->iterateUsersInChunks($userIds, $period, false) as $userId => $ignored)
		{
			yield $userId;
		}
	}

	/**
	 * Same as iterateUsersWithPoints(), but keeps only users with a manual check-in in the window, raw or folded.
	 * A chunk is checked by queries alone. The folded days of users without a raw manual check-in are decoded
	 * only when the consumer reaches one of them, in one batch with the run of such users right after him,
	 * up to the next user with a raw manual check-in; the batch grows from 1 to FOLDED_BATCH_MAX. A batch is read
	 * step by step, and a user leaves as soon as the reads answer for him and the users before him in the batch,
	 * so a consumer that stops early pulls no more than the last batch beyond his stop and reads it no further than
	 * those answers took, and a run of such users takes O(log) batches instead of one per user.
	 *
	 * @param int[] $userIds
	 * @return \Generator<int, int>
	 */
	public function iterateUsersWithManualPoints(array $userIds, LocalPeriod $period): \Generator
	{
		[$windowStart] = CheckInDayRowsReader::getWideDayBoundaries($period->from);
		[, $windowEnd] = CheckInDayRowsReader::getWideDayBoundaries($period->to);
		$candidates = $this->iterateUsersInChunks($userIds, $period, true);
		$started = false;
		$queue = [];
		$decoded = [];
		$batch = [];
		$answers = null;
		$answersStarted = false;
		$batchSize = 1;

		while (true)
		{
			if ($queue === [])
			{
				$candidate = self::pullCandidate($candidates, $started);
				if ($candidate === null)
				{
					return;
				}

				$queue[] = $candidate;
			}

			[$userId, $hasRawManual] = array_shift($queue);
			if (!$hasRawManual && !isset($decoded[$userId]))
			{
				if (!isset($batch[$userId]))
				{
					$batchUsers = self::takeFoldedBatch($userId, $queue, $candidates, $started, $batchSize, $decoded);
					$batch = array_flip($batchUsers);
					$answers = $this->readFoldedBatch($batchUsers, $windowStart, $windowEnd);
					$answersStarted = false;
					$batchSize = min($batchSize * 2, self::FOLDED_BATCH_MAX);
				}

				while (!isset($decoded[$userId]) && ($read = self::pullAnswers($answers, $answersStarted)) !== null)
				{
					$decoded += $read;
				}
			}

			if ($hasRawManual || ($decoded[$userId] ?? false))
			{
				yield $userId;
			}
		}
	}

	/**
	 * Whether any of the users may have a point a marker comes out of, told by queries alone: GEO_DATA of
	 * folded days is not decoded, so with $manualOnly a user with a folded day counts even without a manual
	 * check-in in it. Stops at the first chunk with such a user.
	 *
	 * @param int[] $userIds
	 */
	public function mayHaveUsersWithPoints(array $userIds, LocalPeriod $period, bool $manualOnly): bool
	{
		foreach ($this->iterateUsersInChunks($userIds, $period, $manualOnly) as $ignored)
		{
			return true;
		}

		return false;
	}

	/**
	 * @param int[] $userIds
	 * @return \Generator<int, bool> user ID => whether it is sure without decoding folded days
	 */
	private function iterateUsersInChunks(array $userIds, LocalPeriod $period, bool $manualOnly): \Generator
	{
		$userIds = array_values($userIds);
		if ($userIds === [])
		{
			return;
		}

		[$windowStart] = CheckInDayRowsReader::getWideDayBoundaries($period->from);
		[, $windowEnd] = CheckInDayRowsReader::getWideDayBoundaries($period->to);
		$total = count($userIds);
		$offset = 0;
		$chunkSize = self::USERS_CHUNK_FIRST;

		while ($offset < $total)
		{
			$chunk = array_slice($userIds, $offset, $chunkSize);
			$offset += $chunkSize;
			$chunkSize = min($chunkSize * 2, self::USERS_CHUNK_MAX);
			$found = $manualOnly
				? $this->findUsersWhoMayHaveManualPoints($chunk, $windowStart, $windowEnd)
				: array_fill_keys(
					$this->repository->getUserIdsWithPointsBetween($chunk, $windowStart, $windowEnd),
					true,
				);

			foreach ($chunk as $userId)
			{
				if (isset($found[$userId]))
				{
					yield (int)$userId => $found[$userId];
				}
			}
		}
	}

	/**
	 * Raw check-ins are read before folded days: the fold moves raw rows into a folded day in one transaction,
	 * so a fold between the two queries leaves the user in one of them, while the reverse order may miss him.
	 *
	 * @param int[] $userIds
	 * @return array<int, bool> user ID => whether he has a raw manual check-in; the others have folded days
	 */
	private function findUsersWhoMayHaveManualPoints(array $userIds, DateTime $from, DateTime $to): array
	{
		$found = [];
		foreach ($this->repository->iterateAllUsersManualCheckInMomentsByPeriod($userIds, $from, $to) as $row)
		{
			$found[(int)$row['USER_ID']] = true;
		}

		foreach ($this->repository->getUserIdsWithFoldedDaysBetween($userIds, $from, $to) as $userId)
		{
			$found[(int)$userId] ??= false;
		}

		return $found;
	}

	/**
	 * The user and the users without a raw manual check-in right after him, up to $size: the batch ends at the
	 * first user with a raw manual check-in, so no more than $size + 1 candidates are pulled into the queue.
	 *
	 * @param list<array{int, bool}> $queue
	 * @param bool $started whether the candidates have been pulled from, see pullCandidate()
	 * @param array<int, bool> $decoded users whose folded days are decoded already
	 * @return int[]
	 */
	private static function takeFoldedBatch(
		int $userId,
		array &$queue,
		\Generator $candidates,
		bool &$started,
		int $size,
		array $decoded,
	): array
	{
		$batch = [$userId];
		foreach ($queue as [$queuedId, $isQueuedRaw])
		{
			if (count($batch) >= $size || $isQueuedRaw)
			{
				return $batch;
			}

			if (!isset($decoded[$queuedId]))
			{
				$batch[] = $queuedId;
			}
		}

		while (count($batch) < $size)
		{
			$candidate = self::pullCandidate($candidates, $started);
			if ($candidate === null)
			{
				break;
			}

			$queue[] = $candidate;
			if ($candidate[1])
			{
				break;
			}

			$batch[] = $candidate[0];
		}

		return $batch;
	}

	/**
	 * Moves the candidates on only when the next one is needed: advancing past a candidate right after taking it
	 * would check the following chunks before he is even used.
	 *
	 * @return array{int, bool}|null user ID and whether he has a raw manual check-in, null when none is left
	 */
	private static function pullCandidate(\Generator $candidates, bool &$started): ?array
	{
		if ($started)
		{
			$candidates->next();
		}

		$started = true;

		return $candidates->valid() ? [(int)$candidates->key(), (bool)$candidates->current()] : null;
	}

	/**
	 * Reads the folded days of the batch in steps of days, each read within FOLDED_READ_USER_DAYS employee-days:
	 * the result of a read is buffered whole, and a folded day may hold thousands of points. A step takes the days
	 * that start in it, the first one also the days begun before the window and reaching into it, so a day crossing
	 * the border of two steps is decoded once. A folded day is a server date, see CheckInAggregator, and steps end
	 * at server midnights, so a step of N days holds no more than N days of a user, the first step counting the day
	 * the window starts in; a day widened by a changed portal timezone may add one. A user whose manual check-in is
	 * found leaves the next reads, so his later days are not decoded; reading ends once every user has an answer.
	 * Steps grow from one day, as a manual check-in early in the window is enough for most users; the fewer users
	 * are left, the more days one read may take. The answers come after every read that finds someone, the users
	 * without a manual check-in once the window is read, so the consumer that has his answer stops the reading.
	 *
	 * @param int[] $userIds
	 * @return \Generator<int, array<int, bool>> user ID => whether his folded days hold a manual check-in;
	 *     every given user gets an answer by the end
	 */
	private function readFoldedBatch(array $userIds, DateTime $from, DateTime $to): \Generator
	{
		$found = array_fill_keys($userIds, false);
		$pending = array_values($userIds);
		$windowStart = $from->getTimestamp();
		$windowEnd = $to->getTimestamp();
		$rangeStart = $windowStart;
		$stepDays = 1;

		while ($pending !== [] && $rangeStart <= $windowEnd)
		{
			$days = max(1, min($stepDays, intdiv(self::FOLDED_READ_USER_DAYS, count($pending))));
			$rangeEnd = min(self::serverDayStartAfter($rangeStart, $days) - 1, $windowEnd);
			$usersPerRead = max(1, intdiv(self::FOLDED_READ_USER_DAYS, $days));
			$dayStartFrom = $rangeStart === $windowStart
				? $windowStart - CheckInRepository::AGGREGATED_DAY_MAX_LENGTH_SEC
				: $rangeStart;
			foreach (array_chunk($pending, $usersPerRead) as $reading)
			{
				$withManual = $this->repository->findUserIdsWithFoldedManualPointsByDayStart(
					$reading,
					DateTime::createFromTimestamp($dayStartFrom),
					DateTime::createFromTimestamp($rangeEnd),
					$from,
					$to,
				);
				$answered = [];
				foreach ($withManual as $userId)
				{
					if (isset($found[$userId]) && !$found[$userId])
					{
						$found[$userId] = true;
						$answered[$userId] = true;
					}
				}

				if ($answered !== [])
				{
					yield $answered;
				}
			}

			$pending = array_values(array_filter($pending, static fn (int $userId): bool => !$found[$userId]));
			$rangeStart = $rangeEnd + 1;
			$stepDays = min($stepDays * 2, self::FOLDED_READ_USER_DAYS);
		}

		yield array_fill_keys($pending, false);
	}

	/**
	 * Moves the reading of a batch on only when an answer is needed, see pullCandidate().
	 *
	 * @param \Generator<int, array<int, bool>>|null $answers see readFoldedBatch()
	 * @return array<int, bool>|null the answers of the next read, null once the batch is read
	 */
	private static function pullAnswers(?\Generator $answers, bool &$started): ?array
	{
		if ($answers === null)
		{
			return null;
		}

		if ($started)
		{
			$answers->next();
		}

		$started = true;

		return $answers->valid() ? $answers->current() : null;
	}

	/**
	 * The start of the server day that comes $days days after the one $timestamp falls on: the aggregator takes
	 * a folded day by the date in the server timezone, as strtotime() does. One call counts the days before
	 * the time is settled: a day whose midnight is skipped by a clock change starts at 01:00, and adding days
	 * to that would keep the hour.
	 */
	private static function serverDayStartAfter(int $timestamp, int $days): int
	{
		return (int)strtotime('today +' . $days . ' days', $timestamp);
	}

	protected function isGeoRetentionLimited(): bool
	{
		return Feature::isGeoRetentionLimited();
	}

	protected function geoRetentionCutoff(): int
	{
		return (int)strtotime('-' . CheckInGeoCleanupService::RETENTION_MONTHS . ' months');
	}

	/**
	 * @return list<array>
	 */
	private function readFolded(
		int $userId,
		int $dayStartFrom,
		int $dayStartTo,
		DateTime $windowStart,
		int $windowEndTs,
	): array
	{
		$points = $this->repository->iterateUserAggregatedPointsByDayStart(
			$userId,
			DateTime::createFromTimestamp($dayStartFrom),
			DateTime::createFromTimestamp($dayStartTo),
			$windowStart,
		);

		$rows = [];
		foreach ($points as $point)
		{
			$row = self::normalize($point);
			if ($row['DATE_CREATE']->getTimestamp() <= $windowEndTs)
			{
				$rows[] = $row;
			}
		}

		return $rows;
	}

	/**
	 * @param list<array> $rows
	 * @return array{list<array>, list<array>}
	 */
	private static function splitByTime(array $rows, int $lastTimestamp): array
	{
		$upTo = [];
		$after = [];
		foreach ($rows as $row)
		{
			if ($row['DATE_CREATE']->getTimestamp() <= $lastTimestamp)
			{
				$upTo[] = $row;
			}
			else
			{
				$after[] = $row;
			}
		}

		return [$upTo, $after];
	}

	/**
	 * @param list<array> $foldedRows
	 * @return list<array>
	 */
	private function readStep(
		int $userId,
		int $stepStart,
		int $stepEnd,
		array $foldedRows,
		bool $coordinatesOnly,
	): array
	{
		$rows = $foldedRows;
		$points = $this->repository->iterateUserPointsByPeriod(
			$userId,
			DateTime::createFromTimestamp($stepStart),
			DateTime::createFromTimestamp($stepEnd),
			$coordinatesOnly,
		);
		foreach ($points as $row)
		{
			$rows[] = self::normalize($row);
		}

		usort(
			$rows,
			static fn (array $a, array $b): int => [$a['DATE_CREATE']->getTimestamp(), $a['ID']]
				<=> [$b['DATE_CREATE']->getTimestamp(), $b['ID']],
		);

		return $rows;
	}

	private static function normalize(array $row): array
	{
		$dateCreate = $row['DATE_CREATE'] ?? null;

		return [
			'ID' => (int)($row['ID'] ?? 0),
			'DATE_CREATE' => $dateCreate instanceof DateTime
				? $dateCreate
				: DateTime::createFromTimestamp((int)$dateCreate),
			'ENTITY_TYPE' => (int)($row['ENTITY_TYPE'] ?? 0),
			'SOURCE' => isset($row['SOURCE']) ? (int)$row['SOURCE'] : null,
			'DESCRIPTION' => $row['DESCRIPTION'] ?? null,
			'LATITUDE' => $row['LATITUDE'] ?? null,
			'LONGITUDE' => $row['LONGITUDE'] ?? null,
			'ADDRESS' => $row['ADDRESS'] ?? null,
			'USER_TIMEZONE' => isset($row['USER_TIMEZONE']) ? (int)$row['USER_TIMEZONE'] : null,
			'DIVERGENT' => (int)($row['DIVERGENT'] ?? 0) === 1 ? 1 : 0,
		];
	}

	private static function hasGeo(array $row): bool
	{
		return ($row['LATITUDE'] ?? '') !== '' || ($row['LONGITUDE'] ?? '') !== '';
	}
}
