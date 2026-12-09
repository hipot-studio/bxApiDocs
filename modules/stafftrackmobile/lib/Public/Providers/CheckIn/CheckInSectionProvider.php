<?php

namespace Bitrix\StaffTrackMobile\Public\Providers\CheckIn;

use Bitrix\Mobile\Context;
use Bitrix\StaffTrackMobile\Internal\CheckInTab;

final class CheckInSectionProvider
{
	public function __construct(
		private readonly ?CheckInTab $tab = null,
	)
	{
	}

	public function get(): ?array
	{
		return ($this->tab ?? $this->makeTab())->getSectionComponent();
	}

	private function makeTab(): CheckInTab
	{
		$tab = new CheckInTab();
		$tab->setContext(new Context());

		return $tab;
	}
}
