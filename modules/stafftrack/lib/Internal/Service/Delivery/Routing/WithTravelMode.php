<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/** A mode-scoped view keeps existing callers and the car cache compatible. */
trait WithTravelMode
{
	private string $mode = 'car';

	public function forMode(string $mode): static
	{
		if ($mode === $this->mode)
		{
			return $this;
		}

		$scoped = clone $this;
		$scoped->mode = $mode;

		return $scoped;
	}
}
