<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Portal;

final readonly class PortalMarketSubscriptionSnapshot
{
	private function __construct(public string $format)
	{
	}

	public static function fromOption(?string $value): ?self
	{
		$format = match ($value)
		{
			'T' => 'trial',
			'Y' => 'paid',
			'N', null => 'none',
			default => null,
		};

		return $format === null ? null : new self($format);
	}

	public function toArray(): array
	{
		return ['format' => $this->format];
	}
}
