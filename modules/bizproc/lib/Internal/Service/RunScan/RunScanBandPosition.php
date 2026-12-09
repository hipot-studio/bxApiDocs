<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Type\DateTime;

/**
 * How far the band of a threshold is read: the runs whose moment lies after $from, and after the keyset $after if a
 * pass stopped inside the band. The next pass reads the band from there up to now - the threshold.
 */
final class RunScanBandPosition
{
	public readonly DateTime $from;

	public function __construct(
		DateTime $from,
		public readonly ?RunScanCandidate $after = null,
	)
	{
		$this->from = clone $from;
	}

	/**
	 * @return array{from: int, after?: array{at: int, workflowId: string, episodeKey: string}}
	 */
	public function toArray(): array
	{
		$data = ['from' => $this->from->getTimestamp()];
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
	 * @return self|null null - not a position: the band starts anew
	 */
	public static function fromArray(mixed $data): ?self
	{
		if (!is_array($data) || !is_int($data['from'] ?? null))
		{
			return null;
		}

		$after = null;
		$keyset = $data['after'] ?? null;
		if (is_array($keyset))
		{
			$isKeyset =
				is_int($keyset['at'] ?? null)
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

		return new self(DateTime::createFromTimestamp($data['from']), $after);
	}
}
