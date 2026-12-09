<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\RunScan;

use Bitrix\Bizproc\Internal\Model\RunScan\RunScanRefusalTable;
use Bitrix\Bizproc\Internal\Model\RunScan\RunScanSubscriptionTable;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;

/**
 * The access refusals of the pairs "subscription - source template". A row is the period of a refusal: it is
 * added once, when the refusal is new, and closed when the right comes back. Source 0 is the whole subscription.
 *
 * The row of a pair whose right came back turns into its catch-up: the runs of the template of the pair are read
 * again from the position the row keeps, and the row goes once they are read through. A catch-up is no refusal: a
 * new refusal of the pair turns it back into one, as a new period.
 */
final class RunScanRefusalRepository
{
	public const WHOLE_SUBSCRIPTION = RunScanRefusalTable::WHOLE_SUBSCRIPTION;
	private const PAIRS_PER_WRITE = 1000;

	/**
	 * @param list<int> $subscriptionIds
	 * @return array<int, array<int, string>> code of the refusal by source template by subscription
	 */
	public function getBySubscriptions(array $subscriptionIds): array
	{
		$subscriptionIds = array_values(array_unique(array_map('intval', $subscriptionIds)));
		if ($subscriptionIds === [])
		{
			return [];
		}

		$rows = RunScanRefusalTable::query()
			->setSelect(['SUBSCRIPTION_ID', 'SOURCE_TEMPLATE_ID', 'CODE'])
			->whereIn('SUBSCRIPTION_ID', $subscriptionIds)
			->whereNull('CATCHUP_STARTED')
			->exec()
		;

		$refusals = [];
		while ($row = $rows->fetch())
		{
			$refusals[(int)$row['SUBSCRIPTION_ID']][(int)$row['SOURCE_TEMPLATE_ID']] = (string)$row['CODE'];
		}

		return $refusals;
	}

	/**
	 * A page of the open refusals of the subscriptions in the order of the pairs (the unique index), after the given
	 * pair.
	 *
	 * @param list<int> $subscriptionIds
	 * @return list<array{0: int, 1: int}> the pairs: subscription and source template
	 */
	public function getOpenPage(
		array $subscriptionIds,
		int $afterSubscriptionId,
		int $afterSourceTemplateId,
		int $limit,
	): array
	{
		$subscriptionIds = array_values(array_unique(array_map('intval', $subscriptionIds)));
		if ($subscriptionIds === [])
		{
			return [];
		}

		$rows = RunScanRefusalTable::query()
			->setSelect(['SUBSCRIPTION_ID', 'SOURCE_TEMPLATE_ID'])
			->whereIn('SUBSCRIPTION_ID', $subscriptionIds)
			->whereNull('CATCHUP_STARTED')
			->where(
				Query::filter()
					->logic('or')
					->where('SUBSCRIPTION_ID', '>', $afterSubscriptionId)
					->where(
						Query::filter()
							->where('SUBSCRIPTION_ID', $afterSubscriptionId)
							->where('SOURCE_TEMPLATE_ID', '>', $afterSourceTemplateId)
						,
					)
				,
			)
			->setOrder(['SUBSCRIPTION_ID' => 'ASC', 'SOURCE_TEMPLATE_ID' => 'ASC'])
			->setLimit(max(1, $limit))
			->exec()
		;

		$pairs = [];
		while ($row = $rows->fetch())
		{
			$pairs[] = [(int)$row['SUBSCRIPTION_ID'], (int)$row['SOURCE_TEMPLATE_ID']];
		}

		return $pairs;
	}

