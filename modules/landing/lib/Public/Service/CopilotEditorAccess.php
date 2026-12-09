<?php

declare(strict_types=1);

namespace Bitrix\Landing\Public\Service;

use Bitrix\Landing\Connector\Ai;
use Bitrix\Landing\Internals\SiteTable;
use Bitrix\Landing\Rights;
use Bitrix\Landing\Site\Type;

final class CopilotEditorAccess
{
	public static function canUse(string $context, string $feature, mixed $parameters): bool
	{
		if ($feature === 'image_site' && preg_match('/^image_site_(settings_)?([1-9][0-9]*)$/D', $context, $match))
		{
			$operations = $match[1] === 'settings_'
				? [Rights::ACCESS_TYPES['sett'], Rights::ACCESS_TYPES['edit']]
				: [Rights::ACCESS_TYPES['edit']]
			;

			return self::hasAccessForSite((int)$match[2], $operations) && Ai::isImageActive();
		}

		if ($feature !== '' || !in_array($context, ['editor', 'edit_block_slider', 'settings'], true))
		{
			return false;
		}

		$siteId = is_array($parameters) ? $parameters['siteId'] ?? null : null;
		if ((!is_string($siteId) && !is_int($siteId)) || !preg_match('/^[1-9][0-9]*$/D', (string)$siteId))
		{
			return false;
		}

		$operation = $context === 'settings' ? Rights::ACCESS_TYPES['sett'] : Rights::ACCESS_TYPES['edit'];

		return self::hasAccessForSite((int)$siteId, [$operation]) && Ai::isTextActive();
	}

	private static function hasAccessForSite(int $siteId, array $operations): bool
	{
		$site = SiteTable::query()
			->setSelect(['TYPE'])
			->where('ID', $siteId)
			->where('DELETED', 'N')
			->fetch()
		;
		if (!$site)
		{
			return false;
		}

		$previousScope = Type::getCurrentScopeId();
		try
		{
			Type::setScope($site['TYPE']);

			if (Type::isScopeEntered($site['TYPE']))
			{
				foreach ($operations as $operation)
				{
					if (Rights::hasAccessForSite($siteId, $operation))
					{
						return true;
					}
				}
			}

			return false;
		}
		finally
		{
			if ($previousScope === null)
			{
				Type::clearScope();
			}
			else
			{
				Type::setScope($previousScope);
			}
		}
	}
}
