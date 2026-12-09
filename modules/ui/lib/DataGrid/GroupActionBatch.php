<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Context;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Main\Web\Json;

Loc::loadMessages(__FILE__);

/**
 * A step of a group action on a selection: the portion of rows it takes and the progress
 * of the steps before it. The server keeps nothing between the steps, the cursor carries
 * the last id done, the counts, the total counted on the first step and the snapshot of the rows
 * of all the rows ({@see getSnapshot()}). The cursor is signed: the client hands it back as it is.
 *
 * A data source takes the ids of the portion ({@see getSelectedIds()}, or reads the rows of the
 * filter after {@see getLastId()} in ascending order of ids, up to {@see $stepSize}),
 * {@see begin()}s the portion, marks every row of it done or failed and {@see finish()}es the step.
 * A source that checks {@see hasTime()} before each row may stop once the step has run its time
 * ({@see $timeLimit}): the rows left go to the next step.
 */
final class GroupActionBatch
{
	public const STEP_SIZE = 20;
	/** Messages about failed rows a whole run reports; the rest go into the counts only. */
	public const MAX_ERRORS = 20;
	/** A selection of ids up to this size gets its changed rows back, a larger one reloads the page. */
	public const MAX_ROWS = 50;
	/** Seconds a step runs rows for, so that a slow action ends its request long before the timeouts. */
	public const TIME_LIMIT = 5.0;

	private const CURSOR_SALT = 'ui.data-grid.group-action';

	private int|string|null $lastId = null;
	private int $processed = 0;
	private ?int $total = null;
	private int $failed = 0;
	private ?array $snapshot = null;

	/** @var array<int|string> */
	private array $portion = [];
	/** @var array<string, bool> whether the row has changed, by the key of the id of a row done by this step */
	private array $succeeded = [];
	/** @var array<string, string> the messages by the key of the id of a row failed by this step */
	private array $failures = [];
	private float $deadline;
	private bool $isTimeUp = false;

	/**
	 * @param string|null $cursor the cursor of the previous step, null for the first one
	 * @param float $timeLimit seconds the step runs rows for, see {@see hasTime()}
	 * @throws ArgumentException for a cursor no step has given
	 */
	public function __construct(
		public readonly GroupSelection $selection,
		?string $cursor = null,
		public readonly int $stepSize = self::STEP_SIZE,
		public readonly float $timeLimit = self::TIME_LIMIT,
	)
	{
		$this->deadline = microtime(true) + $timeLimit;
		if ($cursor !== null && $cursor !== '')
		{
			$this->restore($cursor);
		}

		if (!$this->selection->isByFilter())
		{
			$this->total = count($this->selection->ids);
		}
	}

	public function isFirstStep(): bool
	{
		return $this->processed === 0 && $this->lastId === null;
	}

	/**
	 * The last id the steps before have done; the portion of all the rows goes after it.
	 */
	public function getLastId(): int|string|null
	{
		return $this->lastId;
	}

	/**
	 * All the rows are counted once, on the first step; the steps after it keep the total.
	 */
	public function needsTotal(): bool
	{
		return $this->total === null;
	}

	public function setTotal(int $total): void
	{
		$this->total = max(0, $total);
	}

	/**
	 * What all the rows are read by, such as the values of the page filter: taken on the first step
	 * and handed by the cursor to the steps after it. A filter changed while the action runs, on the
	 * page or in another tab, does not move the steps left onto rows nobody selected.
	 *
	 * @param \Closure(): array $take reads the snapshot on the first step; scalars and arrays only
	 */
	public function getSnapshot(\Closure $take): array
	{
		// every step reads what the cursor brings back, the first one as well
		return $this->snapshot ??= Json::decode(Json::encode($take()));
	}

	/**
	 * The ids of the portion of a selection by ids.
	 *
	 * @return array<int|string>
	 */
	public function getSelectedIds(): array
	{
		return array_slice($this->getIdsAfter($this->lastId), 0, $this->stepSize);
	}

	/**
	 * Starts the portion of the step: its rows count as done whatever becomes of each of them,
	 * unless the source stops after {@see hasTime()} has said no.
	 *
	 * @param array<int|string> $ids the ids of the portion in ascending order
	 */
	public function begin(array $ids): void
	{
		$this->portion = array_values($ids);
		$this->processed += count($this->portion);
		if (!empty($this->portion))
		{
			$this->lastId = end($this->portion);
		}
	}

	/**
	 * Whether the step may take one more row of its portion. Once the step has run its time, it ends
	 * at the first row of the portion that is neither done nor failed, and the next step goes on
	 * from that row; a step always takes a row at least, so the action gets to its end.
	 */
	public function hasTime(): bool
	{
		$first = $this->portion[0] ?? null;
		if (!$this->isTimeUp && $first !== null && $this->hasOutcome($first) && microtime(true) >= $this->deadline)
		{
			$this->isTimeUp = true;
		}

		return !$this->isTimeUp;
	}

	/**
	 * @param bool $changed false for a row that already was the way the action makes it
	 */
	public function succeed(int|string $id, bool $changed = true): void
	{
		$this->succeeded[self::key($id)] = $changed;
	}

	public function fail(int|string $id, string $message): void
	{
		$this->failures[self::key($id)] = $message;
	}

