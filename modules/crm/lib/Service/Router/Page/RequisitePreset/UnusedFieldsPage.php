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

final class UnusedFieldsPage extends AbstractPage
{
	private const COMPONENT_NAME = 'bitrix:crm.requisite.preset.unused.fields';
	protected ?bool $canUseFavoriteStar = false;

	public function component(): Contract\Component
	{
		return new Component(self::COMPONENT_NAME);
	}

	public static function routes(): array
	{
		return [
			(new Route('requisite-presets/unused-fields/'))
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
				'requisite-presets/unused-fields/?(?:\?.*)?$',
				'type/\?c=bitrix%3Acrm\.requisite\.preset\.unused\.fields(?:&|$)',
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
