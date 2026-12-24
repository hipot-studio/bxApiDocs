<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Onboarding;

use Bitrix\Main\Config\Option;

/**
 * The moment the last zone of the portal was created, zero before the first one. A wizard pending since before that
 * moment is not opened, even after every zone is deleted.
 */
class ZoneAppearance
{
	private const MODULE_ID = 'stafftrack';
	private const SITE_ID = '';
	private const NAME = 'deliveries_zone_appeared_at';

	public function touch(): void
	{
		$this->store((string)$this->now());
	}

	public function lastAt(): int
	{
		return max(0, (int)$this->readStored());
	}

	protected function now(): int
	{
		return time();
	}

	protected function readStored(): string
	{
		return (string)Option::get(self::MODULE_ID, self::NAME, '', self::SITE_ID);
	}

	protected function store(string $value): void
	{
		Option::set(self::MODULE_ID, self::NAME, $value, self::SITE_ID);
	}
}