	/**
	 * @param \Closure(array<int|string>): Row[] $buildRows the rows of the ids with the columns the client shows
	 * @param bool $reload the action changes the list itself, as a deletion does
	 */
	public function finish(?\Closure $buildRows = null, bool $reload = false): GroupActionStep
	{
		$isCut = $this->cutPortion();
		// the rows after the cut, failed before their turn as not found, fail on the next step
		$kept = $isCut ? array_flip(array_map(self::key(...), $this->portion)) : null;
		$errors = [];
		foreach ($this->failures as $key => $message)
		{
			if ($kept === null || isset($kept[$key]))
			{
				if ($this->failed < self::MAX_ERRORS)
				{
					$errors[] = $message;
				}
				$this->failed++;
			}
		}

		$changedIds = [];
		foreach ($this->succeeded as $key => $changed)
		{
			if ($changed && !isset($this->failures[$key]) && ($kept === null || isset($kept[$key])))
			{
				$changedIds[] = self::fromKey($key);
			}
		}

		$finished = !$isCut && ($this->selection->isByFilter()
			? count($this->portion) < $this->stepSize
			: empty($this->getIdsAfter($this->lastId)));

		$isLarge = $this->selection->isByFilter() || count($this->selection->ids) > self::MAX_ROWS;
		$rows = !$reload && !$isLarge && $buildRows !== null && !empty($changedIds)
			? $buildRows($changedIds)
			: [];

		$total = max((int)$this->total, $this->processed);
		$done = $this->processed - $this->failed;

		return new GroupActionStep(
			processed: $this->processed,
			total: $total,
			finished: $finished,
			cursor: $finished ? null : $this->getCursor(),
			rows: $rows,
			// every step says it, the client stopped after any of them reloads the rows done so far
			reload: $done > 0 && ($reload || $isLarge),
			message: $finished
				? (string)Loc::getMessage('UI_DATA_GRID_GROUP_ACTION_DONE', [
					'#DONE#' => self::formatCount($done),
					'#TOTAL#' => self::formatCount($total),
				])
				: null,
			errors: $errors,
			failed: $this->failed,
			ids: $this->selection->all ? [] : $this->portion,
		);
	}

	/**
	 * A count as the culture of the site writes it, its digits grouped: 12 345 rows, not 12345.
	 */
	private static function formatCount(int $count): string
	{
		$culture = Context::getCurrent()?->getCulture();
		if ($culture === null)
		{
			return (string)$count;
		}

		return number_format($count, 0, '', (string)$culture->getNumberThousandsSeparator());
	}

	/**
	 * A step stopped for the time keeps the rows of its portion up to the first one with no outcome.
	 *
	 * @return bool whether the portion has been cut
	 */
	private function cutPortion(): bool
	{
		if (!$this->isTimeUp)
		{
			return false;
		}

		$done = [];
		foreach ($this->portion as $id)
		{
			if (!$this->hasOutcome($id))
			{
				break;
			}
			$done[] = $id;
		}

		// the time is up only after the first row of the portion, so the cut keeps one at least
		if (empty($done) || count($done) === count($this->portion))
		{
			return false;
		}

		$this->processed -= count($this->portion) - count($done);
		$this->lastId = end($done);
		$this->portion = $done;

		return true;
	}

	private function hasOutcome(int|string $id): bool
	{
		$key = self::key($id);

		return isset($this->succeeded[$key]) || isset($this->failures[$key]);
	}

	private static function key(int|string $id): string
	{
		return (is_int($id) ? 'i' : 's') . $id;
	}

	private static function fromKey(string $key): int|string
	{
		return $key[0] === 'i' ? (int)substr($key, 1) : substr($key, 1);
	}

	/**
	 * @return array<int|string>
	 */
	private function getIdsAfter(int|string|null $lastId): array
	{
		if ($lastId === null)
		{
			return $this->selection->ids;
		}

		return array_values(array_filter(
			$this->selection->ids,
			static fn(int|string $id) => GroupSelection::compare($id, $lastId) > 0,
		));
	}

	private function getCursor(): string
	{
		$data = Json::encode([$this->lastId, $this->processed, $this->total, $this->failed, $this->snapshot]);

		return (new Signer())->sign($data, self::CURSOR_SALT);
	}

	/**
	 * @throws ArgumentException
	 */
	private function restore(string $cursor): void
	{
		try
		{
			$data = Json::decode((new Signer())->unsign($cursor, self::CURSOR_SALT));
		}
		catch (ArgumentException|BadSignatureException)
		{
			$data = null;
		}

		[$lastId, $processed, $total, $failed, $snapshot] = is_array($data) && array_is_list($data) && count($data) === 5
			? $data
			: [null, -1, null, -1, null];

		$isValid = (is_int($lastId) || is_string($lastId))
			&& is_int($processed) && $processed > 0
			&& ($total === null || (is_int($total) && $total >= 0))
			&& is_int($failed) && $failed >= 0 && $failed <= $processed
			&& ($snapshot === null || is_array($snapshot));
		if (!$isValid)
		{
			throw new ArgumentException('The cursor is not one of a previous step', 'cursor');
		}

		$this->lastId = $lastId;
		$this->processed = $processed;
		$this->total = $total;
		$this->failed = $failed;
		$this->snapshot = $snapshot;
	}
}
