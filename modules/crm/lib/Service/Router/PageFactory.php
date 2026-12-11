<?php

namespace Bitrix\Crm\Service\Router;

use Bitrix\Crm\Service\Router;

final class PageFactory implements Router\Contract\PageFactory
{
	private ?array $staticPageComponentUrlMap = null;

	public function __construct(
		private readonly Router $routerService,
	)
	{
	}

	/**
	 * @return array<Router\Contract\Page\StaticPage|string>
	 */
	public function getStaticPages(): array
	{
		return [
			Page\Locations\LocationListPage::class,
			Page\Locations\LocationImportPage::class,
			Page\Locations\LocationDetailsPage::class,
			Page\ItemDetails\QuoteDetailsPage::class,
			Page\ItemDetails\SmartInvoiceDetailsPage::class,
			Page\ItemDetails\SmartDocumentDetailsPage::class,
			Page\ItemDetails\DynamicDetailsPage::class,
			Page\AutomatedSolution\DetailsPage::class,
			Page\AutomatedSolution\ListPage::class,
			Page\AutomatedSolution\PermissionsPage::class,
			Page\DuplicateSearch\ExclusionsPage::class,
			Page\AiReportDrawer\DrawerPage::class,
			Page\Copilot\CallAssessment\ListPage::class,
			Page\Copilot\CallAssessment\DetailsPage::class,
			Page\Copilot\CallAssessment\SummaryPage::class,
			Page\Copilot\CallAssessment\CallListPage::class,
			Page\RepeatSale\Segment\ListPage::class,
			Page\RepeatSale\Segment\DetailsPage::class,
			Page\RepeatSale\Segment\ResultPage::class,
			Page\RepeatSale\Sandbox\SandboxPage::class,
			Page\Item\ListPage::class,
			Page\Item\RecurListPage::class,
			Page\Item\KanbanPage::class,
			Page\Item\DeadlinesPage::class,
			Page\Item\ActivitiesPage::class,
			Page\Item\AutomationPage::class,
			Page\Item\ImportPage::class,
			Page\Type\ListPage::class,
			Page\Type\DetailsPage::class,
			Page\Type\MergeResolverPage::class,
			Page\Measure\GridPage::class,
			Page\Measure\DetailsPage::class,
			Page\PermissionsPage::class,
			Page\SalesTunnelsPage::class,
			Page\ProductProperties\ListPage::class,
			Page\ProductProperties\EditPage::class,
			Page\UserField\OverviewPage::class,
			Page\UserField\ListPage::class,
			Page\UserField\DetailPage::class,
			Page\SettingsHubPage::class,
			Page\SettingsHubSliderPage::class,
			Page\RequisitePreset\ListPage::class,
			Page\RequisitePreset\FieldsPage::class,
			Page\RequisitePreset\UnusedFieldsPage::class,
			Page\Tax\TaxGridPage::class,
			Page\Tax\TaxFormPage::class,
			Page\MessageSender\ConnectionsPage::class,
			Page\MessageSender\CustomTemplatesListPage::class,
		];
	}

	/**
	 * @return Contract\Page\UserDefinedPage[]
	 */
	public function getUserDefinedPages(): array
	{
		$pages = [];

		$templateUrls = $this->routerService->getCustomUrlTemplates();
		foreach ($templateUrls as $componentName => $url)
		{
			$pages[] = new Page\UserDefinedPage($componentName, $url);
		}

		return $pages;
	}

	public function getStaticPagesComponentUrlMap(): array
	{
		if ($this->staticPageComponentUrlMap !== null)
		{
			return $this->staticPageComponentUrlMap;
		}

		$this->staticPageComponentUrlMap = [];

		$routes = array_map(static fn (string $page) => $page::routes(), $this->getStaticPages());
		$routes = array_merge(...$routes);

		/** @var Route[] $routes */
		foreach ($routes as $route)
		{
			if ($route->hasRelatedComponent())
			{
				$this->staticPageComponentUrlMap[$route->getRelatedComponent()] = $route->oldBaseUrl();
			}
		}

		return $this->staticPageComponentUrlMap;
	}
}
