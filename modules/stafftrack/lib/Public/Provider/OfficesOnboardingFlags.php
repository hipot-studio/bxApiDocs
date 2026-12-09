<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

final readonly class OfficesOnboardingFlags
{
	public function __construct(
		public bool $stage1Popup,
		public bool $formHints,
		public bool $generalAha,
		public bool $mapHint,
		public bool $tabAha,
		public bool $profilePopup,
	)
	{
	}

	/**
	 * @return array<string, bool>
	 */
	public function toArray(): array
	{
		return [
			'stage1Popup' => $this->stage1Popup,
			'formHints' => $this->formHints,
			'generalAha' => $this->generalAha,
			'mapHint' => $this->mapHint,
			'tabAha' => $this->tabAha,
			'profilePopup' => $this->profilePopup,
		];
	}
}
