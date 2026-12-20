<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\HumanResources;

/**
 * Opaque position of the Structure.list scan: the findAll portion of the last viewed row
 * and the number of rows of that portion already viewed.
 */
final class StructureListCursor
{
	/** A change of the scan portion size needs a new version. */
	public const VERSION = 1;

	private const MAX_ENCODED_LENGTH = 64;
	private const PAYLOAD_PATTERN = '/^([0-9]{1,9}):(-?[0-9]{1,18}):(-?[0-9]{1,18})$/D';

	public function __construct(
		public readonly int $scanOffset,
		public readonly int $position,
	)
	{
	}

	public function encode(): string
	{
		$payload = self::VERSION . ':' . $this->scanOffset . ':' . $this->position;

		return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
	}

	public static function decode(string $raw, int $chunkSize): ?self
	{
		if (
			$chunkSize <= 0
			|| $raw === ''
			|| strlen($raw) > self::MAX_ENCODED_LENGTH
			|| preg_match('/^[A-Za-z0-9_-]+$/D', $raw) !== 1
		)
		{
			return null;
		}

		$payload = base64_decode(strtr($raw, '-_', '+/'), true);
		if (!is_string($payload) || preg_match(self::PAYLOAD_PATTERN, $payload, $parts) !== 1)
		{
			return null;
		}

		$scanOffset = (int)$parts[2];
		$position = (int)$parts[3];
		if ((int)$parts[1] !== self::VERSION || $scanOffset < 0 || $scanOffset % $chunkSize !== 0 || $position < 1)
		{
			return null;
		}

		return new self($scanOffset, $position);
	}
}
