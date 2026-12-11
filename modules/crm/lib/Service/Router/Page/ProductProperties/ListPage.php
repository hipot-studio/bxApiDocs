<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Router\Page\ProductProperties;

use Bitrix\Crm\Service\Router\AbstractPage;
use Bitrix\Crm\Service\Router\Component\Component;
use Bitrix\Crm\Service\Router\Contract;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorOptions;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorRule;
use Bitrix\Crm\Service\Router\Enum\Scope;
use Bitrix\Crm\Service\Router\Route;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

final class ListPage extends AbstractPage
{
	private const GRID_COMPONENT = 'bitrix:crm.product.props.grid';

	public function component(): Contract\Component
	{
		return new Component(self::GRID_COMPONENT);
	}

	public static function routes(): array
	{
		return [
			(new Route('product-properties/'))
				->setRelatedComponent(self::GRID_COMPONENT)
			,
		];
	}

	public static function scopes(): array
	{
		return [Scope::Crm];
	}

	public static function getSidePanelAnchorRules(): array
	{
		return [
			(new SidePanelAnchorRule('product-properties/?(?:\\?|$)'))
				->scopes(self::scopes())
				->configureOptions(static function (SidePanelAnchorOptions $options): void {
					$options
						->setCustomLeftBoundary(0)
						->setCacheable(false)
						->setAllowChangeHistory(false)
					;
				})
			,
		];
	}

	protected function beforeRender(): void
	{
		$GLOBALS['APPLICATION']->SetTitle(Loc::getMessage('CRM_PRODUCT_PROPERTIES_PAGE_TITLE'));
	}
}
