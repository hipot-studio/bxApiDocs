<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Internal\Model\RunScan\RunScanMarkTable;
use Bitrix\Bizproc\Internal\Model\RunScan\RunScanRefusalTable;
use Bitrix\Bizproc\Internal\Model\RunScan\RunScanSubscriptionTable;
use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanSourceStateRepository;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTriggerTable;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

/**
 * Keeps the tables of the scanner within the live runs and subscriptions, in steps of a limited size:
 * - subscriptions whose trigger row is gone (the node removed, the handler turned off or deleted);
 * - refusals of subscriptions that are gone, the catch-ups of their pairs among them;
 * - the states of the sources no subscription is left of;
 * - marks of runs or subscriptions that are gone;
 * - deferrals that expired more than their life ago;
 * - delivery marks their source calls obsolete (episodes that are over).
 * The marks of gone runs and subscriptions, the refusals of gone subscriptions and the obsolete marks are read by
 * keyset over the id from where the previous step stopped, a bounded number of batches a step.
 */
final class RunScanCleanup
{
	/** Batches of marks a step reads at most while it looks for obsolete marks or for the marks of gone runs. */
	public const READS_PER_STEP = 10;
	/** The option of the module the step keeps the id it stopped at in, by type of the scanner node. */
	public const OBSOLETE_CURSOR_OPTION = 'run_scan_cleanup_obsolete_cursor';
	/**
	 * The option of the module the look for the marks of gone runs and subscriptions keeps the id of the last mark it
	 * read in.
	 */
	public const GONE_RUNS_CURSOR_OPTION = 'run_scan_cleanup_gone_cursor';
	/** The option of the module the look for the refusals of gone subscriptions keeps the id of the last one in. */
	public const GONE_REFUSALS_CURSOR_OPTION = 'run_scan_cleanup_refusals_cursor';
	/** The option of the module the cycle of the cleanup keeps the looks through a table that reached its end in. */
	public const CYCLE_OPTION = 'run_scan_cleanup_cycle';

	private const MODULE_ID = 'bizproc';
	/** The cursor of a source whose delivery marks are read through in the current cycle. */
	private const FINISHED_CURSOR = -1;

	private const TRIGGER_REF = 'RUN_SCAN_TRIGGER';

	private readonly RunScanTriggerResolver $triggers;
	private readonly RunScanSettings $settings;

	public function __construct(?RunScanTriggerResolver $triggers = null, ?RunScanSettings $settings = null)
	{
		$this->triggers = $triggers ?? new RunScanTriggerResolver();
		$this->settings = $settings ?? new RunScanSettings();
	}

	/**
	 * @param int $limit rows a step deletes at most
	 * @return bool whether the next step should follow soon: a step has reached its limit, or the look through the
	 * marks has not reached the end of the table within its reads
	 */
	public function run(int $limit, ?DateTime $now = null): bool
	{
		$limit = max(1, $limit);
		$now ??= new DateTime();

		// a look through a table: the step goes on from its cursor and is over at the end of the table
		$steps = [
			'orphan_subscriptions' => [fn(): bool => $this->deleteOrphanSubscriptions($limit), false],
			'gone_refusals' => [fn(): bool => $this->deleteRefusalsOfGoneSubscriptions($limit), true],
			'source_states' => [fn(): bool => $this->deleteStatesOfGoneSources(), false],
			'gone_marks' => [fn(): bool => $this->deleteMarksOfGoneRunsAndSubscriptions($limit), true],
			'expired_deferrals' => [fn(): bool => $this->deleteExpiredDeferrals($limit, $now), false],
			'obsolete_marks' => [fn(): bool => $this->deleteObsoleteMarks($limit), true],
		];

		// a look that reached the end of its table waits for the others within the cycle: started anew, the looks of
		// tables of different lengths would keep the cycle going for good
		$finished = $this->readCycle();
		$hasMore = false;
		foreach ($steps as $name => [$step, $isLook])
		{
			if ($isLook && isset($finished[$name]))
			{
				continue;
			}

			$stepHasMore = $step();
			if ($isLook && !$stepHasMore)
			{
				$finished[$name] = true;
			}
			$hasMore = $stepHasMore || $hasMore;
		}

		$this->writeCycle($hasMore ? $finished : []);
		if (!$hasMore)
		{
			// the next cycle reads the delivery marks of every source anew
			$this->writeCursors([]);
		}

		return $hasMore;
	}

