<?php

declare(strict_types=1);

namespace Bitrix\MailMobile\Infrastructure\Controller;

use Bitrix\Mail\Controller;
use Bitrix\MailMobile\Public\Features\ScheduledMessageFeature;
use Bitrix\Main\Config\Feature;

class ScheduledMessage extends Controller\ScheduledMessage
{
	protected function isFeatureAvailable(): bool
	{
		return Feature::isEnabled(ScheduledMessageFeature::class) && parent::isFeatureAvailable();
	}
}
