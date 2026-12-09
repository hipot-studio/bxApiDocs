<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\Approval;

use Bitrix\Bizproc\Internal\Model\Approval\TaskStateTable;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\TaskState;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\Type\DateTime;

/**
 * Storage of the state of a run interrupted on an AI condition.
 *
 * Three of its methods are conditional transitions, and each of them counts a changed row as its
 * success: the right to continue a run is taken by a write whose guard still matched, never by a read
 * made before it. That is what makes a second callback, a failure arriving after a success and a
 * watchdog arriving after both change nothing and answer false.
 *
 * The guard always lives in the WHERE of the statement and never in the difference between the old and
 * the new value of a column, because the two supported engines count differently - MySQL reports the
 * rows it changed, PostgreSQL the rows it matched. A guard that only a changed value could satisfy
 * would make them disagree; a guard that no matching row can leave unchanged makes them one answer.
 */
class TaskStateRepository
{
	private const ANSWER_YES = 'yes';
	private const ANSWER_NO = 'no';

	/**
	 * Opens the state of the task, or returns the one already opened untouched: the row belongs to the
	 * task, it appears on the first question of any of its performers, and every later stage of the same
	 * task finds what the previous one left - the answers it received and what it spent on the model.
	 *
	 * What comes back is always a stored state, so a caller that got one may go on to take the wait of
	 * its question. A state that could not be opened is reported by throwing: for the stage of the run
	 * that is an ordinary failure, and a failed stage leaves the task to the person.
	 *
	 * The calls the stage already made are written with the row, not counted from zero. Until the row
	 * exists the budget of the task lives in the memory of the stage alone - the very first question of
	 * a task is asked before there is anything to increment - so a row opened with a zero would hand the
	 * next stage a budget the task has already spent (ADR, "Лимит обращений").
	 *
	 * @param int[] $performers the performers the run has yet to pass, at least one
	 * @param int $aiCalls what the stage opening the row has already spent on the model
	 * @throws \InvalidArgumentException a task with no performers has nothing for the run to stand on
	 * @throws \RuntimeException
	 */
	public function open(int $taskId, string $workflowId, array $performers, int $aiCalls = 0): TaskState
	{
		$opened = $this->getByTask($taskId);
		if ($opened !== null)
		{
			return $opened;
		}

		$performers = $this->normalizePerformers($performers);
		if (!$performers)
		{
			throw new \InvalidArgumentException("The approval task {$taskId} has no performers to run for");
		}

		try
		{
			$added = TaskStateTable::add([
				'TASK_ID' => $taskId,
				'WORKFLOW_ID' => $workflowId,
				'PERFORMERS' => $performers,
				'PENDING_USER_ID' => $performers[0],
				'ANSWERS' => [],
				'AI_CALLS' => max(0, $aiCalls),
				'EXPECTED_HASH' => null,
				'PENDING_FINGERPRINT' => null,
				'WAIT_UNTIL' => null,
				'MODIFIED' => new DateTime(),
			]);

			if (!$added->isSuccess())
			{
				throw new \RuntimeException(implode('; ', $added->getErrorMessages()));
			}
		}
		catch (SqlQueryException)
		{
			// the primary key is the task, so a concurrent opening of the same one is refused by the
			// database; the row that refusal stood for is the state of this task and is read below
		}

		$stored = $this->getByTask($taskId);
		if ($stored === null)
		{
			throw new \RuntimeException("The state of the approval task {$taskId} could not be opened");
		}

		return $stored;
	}

	public function getByTask(int $taskId): ?TaskState
	{
		$row = TaskStateTable::getByPrimary($taskId)->fetch();

		return $row ? $this->hydrate($row) : null;
	}

	/**
	 * The callback of the queue of the module ai arrives with the hash the run gave it and with nothing
	 * else: it is the only way from an answer back to the task it belongs to.
	 */
	public function findByExpectedHash(string $hash): ?TaskState
	{
		if ($hash === '')
		{
			return null;
		}

		$row = TaskStateTable::getList([
			'filter' => ['=EXPECTED_HASH' => $hash],
			'order' => ['TASK_ID' => 'ASC'],
			'limit' => 1,
		])->fetch();

		return $row ? $this->hydrate($row) : null;
	}

