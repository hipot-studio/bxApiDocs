<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Dto;

final class AiSubscriptionState
{
	private const ENDS_AT_FORMAT = 'Y-m-d\TH:i:s\Z';

	public function __construct(
		public readonly bool $active,
		public readonly ?int $count = null,
		public readonly ?\DateTimeImmutable $endsAt = null,
	) {}

	public function toArray(): array
	{
		if (!$this->active)
		{
			return ['active' => false];
		}

		return [
			'active' => true,
			'count' => $this->count,
			'endsAt' => $this->endsAt?->setTimezone(new \DateTimeZone('UTC'))->format(self::ENDS_AT_FORMAT),
		];
	}
}
