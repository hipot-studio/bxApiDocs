<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Facade\TracedLogger;

/**
 * Reads the disk file ids of `outbound_files` of an answer body.
 *
 * The two roads of the same array - the delivery plan of OutboundFileClassifier and the file tail of
 * CallbackResultPostProcessor - read it through this one collector, so an id accepted by one of them is
 * accepted by the other as well.
 */
final class OutboundFileIdCollector
{
	public function __construct(private readonly TracedLogger $logger)
	{
	}

	/**
	 * @param string $journalPrefix name of the calling step, it opens the line written about dropped entries
	 * @return int[] positive disk file ids without repeats, in the order of their first appearance
	 */
	public function collect(mixed $outboundFiles, string $journalPrefix): array
	{
		if (!is_array($outboundFiles) || $outboundFiles === [])
		{
			return [];
		}

		$diskFileIds = [];
		$droppedCount = 0;
		foreach ($outboundFiles as $outboundFile)
		{
			$diskFileId = $this->toDiskFileId(is_array($outboundFile) ? ($outboundFile['disk_file_id'] ?? null) : null);
			if ($diskFileId === null)
			{
				$droppedCount++;

				continue;
			}

			$diskFileIds[$diskFileId] = $diskFileId;
		}

		if ($droppedCount > 0)
		{
			// The only exit of a file from the set that costs no notice, so it must cost a line:
			// "the service sent rubbish" and "the answer named no file" look the same otherwise.
			$this->logger->warning(sprintf(
				'%s: %d entry(ies) of the answer body name no disk file and are dropped',
				$journalPrefix,
				$droppedCount,
			));
		}

		return array_values($diskFileIds);
	}

	/**
	 * An id of the answer body is accepted, not repaired: an id is an integer or a string of digits and
	 * nothing else. A float, a boolean or a string like "1e3" names no file of the portal, while a cast
	 * would silently turn it into one that does exist.
	 */
	private function toDiskFileId(mixed $value): ?int
	{
		$isDigits = is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1;
		if (!is_int($value) && !$isDigits)
		{
			return null;
		}

		$diskFileId = (int)$value;

		return $diskFileId > 0 ? $diskFileId : null;
	}
}
