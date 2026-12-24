<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3;

interface RestFeatureAvailability
{
	public function getRefusalCode(): ?string;
}
