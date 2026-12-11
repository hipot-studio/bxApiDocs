<?php

namespace Bitrix\Crm\Integration\Intranet\SystemPageProvider;

use Bitrix\Crm\Integration\Intranet\CustomSectionProvider;
use Bitrix\Crm\Service\Container;
use Bitrix\Intranet\CustomSection\DataStructures\CustomSection;
use Bitrix\Intranet\CustomSection\DataStructures\CustomSectionPage;

/**
 * Pages of the types bound to a custom section as additional ones.
 *
 * The settings of such a page never match the settings of a type page ('<entityTypeId>_list'),
 * so IntranetManager, Router and permissions do not take it for a page of the type in this section.
 * Don't access Crm Router here: the pages are built inside CustomSectionProvider::getSystemPages.
 */
final class AdditionalTypePage
{
	public const CODE = 'additional';
	// after the own pages of the section and before the system ones
	private const SORT = 990000;
	private const SETTINGS_REGEX = '#^' . self::CODE . '~[^~]+~(\d+)$#';

	/**
	 * @param CustomSection $section
	 * @return CustomSectionPage[]
	 */
	public static function getPageInstances(CustomSection $section): array
	{
		$sectionId = (int)$section->getId();
		$sectionCode = (string)$section->getCode();
		if ($sectionId <= 0 || $sectionCode === '')
		{
			return [];
		}

		$container = Container::getInstance();
		$entityTypeIds = $container
			->getAutomatedSolutionManager()
			->getAdditionalEntityTypeIdsByIntranetCustomSectionId($sectionId)
		;

		$pages = [];
		foreach ($entityTypeIds as $index => $entityTypeId)
		{
			$type = $container->getTypeByEntityTypeId($entityTypeId);
			if ($type === null)
			{
				continue;
			}

			$pages[] = (new CustomSectionPage())
				->setCode(self::CODE . '_' . $entityTypeId)
				->setTitle((string)$type->getTitle())
				->setSort(self::SORT + $index)
				->setSettings(self::buildSettings($sectionCode, $entityTypeId))
				->setModuleId('crm')
				->setDisabledInCtrlPanel(true)
			;
		}

		return $pages;
	}

	public static function isAdditionalPage(string $settings): bool
	{
		return self::getEntityTypeIdBySettings($settings) !== null;
	}

	public static function getEntityTypeIdBySettings(string $settings): ?int
	{
		if (!preg_match(self::SETTINGS_REGEX, $settings, $matches))
		{
			return null;
		}

		$entityTypeId = (int)$matches[1];

		return $entityTypeId > 0 ? $entityTypeId : null;
	}

	private static function buildSettings(string $sectionCode, int $entityTypeId): string
	{
		return implode(
			CustomSectionProvider::PAGE_SETTINGS_SEPARATOR,
			[self::CODE, $sectionCode, $entityTypeId],
		);
	}
}