	/**
	 * Opens the periods of new refusals by batch: a pair in its catch-up is a refusal again, a pair without a row
	 * gets one. The pairs must not be open refusals: those are not new ({@see self::add()}).
	 *
	 * @param list<array{0: int, 1: int, 2: string}> $refusals subscription, source template and code
	 */
	public function addAll(array $refusals, DateTime $refusedAt): void
	{
		$byCode = [];
		$rows = [];
		foreach ($refusals as [$subscriptionId, $sourceTemplateId, $code])
		{
			$byCode[$code][(int)$subscriptionId][] = (int)$sourceTemplateId;
			$rows[] = [
				'SUBSCRIPTION_ID' => (int)$subscriptionId,
				'SOURCE_TEMPLATE_ID' => (int)$sourceTemplateId,
				'CODE' => $code,
				'REFUSED_AT' => $refusedAt,
			];
		}

		foreach ($byCode as $code => $bySubscription)
		{
			foreach ($bySubscription as $subscriptionId => $sourceTemplateIds)
			{
				foreach (array_chunk($sourceTemplateIds, self::PAIRS_PER_WRITE) as $chunk)
				{
					RunScanRefusalTable::updateByFilter(
						[
							'=SUBSCRIPTION_ID' => $subscriptionId,
							'@SOURCE_TEMPLATE_ID' => $chunk,
							'!=CATCHUP_STARTED' => null,
						],
						[
							'CODE' => $code,
							'REFUSED_AT' => $refusedAt,
							'CATCHUP_STARTED' => null,
							'CATCHUP_WORKFLOW_ID' => null,
						],
					);
				}
			}
		}

		foreach (array_chunk($rows, self::PAIRS_PER_WRITE) as $chunk)
		{
			RunScanRefusalTable::addInsertIgnoreMulti($chunk, true);
		}
	}

	/**
	 * Opens the period of a refusal of the pair. The passes of the scanner are serialized by its lock, the unique
	 * key keeps the pair single anyway. A catch-up of the pair is over: the refusal is new. A refusal opened here,
	 * by a delivery, is not one the access gate brought the refusals of the subscription in line with: it reads them
	 * again ({@see RunScanAccessGate}).
	 *
	 * @return bool false - the pair is refused already: the refusal is not new
	 */
	public function add(int $subscriptionId, int $sourceTemplateId, string $code, DateTime $refusedAt): bool
	{
		$isAdded = $this->addOne($subscriptionId, $sourceTemplateId, $code, $refusedAt);
		if ($isAdded)
		{
			RunScanSubscriptionTable::update($subscriptionId, ['DENIED_HASH' => null]);
		}

		return $isAdded;
	}

	private function addOne(int $subscriptionId, int $sourceTemplateId, string $code, DateTime $refusedAt): bool
	{
		$row = $this->find($subscriptionId, $sourceTemplateId);
		if ($row !== null && $row['CATCHUP_STARTED'] === null)
		{
			return false;
		}

		if ($row !== null)
		{
			$result = RunScanRefusalTable::update((int)$row['ID'], [
				'CODE' => $code,
				'REFUSED_AT' => $refusedAt,
				'CATCHUP_STARTED' => null,
				'CATCHUP_WORKFLOW_ID' => null,
			]);

			return $result->isSuccess();
		}

		$result = RunScanRefusalTable::addInsertIgnore([
			'SUBSCRIPTION_ID' => $subscriptionId,
			'SOURCE_TEMPLATE_ID' => $sourceTemplateId,
			'CODE' => $code,
			'REFUSED_AT' => $refusedAt,
		]);

		return $result->isSuccess();
	}

	/**
	 * Closes the period of a refusal of the pair: the right came back.
	 */
	public function remove(int $subscriptionId, int $sourceTemplateId): void
	{
		RunScanRefusalTable::deleteByFilter([
			'=SUBSCRIPTION_ID' => $subscriptionId,
			'=SOURCE_TEMPLATE_ID' => $sourceTemplateId,
		]);
	}

	/**
	 * Closes the period of a refusal of the pair and starts its catch-up from the first run of the template.
	 */
	public function startCatchUp(int $subscriptionId, int $sourceTemplateId, DateTime $now): void
	{
		$row = $this->find($subscriptionId, $sourceTemplateId);
		if ($row === null || $row['CATCHUP_STARTED'] !== null)
		{
			return;
		}

		RunScanRefusalTable::update((int)$row['ID'], [
			'CATCHUP_STARTED' => $now,
			'CATCHUP_WORKFLOW_ID' => null,
		]);
	}

