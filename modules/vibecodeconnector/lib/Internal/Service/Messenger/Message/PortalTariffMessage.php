<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Messenger\Message;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Messenger\Entity\AbstractMessage;
use Bitrix\Main\Messenger\Entity\MessageInterface;
use Bitrix\Vibecodeconnector\Internal\Service\Portal\PortalTariffSnapshot;

final class PortalTariffMessage extends AbstractMessage
{
	public function __construct(
		public readonly string $pairingIss,
		public readonly PortalTariffSnapshot $snapshot,
		public readonly int $occurredAt,
		public readonly int $enqueuedAt,
		public readonly int $tariffEventSequence,
		public ?int $firstAttemptAt = null,
		public bool $attemptPrepared = false,
		public int $attemptCount = 0,
	) {
		if (trim($this->pairingIss) === '')
		{
			throw new \InvalidArgumentException('Portal tariff event requires a target issuer');
		}
		if ($this->occurredAt <= 0 || $this->enqueuedAt <= 0)
		{
			throw new \InvalidArgumentException('Portal tariff event timestamps must be positive');
		}
		if ($this->tariffEventSequence <= 0 || $this->tariffEventSequence > 9007199254740991)
		{
			throw new \InvalidArgumentException('Portal tariff event sequence must be a positive safe integer');
		}
		if ($this->firstAttemptAt !== null && $this->firstAttemptAt <= 0)
		{
			throw new \InvalidArgumentException('First attempt timestamp must be positive');
		}
		if ($this->attemptCount < 0)
		{
			throw new \InvalidArgumentException('Attempt count must not be negative');
		}
	}

	public static function createFromData(array $data): MessageInterface
	{
		try
		{
			$fields = [
				'pairingIss',
				'snapshot',
				'occurredAt',
				'enqueuedAt',
				'tariffEventSequence',
				'firstAttemptAt',
				'attemptPrepared',
				'attemptCount',
			];
			if (count($data) !== count($fields) || array_diff($fields, array_keys($data)) !== [])
			{
				throw new \InvalidArgumentException('Invalid portal tariff message fields');
			}
			if (
				!is_string($data['pairingIss'])
				|| !is_array($data['snapshot'])
				|| !is_int($data['occurredAt'])
				|| !is_int($data['enqueuedAt'])
				|| !is_int($data['tariffEventSequence'])
				|| ($data['firstAttemptAt'] !== null && !is_int($data['firstAttemptAt']))
				|| !is_bool($data['attemptPrepared'])
				|| !is_int($data['attemptCount'])
			)
			{
				throw new \InvalidArgumentException('Invalid portal tariff message types');
			}

			$snapshotData = $data['snapshot'];
			if (
				count($snapshotData) !== 2
				|| !is_string($snapshotData['code'] ?? null)
				|| !is_string($snapshotData['family'] ?? null)
			)
			{
				throw new \InvalidArgumentException('Invalid portal tariff snapshot fields');
			}

			$snapshot = PortalTariffSnapshot::fromCode($snapshotData['code']);
			if ($snapshot->code !== $snapshotData['code'] || $snapshot->family !== $snapshotData['family'])
			{
				throw new \InvalidArgumentException('Portal tariff snapshot must contain canonical code and family');
			}

			return new self(
				pairingIss: $data['pairingIss'],
				snapshot: $snapshot,
				occurredAt: $data['occurredAt'],
				enqueuedAt: $data['enqueuedAt'],
				tariffEventSequence: $data['tariffEventSequence'],
				firstAttemptAt: $data['firstAttemptAt'],
				attemptPrepared: $data['attemptPrepared'],
				attemptCount: $data['attemptCount'],
			);
		}
		catch (\InvalidArgumentException | \TypeError $exception)
		{
			throw new ArgumentException($exception->getMessage(), 'data', $exception);
		}
	}

	public function jsonSerialize(): mixed
	{
		return [
			'pairingIss' => $this->pairingIss,
			'snapshot' => $this->snapshot->toArray(),
			'occurredAt' => $this->occurredAt,
			'enqueuedAt' => $this->enqueuedAt,
			'tariffEventSequence' => $this->tariffEventSequence,
			'firstAttemptAt' => $this->firstAttemptAt,
			'attemptPrepared' => $this->attemptPrepared,
			'attemptCount' => $this->attemptCount,
		];
	}
}
