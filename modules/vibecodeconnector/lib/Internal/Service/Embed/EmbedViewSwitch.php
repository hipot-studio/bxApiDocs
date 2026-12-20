<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Embed;

use Bitrix\Main\Config\Feature;
use Bitrix\Vibecodeconnector\Internal\Config\Feature\PersonalAiLimits;

final class EmbedViewSwitch
{
	public function __construct(
		private readonly EmbedCreateSettings $createSettings = new EmbedCreateSettings(),
		private readonly EmbedCoworkAdminSettings $coworkAdminSettings = new EmbedCoworkAdminSettings(),
	) {
	}

	public function isEnabled(EmbedView $view): bool
	{
		if ($view === EmbedView::CoworkPersonal)
		{
			return Feature::isEnabled(PersonalAiLimits::class);
		}

		return $view === EmbedView::CoworkAdmin
			? $this->coworkAdminSettings->isEnabled()
			: $this->createSettings->isEnabled()
		;
	}
}