	private function deleteOrphanSubscriptions(int $limit): bool
	{
		$query = RunScanSubscriptionTable::query()
			->setSelect(['ID'])
			->registerRuntimeField(
				self::TRIGGER_REF,
				(new Reference(
					self::TRIGGER_REF,
					WorkflowTemplateTriggerTable::class,
					Join::on('this.HANDLER_TEMPLATE_ID', 'ref.TEMPLATE_ID')
						->whereColumn('this.TRIGGER_NAME', 'ref.TRIGGER_NAME')
					,
				))->configureJoinType(Join::TYPE_LEFT),
			)
			->whereNull(self::TRIGGER_REF . '.TEMPLATE_ID')
		;

		$ids = self::fetchIds($query, $limit);
		if ($ids !== [])
		{
			RunScanSubscriptionTable::deleteByFilter(['@ID' => $ids]);
		}

		return count($ids) >= $limit;
	}

	/**
	 * The refusals of gone subscriptions are looked for by keyset over the id of the refusals from where the previous
	 * step stopped, {@see self::READS_PER_STEP} portions a step, the subscriptions of a portion by their primary key:
	 * a join with the subscriptions would look through every refusal each step, and the refusals are subscriptions
	 * times source templates.
	 *
	 * @return bool whether a next step has more to look through
	 */
	private function deleteRefusalsOfGoneSubscriptions(int $limit): bool
	{
		$portion = max(1, $this->settings->getCleanupBatchSize());
		$lastId = $this->readCursor(self::GONE_REFUSALS_CURSOR_OPTION);
		$deleted = 0;
		$isOver = false;

		for ($read = 0; $read < self::READS_PER_STEP && $deleted < $limit; $read++)
		{
			$rows = RunScanRefusalTable::query()
				->setSelect(['ID', 'SUBSCRIPTION_ID'])
				->where('ID', '>', $lastId)
				->setOrder(['ID' => 'ASC'])
				->setLimit($portion)
				->fetchAll()
			;

			$liveSubscriptions = self::findLiveSubscriptions(array_column($rows, 'SUBSCRIPTION_ID'));
			$gone = [];
			$isCut = false;
			foreach ($rows as $row)
			{
				if (count($gone) >= $limit - $deleted)
				{
					// the rest of the portion is read by the next step
					$isCut = true;
					break;
				}
				if (!isset($liveSubscriptions[(int)$row['SUBSCRIPTION_ID']]))
				{
					$gone[] = (int)$row['ID'];
				}
				$lastId = (int)$row['ID'];
			}

			if ($gone !== [])
			{
				RunScanRefusalTable::deleteByFilter(['@ID' => $gone]);
				$deleted += count($gone);
			}

			if (!$isCut && count($rows) < $portion)
			{
				$isOver = true;

				break;
			}
		}

		$this->writeCursor(self::GONE_REFUSALS_CURSOR_OPTION, $isOver ? 0 : $lastId);

		return !$isOver;
	}

	/**
	 * A source has one state row per type of a scanner node, so the rows are few and go at once.
	 */
	private function deleteStatesOfGoneSources(): bool
	{
		(new RunScanSourceStateRepository())->deleteExcept($this->getTriggerTypes());

		return false;
	}

