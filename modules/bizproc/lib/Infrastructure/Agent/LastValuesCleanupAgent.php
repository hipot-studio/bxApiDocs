<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Agent;

use Bitrix\Bizproc\Internal\Config\LastValues;
use Bitrix\Bizproc\Internal\Model\LastValues\WorkflowLastValuesTable;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Update\Stepper;

/**
 * Stepper deletes expired trigger events and snapshots of finished classic runs. Runs regardless of the
 * capture flag: a portal with the mechanism turned off still has to lose its stored values.
 */
class LastValuesCleanupAgent extends Stepper
{
	private const RECORD_LIMIT = 100;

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
	 * Deletes event ids in bounded batches. An expired non-ready event stays as a barrier until all
	 * earlier events of its block/version are removed, so cleanup never reveals an older ready replay.
	 */
	public static function deleteExpired(int $limit): int
	{
		if ($limit <= 0)
		{
			return 0;
		}

		$config = new LastValues();
		$retentionBefore = (new DateTime())->add('-' . $config->getRetentionDays() . ' days');
		$pendingBefore = DateTime::createFromTimestamp(
			max($retentionBefore->getTimestamp(), time() - $config->getPendingTtl()),
		);
		$branches = self::expirationBranches($retentionBefore, $pendingBefore);
		$filter = ['LOGIC' => 'OR', ...array_column($branches, 'filter')];
		$rows = [];
		foreach ($branches as $branch)
		{
			$branchRows = WorkflowLastValuesTable::query()
				->setSelect([
					'ID', 'TEMPLATE_ID', 'BLOCK_ID', 'VERSION_KEY', 'VERSION_HASH', 'CAPTURE_KIND', 'CAPTURE_STATE',
				])
				->setFilter($branch['filter'])
				->setOrder($branch['order'])
				->setLimit($limit)
				->fetchAll()
			;
			foreach ($branchRows as $row)
			{
				$rows[(int)$row['ID']] = $row;
			}
		}
		ksort($rows);

		$deletedCount = 0;
		$expiredIds = [];
		foreach ($rows as $row)
		{
			if ($deletedCount + count($expiredIds) >= $limit)
			{
				break;
			}

			if ($row['CAPTURE_KIND'] !== 'trigger' || $row['CAPTURE_STATE'] === 'ready')
			{
				$expiredIds[] = (int)$row['ID'];

				continue;
			}

			if ($expiredIds !== [])
			{
				WorkflowLastValuesTable::deleteByFilter(['@ID' => $expiredIds, $filter]);
				$deletedCount += count($expiredIds);
				$expiredIds = [];
			}
			$remaining = $limit - $deletedCount;

			// Completion only accepts pending rows; this CAS closes that route before deleting predecessors.
			$changed = $row['CAPTURE_STATE'] === 'failed' ? 1 : WorkflowLastValuesTable::updateByFilter([
				'=ID' => (int)$row['ID'],
				'=CAPTURE_STATE' => $row['CAPTURE_STATE'],
				$filter,
			], ['CAPTURE_STATE' => 'failed']);
			if ($changed === 0)
			{
				continue;
			}

			$scope = [
				'=TEMPLATE_ID' => (int)$row['TEMPLATE_ID'],
				'=BLOCK_ID' => $row['BLOCK_ID'],
				'=VERSION_KEY' => $row['VERSION_KEY'],
				'=VERSION_HASH' => $row['VERSION_HASH'],
				'=CAPTURE_KIND' => 'trigger',
				'<=ID' => (int)$row['ID'],
			];
			$predecessors = WorkflowLastValuesTable::getList([
				'select' => ['ID'],
				'filter' => $scope,
				'order' => ['ID' => 'ASC'],
				'limit' => $remaining,
			])->fetchAll();
			$ids = array_column($predecessors, 'ID');
			if ($ids !== [])
			{
				WorkflowLastValuesTable::deleteByFilter($scope + ['@ID' => $ids]);
				$deletedCount += count($ids);
			}
		}

		if ($expiredIds !== [])
		{
			// Legacy terminal capture can still refresh a selected row, so repeat the deadline on delete.
			WorkflowLastValuesTable::deleteByFilter(['@ID' => $expiredIds, $filter]);
			$deletedCount += count($expiredIds);
		}

		return $deletedCount;
	}

	/**
	 * Each branch is a range over its own index and is read in the order of that index, so a batch never
	 * walks the rows that are still alive. TRIGGERED_AT is set on every trigger event and COMPLETED_AT on
	 * every terminal snapshot, so neither range has to look at NULL stamps.
	 *
	 * @return list<array{filter: array, order: array}>
	 */
	private static function expirationBranches(DateTime $retentionBefore, DateTime $pendingBefore): array
	{
		return [
			[
				'filter' => ['=CAPTURE_KIND' => 'terminal', '<COMPLETED_AT' => $retentionBefore],
				'order' => ['COMPLETED_AT' => 'ASC', 'ID' => 'ASC'],
			],
			[
				'filter' => ['=CAPTURE_KIND' => 'trigger', '<TRIGGERED_AT' => $retentionBefore],
				'order' => ['TRIGGERED_AT' => 'ASC', 'ID' => 'ASC'],
			],
			[
				'filter' => [
					'=CAPTURE_KIND' => 'trigger', '!=CAPTURE_STATE' => 'ready', '<TRIGGERED_AT' => $pendingBefore,
				],
				'order' => ['CAPTURE_STATE' => 'ASC', 'TRIGGERED_AT' => 'ASC', 'ID' => 'ASC'],
			],
		];
	}
}
