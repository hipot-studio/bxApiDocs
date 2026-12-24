<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\Bitrix24\Feature;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\StaffTrack\Internal\Integration\Bitrix24\PortalEnvironment;

class OfficesTariffRule
{
	public const CLOUD_FEATURE_ID = 'stafftrack_offices';
	private const BOX_ALLOWED_EDITION_CODES = ['Company', 'Enterprise', 'Holding'];

	public function __construct(private readonly ?PortalEnvironment $environment = null)
	{
	}

	public function isAllowed(): bool
	{
		$environment = $this->environment ?? ServiceLocator::getInstance()->get(PortalEnvironment::class);
		if ($environment->isCloud())
		{
			return $this->isFeatureEnabled();
		}

		$codes = $this->getLicenseCodes();
		if (empty($codes))
		{
			return true;
		}

		return !empty(array_intersect($codes, self::BOX_ALLOWED_EDITION_CODES));
	}

	protected function isFeatureEnabled(): bool
	{
		return Loader::includeModule('bitrix24') && Feature::isFeatureEnabled(self::CLOUD_FEATURE_ID);
	}

	/**
	 * @return string[]
	 */
	protected function getLicenseCodes(): array
	{
		return Application::getInstance()->getLicense()->getCodes();
	}
}
