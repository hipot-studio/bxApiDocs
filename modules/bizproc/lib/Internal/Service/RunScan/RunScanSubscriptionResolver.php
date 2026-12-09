<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Model\RunScan\RunScanSubscriptionTable;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanConditions;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanSubscription;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlSubscription;
use Bitrix\Bizproc\Public\Service\ProcessControl\ProcessControlEventService;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Type\DateTime;

/**
 * The subscriptions of a pass: the rows of the scanner the base reports a subscription for, with the source
 * templates resolved. The base is asked by the kind of event the node of a type names; the subscriptions of the
 * other types of the kind are dropped.
 *
 * - A row without a subscription of the base, and a subscription of the base without a row, take no part.
 * - A subscription counted from later than now - N has no idle run yet and is skipped.
 * - The sources are the templates of the new editor only: the scope "any template" is the active ones, a list of
 *   the base loses the templates of the old editor and of robots.
 * - The order is the one of the round of the pass: never served first, then the longest unserved.
 */
final class RunScanSubscriptionResolver
{
	private const TEMPLATE_CACHE_TTL = 3600;

	private readonly RunScanTriggerResolver $triggers;

	public function __construct(
		private readonly ProcessControlEventService $service,
		?RunScanTriggerResolver $triggers = null,
	)
	{
		$this->triggers = $triggers ?? new RunScanTriggerResolver();
	}

	/**
	 * @return list<RunScanPassSubscription>
	 */
	public function resolve(DateTime $now): array
	{
		$rows = $this->getRows();
		if ($rows === [])
		{
			return [];
		}

		$baseSubscriptions = $this->getBaseSubscriptions(array_unique(array_column($rows, 'TRIGGER_TYPE')));
		$templates = null;

		$resolved = [];
		foreach ($rows as $row)
		{
			$baseSubscription = $baseSubscriptions[self::address($row['HANDLER_TEMPLATE_ID'], $row['TRIGGER_NAME'])]
				?? null
			;
			$thresholdSeconds = (int)$row['THRESHOLD_SECONDS'];
			if ($baseSubscription === null || $thresholdSeconds < 1)
			{
				continue;
			}

			$countedFrom = $row['COUNTED_FROM'];
			$isFresh =
				!($countedFrom instanceof DateTime)
				|| $countedFrom->getTimestamp() > $now->getTimestamp() - $thresholdSeconds
			;
			if ($isFresh)
			{
				continue;
			}

			$templates ??= $this->getNodesTemplates();
			$sourceTemplateIds =
				$baseSubscription->isAnyScope
					? $templates['active']
					: array_values(array_intersect(
						array_map('intval', $baseSubscription->sourceTemplateIds),
						$templates['all'],
					))
			;
			if ($sourceTemplateIds === [])
			{
				continue;
			}

			$id = (int)$row['ID'];
			$params = is_array($row['PARAMS'] ?? null) ? $row['PARAMS'] : [];
			$resolved[] = new RunScanPassSubscription(
				new RunScanSubscription(
					$id,
					(int)$row['HANDLER_TEMPLATE_ID'],
					(string)$row['TRIGGER_NAME'],
					(string)$row['TRIGGER_TYPE'],
					new RunScanConditions($thresholdSeconds, $params),
					$sourceTemplateIds,
					$countedFrom,
				),
				$baseSubscription,
				$row['SERVED_AT'] instanceof DateTime ? $row['SERVED_AT'] : null,
				isset($row['DENIED_HASH']) ? (string)$row['DENIED_HASH'] : null,
			);
		}

		usort($resolved, self::compareTurn(...));

		return $resolved;
	}

	private static function compareTurn(RunScanPassSubscription $left, RunScanPassSubscription $right): int
	{
		$leftServed = $left->servedAt?->getTimestamp() ?? PHP_INT_MIN;
		$rightServed = $right->servedAt?->getTimestamp() ?? PHP_INT_MIN;

		return [$leftServed, $left->getId()] <=> [$rightServed, $right->getId()];
	}

	private function getRows(): array
	{
		return RunScanSubscriptionTable::query()
			->setSelect([
				'ID',
				'HANDLER_TEMPLATE_ID',
				'TRIGGER_NAME',
				'TRIGGER_TYPE',
				'THRESHOLD_SECONDS',
				'PARAMS',
				'COUNTED_FROM',
				'SERVED_AT',
				'DENIED_HASH',
			])
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;
	}

	/**
	 * @param array<string> $triggerTypes
	 * @return array<string, ProcessControlSubscription> by address of the node
	 */
	private function getBaseSubscriptions(array $triggerTypes): array
	{
		/** @var array<string, list<ProcessControlSubscription>> $byKind */
		$byKind = [];
		$subscriptions = [];
		foreach ($triggerTypes as $triggerType)
		{
			$kind = $this->triggers->getEventKind((string)$triggerType);
			if ($kind === null)
			{
				continue;
			}

			$byKind[$kind->value] ??= $this->service->getSubscriptions($kind);
			foreach ($byKind[$kind->value] as $subscription)
			{
				if ($subscription->triggerType !== (string)$triggerType)
				{
					continue;
				}

				$address = self::address($subscription->handlerTemplateId, $subscription->triggerName);
				$subscriptions[$address] = $subscription;
			}
		}

		return $subscriptions;
	}

	/**
	 * The templates of the new editor. The list is cached: a save of a template cleans the cache of its table.
	 *
	 * @return array{all: list<int>, active: list<int>}
	 */
	private function getNodesTemplates(): array
	{
		$rows = WorkflowTemplateTable::query()
			->setSelect(['ID', 'ACTIVE'])
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->setOrder(['ID' => 'ASC'])
			->setCacheTtl(self::TEMPLATE_CACHE_TTL)
			->fetchAll()
		;

		$templates = ['all' => [], 'active' => []];
		foreach ($rows as $row)
		{
			$templates['all'][] = (int)$row['ID'];
			if ($row['ACTIVE'] === 'Y' || $row['ACTIVE'] === true)
			{
				$templates['active'][] = (int)$row['ID'];
			}
		}

		return $templates;
	}

	private static function address(mixed $handlerTemplateId, mixed $triggerName): string
	{
		return (int)$handlerTemplateId . ':' . $triggerName;
	}
}
