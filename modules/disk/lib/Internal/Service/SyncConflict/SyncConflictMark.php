<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\SyncConflict;

/**
 * The mark of a sync conflict on a version: the version was written by the client and overwrote
 * another version of the file, which stays in the history.
 */
final class SyncConflictMark
{
	public function __construct(
		public readonly int $overwrittenVersionId,
		public readonly int $overwrittenById,
		public readonly string $clientVersion,
		public readonly ?string $deviceName = null,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'overwrittenVersionId' => $this->overwrittenVersionId,
			'overwrittenById' => $this->overwrittenById,
			'clientVersion' => $this->clientVersion,
			'deviceName' => $this->deviceName,
		];
	}

	public static function fromArray(array $data): ?self
	{
		$deviceName = $data['deviceName'] ?? null;
		if (
			!isset($data['overwrittenVersionId'], $data['overwrittenById'], $data['clientVersion'])
			|| !is_int($data['overwrittenVersionId'])
			|| !is_int($data['overwrittenById'])
			|| !is_string($data['clientVersion'])
			|| ($deviceName !== null && !is_string($deviceName))
		)
		{
			return null;
		}

		return new self(
			$data['overwrittenVersionId'],
			$data['overwrittenById'],
			$data['clientVersion'],
			$deviceName,
		);
	}
}
