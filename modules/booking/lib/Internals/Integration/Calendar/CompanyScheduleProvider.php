<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Calendar;

class CompanyScheduleProvider
{
	private CompanyWorkTime|null $workTime = null;

	public function __construct(
		private readonly CompanyWorkTimeSourceInterface $workTimeSource,
	)
	{
	}

	public function get(): CompanyWorkTime
	{
		if ($this->workTime === null)
		{
			$this->workTime = $this->workTimeSource->get();
		}

		return $this->workTime;
	}
}
