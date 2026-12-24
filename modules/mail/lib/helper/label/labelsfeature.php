<?php

declare(strict_types=1);

namespace Bitrix\Mail\Helper\Label;

use Bitrix\Mail\Public\Features\UserLabelsFeature;
use Bitrix\Main\Config\Feature;

final class LabelsFeature
{
	public static function isEnabled(): bool
	{
		return Feature::isEnabled(UserLabelsFeature::class);
	}
}
