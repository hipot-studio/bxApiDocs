<?php

namespace Bitrix\Crm\Integration\Intranet;

use Bitrix\Crm\AutomatedSolution\Action\Read\FetchAdditionalBindings;
use Bitrix\Crm\Counter\EntityCounterFactory;
use Bitrix\Crm\Integration\Analytics\Builder\Security\ViewEvent;
use Bitrix\Crm\Integration\Analytics\Dictionary;
use Bitrix\Crm\Integration\Intranet\SystemPageProvider\ActivityPage;
use Bitrix\Crm\Integration\Intranet\SystemPageProvider\AdditionalTypePage;
use Bitrix\Crm\Integration\Intranet\SystemPageProvider\EventsPage;
use Bitrix\Crm\Integration\Intranet\SystemPageProvider\PermissionsPage;
use Bitrix\Crm\Integration\Intranet\SystemPageProvider\StartPage;
use Bitrix\Crm\Integration\IntranetManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory\Dynamic;
use Bitrix\Crm\Service\Router;
use Bitrix\Crm\Service\Router\Enum\Scope;
use Bitrix\Crm\Service\Router\Page\Item;
use Bitrix\Intranet\CustomSection\DataStructures\CustomSection;
use Bitrix\Intranet\CustomSection\Entity\CustomSectionPageTable;
use Bitrix\Intranet\CustomSection\Manager;
use Bitrix\Intranet\CustomSection\Provider;
use Bitrix\Intranet\CustomSection\Provider\Component;
use Bitrix\Main\Application;
use Bitrix\Main\Web\Uri;

class CustomSectionProvider extends Provider
{
	public const COUNTER_PREFIX = 'crm_custom_page_';

	public static function getSystemPageProviders(): array
	{
		/**
		 * WARNING! Don't access Crm Router here and in `getSystemPages`.
		 *
		 * It will cause infinite recursion since \Bitrix\Crm\Service\Router::__construct gets info about custom
		 * section pages.
		 */

		return [
			ActivityPage::CODE => ActivityPage::class,
			PermissionsPage::CODE => PermissionsPage::class,
			EventsPage::CODE => EventsPage::class,
			StartPage::CODE => StartPage::class,
		];
	}

	public static function getEntityTypeByPageSetting(string $pageSetting): ?int
	{
		return IntranetManager::getEntityTypeIdByPageSettings($pageSetting);
	}

	public static function getEntityTypeIdByCounterId(string $code): ?int
	{
		return IntranetManager::getEntityTypeIdByPageSettings(self::getPageSettingsByCounterId($code));
	}

	/**
	 * @inheritDoc
	 */
	public function isAvailable(string $pageSettings, int $userId): bool
	{
		$additionalEntityTypeId = AdditionalTypePage::getEntityTypeIdBySettings($pageSettings);
		if ($additionalEntityTypeId !== null)
		{
			return self::isEntityTypePageAvailable($additionalEntityTypeId, $userId);
		}

		if (self::isSystemPage($pageSettings))
		{
			return self::checkIfSystemPageIsAvailable($pageSettings, $userId);
		}

		return self::isEntityTypePageAvailable(
			IntranetManager::getEntityTypeIdByPageSettings($pageSettings),
			$userId,
		);
	}

	private static function isEntityTypePageAvailable(?int $entityTypeId, int $userId): bool
	{
		if (!\CCrmOwnerType::IsDefined($entityTypeId))
		{
			return false;
		}

		$userPermissions = Container::getInstance()->getUserPermissions($userId);

		return
			$userPermissions->entityType()->canReadItems($entityTypeId)
			|| $userPermissions->dynamicType()->canUpdate($entityTypeId)
		;
	}

