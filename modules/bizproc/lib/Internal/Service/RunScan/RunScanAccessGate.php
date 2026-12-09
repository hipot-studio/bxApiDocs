<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Internal\Model\RunScan\RunScanSubscriptionTable;
use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanRefusalRepository;
use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanSourceStateRepository;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlAccessDecision;
use Bitrix\Bizproc\Public\Service\ProcessControl\ProcessControlEventService;
use Bitrix\Main\Type\DateTime;

/**
 * The access of the pairs "subscription - source template" decided before any run is read (rule О4): one call of
 * the base for every subscription of the pass, without the log of the base.
 *
 * - A refusal that is new opens the period of the pair and goes to the log once; a refusal already open is silent.
 * - A refused subscription takes no part in the pass, a denied source is dropped from the selection of its
 *   subscription: refusals use up no batch and no limit.
 * - A right that came back closes the period of the pair, and the pair takes part in this very pass. The runs of
 *   its template the cursor of the source walked past meanwhile are read again: by the catch-up of the pair, or by
 *   a new circle of the queue of the source for the whole subscription.
 */
final class RunScanAccessGate
{
	/** Subscriptions of the pass the open refusals are read for at once. */
	public const SUBSCRIPTIONS_PER_READ = 100;
	/** Rows of the open refusals a page reads. */
	public const REFUSALS_PER_READ = 1000;

	private readonly RunScanRefusalRepository $refusals;
	private readonly RunScanSourceStateRepository $sourceStates;

	/** @var array<string, int> */
	private array $refusedCounts = [];

	public function __construct(
		private readonly ProcessControlEventService $service,
		?RunScanRefusalRepository $refusals = null,
		private readonly int $subscriptionsPerRead = self::SUBSCRIPTIONS_PER_READ,
		private readonly int $refusalsPerRead = self::REFUSALS_PER_READ,
	)
	{
		$this->refusals = $refusals ?? new RunScanRefusalRepository();
		$this->sourceStates = new RunScanSourceStateRepository();
	}

	/**
	 * @param list<RunScanPassSubscription> $subscriptions
	 * @return list<RunScanPassSubscription> the allowed ones in the same order, with the allowed sources only
	 */
	public function filter(array $subscriptions, DateTime $now): array
	{
		$this->refusedCounts = [];
		if ($subscriptions === [])
		{
			return [];
		}

		$subscriptions = array_values($subscriptions);
		$decisions = $this->service->checkPublisherAccess(
			array_map(static fn(RunScanPassSubscription $item) => $item->base, $subscriptions),
			logRefusals: false,
		);

		$allowed = [];
		// a part of the subscriptions at a time, their open refusals a page of rows at a time: the refusals are
		// subscriptions times sources, and only the ones still refused are remembered - fewer than the denied
		// sources the decisions of the base hold anyway
		foreach (array_chunk($subscriptions, max(1, $this->subscriptionsPerRead), true) as $part)
		{
			$decided = [];
			foreach ($part as $key => $item)
			{
				$access = $decisions[$key] ?? null;
				// no decision is no right
				if ($access instanceof ProcessControlAccessDecision)
				{
					$decided[$item->getId()] = [$item, $access];
				}
			}

			// a decision the open refusals of the subscription are in line with already leaves them as they are:
			// they are not read at all
			$hashes = [];
			$toRead = [];
			$stillOpen = [];
			foreach ($decided as $id => [$item, $access])
			{
				$hashes[$id] = self::hashOf($item, $access);
				if ($item->deniedHash === $hashes[$id])
				{
					$stillOpen[$id] = self::refusedPairsOf($item, $access);
				}
				else
				{
					$toRead[$id] = $decided[$id];
				}
			}

			$stillOpen += $this->closeRestored($toRead, $now);
			$new = [];
			foreach ($decided as $id => [$item, $access])
			{
				$filtered = $this->apply($item, $access, $stillOpen[$id] ?? [], $new);
				if ($filtered !== null)
				{
					$allowed[] = $filtered;
				}
			}
			$this->openAll($new, $now);
			foreach (array_intersect_key($hashes, $toRead) as $id => $hash)
			{
				RunScanSubscriptionTable::update($id, ['DENIED_HASH' => $hash]);
			}
		}

		return $allowed;
	}

	/**
	 * The hash of the decision of the base on the access of a subscription: the refusal of the whole subscription, or
	 * the sources of it denied.
	 */
	private static function hashOf(RunScanPassSubscription $item, ProcessControlAccessDecision $access): string
	{
		if ($access->refusal !== null)
		{
			return md5('refused' . "\0" . $access->refusal);
		}

		$denied = array_map('intval', array_intersect(
			$item->subscription->sourceTemplateIds,
			$access->deniedSourceTemplateIds,
		));
		sort($denied);

		return md5('denied' . "\0" . implode(',', $denied));
	}

	/**
	 * The pairs the decision refuses, open since the decision is the one the refusals are in line with.
	 *
	 * @return array<int, true>
	 */
	private static function refusedPairsOf(RunScanPassSubscription $item, ProcessControlAccessDecision $access): array
	{
		if ($access->refusal !== null)
		{
			return [RunScanRefusalRepository::WHOLE_SUBSCRIPTION => true];
		}

		return array_fill_keys(
			array_map('intval', array_intersect(
				$item->subscription->sourceTemplateIds,
				$access->deniedSourceTemplateIds,
			)),
			true,
		);
	}