	/**
	 * Counts one call to the model against the budget of the task and returns what it now stands at. The
	 * increment is made by the database, so parallel stages of the same task cannot spend one call twice;
	 * the value comes from a read after it, and under a race it may already hold a later increment - the
	 * budget stays faithful either way, because it is never written from what was read.
	 *
	 * @return int the calls spent on the task, zero for a task whose state is not open
	 */
	public function registerAiCall(int $taskId): int
	{
		$written = TaskStateTable::updateByFilter(
			['=TASK_ID' => $taskId],
			[
				'AI_CALLS' => new SqlExpression('?# + ?i', 'AI_CALLS', 1),
				'MODIFIED' => new DateTime(),
			],
		);

		if ($written === 0)
		{
			return 0;
		}

		$row = TaskStateTable::getByPrimary($taskId, ['select' => ['AI_CALLS']])->fetch();

		return $row ? (int)$row['AI_CALLS'] : 0;
	}

	/**
	 * Keeps the answers a stage received within itself, beside the ones the row already carries.
	 *
	 * A verdict that came back without the queue - the cache of the engine, a model of a box - is an
	 * answer like the one a callback brings, and only the row makes it survive the stage. Without it a
	 * run interrupted on a later question would meet the same condition on the next stage with nothing
	 * to answer it by and ask it again, at the price of a call (ADR, "Состояние разбора").
	 *
	 * An answer the row already has is left as it is: it is the one a callback claimed, and this is the
	 * same question either way.
	 *
	 * Written only while the row waits for nothing, which is where the stage that opened it stands. A row
	 * that already waits for an answer belongs to another stage, and the merge here reads before it
	 * writes: the guard is what keeps it from overwriting the answer that stage is about to claim.
	 *
	 * @param array<string, bool|null> $answers verdicts by the print of their question
	 * @return bool whether anything was written
	 */
	public function rememberAnswers(int $taskId, array $answers): bool
	{
		if (!$answers)
		{
			return false;
		}

		$state = $this->getByTask($taskId);
		if ($state === null || $state->isWaiting())
		{
			return false;
		}

		$merged = $state->answers;
		foreach ($answers as $fingerprint => $verdict)
		{
			$fingerprint = (string)$fingerprint;
			if ($fingerprint !== '' && !array_key_exists($fingerprint, $merged))
			{
				$merged[$fingerprint] = $verdict;
			}
		}

		if ($merged === $state->answers)
		{
			return false;
		}

		return TaskStateTable::updateByFilter(
			[
				'=TASK_ID' => $taskId,
				'=EXPECTED_HASH' => null,
			],
			[
				'ANSWERS' => $this->encodeJson('ANSWERS', $this->packAnswers($merged)),
				'MODIFIED' => new DateTime(),
			],
		) > 0;
	}

	/**
	 * Removes the state of the task: the run is over for every performer of it. Called by the stage that
	 * decided the task without knowing whether a row was ever opened, hence no answer and no complaint
	 * about a task that has none.
	 */
	public function close(int $taskId): void
	{
		TaskStateTable::deleteByFilter(['=TASK_ID' => $taskId]);
	}

	/**
	 * Takes the wait of the question just sent, and only from the row standing on this performer and
	 * waiting for nothing: a row that already waits for an answer has a stage of its own on the way, and
	 * a second hash on it would leave one of the two answers with nothing to match.
	 *
	 * The print of the question is stored beside the hash, because the callback of the queue brings the
	 * hash alone and the answer it carries belongs to the question.
	 */
	public function markAsked(
		int $taskId,
		int $userId,
		string $hash,
		string $fingerprint,
		DateTime $waitUntil,
	): bool
	{
		if ($hash === '' || $fingerprint === '')
		{
			return false;
		}

		return TaskStateTable::updateByFilter(
			[
				'=TASK_ID' => $taskId,
				'=PENDING_USER_ID' => $userId,
				'=EXPECTED_HASH' => null,
			],
			[
				'EXPECTED_HASH' => $hash,
				'PENDING_FINGERPRINT' => $fingerprint,
				'WAIT_UNTIL' => $waitUntil,
				'MODIFIED' => new DateTime(),
			],
		) > 0;
	}

	/**
	 * Writes the answer of the question the row is waiting for and releases the wait. Only the row still
	 * waiting for this very hash is written, so of a second callback, of a failure following a success
	 * and of a watchdog following both, exactly one is the one that continues the run.
	 *
	 * A null verdict is stored as an answer of its own: the rule it belongs to gives no outcome either
	 * way, and a missing answer would make the next stage ask the same question again.
	 */
	public function claimAnswer(int $taskId, string $hash, string $fingerprint, ?bool $verdict): bool
	{
		if ($hash === '' || $fingerprint === '')
		{
			return false;
		}

		$state = $this->getByTask($taskId);
		if ($state === null)
		{
			return false;
		}

		$answers = $state->answers;
		$answers[$fingerprint] = $verdict;

		return TaskStateTable::updateByFilter(
			[
				'=TASK_ID' => $taskId,
				'=EXPECTED_HASH' => $hash,
			],
			[
				'ANSWERS' => $this->encodeJson('ANSWERS', $this->packAnswers($answers)),
				'EXPECTED_HASH' => null,
				'PENDING_FINGERPRINT' => null,
				'WAIT_UNTIL' => null,
				'MODIFIED' => new DateTime(),
			],
		) > 0;
	}

