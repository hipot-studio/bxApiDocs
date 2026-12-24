<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanSubscription;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Type\DateTime;

/**
 * A subscription that lags behind the common cursor of its source: the windows of the cursor do not read it, it is
 * read from its own position in the order of the queue - the runs after the keyset $after, null - the head of the
 * queue. $circleStartedAt is the start of the circle of the cursor the position belongs to; $fingerprint - the
 * conditions of the subscription the position was got under: a lag of changed conditions is dropped.
 */
final class RunScanLag
{
	public readonly DateTime $circleStartedAt;

	public function __construct(
		public readonly int $subscriptionId,
		public readonly ?RunScanCandidate $after,
		DateTime $circleStartedAt,
		public readonly string $fingerprint,
	)
	{
		$this->circleStartedAt = clone $circleStartedAt;
	}

	/**
	 * The threshold and the moment the idle time is counted from: what the candidates of a subscription depend on.
	 */
	public static function fingerprintOf(RunScanSubscription $subscription): string
	{
		return $subscription->conditions->thresholdSeconds . ':' . $subscription->countedFrom->getTimestamp();
	}

	/**
	 * @return array{
	 *     subscriptionId: int,
	 *     circleStartedAt: int,
	 *     fingerprint: string,
	 *     after?: array{at: int, workflowId: string, episodeKey: string},
	 * }
	 */
	public function toArray(): array
	{
		$data = [
			'subscriptionId' => $this->subscriptionId,
			'circleStartedAt' => $this->circleStartedAt->getTimestamp(),
			'fingerprint' => $this->fingerprint,
		];
		if ($this->after !== null)
		{
			$data['after'] = [
				'at' => $this->after->referenceAt->getTimestamp(),
				'workflowId' => $this->after->workflowId,
				'episodeKey' => $this->after->episodeKey,
			];
		}

		return $data;
	}

	/**
	 * @return self|null null - not a lag: the subscription goes back to the common cursor
	 */
	public static function fromArray(mixed $data): ?self
	{
		$isLag =
			is_array($data)
			&& is_int($data['subscriptionId'] ?? null)
			&& $data['subscriptionId'] > 0
			&& is_int($data['circleStartedAt'] ?? null)
			&& is_string($data['fingerprint'] ?? null)
			&& $data['fingerprint'] !== ''
		;
		if (!$isLag)
		{
			return null;
		}

		$after = null;
		if (array_key_exists('after', $data))
		{
			$keyset = $data['after'];
			$isKeyset =
				is_array($keyset)
				&& is_int($keyset['at'] ?? null)
				&& is_string($keyset['workflowId'] ?? null)
				&& is_string($keyset['episodeKey'] ?? null)
			;
			if (!$isKeyset)
			{
				return null;
			}

			try
			{
				$after = new RunScanCandidate(
					$keyset['workflowId'],
					0,
					$keyset['episodeKey'],
					DateTime::createFromTimestamp($keyset['at']),
				);
			}
			catch (ArgumentException)
			{
				return null;
			}
		}

		return new self(
			$data['subscriptionId'],
			$after,
			DateTime::createFromTimestamp($data['circleStartedAt']),
			$data['fingerprint'],
		);
	}
}
