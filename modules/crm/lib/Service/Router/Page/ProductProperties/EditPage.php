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

final class EditPage extends AbstractPage
{
	private const COMPONENT = 'bitrix:crm.product.props.edit';
	protected ?bool $canUseFavoriteStar = false;

	public function component(): Contract\Component
	{
		$propId = $this->request->getQuery('prop_id');
		$propId = (is_string($propId) || is_int($propId))
			&& preg_match('/^[0-9]+$/D', (string)$propId) === 1
			? (filter_var($propId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) ?: 0)
			: 0;

		return new Component(self::COMPONENT, [
			'PROP_ID' => $propId,
		]);
	}

	public static function routes(): array
	{
		return [
			(new Route('product-properties/edit/'))
				->setRelatedComponent(self::COMPONENT)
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
			(new SidePanelAnchorRule('product-properties/edit/?(?:\\?|$)'))
				->scopes(self::scopes())
				->configureOptions(static function (SidePanelAnchorOptions $options): void {
					$options
						->setWidth(920)
						->setCacheable(false)
						->setAllowChangeHistory(false)
					;
				})
			,
		];
	}

	protected function beforeRender(): void
	{
		$GLOBALS['APPLICATION']->SetTitle(Loc::getMessage('CRM_PRODUCT_PROPERTY_EDIT_PAGE_TITLE'));
	}
}