	/**
	 * The marks are read by keyset over their id, a portion of the size of a cleanup batch at a time, and the runs and
	 * the subscriptions of a portion are looked up by their primary keys: a join of the marks to the instances compares
	 * columns of different collations and reads the whole index of the instances, and one to the subscriptions reads
	 * every mark of a subscription when none is gone. A step reads a bounded number of portions and keeps the id of the
	 * last mark it looked at, so the next step goes on from there; the end of the table resets it.
	 */
	private function deleteMarksOfGoneRunsAndSubscriptions(int $limit): bool
	{
		$portion = max(1, $this->settings->getCleanupBatchSize());
		$lastId = $this->readGoneRunsCursor();
		$readsLeft = self::READS_PER_STEP;
		$deleted = 0;
		$isOver = false;

		while (true)
		{
			if ($readsLeft < 1 || $deleted >= $limit)
			{
				break;
			}

			$readsLeft--;
			$rows = RunScanMarkTable::query()
				->setSelect(['ID', 'WORKFLOW_ID', 'SUBSCRIPTION_ID'])
				->where('ID', '>', $lastId)
				->setOrder(['ID' => 'ASC'])
				->setLimit($portion)
				->fetchAll()
			;

			$live = $rows === [] ? [] : self::findLiveRuns(array_column($rows, 'WORKFLOW_ID'));
			$liveSubscriptions = self::findLiveSubscriptions(array_column($rows, 'SUBSCRIPTION_ID'));
			$gone = [];
			$isCut = false;
			foreach ($rows as $row)
			{
				if (count($gone) >= $limit - $deleted)
				{
					// the rest of the portion is read by the next step
					$isCut = true;
					break;
				}
				$subscriptionId = (int)$row['SUBSCRIPTION_ID'];
				$isGone =
					!isset($live[(string)$row['WORKFLOW_ID']])
					|| (
						$subscriptionId !== RunScanMarkTable::NO_SUBSCRIPTION
						&& !isset($liveSubscriptions[$subscriptionId])
					)
				;
				if ($isGone)
				{
					$gone[] = (int)$row['ID'];
				}
				$lastId = (int)$row['ID'];
			}

			if ($gone !== [])
			{
				RunScanMarkTable::deleteByFilter(['@ID' => $gone]);
				$deleted += count($gone);
			}

			if (!$isCut && count($rows) < $portion)
			{
				$isOver = true;

				break;
			}
		}

		$this->writeGoneRunsCursor($isOver ? 0 : $lastId);

		return !$isOver;
	}

	private function readGoneRunsCursor(): int
	{
		return $this->readCursor(self::GONE_RUNS_CURSOR_OPTION);
	}

	/**
	 * @return array<string, true> the looks through a table that reached its end in the current cycle
	 */
	private function readCycle(): array
	{
		$value = (string)Option::get(self::MODULE_ID, self::CYCLE_OPTION, '');
		$names = $value === '' ? [] : explode(',', $value);

		return array_fill_keys(array_filter($names, static fn(string $name): bool => $name !== ''), true);
	}

	/**
	 * @param array<string, true> $finished
	 */
	private function writeCycle(array $finished): void
	{
		if ($finished === $this->readCycle())
		{
			return;
		}

		if ($finished === [])
		{
			Option::delete(self::MODULE_ID, ['name' => self::CYCLE_OPTION]);

			return;
		}

		Option::set(self::MODULE_ID, self::CYCLE_OPTION, implode(',', array_keys($finished)));
	}

	private function readCursor(string $option): int
	{
		return max(0, (int)Option::get(self::MODULE_ID, $option, '0'));
	}

	private function writeGoneRunsCursor(int $lastId): void
	{
		$this->writeCursor(self::GONE_RUNS_CURSOR_OPTION, $lastId);
	}

	private function writeCursor(string $option, int $lastId): void
	{
		if ($lastId === $this->readCursor($option))
		{
			return;
		}

		if ($lastId < 1)
		{
			Option::delete(self::MODULE_ID, ['name' => $option]);

			return;
		}

		Option::set(self::MODULE_ID, $option, (string)$lastId);
	}

	/**
	 * @param array<int|string> $workflowIds
	 * @return array<string, true> the runs that have an instance
	 */
	private static function findLiveRuns(array $workflowIds): array
	{
		$rows = WorkflowInstanceTable::query()
			->setSelect(['ID'])
			->whereIn('ID', array_values(array_unique(array_map('strval', $workflowIds))))
			->fetchAll()
		;

		$live = [];
		foreach ($rows as $row)
		{
			$live[(string)$row['ID']] = true;
		}

		return $live;
	}

