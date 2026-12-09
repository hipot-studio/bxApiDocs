<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TaskSuggestion;

use Bitrix\Bizproc\Internal\Model\TaskSuggestion\TaskSuggestionRefusalTable;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Type\DateTime;

/**
 * Whether the offers of this type of task are shown to this user, and the three transitions that move
 * that answer: the refusal, the reset a finished bulk run leaves behind and the return of the offers.
 *
 * The state is nothing but the two stored numbers of the mark - the pause comes from LAST_REFUSED_AT and
 * the disabled state from REFUSAL_COUNT - so the return of the offers is the deletion of the row and no
 * column of state can disagree with it. A user with no mark of a type is a user the offers of that type
 * are shown to, which is both the state before the first refusal and the state after the pause has been
 * cleaned away.
 *
 * Reads and writes the rows of the user it is given and of nobody else: the caller passes the identifier
 * of the current user, and the service never widens that to a filter of its own.
 *
 * The retention of {@see \Bitrix\Bizproc\Infrastructure\Agent\TaskSuggestionRefusalCleanupAgent} has to
 * stay strictly wider than the pause below, or the cleanup would take marks whose pause is still running
 * and bring their offers back early.
 */
final class SuggestionPreferenceService
{
	/**
	 * Days the offers of a refused type are paused for. PAUSE_PERIOD of ALG-02, in the unit the retention
	 * of the cleanup is counted in, so the two are read against each other without a conversion.
	 */
	public const PAUSE_PERIOD_DAYS = 3;

	/**
	 * Marks one user may hold at once. The type key comes from the client, so the number of the marks of
	 * one person is bounded by the behaviour of the client and not by the nature of the data.
	 */
	public const USER_MARK_LIMIT = 50;

	private const FIRST_REFUSAL_COUNT = 1;

	public function isSuggestionAllowed(int $userId, string $typeKey): bool
	{
		$mark = $this->findMark($userId, $typeKey);
		if ($mark === null)
		{
			return true;
		}

		if ($this->isDisablingCount((int)$mark['REFUSAL_COUNT']))
		{
			return false;
		}

		return $mark['LAST_REFUSED_AT']->getTimestamp() <= $this->getPauseStartedBeforeTimestamp();
	}

	/**
	 * Counts one refusal of the user against this type of task and reports whether the offers of the type
	 * are turned off from now on - the answer the client shows the notice of the return by.
	 *
	 * The only operation that raises the counter: closing the window of the offer is not a refusal and
	 * never reaches this service.
	 *
	 * A refusal of a type the person holds no mark of is taken only while the ceiling has room for the
	 * mark: with every mark of the person holding the offers of its type off, there is nothing to evict
	 * and no row is written - the answer is the state of the type, and the offers of it stay on.
	 *
	 * @return bool whether the mark has reached the disabling count
	 */
	public function refuse(int $userId, string $typeKey): bool
	{
		$mark = $this->findMark($userId, $typeKey);

		if ($mark === null)
		{
			if (!$this->makeRoomForNewMark($userId))
			{
				return false;
			}

			$addedCount = $this->addMark($userId, $typeKey);
			if ($addedCount !== null)
			{
				return $this->isDisablingCount($addedCount);
			}

			// the mark appeared between the read and the insert - another request of the same person
			// left it, and its counter is the one this refusal continues rather than starts over
			$mark = $this->findMark($userId, $typeKey);
			if ($mark === null)
			{
				return false;
			}
		}

		// the counter is raised by the database and read back after: two refusals of one type arriving
		// together both count, while a read-modify-write would let one of them overwrite the other
		TaskSuggestionRefusalTable::update((int)$mark['ID'], [
			'REFUSAL_COUNT' => new SqlExpression('?# + 1', 'REFUSAL_COUNT'),
			'LAST_REFUSED_AT' => new DateTime(),
		]);

		$raisedMark = $this->findMark($userId, $typeKey);
		$count = $raisedMark === null
			? (int)$mark['REFUSAL_COUNT'] + 1
			: (int)$raisedMark['REFUSAL_COUNT']
		;

		return $this->isDisablingCount($count);
	}

	/**
	 * Forgets the refusals of the types after the user has run the tasks of them in a batch: the offers
	 * come back at once, and the next refusal of any of them is counted as the first one.
	 *
	 * The whole set is taken by one deletion. A bulk run of a mixed selection ends in as many types as it
	 * held templates, and a deletion per type would put the length of that selection on the table the
	 * whole portal shares - while the rows it takes away are the marks of one user all the same.
	 *
	 * @param string[] $typeKeys the similarity keys of the tasks performed, each of them once
	 */
	public function reset(int $userId, array $typeKeys): void
	{
		$this->deleteMarks($userId, $typeKeys);
	}

