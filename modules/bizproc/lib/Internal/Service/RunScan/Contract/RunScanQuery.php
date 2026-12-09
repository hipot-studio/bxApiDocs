<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Contract;

use Bitrix\Bizproc\Internal\Service\RunScan\RunScanSettings;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ArgumentOutOfRangeException;
use Bitrix\Main\Type\DateTime;

/**
 * One read of the queue of a source for its subscriptions: the source reads the candidates of the templates of all
 * of them at once (the scope "any template" is already the list of the active templates), the scanner matches the
 * candidates with the subscriptions and drops what its marks close.
 *
 * The reads go by keyset: the next one starts after the position the previous one was read up to
 * ({@see RunScanBatch::$readUpTo}). A position carries no row of the source and no source template (0): the keyset
 * goes by the moment of the candidate, its run and the key of its episode, in the strict order of the selection.
 * - window: the queue after the cursor of the source, a window of at most `windowRows` rows of the index of the
 *   queue, the runs idle for the lowest threshold of the subscriptions;
 * - band: the runs whose moment lies in (`bandFrom`, `bandTo`], after `after` if it is given, in the order of the
 *   queue and at most `windowRows` rows of its index;
 * - catchUp: the runs of the template `catchUpTemplateId` idle for the threshold, in the order the source keeps the
 *   runs of a template, after `after` and up to the `windowRows`-th row of its index after the moment of `after`; the
 *   positions of this mode are in that order - the moment of a position is the one the source orders the template
 *   by, not the moment of the candidate.
 * The end of what the read covers is told by the batch ({@see RunScanBatch::$isQueueEnd}).
 */
final class RunScanQuery
{
	/** @var list<RunScanSubscription> */
	public readonly array $subscriptions;

	public readonly DateTime $now;
	public readonly ?DateTime $bandFrom;
	public readonly ?DateTime $bandTo;

	/**
	 * @param list<RunScanSubscription> $subscriptions the subscriptions of the source the read is made for
	 * @param int $limit the candidates of the read at most
	 * @param RunScanCandidate|null $after the position the read goes on after; null - the head
	 * @param int $windowRows the rows of its index a window, a band or a catch-up reads at most
	 */
	public function __construct(
		array $subscriptions,
		DateTime $now,
		public readonly int $limit,
		public readonly ?RunScanCandidate $after = null,
		public readonly int $windowRows = RunScanSettings::WINDOW_ROWS,
		public readonly RunScanReadMode $mode = RunScanReadMode::Window,
		?DateTime $bandFrom = null,
		?DateTime $bandTo = null,
		public readonly int $catchUpTemplateId = 0,
	)
	{
		$subscriptions = array_values($subscriptions);
		if ($subscriptions === [])
		{
			throw new ArgumentException('A query is made for the subscriptions of a source', 'subscriptions');
		}
		foreach ($subscriptions as $subscription)
		{
			if (!($subscription instanceof RunScanSubscription))
			{
				throw new ArgumentException('A query is made for the subscriptions of a source', 'subscriptions');
			}
		}
		if ($limit < 1)
		{
			throw new ArgumentOutOfRangeException('limit', 1);
		}
		if ($windowRows < 1)
		{
			throw new ArgumentOutOfRangeException('windowRows', 1);
		}
		if ($mode === RunScanReadMode::Band && ($bandFrom === null || $bandTo === null))
		{
			throw new ArgumentException('A band is read between two moments', 'bandFrom');
		}
		if ($mode === RunScanReadMode::CatchUp && $catchUpTemplateId < 1)
		{
			throw new ArgumentOutOfRangeException('catchUpTemplateId', 1);
		}

		$this->subscriptions = $subscriptions;
		$this->now = clone $now;
		$this->bandFrom = $bandFrom === null ? null : clone $bandFrom;
		$this->bandTo = $bandTo === null ? null : clone $bandTo;
	}

	/**
	 * @param list<RunScanSubscription> $subscriptions
	 */
	public static function window(
		array $subscriptions,
		DateTime $now,
		int $limit,
		?RunScanCandidate $after,
		int $windowRows = RunScanSettings::WINDOW_ROWS,
	): self
	{
		return new self($subscriptions, $now, $limit, $after, $windowRows);
	}

	/**
	 * @param list<RunScanSubscription> $subscriptions
	 */
	public static function band(
		array $subscriptions,
		DateTime $now,
		int $limit,
		DateTime $from,
		DateTime $to,
		?RunScanCandidate $after = null,
		int $windowRows = RunScanSettings::WINDOW_ROWS,
	): self
	{
		return new self($subscriptions, $now, $limit, $after, $windowRows, RunScanReadMode::Band, $from, $to);
	}

	public static function catchUp(
		RunScanSubscription $subscription,
		DateTime $now,
		int $limit,
		int $templateId,
		?RunScanCandidate $after,
		int $windowRows = RunScanSettings::WINDOW_ROWS,
	): self
	{
		return new self(
			[$subscription],
			$now,
			$limit,
			$after,
			$windowRows,
			RunScanReadMode::CatchUp,
			catchUpTemplateId: $templateId,
		);
	}

	/** Runs that have not advanced since this moment are idle for the lowest threshold of the subscriptions. */
	public function getIdleBefore(): DateTime
	{
		$threshold = min(array_map(
			static fn(RunScanSubscription $subscription): int => $subscription->conditions->thresholdSeconds,
			$this->subscriptions,
		));

		return DateTime::createFromTimestamp($this->now->getTimestamp() - $threshold);
	}

	/**
	 * @return list<int> the templates of all the subscriptions, each once
	 */
	public function getSourceTemplateIds(): array
	{
		$templateIds = [];
		foreach ($this->subscriptions as $subscription)
		{
			foreach ($subscription->sourceTemplateIds as $templateId)
			{
				$templateIds[$templateId] = $templateId;
			}
		}

		return array_values($templateIds);
	}
}
