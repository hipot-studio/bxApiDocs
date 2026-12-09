<?php

namespace Bitrix\Recyclebin\Update;

use Bitrix\Main\Config\Option;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Update\Stepper;
use Bitrix\Recyclebin\Internals\DataCodec;
use Bitrix\Recyclebin\Internals\DataCompressionDiagnostics;
use Bitrix\Recyclebin\Internals\DataStorage;
use Bitrix\Recyclebin\Internals\Models\RecyclebinDataTable;

/**
 * Moves the payload of legacy rows of b_recyclebin_data into DATA_COMPRESSED. The payload of a row
 * may be as large as the column, so the rows are read and moved one by one, a step moves a limited
 * number of bytes and the next step waits for a pause.
 *
 * The progress is told by ids: the table is too large to count its legacy rows.
 */
final class DataCompressionStepper extends Stepper
{
	/**
	 * The version of tasks that no longer reads DATA of its rows itself and finds the members of the tasks
	 * in the recycle bin by its own index: an older one would miss the compressed rows.
	 */
	public const TASKS_VERSION = '26.1400.0';

	private const IDS_LIMIT = 500;
	private const TIME_LIMIT = 5;
	private const BYTES_LIMIT = 4 * 1024 * 1024;
	private const PAUSE = 5;
	private const START_DELAY = 60;

	protected static $moduleId = 'recyclebin';

	private readonly \Closure $compressLegacyRow;

	/**
	 * Whether the updater and the installer of recyclebin turn compression on. With an older version of
	 * tasks installed they leave it off, and the updater of tasks calls start() once it is new enough.
	 */
	public static function canStart(): bool
	{
		return self::isTasksVersionSupported(
			ModuleManager::isModuleInstalled('tasks') ? (string)ModuleManager::getVersion('tasks') : null,
		);
	}

	/**
	 * @param string|null $tasksVersion Null when tasks is not installed.
	 */
	public static function isTasksVersionSupported(?string $tasksVersion): bool
	{
		return $tasksVersion === null || version_compare($tasksVersion, self::TASKS_VERSION, '>=');
	}

	/**
	 * Turns compression on and binds the stepper, so the legacy rows left since stop() are moved too.
	 */
	public static function start(): void
	{
		DataCodec::setCompressionEnabled(true);

		self::bind(self::START_DELAY);
	}

	/**
	 * Turns compression off and removes the agent of the stepper: start() resumes it from the first row.
	 */
	public static function stop(): void
	{
		DataCodec::setCompressionEnabled(false);

		foreach ([self::class, '\\' . self::class] as $className)
		{
			\CAgent::RemoveAgent($className . '::execAgent();', self::$moduleId);
			Option::delete('main.stepper.' . self::$moduleId, ['name' => $className]);
		}
	}

	/**
	 * @param \Closure(int, string): bool|null $compressLegacyRow Moves the payload of a legacy row,
	 *     DataStorage::compressLegacyRow() when omitted.
	 */
	public function __construct(?\Closure $compressLegacyRow = null)
	{
		$this->compressLegacyRow = $compressLegacyRow ?? DataStorage::compressLegacyRow(...);
	}

	public function execute(array &$option): bool
	{
		// an idle agent would run every second: start() binds the stepper again
		if (!DataCodec::isCompressionEnabled())
		{
			return self::FINISH_EXECUTION;
		}

		$startTime = microtime(true);
		$lastId = (int)($option['lastId'] ?? 0);

		if (!isset($option['startId']))
		{
			$option['startId'] = $lastId;
			$option['count'] = max($this->selectMaxId() - $lastId, 0);
		}

		$ids = $this->selectLegacyIds($lastId);
		if (empty($ids))
		{
			return self::FINISH_EXECUTION;
		}

		$deadline = $startTime + self::TIME_LIMIT;
		$bytes = 0;
		while ($this->compressRows($ids, $option, $bytes, $deadline) && count($ids) === self::IDS_LIMIT)
		{
			$ids = $this->selectLegacyIds((int)$option['lastId']);
		}

		$this->pause($startTime);

		return self::CONTINUE_EXECUTION;
	}

