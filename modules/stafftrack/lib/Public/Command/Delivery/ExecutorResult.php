<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

final class ExecutorResult
{
	private const MAX_REASON_LENGTH = 255;
	private const OTHER_REASON = 'other';
	private const REASONS = ['client_refused', 'no_answer', 'wrong_address', 'rescheduled', 'other'];

	public readonly ?string $reasonText;

	public function __construct(
		public readonly int $visitId,
		public readonly int $runId,
		public readonly int $stopId,
		public readonly string $planDate,
		public readonly string $status,
		public readonly ?string $reason = null,
		?string $reasonText = null,
	)
	{
		$this->reasonText = self::normalizeReasonText($reasonText);
	}

	public static function normalizeReasonText(?string $text): ?string
	{
		return $text === null ? null : (preg_replace('/(*UCP)^[\s\x{FEFF}]+|[\s\x{FEFF}]+$/u', '', $text) ?? $text);
	}

	public static function isValidPair(string $status, ?string $reason, ?string $reasonText = null): bool
	{
		$reasonText = self::normalizeReasonText($reasonText);

		return match ($status)
		{
			StopRepository::DELIVERY_STATUS_DELIVERED => $reason === null && $reasonText === null,
			StopRepository::DELIVERY_STATUS_NOT_DELIVERED => $reason === self::OTHER_REASON
				? $reasonText !== null && $reasonText !== '' && !str_contains($reasonText, "\0")
					&& mb_check_encoding($reasonText, 'UTF-8') && mb_strlen($reasonText, 'UTF-8') <= self::MAX_REASON_LENGTH
				: $reasonText === null && in_array($reason, self::REASONS, true),
			default => false,
		};
	}
}
