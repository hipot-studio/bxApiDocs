<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Dto\AiLimits;

use Bitrix\Main\Type\DateTime;

final class AiSubscriptionState
{
	public function __construct(
		public readonly bool $active,
		public readonly ?int $count = null,
		public readonly ?DateTime $endsAt = null,
		public readonly DateTime $checkedAt = new DateTime(),
	) {}

	public function toArray(): array
	{
		$utc = new \DateTimeZone('UTC');
		$state = [
			'active' => $this->active,
			'checkedAt' => (clone $this->checkedAt)->setTimeZone($utc)->format('Y-m-d\TH:i:s.v\Z'),
		];
		if (!$this->active)
		{
			return $this->count === 0 ? $state + ['count' => 0] : $state;
		}

		return $state + [
			'count' => $this->count,
			'endsAt' => $this->endsAt === null ? null : (clone $this->endsAt)->setTimeZone($utc)->format('Y-m-d\TH:i:s\Z'),
		];
	}
}
