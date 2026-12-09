<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Event\UserProcesses\OnCollectStartableProcessesEvent;

use Bitrix\Main\Event;

/**
 * Asks other modules for the processes the user may start from the catalog of processes.
 */
class OnCollectStartableProcessesEvent extends Event
{
	public const ON_COLLECT_STARTABLE_PROCESSES_EVENT = 'onCollectStartableProcesses';
	private const MODULE_ID = 'bizproc';

	/** @var StartableProcess[] */
	private array $processes = [];

	public function __construct(
		private readonly int $userId,
		private readonly string $searchString = '',
	)
	{
		parent::__construct(self::MODULE_ID, self::ON_COLLECT_STARTABLE_PROCESSES_EVENT);
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getSearchString(): string
	{
		return $this->searchString;
	}

	public function addProcesses(StartableProcess ...$processes): void
	{
		array_push($this->processes, ...$processes);
	}

	/**
	 * @return StartableProcess[]
	 */
	public function getProcesses(): array
	{
		return $this->processes;
	}
}
