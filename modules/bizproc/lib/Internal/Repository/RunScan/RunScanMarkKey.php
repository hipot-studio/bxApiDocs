<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\RunScan;

use Bitrix\Bizproc\Internal\Model\RunScan\RunScanMarkTable;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanSubscription;
use Bitrix\Main\ArgumentException;

/**
 * The episode of a run a subscription marks: the unique key of a mark without its kind. The key of the mark is the
 * hash of the type of the node and the key of the episode ({@see self::hash()}).
 */
final class RunScanMarkKey
{
	public function __construct(
		public readonly int $subscriptionId,
		public readonly string $triggerType,
		public readonly string $workflowId,
		public readonly string $episodeKey,
	)
	{
		if ($subscriptionId < 1)
		{
			throw new ArgumentException('A mark of an episode belongs to a subscription', 'subscriptionId');
		}
		if ($workflowId === '')
		{
			throw new ArgumentException('The id of a run is empty', 'workflowId');
		}

		$keyLength = mb_strlen($episodeKey);
		if ($keyLength < 1 || $keyLength > RunScanMarkTable::EPISODE_KEY_LENGTH)
		{
			throw new ArgumentException(
				'The key of an episode takes 1 to ' . RunScanMarkTable::EPISODE_KEY_LENGTH . ' characters',
				'episodeKey',
			);
		}
	}

	public static function of(RunScanSubscription $subscription, RunScanCandidate $candidate): self
	{
		return new self(
			$subscription->id,
			$subscription->triggerType,
			$candidate->workflowId,
			$candidate->episodeKey,
		);
	}

	/**
	 * The key of a mark: the episode of a run as one source keys it, of a fixed length whatever the type and the key.
	 * The marks of a run with no type and no episode (an exclusion) take the hash of empty ones.
	 */
	public static function hash(string $triggerType, string $episodeKey): string
	{
		return md5($triggerType . "\0" . $episodeKey);
	}

	public function getMarkKey(): string
	{
		return self::hash($this->triggerType, $this->episodeKey);
	}

	/**
	 * The filter of the mark of the given kind.
	 */
	public function toFilter(string $kind): array
	{
		return [
			'=SUBSCRIPTION_ID' => $this->subscriptionId,
			'=WORKFLOW_ID' => $this->workflowId,
			'=MARK_KEY' => $this->getMarkKey(),
			'=KIND' => $kind,
		];
	}
}