	/**
	 * @param array<int|string> $subscriptionIds
	 * @return array<int, true> the subscriptions that are there
	 */
	private static function findLiveSubscriptions(array $subscriptionIds): array
	{
		$subscriptionIds = array_values(array_diff(
			array_unique(array_map('intval', $subscriptionIds)),
			[RunScanMarkTable::NO_SUBSCRIPTION],
		));
		if ($subscriptionIds === [])
		{
			return [];
		}

		$rows = RunScanSubscriptionTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $subscriptionIds)
			->fetchAll()
		;

		$live = [];
		foreach ($rows as $row)
		{
			$live[(int)$row['ID']] = true;
		}

		return $live;
	}

	/**
	 * A deferral of a source lives max(the recheck period, the last circle of the source, at most its cap)
	 * ({@see RunScanSourceState::getDeferralSeconds()}), and one expired within its last life still tells the pass
	 * that a circle of the queue is due ({@see RunScanSourcePass}): only the ones older than two lives are deleted.
	 * Every life is at least the recheck period, so the range of the index over KIND and CREATED_AT is bounded by two
	 * of them, and a longer life of a source is told within it.
	 */
	private function deleteExpiredDeferrals(int $limit, DateTime $now): bool
	{
		$recheckSeconds = $this->settings->getRecheckSeconds();
		$triggerTypes = $this->getTriggerTypes();
		$longer = [];
		foreach ((new RunScanSourceStateRepository())->getMany($triggerTypes) as $triggerType => $state)
		{
			$deferralSeconds = $state->getDeferralSeconds($recheckSeconds);
			if ($deferralSeconds > $recheckSeconds)
			{
				$longer[$triggerType] = $deferralSeconds;
			}
		}

		$query = RunScanMarkTable::query()
			->setSelect(['ID'])
			->where('KIND', RunScanMarkTable::KIND_DEFERRED)
			->where('CREATED_AT', '<=', DateTime::createFromTimestamp($now->getTimestamp() - 2 * $recheckSeconds))
		;
		if ($longer !== [])
		{
			$byLife = Query::filter()
				->logic('or')
				->whereNotIn('TRIGGER_TYPE', array_keys($longer))
			;
			foreach ($longer as $triggerType => $deferralSeconds)
			{
				$byLife->where(
					Query::filter()
						->where('TRIGGER_TYPE', $triggerType)
						->where(
							'CREATED_AT',
							'<=',
							DateTime::createFromTimestamp($now->getTimestamp() - 2 * $deferralSeconds),
						)
				);
			}
			$query->where($byLife);
		}

		return $this->deleteMarks(self::fetchIds($query, $limit), $limit);
	}

	/**
	 * Looks through the delivery marks of each source by keyset over the id, a bounded number of batches a step.
	 * The id a step stopped at is kept between the steps, so the table is read once per round, not from its start
	 * by every step; the round of a source ends at the end of its marks and the next one starts from the start.
	 */
	private function deleteObsoleteMarks(int $limit): bool
	{
		$triggerTypes = $this->getTriggerTypes();
		$cursors = array_intersect_key($this->readCursors(), array_flip($triggerTypes));
		$readsLeft = self::READS_PER_STEP;
		$deleted = 0;
		$hasMore = false;

		foreach ($triggerTypes as $triggerType)
		{
			$source = $this->triggers->getSource($triggerType);
			if ($source === null)
			{
				unset($cursors[$triggerType]);

				continue;
			}

			$lastId = $cursors[$triggerType] ?? 0;
			if ($lastId === self::FINISHED_CURSOR)
			{
				// read through in this cycle: started anew, it would take the reads of the step from the sources
				// after it
				continue;
			}

			while (true)
			{
				if ($readsLeft < 1 || $deleted >= $limit)
				{
					$hasMore = true;

					break 2;
				}

				$readsLeft--;
				// a batch never holds more obsolete marks than the step may still delete: none is skipped
				$size = $limit - $deleted;
				$rows = RunScanMarkTable::query()
					->setSelect(['ID', 'WORKFLOW_ID', 'EPISODE_KEY'])
					->where('TRIGGER_TYPE', $triggerType)
					->where('KIND', RunScanMarkTable::KIND_DELIVERY)
					->where('ID', '>', $lastId)
					->setOrder(['ID' => 'ASC'])
					->setLimit($size)
					->fetchAll()
				;

				$marks = [];
				foreach ($rows as $row)
				{
					$marks[(int)$row['ID']] = [
						'workflowId' => (string)$row['WORKFLOW_ID'],
						'episodeKey' => (string)$row['EPISODE_KEY'],
					];
					$lastId = (int)$row['ID'];
				}

				$obsolete = $marks === [] ? [] : array_map('intval', $source->filterObsoleteMarks($marks));
				$obsolete = array_values(array_intersect($obsolete, array_keys($marks)));
				if ($obsolete !== [])
				{
					RunScanMarkTable::deleteByFilter(['@ID' => $obsolete]);
					$deleted += count($obsolete);
				}

				if (count($rows) < $size)
				{
					$cursors[$triggerType] = self::FINISHED_CURSOR;

					continue 2;
				}

				$cursors[$triggerType] = $lastId;
			}
		}

		$this->writeCursors($cursors);

		return $hasMore;
	}

	/**
	 * @return array<string, int> the id the look for obsolete marks stopped at, by type of the scanner node
	 */
	private function readCursors(): array
	{
		$value = Option::get(self::MODULE_ID, self::OBSOLETE_CURSOR_OPTION, '');
		try
		{
			$cursors = $value === '' ? [] : Json::decode($value);
		}
		catch (ArgumentException)
		{
			$cursors = [];
		}

		$result = [];
		foreach (is_array($cursors) ? $cursors : [] as $triggerType => $lastId)
		{
			if (is_int($lastId) && ($lastId > 0 || $lastId === self::FINISHED_CURSOR))
			{
				$result[(string)$triggerType] = $lastId;
			}
		}

		return $result;
	}

	/**
	 * @param array<string, int> $cursors
	 */
	private function writeCursors(array $cursors): void
	{
		if ($cursors === $this->readCursors())
		{
			return;
		}

		if ($cursors === [])
		{
			Option::delete(self::MODULE_ID, ['name' => self::OBSOLETE_CURSOR_OPTION]);

			return;
		}

		Option::set(self::MODULE_ID, self::OBSOLETE_CURSOR_OPTION, Json::encode($cursors));
	}

	/**
	 * @return list<string>
	 */
	private function getTriggerTypes(): array
	{
		$rows = RunScanSubscriptionTable::query()
			->setSelect(['TRIGGER_TYPE'])
			->setDistinct()
			->fetchAll()
		;

		return array_map('strval', array_column($rows, 'TRIGGER_TYPE'));
	}

	/**
	 * A step of the cleanup of the marks of a removed subscription: portions of the index over its id
	 * (IX_BP_RUN_SCAN_MARK_SUBSCRIPTION_KIND_STATE), up to the given number of them: one in the write that removes
	 * the subscription ({@see RunScanSubscriptionSync}), the rest by its agent. A step after the end deletes nothing.
	 *
	 * @return bool whether a next step has more to delete: the last portion read was full
	 */
	public function deleteMarksOfSubscription(
		int $subscriptionId,
		int $portionRows,
		int $portions = self::READS_PER_STEP,
	): bool
	{
		// the marks of the run itself belong to no subscription and are never the marks of a removed one
		if ($subscriptionId <= RunScanMarkTable::NO_SUBSCRIPTION)
		{
			return false;
		}

		$portionRows = max(1, $portionRows);
		for ($read = 0; $read < max(1, $portions); $read++)
		{
			$ids = array_map('intval', array_column(
				RunScanMarkTable::query()
					->setSelect(['ID'])
					->where('SUBSCRIPTION_ID', $subscriptionId)
					->setLimit($portionRows)
					->fetchAll(),
				'ID',
			));
			if (!$this->deleteMarks($ids, $portionRows))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @param list<int> $ids
	 */
	private function deleteMarks(array $ids, int $limit): bool
	{
		if ($ids !== [])
		{
			RunScanMarkTable::deleteByFilter(['@ID' => $ids]);
		}

		return count($ids) >= $limit;
	}

	/**
	 * @return list<int>
	 */
	private static function fetchIds(Query $query, int $limit): array
	{
		$rows = $query
			->setOrder(['ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;

		return array_map('intval', array_column($rows, 'ID'));
	}
}
