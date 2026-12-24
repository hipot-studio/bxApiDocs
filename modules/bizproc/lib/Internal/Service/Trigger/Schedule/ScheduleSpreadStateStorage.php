<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Trigger\Schedule;

use Bitrix\Main\Application;

/**
 * Keeps the state of the spread start of the portal in one row of the options table.
 *
 * The row is read and written past Option on purpose. Option answers from a cache filled once per process, while
 * the receivers of the queue live long and change the state of each other; and Option::set() drops the cache of
 * every option of the module, which a write on each start would do several times a minute. So the option must not
 * be read through Option: its cached value is stale.
 */
class ScheduleSpreadStateStorage
{
	public const MODULE_ID = 'bizproc';
	public const OPTION_STATE = 'schedule_spread_state';

	public const LOCK_TIMEOUT = 10;

	private const TABLE = 'b_option';

	/**
	 * @param string $name name of the option row; the state of the portal is kept under the default one
	 */
	public function __construct(
		private readonly string $name = self::OPTION_STATE,
	)
	{
	}

	/**
	 * @param int $timeout seconds to wait for the lock held by another process
	 */
	public function lock(int $timeout = self::LOCK_TIMEOUT): bool
	{
		return Application::getConnection()->lock($this->getLockName(), $timeout);
	}

	public function unlock(): void
	{
		try
		{
			Application::getConnection()->unlock($this->getLockName());
		}
		catch (\Throwable)
		{
			// the lock goes away with the connection anyway
		}
	}

	public function read(): ?string
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$row = $connection->query(
				'SELECT ' . $helper->quote('VALUE')
				. ' FROM ' . $helper->quote(self::TABLE)
				. " WHERE MODULE_ID = '" . self::MODULE_ID . "' AND NAME = '" . $helper->forSql($this->name) . "'"
			)->fetch();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		return $row ? (string)$row['VALUE'] : null;
	}

	public function write(string $value): void
	{
		$connection = Application::getConnection();
		$sql = $connection->getSqlHelper()->prepareMerge(
			self::TABLE,
			['MODULE_ID', 'NAME'],
			['MODULE_ID' => self::MODULE_ID, 'NAME' => $this->name, 'VALUE' => $value],
			['VALUE' => $value],
		);
		$connection->queryExecute(current($sql));
	}

	private function getLockName(): string
	{
		return self::MODULE_ID . '_' . $this->name;
	}
}
