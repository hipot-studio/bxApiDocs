<?php

namespace Bitrix\Intranet\License;

use Bitrix\Main\Type\Date;

final class ExpirationDate
{
	private ?Date $date;
	private Date $today;

	public function __construct(?Date $date, ?Date $today = null)
	{
		$this->date = $date;
		$this->today = $today ?? new Date();
	}

	public function getDate(): ?Date
	{
		return $this->date;
	}

	/**
	 * Days from today to the expiration date: positive before it, zero on it, negative after it.
	 */
	public function getDaysLeft(): ?int
	{
		if ($this->date === null)
		{
			return null;
		}

		$diff = $this->today->getDiff($this->date);

		return $diff->invert ? -$diff->days : $diff->days;
	}

	public function isPassed(): bool
	{
		$daysLeft = $this->getDaysLeft();

		return $daysLeft !== null && $daysLeft < 0;
	}

	public function isWithinDaysBefore(int $days): bool
	{
		$daysLeft = $this->getDaysLeft();

		return $daysLeft !== null && $daysLeft >= 0 && $daysLeft < $days;
	}

	public function addDays(int $days): self
	{
		if ($this->date === null)
		{
			return new self(null, $this->today);
		}

		$date = clone $this->date;
		$date->add($days . 'D');

		return new self($date, $this->today);
	}
}