	/**
	 * Reads the open refusals of the subscriptions page by page: a pair whose right came back closes its period - a
	 * catch-up for a source, a new circle of the source for the whole subscription.
	 *
	 * @param array<int, array{RunScanPassSubscription, ProcessControlAccessDecision}> $decided by id of a subscription
	 * @return array<int, array<int, true>> the refusals still open by source template by subscription
	 */
	private function closeRestored(array $decided, DateTime $now): array
	{
		if ($decided === [])
		{
			return [];
		}

		$denied = [];
		foreach ($decided as $id => [, $access])
		{
			$denied[$id] = $access->refusal !== null ? null : array_fill_keys($access->deniedSourceTemplateIds, true);
		}

		$stillOpen = [];
		$after = [0, 0];
		$limit = max(1, $this->refusalsPerRead);
		do
		{
			$page = $this->refusals->getOpenPage(array_keys($decided), $after[0], $after[1], $limit);
			$restored = [];
			foreach ($page as [$id, $sourceTemplateId])
			{
				$after = [$id, $sourceTemplateId];
				if ($denied[$id] === null)
				{
					// a refused subscription keeps the refusals of its pairs as they are
					if ($sourceTemplateId === RunScanRefusalRepository::WHOLE_SUBSCRIPTION)
					{
						$stillOpen[$id][$sourceTemplateId] = true;
					}

					continue;
				}

				if (isset($denied[$id][$sourceTemplateId]))
				{
					$stillOpen[$id][$sourceTemplateId] = true;
				}
				elseif ($sourceTemplateId === RunScanRefusalRepository::WHOLE_SUBSCRIPTION)
				{
					$this->refusals->remove($id, $sourceTemplateId);
					$this->sourceStates->markCircleDue($decided[$id][0]->getTriggerType());
				}
				else
				{
					$restored[$id][] = $sourceTemplateId;
				}
			}

			foreach ($restored as $id => $sourceTemplateIds)
			{
				$this->refusals->startCatchUps($id, $sourceTemplateIds, $now);
			}
		}
		while (count($page) === $limit);

		return $stillOpen;
	}

	/**
	 * @return array<string, int> the pairs refused in the last filter by type of the node, the open periods included
	 */
	public function getRefusedCounts(): array
	{
		return $this->refusedCounts;
	}

	/**
	 * @param array<int, true> $stillOpen the open refusals of the subscription still refused, by source template
	 * @param list<array{RunScanPassSubscription, int, string}> $new the refusals new to the pass, added to
	 */
	private function apply(
		RunScanPassSubscription $item,
		ProcessControlAccessDecision $access,
		array $stillOpen,
		array &$new,
	): ?RunScanPassSubscription
	{
		if ($access->refusal !== null)
		{
			$this->open($item, RunScanRefusalRepository::WHOLE_SUBSCRIPTION, $access->refusal, $stillOpen, $new);

			return null;
		}

		$sources = $item->subscription->sourceTemplateIds;
		$denied = array_values(array_intersect($sources, $access->deniedSourceTemplateIds));
		if ($denied === [])
		{
			return $item;
		}

		foreach ($denied as $sourceTemplateId)
		{
			$this->open($item, $sourceTemplateId, ProcessControlTrigger::REFUSAL_ACCESS_DENIED, $stillOpen, $new);
		}

		$allowedSources = array_values(array_diff($sources, $denied));

		return $allowedSources === [] ? null : $item->withSourceTemplateIds($allowedSources);
	}

	/**
	 * @param array<int, true> $stillOpen
	 * @param list<array{RunScanPassSubscription, int, string}> $new
	 */
	private function open(
		RunScanPassSubscription $item,
		int $sourceTemplateId,
		string $code,
		array $stillOpen,
		array &$new,
	): void
	{
		$type = $item->getTriggerType();
		$this->refusedCounts[$type] = ($this->refusedCounts[$type] ?? 0) + 1;

		if (!isset($stillOpen[$sourceTemplateId]))
		{
			$new[] = [$item, $sourceTemplateId, $code];
		}
	}

	/**
	 * Opens the periods of the refusals new to the pass by batch, and logs each of them once.
	 *
	 * @param list<array{RunScanPassSubscription, int, string}> $new
	 */
	private function openAll(array $new, DateTime $now): void
	{
		if ($new === [])
		{
			return;
		}

		$this->refusals->addAll(
			array_map(
				static fn(array $refusal): array => [$refusal[0]->getId(), $refusal[1], $refusal[2]],
				$new,
			),
			$now,
		);
		foreach ($new as [$item, $sourceTemplateId, $code])
		{
			$this->service->logRefusal($code, [
				'handlerTemplateId' => $item->base->handlerTemplateId,
				'triggerName' => $item->base->triggerName,
				'sourceWorkflowId' => null,
				'sourceTemplateId' => $sourceTemplateId > 0 ? $sourceTemplateId : null,
				'kind' => $item->base->kind->value,
			]);
		}
	}
}
