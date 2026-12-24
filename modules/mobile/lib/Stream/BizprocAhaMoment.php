<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Stream;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ModuleManager;
use Bitrix\Mobile\Config\Feature;
use Bitrix\Mobile\Context;
use Bitrix\Mobile\Feature\AhaMomentFeature;
use Bitrix\Mobile\Feature\MenuFeature;
use Bitrix\Mobile\Tab\Preset\Service\ActiveTabProvider;
use Bitrix\Mobile\Tab\Preset\Service\MobileMenuCacheInvalidator;
use Bitrix\Mobile\Tab\Tabable;
use Bitrix\Mobile\Tourist;

class BizprocAhaMoment
{
	public const EVENT_NAME = 'mobile_livefeed_bizproc_aha_moment';

	private const BIZPROC_TAB_CODE = 'bizproc';

	private ?ActiveTabProvider $activeTabProvider = null;

	public function __construct(private readonly Context $context)
	{}

	/**
	 * @return array{eventName: string}|null
	 */
	public function get(): ?array
	{
		try
		{
			return $this->shouldShow() ? ['eventName' => self::EVENT_NAME] : null;
		}
		catch (\Throwable $e)
		{
			AddMessage2Log('Livefeed bizproc aha moment: ' . $e->getMessage(), 'mobile');

			return null;
		}
	}

	private function shouldShow(): bool
	{
		if (!Feature::isEnabled(AhaMomentFeature::class) || !Feature::isEnabled(MenuFeature::class))
		{
			return false;
		}

		if (array_key_exists(self::EVENT_NAME, $this->getTouristEvents()))
		{
			return false;
		}

		if ($this->context->extranet || !$this->isBizprocModuleInstalled())
		{
			return false;
		}

		if (!$this->getBizprocTab()?->isAvailable())
		{
			return false;
		}

		return !in_array(self::BIZPROC_TAB_CODE, $this->getActiveTabCodes(), true);
	}

	protected function getTouristEvents(): array
	{
		return Tourist::getEvents();
	}

	protected function isBizprocModuleInstalled(): bool
	{
		return ModuleManager::isModuleInstalled('bizprocmobile');
	}

	protected function getBizprocTab(): ?Tabable
	{
		$tab = $this->getActiveTabProvider()->getManager()->getTabInstance(self::BIZPROC_TAB_CODE);

		return $tab instanceof Tabable ? $tab : null;
	}

	protected function getActiveTabCodes(): array
	{
		return array_keys($this->getActiveTabProvider()->getActiveTabs());
	}

	private function getActiveTabProvider(): ActiveTabProvider
	{
		return $this->activeTabProvider ??= ActiveTabProvider::forContext(
			context: $this->context,
			cacheInvalidator: ServiceLocator::getInstance()->get(MobileMenuCacheInvalidator::class),
		);
	}
}
