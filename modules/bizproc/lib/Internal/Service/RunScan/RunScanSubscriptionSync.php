<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Infrastructure\Agent\RunScanSubscriptionCleanupAgent;
use Bitrix\Bizproc\Internal\Model\RunScan\RunScanRefusalTable;
use Bitrix\Bizproc\Internal\Model\RunScan\RunScanSubscriptionTable;
use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanSourceStateRepository;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanConditions;
use Bitrix\Main\Application;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;

/**
 * Keeps the subscriptions of the scanner in line with the published scanner nodes of a handler template, in the
 * write of its trigger rows (rule О3):
 * - a new node, or a node whose rules changed, counts its idle time from now; the row and its id stay, so the
 *   episodes that fired are not fired again; a deferral is of the run and its episode, not of the node, so it stays;
 *   the runs the cursor of the source has walked past are read again by a new circle of its queue;
 * - a node published again without a change keeps its moment of counting;
 * - a node removed, turned off, retyped, or a template turned off or deleted loses its row together with its
 *   marks and the refusals of its pairs (a long-lived node's marks beyond a portion go by a cleanup of their own):
 *   turning it on again gives a new id and counts from that moment.
 */
final class RunScanSubscriptionSync
{
	private const MODULE_ID = 'bizproc';

	private readonly RunScanTriggerResolver $resolver;
	private readonly RunScanSourceStateRepository $sourceStates;

	public function __construct(?RunScanTriggerResolver $resolver = null)
	{
		$this->resolver = $resolver ?? new RunScanTriggerResolver();
		$this->sourceStates = new RunScanSourceStateRepository();
	}

	/**
	 * @param list<array{TRIGGER_NAME: string, TRIGGER_TYPE: string, APPLY_RULES: array}> $triggers the active
	 * trigger nodes of the template as its trigger rows are written
	 * @param list<string> $changedNames the nodes whose rows the write has created or changed
	 */
	public function sync(
		int $templateId,
		bool $active,
		array $triggers,
		array $changedNames,
		?DateTime $now = null,
	): void
	{
		if ($templateId <= 0)
		{
			return;
		}

		if (!$active)
		{
			$this->removeTemplate($templateId);

			return;
		}

		$now ??= new DateTime();
		$nodes = $this->collectScanNodes($triggers);
		$changedNames = array_map('strval', $changedNames);

		$goneIds = [];
		foreach ($this->getRows($templateId) as $name => $row)
		{
			$node = $nodes[$name] ?? null;
			if ($node === null || $node['type'] !== (string)$row['TRIGGER_TYPE'])
			{
				$goneIds[] = (int)$row['ID'];

				continue;
			}

			unset($nodes[$name]);

			$isChanged =
				// a numeric name of a node is an integer key of the rows
				in_array((string)$name, $changedNames, true)
				|| !self::isSameConditions($row, $node['conditions'])
			;
			if ($isChanged)
			{
				$this->update((int)$row['ID'], $node['conditions'], $now);
				$this->sourceStates->markCircleDue($node['type']);
			}
		}

		$this->deleteSubscriptions($goneIds);

		foreach ($nodes as $name => $node)
		{
			$this->add($templateId, (string)$name, $node['type'], $node['conditions'], $now);
			$this->sourceStates->markCircleDue($node['type']);
		}
	}

	public function removeTemplate(int $templateId): void
	{
		if ($templateId <= 0)
		{
			return;
		}

		$this->deleteSubscriptions(array_map('intval', array_column($this->getRows($templateId), 'ID')));
	}

	/**
	 * A subscription goes with the refusals of its pairs and its marks at once: a node turned on again is a new
	 * subscription and owes nothing to the episodes of the old one. The marks may be many - the deliveries of a
	 * long-lived node - so the write that saves the template deletes one portion of them a subscription, and the rest
	 * goes by the cleanup of the subscription, an agent of its own ({@see RunScanSubscriptionCleanupAgent}). The marks
	 * left close nothing meanwhile, as no subscription of a source has their id.
	 *
	 * @param list<int> $ids
	 */
	private function deleteSubscriptions(array $ids): void
	{
		if ($ids === [])
		{
			return;
		}

		$portion = (new RunScanSettings())->getSubscriptionCleanupPortion();
		$cleanup = new RunScanCleanup();
		$marksLeft = [];
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			foreach ($ids as $id)
			{
				if ($cleanup->deleteMarksOfSubscription($id, $portion, 1))
				{
					$marksLeft[] = $id;
				}
			}
			RunScanRefusalTable::deleteByFilter(['@SUBSCRIPTION_ID' => $ids]);
			RunScanSubscriptionTable::deleteByFilter(['@ID' => $ids]);
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (TransactionException)
			{
				// a nested transaction is rolled back to its savepoint, and the cause is the one thrown below
			}

			throw $exception;
		}

