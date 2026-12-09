<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Agent;

use Bitrix\Bizproc\Internal\Model\ProcessControl\ProcessControlRunStartedDoneTable;
use Bitrix\Bizproc\Internal\Service\ProcessControl\RunStarted\RunStartedReceiver;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Update\Stepper;

/**
 * Stepper deletes the marks of the event «создан запуск» already handed to the handlers once the queue can no longer
 * give their message back. The marks are written whatever the rollout flag says, so the flag is not consulted here
 * either.
 */
class ProcessControlRunStartedDoneCleanupAgent extends Stepper
{
	/**
	 * Days a mark is kept for. Strictly wider than the days the receiver still dispatches a message for: a message
	 * coming after its mark is taken away is past that horizon and starts no handler.
	 */
	public const RETENTION_DAYS = RunStartedReceiver::DISPATCH_HORIZON_DAYS + 1;

	private const RECORD_LIMIT = 500;

	protected static $moduleId = 'bizproc';

	/**
	 * Run stepper as agent, for periodic runs.
	 */
	public static function runAgent(): string
	{
		self::bind(0);

		return __METHOD__ . '();';
	}

	/**
	 * @inheritDoc
	 */
	public function execute(array &$option)
	{
		$deletedCount = self::deleteExpired(self::RECORD_LIMIT);

		return $deletedCount < self::RECORD_LIMIT ? self::FINISH_EXECUTION : self::CONTINUE_EXECUTION;
	}

	/**
	 * Deletes at most $limit expired marks and reports the size of the batch it took. Every mark the pass reads is
	 * deleted, so the next pass starts where this one stopped without a cursor.
	 */
	public static function deleteExpired(int $limit): int
	{
		$expiredBefore = (new DateTime())->add('-' . self::RETENTION_DAYS . ' days');

		$rows = ProcessControlRunStartedDoneTable::query()
			->setSelect(['WORKFLOW_ID'])
			->where('CREATED_AT', '<', $expiredBefore)
			->setLimit($limit)
			->fetchAll()
		;

		if ($rows === [])
		{
			return 0;
		}

		ProcessControlRunStartedDoneTable::deleteByFilter(['@WORKFLOW_ID' => array_column($rows, 'WORKFLOW_ID')]);

		return count($rows);
	}
}
