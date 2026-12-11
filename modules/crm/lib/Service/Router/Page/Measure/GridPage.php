<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Router\Page\Measure;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Router\AbstractPage;
use Bitrix\Crm\Service\Router\Component\Component;
use Bitrix\Crm\Service\Router\Component\SidePanelWrapper;
use Bitrix\Crm\Service\Router\Contract;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorOptions;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorRule;
use Bitrix\Crm\Service\Router\Enum\Scope;
use Bitrix\Crm\Service\Router\PageValidator\PermissionValidator;
use Bitrix\Crm\Service\Router\PageValidator\ScopeAvailabilityValidator;
use Bitrix\Crm\Service\Router\Route;
use Bitrix\Crm\V2\Internal\Access\Measure\MeasureAccess;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\LoaderException;
use Bitrix\Main\Localization\Loc;
use Bitrix\UI\Buttons\AddButton;
use Bitrix\UI\Toolbar\ButtonLocation;
use Bitrix\UI\Toolbar\Facade\Toolbar;

final class GridPage extends AbstractPage
{
	private const COMPONENT_NAME = 'bitrix:crm.config.measure.list';

	public function __construct(HttpRequest $request, ?Scope $currentScope)
	{
		parent::__construct($request, $currentScope);
		$this->title = Loc::getMessage('CRM_MEASURE_GRID_PAGE_TITLE');
		$this->canUseFavoriteStar = false;
	}

	public function component(): Contract\Component
	{
		return new Component(self::COMPONENT_NAME);
	}

	public static function routes(): array
	{
		return [(new Route('measure/'))->setRelatedComponent(self::COMPONENT_NAME)];
	}

	public static function scopes(): array
	{
		return [Scope::Crm];
	}

	public static function getSidePanelAnchorRules(): array
	{
		return [
			(new SidePanelAnchorRule([
				'measure/?(?:\\?.*)?$',
			]))
				->scopes(self::scopes())
				->configureOptions(static function (SidePanelAnchorOptions $options): void {
					$options->setCustomLeftBoundary(0);
				})
			,
		];
	}

	protected function getPageValidators(): array
	{
		return [
			new ScopeAvailabilityValidator(Scope::Crm),
			new PermissionValidator(static function (): bool {
				try
				{
					return (new MeasureAccess())->canEdit();
				}
				catch (LoaderException)
				{
					return false;
				}
			}),
		];
	}

	protected function beforeRender(): void
	{
		Toolbar::addButton(
			new AddButton([
				'link' => Container::getInstance()->getRouter()->getMeasureDetailUrl()->getUri(),
				'dataset' => ['testid' => 'crm-measure-list-add-button'],
			]),
			ButtonLocation::AFTER_TITLE,
		);
	}

	protected function configureSidePanel(SidePanelWrapper $sidePanel): void
	{
		$sidePanel->isUsePadding = false;
	}
}
