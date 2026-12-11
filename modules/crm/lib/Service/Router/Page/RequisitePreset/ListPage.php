<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Router\Page\RequisitePreset;

use Bitrix\Crm\Service\Router\AbstractPage;
use Bitrix\Crm\Service\Router\Component\Component;
use Bitrix\Crm\Service\Router\Contract;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorOptions;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorRule;
use Bitrix\Crm\Service\Router\Enum\Scope;
use Bitrix\Crm\Service\Router\Route;

final class ListPage extends AbstractPage
{
	private const COMPONENT_NAME = 'bitrix:crm.requisite.preset.list';
	protected ?bool $canUseFavoriteStar = false;

	public function component(): Contract\Component
	{
		return new Component(self::COMPONENT_NAME);
	}

	public static function routes(): array
	{
		return [
			(new Route('requisite-presets/'))
				->setRelatedComponent(self::COMPONENT_NAME),
		];
	}

	public static function scopes(): array
	{
		return [Scope::Crm];
	}

	public static function getSidePanelAnchorRules(): array
	{
		return [
			(new SidePanelAnchorRule([
				'requisite-presets/?(?:\?.*)?$',
				'type/\?c=bitrix%3Acrm\.requisite\.preset\.list(?:&|$)',
			]))
				->scopes(self::scopes())
				->configureOptions(static function (SidePanelAnchorOptions $options): void {
					$options
						->setCacheable(false)
						->setAllowChangeHistory(false)
						->setCustomLeftBoundary(0)
					;
				}),
		];
	}
}
