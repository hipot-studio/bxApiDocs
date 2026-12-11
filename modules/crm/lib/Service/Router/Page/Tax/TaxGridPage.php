<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Router\Page\Tax;

use Bitrix\Catalog\Access\AccessController;
use Bitrix\Catalog\Access\ActionDictionary;
use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\SettingsHub;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Router\AbstractPage;
use Bitrix\Crm\Service\Router\Component\Component;
use Bitrix\Crm\Service\Router\Contract;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorOptions;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorRule;
use Bitrix\Crm\Service\Router\Enum\Scope;
use Bitrix\Crm\Service\Router\PageValidator\ModuleIncludedValidator;
use Bitrix\Crm\Service\Router\PageValidator\PermissionValidator;
use Bitrix\Crm\Service\Router\Route;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

final class TaxGridPage extends AbstractPage
{
	public const PATH = 'crm/tax/list/';
	private const COMPONENT_NAME = 'bitrix:crm.settings.tax.grid';

	protected ?bool $canUseFavoriteStar = false;

	public function __construct(HttpRequest $request, ?Scope $currentScope)
	{
		parent::__construct($request, $currentScope);
		$this->title = Loc::getMessage('CRM_TAX_GRID_PAGE_TITLE');
	}

	public function component(): Contract\Component
	{
		return new Component(self::COMPONENT_NAME);
	}

	public static function routes(): array
	{
		return [
			(new Route('tax/list/'))
				->setRelatedComponent(self::COMPONENT_NAME),
		];
	}

	public static function scopes(): array
	{
		return [Scope::Crm];
	}

	public static function getSidePanelAnchorRules(): array
	{
		if (!self::isActive())
		{
			return [];
		}

		return [
			(new SidePanelAnchorRule('tax/list/(?:\\?[^#]*)?$'))
				->scopes(self::scopes())
				->configureOptions(static function (SidePanelAnchorOptions $options): void {
					$options
						->setCustomLeftBoundary(0)
						->setCacheable(false)
						->setAllowChangeHistory(false)
					;
				}),
		];
	}

	public static function isActive(): bool
	{
		return Feature::enabled(SettingsHub::class);
	}

	protected function getPageValidators(): array
	{
		return [
			...parent::getPageValidators(),
			new ModuleIncludedValidator('catalog'),
			new ModuleIncludedValidator('sale'),
			new ModuleIncludedValidator('currency'),
			new PermissionValidator(static fn (): bool =>
				Container::getInstance()->getUserPermissions()->isCrmAdmin()
				&& AccessController::getCurrent()->check(ActionDictionary::ACTION_VAT_EDIT)
			),
		];
	}
}