	private function selectMaxId(): int
	{
		$connection = RecyclebinDataTable::getEntity()->getConnection();
		$sqlHelper = $connection->getSqlHelper();

		// Raw SQL: the ORM adds NULLS FIRST/LAST to ORDER BY on PostgreSQL, so the index order is not used.
		// Return to the ORM query after task 759089.
		$sql = 'SELECT ID FROM ' . $sqlHelper->quote(RecyclebinDataTable::getTableName()) . ' ORDER BY ID DESC';
		$row = $connection->query($sqlHelper->getTopSql($sql, 1))->fetch();

		return $row ? (int)$row['ID'] : 0;
	}

	/**
	 * @return int[]
	 */
	private function selectLegacyIds(int $lastId): array
	{
		$connection = RecyclebinDataTable::getEntity()->getConnection();
		$sqlHelper = $connection->getSqlHelper();

		// Raw SQL: the ORM adds NULLS FIRST/LAST to ORDER BY on PostgreSQL, so the index order is not used.
		// Return to the ORM query after task 759089.
		$sql = 'SELECT ID FROM ' . $sqlHelper->quote(RecyclebinDataTable::getTableName())
			. ' WHERE ID > ' . $lastId . ' AND DATA_COMPRESSED IS NULL'
			. ' ORDER BY ID ASC'
		;
		$rows = $connection->query($sqlHelper->getTopSql($sql, self::IDS_LIMIT))->fetchAll();

		return array_map('intval', array_column($rows, 'ID'));
	}

	/**
	 * A row gone since the select is skipped by the conditional update, the cursor moves past it anyway.
	 * The budget of the step is checked after a row has been moved, so the last row of a step may run over it:
	 * a payload once read is not put off and read again.
	 *
	 * A row that fails stays legacy, readable as it was: the failure is logged and the cursor moves past it,
	 * so the stepper does not stop at the row forever. The step ends there, since the failure may have taken
	 * the connection down with it.
	 *
	 * @param int[] $ids
	 *
	 * @return bool Whether the step may go on past the rows.
	 */
	private function compressRows(array $ids, array &$option, int &$bytes, float $deadline): bool
	{
		foreach ($ids as $id)
		{
			$isRowDone = $this->compressRow($id, $bytes);
			$this->moveCursor($id, $option);

			if (!$isRowDone || $bytes >= self::BYTES_LIMIT || microtime(true) >= $deadline)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @return bool False when the row has failed.
	 */
	private function compressRow(int $id, int &$bytes): bool
	{
		$payload = null;
		$connectionType = '';
		try
		{
			$connectionType = RecyclebinDataTable::getEntity()->getConnection()->getType();
			$payload = DataStorage::getLegacyPayload($id);
			if ($payload !== null)
			{
				$bytes += strlen($payload);
				($this->compressLegacyRow)($id, $payload);
			}

			return true;
		}
		catch (\Throwable $exception)
		{
			DataCompressionDiagnostics::logFailure($id, $exception, $connectionType, null, $payload);

			return false;
		}
	}

	private function moveCursor(int $id, array &$option): void
	{
		$startId = (int)($option['startId'] ?? 0);

		$option['lastId'] = $id;
		$option['steps'] = $id - $startId;
		// a legacy row may have been added after the start
		$option['count'] = max((int)($option['count'] ?? 0), $option['steps']);
	}

	/**
	 * The period of the agent of a stepper is a second; the next step starts after the pause since this one
	 * has ended. The period is counted from the planned start of the run, so the step time is added.
	 *
	 * @see \CAgent::ExecuteAgents
	 */
	private function pause(float $startTime): void
	{
		global $pPERIOD;
		$pPERIOD = (int)ceil(microtime(true) - $startTime) + self::PAUSE;
	}
}