	/**
	 * Steps away from the performer the run stands on and hands it to the next one, dropping the row once
	 * no performer is left. The expected hash is the precondition of the step: a hash means "only while
	 * the row still waits for this answer", which is what the watchdog of an interrupted run asks for,
	 * and null means "only while it waits for nothing" - the ordinary hand-over made by a stage that
	 * ended without an outcome. A row that got its verdict in time is therefore left alone.
	 */
	public function retreatFrom(int $taskId, int $userId, ?string $expectedHash): bool
	{
		$state = $this->getByTask($taskId);
		if ($state === null || $state->pendingUserId !== $userId || !in_array($userId, $state->performers, true))
		{
			return false;
		}

		$guard = [
			'=TASK_ID' => $taskId,
			'=PENDING_USER_ID' => $userId,
			'=EXPECTED_HASH' => $expectedHash === '' ? null : $expectedHash,
		];

		$remaining = array_values(array_filter(
			$state->performers,
			static fn(int $performerId) => $performerId !== $userId,
		));

		if (!$remaining)
		{
			return TaskStateTable::deleteByFilterAndCount($guard) > 0;
		}

		return TaskStateTable::updateByFilter($guard, [
			'PERFORMERS' => $this->encodeJson('PERFORMERS', $remaining),
			'PENDING_USER_ID' => $remaining[0],
			'EXPECTED_HASH' => null,
			'PENDING_FINGERPRINT' => null,
			'WAIT_UNTIL' => null,
			'MODIFIED' => new DateTime(),
		]) > 0;
	}

	private function hydrate(array $row): TaskState
	{
		$expectedHash = $row['EXPECTED_HASH'] ?? null;
		$fingerprint = $row['PENDING_FINGERPRINT'] ?? null;
		$waitUntil = $row['WAIT_UNTIL'] ?? null;
		$pendingUserId = (int)($row['PENDING_USER_ID'] ?? 0);

		return new TaskState(
			taskId: (int)$row['TASK_ID'],
			workflowId: (string)$row['WORKFLOW_ID'],
			performers: $this->normalizePerformers(is_array($row['PERFORMERS'] ?? null) ? $row['PERFORMERS'] : []),
			pendingUserId: $pendingUserId > 0 ? $pendingUserId : null,
			answers: $this->unpackAnswers(is_array($row['ANSWERS'] ?? null) ? $row['ANSWERS'] : []),
			aiCalls: (int)($row['AI_CALLS'] ?? 0),
			expectedHash: ($expectedHash === null || $expectedHash === '') ? null : (string)$expectedHash,
			waitUntil: $waitUntil instanceof DateTime ? $waitUntil : null,
			pendingFingerprint: ($fingerprint === null || $fingerprint === '') ? null : (string)$fingerprint,
		);
	}

	/**
	 * @param array<string, bool|null> $answers
	 * @return array<string, string|null>
	 */
	private function packAnswers(array $answers): array
	{
		$packed = [];
		foreach ($answers as $fingerprint => $verdict)
		{
			$packed[(string)$fingerprint] = match ($verdict)
			{
				true => self::ANSWER_YES,
				false => self::ANSWER_NO,
				default => null,
			};
		}

		return $packed;
	}

	/**
	 * @return array<string, bool|null>
	 */
	private function unpackAnswers(array $stored): array
	{
		$answers = [];
		foreach ($stored as $fingerprint => $verdict)
		{
			$answers[(string)$fingerprint] = match ($verdict)
			{
				self::ANSWER_YES => true,
				self::ANSWER_NO => false,
				default => null,
			};
		}

		return $answers;
	}

	/**
	 * A conditional write goes by table name and knows nothing of the field map, so a serialized value
	 * has to arrive already encoded. The encoder of the field itself does it, so the write and the read
	 * of the column stay one decision.
	 */
	private function encodeJson(string $fieldName, array $value): string
	{
		/** @var ArrayField $field */
		$field = TaskStateTable::getEntity()->getField($fieldName);

		return (string)$field->encode($value);
	}

	/**
	 * @return int[]
	 */
	private function normalizePerformers(array $performers): array
	{
		$normalized = [];
		foreach ($performers as $performerId)
		{
			if ((int)$performerId > 0)
			{
				$normalized[] = (int)$performerId;
			}
		}

		return array_values(array_unique($normalized));
	}
}
