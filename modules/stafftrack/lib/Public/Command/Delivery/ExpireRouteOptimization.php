<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\StaffTrack\Internal\Repository\Delivery\OptimizationRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;

/**
 * The read of the outcome of a calculation still running at its deadline writes «не удалось» (PRD Д-17): after the
 * deadline nothing is applied any more. The write goes under the lock of the runs of the date and only over a running
 * calculation, so the job applying the order in a transaction with its outcome and this write never both write:
 * whatever writes first is the outcome. Without the lock the write is still conditional.
 */
class ExpireRouteOptimization
{
	public function execute(int $id): void
	{
		$optimizations = new OptimizationRepository();
		$optimization = $optimizations->get($id);
		if (
			$optimization === null
			|| $optimization['status'] !== OptimizationRepository::STATUS_RUNNING
			|| $this->time() < $optimization['startedAt'] + RunRouteOptimization::DEADLINE_SECONDS
		)
		{
			return;
		}

		$runs = new RunRepository();
		$run = $runs->findShared($optimization['date']);
		$isLocked = $run !== null && $runs->lock($run['id']);
		try
		{
			$optimizations->finish($id, OptimizationRepository::STATUS_FAILED);
		}
		finally
		{
			if ($isLocked)
			{
				$runs->unlock($run['id']);
			}
		}
	}

	/**
	 * Now, a timestamp.
	 */
	protected function time(): int
	{
		return time();
	}
}
