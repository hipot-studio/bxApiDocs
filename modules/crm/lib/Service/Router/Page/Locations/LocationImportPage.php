<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Router\Page\Locations;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Router\AbstractPage;
use Bitrix\Crm\Service\Router\Component\Component;
use Bitrix\Crm\Service\Router\Component\SidePanelWrapper;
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

final class LocationImportPage extends AbstractPage
{
	private const COMPONENT_NAME = 'bitrix:crm.location.import';

	protected bool $isPlainView = true;
	protected ?bool $canUseFavoriteStar = false;

	public function __construct(HttpRequest $request, ?Scope $currentScope)
	{
		parent::__construct($request, $currentScope);

		$this->title = Loc::getMessage('CRM_LOCATION_IMPORT_PAGE_TITLE');
	}

	public function component(): Contract\Component
	{
		return new Component(self::COMPONENT_NAME);
	}

	public static function routes(): array
	{
		return [
			(new Route('locations/import/'))->setRelatedComponent(self::COMPONENT_NAME),
		];
	}

	public static function scopes(): array
	{
		return [Scope::Crm];
	}

	public static function getSidePanelAnchorRules(): array
	{
		return [
			(new SidePanelAnchorRule('locations/import/?(?:\\?.*)?$'))
				->scopes(self::scopes())
				->configureOptions(static function (SidePanelAnchorOptions $options): void {
					$options->setCacheable(false)->setAllowChangeHistory(false)->setWidth(900);
				}),
		];
	}

	protected function getPageValidators(): array
	{
		return [
			...parent::getPageValidators(),
			new ModuleIncludedValidator('sale'),
			new PermissionValidator(static fn (): bool => Container::getInstance()->getUserPermissions()->isCrmAdmin()),
		];
	}

	protected function configureSidePanel(SidePanelWrapper $sidePanel): void
	{
		$sidePanel->isUsePadding = false;
		$sidePanel->isUseToolbar = false;
		$sidePanel->isHideToolbar = true;
		$sidePanel->isUseBackgroundContent = false;
	}
}
