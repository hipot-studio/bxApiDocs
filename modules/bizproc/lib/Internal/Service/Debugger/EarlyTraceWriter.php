<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Debugger;

use Bitrix\Bizproc\Public\Feature\Debugger\ProcessDebuggerFlag;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;

/**
 * Stores the trace a hit has gathered right before a leaf node runs, so other hits see the start of the node
 * while it is still running. Only the stored own session of a production run is written, and only outside an
 * outer transaction: rows written inside it would stay invisible until its commit anyway. A failed write keeps
 * the rows in memory for the regular write and turns the early writes off for the rest of the life of the writer.
 */
final class EarlyTraceWriter
{
	private bool $isDisabled = false;

	/**
	 * @param \Closure(): bool|null $isFlagEnabled
	 * @param \Closure(): object|null $connection
	 */
	public function __construct(
		private readonly ?\Closure $isFlagEnabled = null,
		private readonly ?\Closure $connection = null,
	)
	{
	}

	public function writeBeforeNode(
		\CBPActivity $activity,
		string $workflowId,
		?DebugSessionServiceInterface $debugger,
	): void
	{
		if ($this->isDisabled || $debugger === null || $activity instanceof \CBPCompositeActivity)
		{
			return;
		}

		try
		{
			if (!$this->shouldWrite($workflowId, $debugger))
			{
				return;
			}

			$debugger->flushTraces();
		}
		catch (\Throwable)
		{
			$this->isDisabled = true;
		}
	}

	private function shouldWrite(string $workflowId, DebugSessionServiceInterface $debugger): bool
	{
		$session = $debugger->findDebugSession();
		if (
			$session === null
			|| $session->getWorkflowId() !== $workflowId
			|| $session->isTestRun()
			|| $session->isNew()
		)
		{
			return false;
		}

		return $this->isFlagEnabled() && !$this->isInTransaction();
	}

	private function isFlagEnabled(): bool
	{
		return $this->isFlagEnabled !== null
			? (bool)($this->isFlagEnabled)()
			: Feature::isEnabled(ProcessDebuggerFlag::class);
	}

	/** A driver that cannot tell whether a transaction is open is taken as being inside one. */
	private function isInTransaction(): bool
	{
		$connection = $this->connection !== null ? ($this->connection)() : Application::getConnection();
		if (!is_object($connection) || !method_exists($connection, 'isTransactionActive'))
		{
			return true;
		}

		return (bool)$connection->isTransactionActive();
	}
}