	/**
	 * Closes the periods of the refusals of pairs of a subscription and starts their catch-ups from the first run
	 * of the template: one write, the pairs in a catch-up already left as they are.
	 *
	 * @param list<int> $sourceTemplateIds
	 */
	public function startCatchUps(int $subscriptionId, array $sourceTemplateIds, DateTime $now): void
	{
		$sourceTemplateIds = array_values(array_unique(array_map('intval', $sourceTemplateIds)));
		foreach (array_chunk($sourceTemplateIds, self::PAIRS_PER_WRITE) as $chunk)
		{
			RunScanRefusalTable::updateByFilter(
				['=SUBSCRIPTION_ID' => $subscriptionId, '@SOURCE_TEMPLATE_ID' => $chunk, '=CATCHUP_STARTED' => null],
				['CATCHUP_STARTED' => $now, 'CATCHUP_WORKFLOW_ID' => null],
			);
		}
	}

	/**
	 * @param list<int> $subscriptionIds
	 * @param int $afterId the page goes on after the catch-up of this id
	 * @param int|null $limit the catch-ups of a page, null - all of them
	 * @return list<array{id: int, subscriptionId: int, sourceTemplateId: int, after: RunScanCandidate|null}> the
	 * catch-ups of the subscriptions, the oldest first; `after` - the position, null - the first run of the template
	 */
	public function getCatchUps(array $subscriptionIds, int $afterId = 0, ?int $limit = null): array
	{
		$subscriptionIds = array_values(array_unique(array_map('intval', $subscriptionIds)));
		if ($subscriptionIds === [])
		{
			return [];
		}

		$rows = RunScanRefusalTable::query()
			->setSelect(['ID', 'SUBSCRIPTION_ID', 'SOURCE_TEMPLATE_ID', 'CATCHUP_STARTED', 'CATCHUP_WORKFLOW_ID'])
			->whereIn('SUBSCRIPTION_ID', $subscriptionIds)
			->whereNotNull('CATCHUP_STARTED')
			->where('ID', '>', $afterId)
			->setOrder(['ID' => 'ASC'])
			->setLimit($limit === null ? null : max(1, $limit))
			->fetchAll()
		;

		$catchUps = [];
		foreach ($rows as $row)
		{
			$catchUps[] = [
				'id' => (int)$row['ID'],
				'subscriptionId' => (int)$row['SUBSCRIPTION_ID'],
				'sourceTemplateId' => (int)$row['SOURCE_TEMPLATE_ID'],
				'after' => self::getPosition($row),
			];
		}

		return $catchUps;
	}

	/**
	 * The catch-up goes on after the position: the moment of the order of the template and the run. A row that is a
	 * refusal again - a delivery of the same pass was refused ({@see self::add()}) - is not a catch-up to move.
	 */
	public function moveCatchUp(int $id, RunScanCandidate $position): void
	{
		RunScanRefusalTable::updateByFilter(
			['=ID' => $id, '!=CATCHUP_STARTED' => null],
			[
				'CATCHUP_STARTED' => $position->referenceAt,
				'CATCHUP_WORKFLOW_ID' => $position->workflowId,
			],
		);
	}

	/**
	 * The runs of the template of the pair are read through: the catch-up is over. A row that is a refusal again
	 * stays open.
	 */
	public function finishCatchUp(int $id): void
	{
		RunScanRefusalTable::deleteByFilter(['=ID' => $id, '!=CATCHUP_STARTED' => null]);
	}

	private function find(int $subscriptionId, int $sourceTemplateId): ?array
	{
		$row = RunScanRefusalTable::query()
			->setSelect(['ID', 'CATCHUP_STARTED'])
			->where('SUBSCRIPTION_ID', $subscriptionId)
			->where('SOURCE_TEMPLATE_ID', $sourceTemplateId)
			->setLimit(1)
			->fetch()
		;

		return $row ?: null;
	}

	private static function getPosition(array $row): ?RunScanCandidate
	{
		$workflowId = (string)($row['CATCHUP_WORKFLOW_ID'] ?? '');
		$moment = $row['CATCHUP_STARTED'] ?? null;
		if ($workflowId === '' || !($moment instanceof DateTime))
		{
			return null;
		}

		try
		{
			// the position is no episode: the run stands for its key
			$key = mb_substr($workflowId, 0, RunScanCandidate::EPISODE_KEY_LENGTH);

			return new RunScanCandidate($workflowId, 0, $key, $moment);
		}
		catch (ArgumentException)
		{
			return null;
		}
	}
}
