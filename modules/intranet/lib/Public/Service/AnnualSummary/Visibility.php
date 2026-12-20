<?php

namespace Bitrix\Intranet\Public\Service\AnnualSummary;

use Bitrix\Intranet\Internal\Config\Feature\AnnualSummaryFlag;
use Bitrix\Intranet\Internal\Repository\AnnualSummaryRepository;
use Bitrix\Intranet\Public\Provider\AnnualSummary\CardsProvider;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Option;

class Visibility
{
	public function __construct(
		private readonly int $userId,
	) {
	}

	public function canShow(): bool
	{
		return Feature::isEnabled(AnnualSummaryFlag::class, new Feature\Context($this->userId))
			&& $this->getStartShowTime() <= time()
			&& (int)Option::get(
				'intranet',
				'annual_summary_end_show',
				strtotime(date('Y') . '-12-31 00:00:00 Europe/Moscow'),
			) > time()
			&& (new AnnualSummaryRepository())->has($this->userId)
			&& $this->hasReadyCards();
	}

	public function canForceShow(): bool
	{
		return $this->canShow()
			&& (int)\CUserOptions::GetOption('intranet', 'annual_summary_last_show', 0, $this->userId)
				< $this->getStartShowTime();
	}

	protected function hasReadyCards(): bool
	{
		return CardsProvider::isReady($this->userId);
	}

	private function getStartShowTime(): int
	{
		return (int)Option::get('intranet', 'annual_summary_start_show', strtotime(date('Y') . '-12-15'));
	}
}