		$this->scheduleMarksCleanup($marksLeft);
	}

	/**
	 * A cleanup that is not scheduled leaves the marks to the cleanup of the whole table, which finds the marks of
	 * gone subscriptions as well: the save of the template does not fail for it.
	 *
	 * @param list<int> $ids
	 */
	private function scheduleMarksCleanup(array $ids): void
	{
		$interval = (new RunScanSettings())->getCleanupContinueSeconds();
		foreach ($ids as $id)
		{
			try
			{
				\CAgent::AddAgent(
					name: RunScanSubscriptionCleanupAgent::getName($id),
					module: self::MODULE_ID,
					interval: $interval,
					existError: false,
				);
			}
			catch (\Throwable $exception)
			{
				Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			}
		}
	}

	/**
	 * @return array<string, array{type: string, conditions: RunScanConditions}> by name of the node
	 */
	private function collectScanNodes(array $triggers): array
	{
		$nodes = [];
		foreach ($triggers as $trigger)
		{
			$name = (string)($trigger['TRIGGER_NAME'] ?? '');
			$type = (string)($trigger['TRIGGER_TYPE'] ?? '');
			if ($name === '' || $type === '' || !$this->resolver->isScanTrigger($type))
			{
				continue;
			}

			$applyRules = is_array($trigger['APPLY_RULES'] ?? null) ? $trigger['APPLY_RULES'] : [];
			try
			{
				$conditions = $this->resolver->getConditions($type, $applyRules);
			}
			catch (\Throwable $exception)
			{
				// a node whose rules cannot be read subscribes nothing, and the save of the template goes on
				Application::getInstance()->getExceptionHandler()->writeToLog($exception);
				$conditions = null;
			}

			if ($conditions !== null)
			{
				$nodes[$name] = ['type' => $type, 'conditions' => $conditions];
			}
		}

		return $nodes;
	}

	/**
	 * @return array<string, array> by name of the node
	 */
	private function getRows(int $templateId): array
	{
		$rows = RunScanSubscriptionTable::query()
			->setSelect(['ID', 'TRIGGER_NAME', 'TRIGGER_TYPE', 'THRESHOLD_SECONDS', 'PARAMS'])
			->where('HANDLER_TEMPLATE_ID', $templateId)
			->fetchAll()
		;

		return array_column($rows, null, 'TRIGGER_NAME');
	}

	private function add(
		int $templateId,
		string $name,
		string $type,
		RunScanConditions $conditions,
		DateTime $now,
	): void
	{
		$result = RunScanSubscriptionTable::add([
			'HANDLER_TEMPLATE_ID' => $templateId,
			'TRIGGER_NAME' => $name,
			'TRIGGER_TYPE' => $type,
			'THRESHOLD_SECONDS' => $conditions->thresholdSeconds,
			'PARAMS' => $conditions->params,
			'COUNTED_FROM' => $now,
		]);

		if (!$result->isSuccess())
		{
			throw new SystemException(
				"Cannot subscribe the scanner node {$name} of the template {$templateId}: "
				. implode('; ', $result->getErrorMessages())
			);
		}
	}

	private function update(int $id, RunScanConditions $conditions, DateTime $now): void
	{
		$result = RunScanSubscriptionTable::update($id, [
			'THRESHOLD_SECONDS' => $conditions->thresholdSeconds,
			'PARAMS' => $conditions->params,
			'COUNTED_FROM' => $now,
		]);

		if (!$result->isSuccess())
		{
			throw new SystemException(
				"Cannot update the subscription {$id} of the scanner: " . implode('; ', $result->getErrorMessages())
			);
		}
	}

	private static function isSameConditions(array $row, RunScanConditions $conditions): bool
	{
		$storedParams = is_array($row['PARAMS'] ?? null) ? $row['PARAMS'] : [];

		return
			(int)$row['THRESHOLD_SECONDS'] === $conditions->thresholdSeconds
			&& self::normalizeParams($storedParams) === self::normalizeParams($conditions->params)
		;
	}

	/**
	 * The order of the keys of the params is no change of the conditions.
	 */
	private static function normalizeParams(array $params): array
	{
		ksort($params);

		return array_map(
			static fn(mixed $item): mixed => is_array($item) ? self::normalizeParams($item) : $item,
			$params,
		);
	}
}
