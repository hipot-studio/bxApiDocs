<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Integration\Rest;

use Bitrix\Main\Loader;
use Bitrix\Main\Type\Date;
use Bitrix\Market\Subscription;
use Bitrix\Market\Subscription\Status;
use Bitrix\Rest\Marketplace;

final class SubscriptionProvider
{
	private readonly bool $isModuleIncluded;

	public function __construct()
	{
		$this->isModuleIncluded = Loader::includeModule('rest');
	}

	public function getStatus(): string
	{
		return Status::get();
	}

	public function isAccessible(): bool
	{
		return $this->isModuleIncluded && Marketplace\Client::isSubscriptionAccess();
	}

	public function isAvailable(): bool
	{
		return $this->isModuleIncluded && Marketplace\Client::isSubscriptionAvailable();
	}

	public function isDemo(): bool
	{
		return $this->isModuleIncluded && Marketplace\Client::isSubscriptionDemo();
	}

	public function isTrialUsed(): bool
	{
		return Subscription::isTrialUsed();
	}

	public function getFinishDate(): ?Date
	{
		return Subscription::getFinishDate();
	}
}
