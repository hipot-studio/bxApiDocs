<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\RunScan;

use Bitrix\Bizproc\Internal\Model\RunScan\RunScanMarkTable;

/**
 * The marks that close candidates of a portion of runs ({@see RunScanMarkRepository::findClosing()}): a run excluded
 * for every subscription, an episode deferred for the subscriptions that take the deferral, an episode closed for one
 * subscription. An episode is told by the key of its mark ({@see RunScanMarkKey::hash()}), the type of the node in it.
 */
final class RunScanClosingMarks
{
	/** @var array<string, true> */
	private array $excluded = [];

	/** @var array<string, true> by run and key of the mark */
	private array $deferred = [];

	/** @var array<string, array<int, true>> the subscriptions an episode is closed for, by run and key of the mark */
	private array $closed = [];

	public function add(int $subscriptionId, string $workflowId, string $markKey, string $kind): void
	{
		if ($kind === RunScanMarkTable::KIND_EXCLUDED)
		{
			$this->excluded[$workflowId] = true;

			return;
		}
		if ($kind === RunScanMarkTable::KIND_DEFERRED)
		{
			$this->deferred[$workflowId . "\n" . $markKey] = true;

			return;
		}

		$this->closed[$workflowId . "\n" . $markKey][$subscriptionId] = true;
	}

	public function isExcluded(string $workflowId): bool
	{
		return isset($this->excluded[$workflowId]);
	}

	public function isDeferred(string $workflowId, string $markKey): bool
	{
		return isset($this->deferred[$workflowId . "\n" . $markKey]);
	}

	public function isClosed(int $subscriptionId, string $workflowId, string $markKey): bool
	{
		return isset($this->closed[$workflowId . "\n" . $markKey][$subscriptionId]);
	}

	/**
	 * @return array<int, true> the subscriptions the episode is closed for by their marks
	 */
	public function getClosedFor(string $workflowId, string $markKey): array
	{
		return $this->closed[$workflowId . "\n" . $markKey] ?? [];
	}
}
