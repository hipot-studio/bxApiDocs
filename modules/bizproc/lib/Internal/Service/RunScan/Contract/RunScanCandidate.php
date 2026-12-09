<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Contract;

use Bitrix\Bizproc\Internal\Model\RunScan\RunScanMarkTable;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Type\DateTime;

/**
 * A run a source selected for the subscriptions of its query: the template it is of, the episode it is in and the
 * moment the episode is counted from. The key of the episode is chosen by the source; one episode of a run fires
 * once per subscription.
 */
final class RunScanCandidate
{
	public const EPISODE_KEY_LENGTH = RunScanMarkTable::EPISODE_KEY_LENGTH;

	public readonly DateTime $referenceAt;

	/**
	 * @param array $row what the source read with the candidate, for its own check and keyset
	 */
	public function __construct(
		public readonly string $workflowId,
		public readonly int $sourceTemplateId,
		public readonly string $episodeKey,
		DateTime $referenceAt,
		public readonly array $row = [],
	)
	{
		if ($workflowId === '')
		{
			throw new ArgumentException('The id of a run is empty', 'workflowId');
		}

		$keyLength = mb_strlen($episodeKey);
		if ($keyLength < 1 || $keyLength > self::EPISODE_KEY_LENGTH)
		{
			throw new ArgumentException(
				'The key of an episode takes 1 to ' . self::EPISODE_KEY_LENGTH . ' characters',
				'episodeKey',
			);
		}

		$this->referenceAt = clone $referenceAt;
	}
}
