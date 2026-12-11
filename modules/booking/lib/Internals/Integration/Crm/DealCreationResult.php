<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Crm;

use Bitrix\Booking\Entity\Booking\BookingDealFailReason;

/**
 * A creation either produced a deal, was never attempted, or was refused with a reason. The reason lives
 * only as long as the request that asked for the deal: a creation by hand turns it into an error for the
 * user, an automatic one has nobody to tell.
 */
class DealCreationResult
{
	private function __construct(
		private readonly int|null $dealId,
		private readonly BookingDealFailReason|null $reason,
	)
	{
	}

	public static function created(int $dealId): self
	{
		return new self($dealId, null);
	}

	public static function skipped(): self
	{
		return new self(null, null);
	}

	public static function failed(BookingDealFailReason $reason): self
	{
		return new self(null, $reason);
	}

	public function getDealId(): int|null
	{
		return $this->dealId;
	}

	public function getReason(): BookingDealFailReason|null
	{
		return $this->reason;
	}

	public function isCreated(): bool
	{
		return $this->dealId !== null;
	}

	public function isSkipped(): bool
	{
		return $this->dealId === null && $this->reason === null;
	}
}
