<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

/**
 * Position in the list of the runs of a template: the start moment and the id of the last run read, the list going
 * from the newest to the oldest. Travels to the client as an opaque string.
 */
final class RunCursor
{
	private const SEPARATOR = ':';

	public function __construct(
		public readonly int $startedAt,
		public readonly string $workflowId,
	)
	{
	}

	public function encode(): string
	{
		$raw = $this->startedAt . self::SEPARATOR . $this->workflowId;

		return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
	}

	public static function decode(string $cursor): ?self
	{
		if ($cursor === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) !== 1)
		{
			return null;
		}

		$raw = base64_decode(strtr($cursor, '-_', '+/'), true);
		if ($raw === false)
		{
			return null;
		}

		$parts = explode(self::SEPARATOR, $raw, 2);
		if (
			count($parts) !== 2
			|| preg_match('/^[1-9][0-9]{0,11}$/D', $parts[0]) !== 1
			|| preg_match('/^[A-Za-z0-9._-]{1,32}$/D', $parts[1]) !== 1
		)
		{
			return null;
		}

		return new self((int)$parts[0], $parts[1]);
	}
}
