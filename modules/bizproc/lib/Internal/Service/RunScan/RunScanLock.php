<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;

/**
 * The named lock of a pass of the run scanner: one pass at a time on a portal. The lock belongs to the session
 * of the database, so a second hit meeting a pass that is running is refused at once instead of waiting for it.
 */
final class RunScanLock
{
	private const NAME = 'bizproc_run_scan_pass';

	private ?Connection $held = null;

	/**
	 * @param Connection|null $connection null - the default connection at the moment of acquiring
	 */
	public function __construct(private readonly ?Connection $connection = null)
	{
	}

	/**
	 * @return bool false - another session holds the lock: a pass is going on
	 */
	public function acquire(): bool
	{
		if ($this->held !== null)
		{
			return true;
		}

		$connection = $this->connection ?? Application::getConnection();
		if (!$connection->lock(self::NAME, 0))
		{
			return false;
		}

		$this->held = $connection;

		return true;
	}

	public function release(): void
	{
		if ($this->held === null)
		{
			return;
		}

		$this->held->unlock(self::NAME);
		$this->held = null;
	}
}