	/**
	 * Brings the offers back by the will of the user: of one type, or of every type they have refused.
	 * The same deletion the reset does - the two differ in what makes them happen, not in what they leave.
	 */
	public function enable(int $userId, ?string $typeKey = null): void
	{
		$this->deleteMarks($userId, $typeKey === null ? null : [$typeKey]);
	}

	/**
	 * Whether the user has turned the offers of any type off at all - what the entry point bringing them
	 * back is drawn by. One read of the marks of this user and no walking of the types: the answer is a
	 * yes or a no, so the first mark that has reached the disabling count ends the read.
	 */
	public function hasDisabledTypes(int $userId): bool
	{
		$mark =
			TaskSuggestionRefusalTable::query()
				->setSelect(['ID'])
				->where('USER_ID', $userId)
				->where('REFUSAL_COUNT', '>=', TaskSuggestionRefusalTable::DISABLING_REFUSAL_COUNT)
				->setLimit(1)
				->fetch()
		;

		return (bool)$mark;
	}

	/**
	 * @return array{ID: int, REFUSAL_COUNT: int, LAST_REFUSED_AT: DateTime}|null
	 */
	private function findMark(int $userId, string $typeKey): ?array
	{
		$mark =
			TaskSuggestionRefusalTable::query()
				->setSelect(['ID', 'REFUSAL_COUNT', 'LAST_REFUSED_AT'])
				->where('USER_ID', $userId)
				->where('TYPE_KEY', $typeKey)
				->setLimit(1)
				->fetch()
		;

		return $mark ?: null;
	}

	/**
	 * @return int|null the counter of the mark just added, or null when the pair already had one
	 */
	private function addMark(int $userId, string $typeKey): ?int
	{
		try
		{
			TaskSuggestionRefusalTable::add([
				'USER_ID' => $userId,
				'TYPE_KEY' => $typeKey,
				'REFUSAL_COUNT' => self::FIRST_REFUSAL_COUNT,
				'LAST_REFUSED_AT' => new DateTime(),
			]);
		}
		catch (DuplicateEntryException)
		{
			return null;
		}

		return self::FIRST_REFUSAL_COUNT;
	}

	/**
	 * @param string[]|null $typeKeys the types to take the marks of, or every type of the user when null.
	 *   A set given empty names no type and is not "every type": deleting over the whole user for it
	 *   would turn a caller with nothing to forget into a caller who lost everything.
	 */
	private function deleteMarks(int $userId, ?array $typeKeys): void
	{
		if ($typeKeys === [])
		{
			return;
		}

		$filter = ['=USER_ID' => $userId];
		if ($typeKeys !== null)
		{
			$filter['@TYPE_KEY'] = $typeKeys;
		}

		TaskSuggestionRefusalTable::deleteByFilter($filter);
	}

	/**
	 * Keeps the marks of one person under the ceiling by taking the oldest of those still in the pause.
	 * A mark that turned the offers of its type off is never taken: deleting it would silently bring
	 * those offers back, and that is the loss the ceiling is not worth. Evicting a pause ends it earlier
	 * than the person who left it expects - the price of the ceiling, and it falls only on someone who
	 * has refused the offers of dozens of different types.
	 *
	 * The ceiling holds even when nothing may be evicted: room that could not be freed is answered with
	 * a no, and the caller writes no row. Otherwise the ceiling would bound nothing at all - a made-up
	 * key reaching the disabling count leaves a mark no eviction and no cleanup ever takes again.
	 *
	 * @return bool whether the person has room for one more mark
	 */
	private function makeRoomForNewMark(int $userId): bool
	{
		$excess = TaskSuggestionRefusalTable::getCount(['=USER_ID' => $userId]) - self::USER_MARK_LIMIT + 1;
		if ($excess <= 0)
		{
			return true;
		}

		$evicted =
			TaskSuggestionRefusalTable::query()
				->setSelect(['ID'])
				->where('USER_ID', $userId)
				->where('REFUSAL_COUNT', '<', TaskSuggestionRefusalTable::DISABLING_REFUSAL_COUNT)
				->setOrder(['LAST_REFUSED_AT' => 'ASC'])
				->setLimit($excess)
				->fetchAll()
		;

		// a partial eviction buys nothing: the mark would be added over the ceiling all the same, and the
		// marks taken for it would be lost for nothing
		if (count($evicted) < $excess)
		{
			return false;
		}

		TaskSuggestionRefusalTable::deleteByFilter(['@ID' => array_column($evicted, 'ID')]);

		return true;
	}

	private function isDisablingCount(int $refusalCount): bool
	{
		return $refusalCount >= TaskSuggestionRefusalTable::DISABLING_REFUSAL_COUNT;
	}

	private function getPauseStartedBeforeTimestamp(): int
	{
		return (new DateTime())->add('-' . self::PAUSE_PERIOD_DAYS . ' days')->getTimestamp();
	}
}
