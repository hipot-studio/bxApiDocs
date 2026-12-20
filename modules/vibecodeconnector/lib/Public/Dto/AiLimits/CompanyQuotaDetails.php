<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Dto\AiLimits;

use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\QuotaRecovery;

final class CompanyQuotaDetails
{
	private function __construct(
		public readonly ?string $windowId,
		public readonly ?DateTime $resetAt,
		public readonly ?string $type,
	)
	{
	}

	public static function fromPlatformData(array $data): self
	{
		$subscription = $data['subscription'] ?? [];
		$type = match ($subscription['active'] ?? null) {
			true => 'paid',
			false => isset($subscription['count']) || isset($subscription['endsAt']) ? 'free' : null,
			default => null,
		};

		try
		{
			[$resetAt] = QuotaRecovery::fromPlatformData($data);
		}
		catch (\UnexpectedValueException)
		{
			return new self(null, null, $type);
		}

		$exhausted = [];
		foreach ($data['windows'] ?? [] as $window)
		{
			$status = $window['status'] ?? null;
			$percent = $window['usedPercent'] ?? null;
			if (
				($window['isBlocking'] ?? true) !== false
				&& ($window['notifyOnly'] ?? false) !== true
				&& ($status === 'exhausted' || ($status === null && is_numeric($percent) && $percent >= 100))
			)
			{
				$exhausted[$window['id']] = true;
			}
		}

		$windowId = array_keys(array_intersect_key(array_fill_keys(['month', 'week', 'day'], true), $exhausted))[0] ?? null;

		return new self($windowId, $resetAt, $type);
	}
}