	/**
	 * @inheritDoc
	 */
	public function resolveComponent(string $pageSettings, Uri $url): ?Component
	{
		$additionalEntityTypeId = AdditionalTypePage::getEntityTypeIdBySettings($pageSettings);
		if ($additionalEntityTypeId !== null)
		{
			return self::redirectToPrimaryList($additionalEntityTypeId);
		}

		if (self::isSystemPage($pageSettings))
		{
			$systemPageCode = self::getSystemPageCode($pageSettings);
			$pageProviders = static::getSystemPageProviders();
			$dataClass = $pageProviders[$systemPageCode] ?? null;

			if (is_subclass_of($dataClass, SystemPageProvider::class))
			{
				return $dataClass::getComponent($pageSettings, $url);
			}

			return null;
		}

		$entityTypeId = IntranetManager::getEntityTypeIdByPageSettings($pageSettings);
		if (is_null($entityTypeId) || !\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
		{
			return null;
		}

		$customSections = IntranetManager::getCustomSections();
		if (is_null($customSections))
		{
			return null;
		}

		$router = Container::getInstance()->getRouter();
		$componentParameters = [];
		foreach ($customSections as $section)
		{
			foreach ($section->getPages() as $page)
			{
				if ($page->getSettings() !== $pageSettings)
				{
					continue;
				}

				$entityTypeId = IntranetManager::getEntityTypeIdByPageSettings($page->getSettings());
				if ($entityTypeId > 0)
				{
					$url = IntranetManager::getUrlForCustomSectionPage($section->getCode(), $page->getCode());
					$componentParameters = [
						'root' => $url?->getPath(),
					];

					$listView = $router->getCurrentListView($entityTypeId);
					$request = Application::getInstance()->getContext()->getRequest();
					$routerPageArgs = [
						'entityTypeId' => $entityTypeId,
						'request' => $request,
						'currentScope' => Scope::AutomatedSolution,
					];

					$defaultPage = $listView === Router::LIST_VIEW_LIST
						? new Item\ListPage(...$routerPageArgs)
						: new Item\KanbanPage(...$routerPageArgs);

					$router->setDefaultPage($defaultPage);
				}
			}
		}

		return (new Component())
			->setComponentTemplate('')
			->setComponentName('bitrix:crm.router')
			->setComponentParams($componentParameters)
		;
	}

	/**
	 * The page of a type in its additional section leads to the list of the type in the primary one.
	 */
	private static function redirectToPrimaryList(int $entityTypeId): ?Component
	{
		if (!\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
		{
			return null;
		}

		$url = Container::getInstance()->getRouter()->getItemListUrlInCurrentView($entityTypeId);
		if ($url === null || $url->getUri() === '')
		{
			return null;
		}

		LocalRedirect($url->getUri());

		return null;
	}

	public function getCounterId(string $pageSettings): ?string
	{
		$additionalEntityTypeId = AdditionalTypePage::getEntityTypeIdBySettings($pageSettings);
		if ($additionalEntityTypeId !== null)
		{
			// the very counter of the type page in the primary section
			return self::COUNTER_PREFIX . IntranetManager::preparePageSettingsForItemsList($additionalEntityTypeId);
		}

		return self::COUNTER_PREFIX . $pageSettings;
	}

	public function getCounterValue(string $pageSettings): ?int
	{
		return EntityCounterFactory::createNamed($this->getCounterId($pageSettings))?->getValue();
	}

	public static function getPageSettingsByCounterId(string $counterId): string
	{
		return preg_replace(sprintf("#^%s#", self::COUNTER_PREFIX), '', $counterId);
	}

	public static function isCustomSectionPageCounter(string $counterId): bool
	{
		return preg_match(sprintf("#^%s#", self::COUNTER_PREFIX), $counterId);
	}

	public static function isCustomSectionCounter(string $code): bool
	{
		return
			method_exists(Manager::class, 'isCustomSectionCounter')
			&& Manager::isCustomSectionCounter($code, 'crm');
	}

	public static function getCustomSectionIdByCounterId(string $code): int
	{
		return
			method_exists(Manager::class, 'getCustomSectionIdByCounterId')
				? Manager::getCustomSectionIdByCounterId($code, 'crm')
				: 0;
	}

	public static function getPagesSettingsByCustomSectionCounterId(string $code): array
	{
		$customSectionId = self::getCustomSectionIdByCounterId($code);

		return self::customSectionsCache()->getAllSettingsByCustomSectionId($customSectionId);
	}

	public static function hasCustomSection(Dynamic $factory): bool
	{
		$typeId = $factory->getEntityTypeId();
		$settingsName = IntranetManager::preparePageSettingsForItemsList($typeId);

		return self::customSectionsCache()->hasBySettingsName($settingsName);
	}

	/**
	 * @param int $entityTypeId
	 * @return int[]
	 */
	public static function getAllCustomSectionIdsByEntityTypeId(int $entityTypeId): array
	{
		$settingsName = IntranetManager::preparePageSettingsForItemsList($entityTypeId);
		return self::customSectionsCache()->getAllCustomSectionIdsBySettings($settingsName);
	}

	private static ?CrmCustomSectionCache $allAvailableCustomSections = null;

	private static function customSectionsCache(): CrmCustomSectionCache
	{
		if (self::$allAvailableCustomSections === null)
		{
			$sections = CustomSectionPageTable::getList([
				'select' => ['SETTINGS', 'CUSTOM_SECTION_ID'],
				'filter' => ['=MODULE_ID' => 'crm'],
				'cache' => ['ttl' => 3600],
			])->fetchAll();
			self::$allAvailableCustomSections = new CrmCustomSectionCache(
				array_merge($sections, self::fetchAdditionalSectionPagesSettings()),
			);
		}
		return self::$allAvailableCustomSections;
	}

	/**
	 * Rows like the ones of CustomSectionPageTable for the types bound to sections as additional ones,
	 * so the counters of these sections include the types too.
	 *
	 * @return array{SETTINGS: string, CUSTOM_SECTION_ID: int}[]
	 */
	private static function fetchAdditionalSectionPagesSettings(): array
	{
		$result = (new FetchAdditionalBindings())->execute();
		if (!$result->isSuccess())
		{
			return [];
		}

		$rows = [];
		foreach ($result->getData()['bindings'] ?? [] as $binding)
		{
			if ($binding['INTRANET_CUSTOM_SECTION_ID'] <= 0 || $binding['ENTITY_TYPE_ID'] <= 0)
			{
				continue;
			}

			$rows[] = [
				'SETTINGS' => IntranetManager::preparePageSettingsForItemsList($binding['ENTITY_TYPE_ID']),
				'CUSTOM_SECTION_ID' => $binding['INTRANET_CUSTOM_SECTION_ID'],
			];
		}

		return $rows;
	}

	public static function clearRuntimeCache(): void
	{
		self::$allAvailableCustomSections = null;
	}

	public static function buildCustomSectionCounterId(int $customSectionId): string
	{
		// @fixMe remove the condition after Manager::buildCustomSectionCounterId will be released in the intranet
		if (method_exists(Manager::class, 'buildCustomSectionCounterId'))
		{
			return Manager::buildCustomSectionCounterId('crm', $customSectionId);
		}

		return 'crm_custom_section_' . $customSectionId;
	}

	/**
	 * Returns true if page is a system (added by the developer)
	 *
	 * @param string $pageSettings
	 * @return bool
	 */
	public static function isSystemPage(string $pageSettings): bool
	{
		if (AdditionalTypePage::isAdditionalPage($pageSettings))
		{
			return false;
		}

		$pageProviders = static::getSystemPageProviders();
		foreach ($pageProviders as $systemPageCode => $systemPageProvider)
		{
			if (str_starts_with($pageSettings, $systemPageCode))
			{
				return true;
			}
		}

		return false;
	}

	public static function isSystemPageCounter(string $code): bool
	{
		$pageProviders = static::getSystemPageProviders();
		foreach ($pageProviders as $systemPageCode => $systemPageProvider)
		{
			if (str_starts_with($code, self::COUNTER_PREFIX . $systemPageCode))
			{
				return true;
			}
		}

		return false;
	}

	public function getSystemPages(CustomSection $section, bool $ignorePageAvailability = false): array
	{
		$systemPages = [];

		$pageProviders = static::getSystemPageProviders();
		foreach ($pageProviders as $systemPageProvider)
		{
			/** @var SystemPageProvider $systemPageProvider */
			if (!$ignorePageAvailability && !$systemPageProvider::isPageAvailable($section))
			{
				continue;
			}

			$systemPage = $systemPageProvider::getPageInstance($section);
			if (!is_null($systemPage))
			{
				$systemPages[] = $systemPage;
			}
		}

		return array_merge($systemPages, AdditionalTypePage::getPageInstances($section));
	}

	public function getPublicSystemPages(CustomSection $section, int $userId): array
	{
		$systemPages = [];

		$pageProviders = static::getSystemPageProviders();
		foreach ($pageProviders as $systemPageProvider)
		{
			/** @var SystemPageProvider $systemPageProvider */
			if (
				!$systemPageProvider::isPublicPage()
				|| !$systemPageProvider::isPageAvailable($section)
			)
			{
				continue;
			}

			$systemPage = $systemPageProvider::getPageInstance($section);
			if (!is_null($systemPage) && $this->isAvailable($systemPage->getSettings(), $userId))
			{
				$systemPages[] = $systemPage;
			}
		}

		foreach (AdditionalTypePage::getPageInstances($section) as $additionalPage)
		{
			if ($this->isAvailable($additionalPage->getSettings(), $userId))
			{
				$systemPages[] = $additionalPage;
			}
		}

		return $systemPages;
	}

	private static function checkIfSystemPageIsAvailable(string $pageSettings, int $userId): bool
	{
		[$pageCode, $sectionCode] = self::getSystemPageCodeAndSectionCode($pageSettings);
		$pageProviders = static::getSystemPageProviders();
		if (!isset($pageProviders[$pageCode]))
		{
			return false;
		}
		$customSections = IntranetManager::getCustomSections();
		$provider = new self();
		foreach ($customSections ?? [] as $customSection)
		{
			if ($customSection->getCode() === $sectionCode)
			{
				$isAutomatedSolutionAdmin = Container::getInstance()
					->getUserPermissions($userId)
					->automatedSolution()
					->isAutomatedSolutionAdmin($customSection->getId())
				;
				if ($isAutomatedSolutionAdmin)
				{
					return true;
				}

				$pages = $customSection->getPages();
				// system pages are available only if any entity pages are available:
				foreach ($pages as $page)
				{
					if (
						!self::isSystemPage($page->getSettings())
						&& !AdditionalTypePage::isAdditionalPage($page->getSettings())
						&& $provider->isAvailable($page->getSettings(), $userId)
					)
					{
						return true;
					}
				}

				break;
			}
		}

		return false;
	}

	private static function getSystemPageCode(string $pageSettings): string
	{
		[$pageCode] = self::getSystemPageCodeAndSectionCode($pageSettings);

		return $pageCode;
	}

	private static function getSystemPageCodeAndSectionCode(string $pageSettings): array
	{
		return explode(Provider::PAGE_SETTINGS_SEPARATOR, $pageSettings);
	}

	public function getAnalytics(string $pageSettings): array
	{
		if (self::isSystemPage($pageSettings))
		{
			if (self::getSystemPageCode($pageSettings) === PermissionsPage::CODE)
			{
				return (new ViewEvent())
					->setSection(Dictionary::SECTION_CUSTOM)
					->setSubSection(Dictionary::SUB_SECTION_CONTROL_PANEL)
					->buildData()
				;
			}
		}

		return [];
	}
}
