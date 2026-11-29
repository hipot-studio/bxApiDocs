<?php

namespace Bitrix\BIConnector\ExternalSource\Access;

use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Service\SourceAccessService;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Main\Localization\Loc;

/**
 * Entry point checks for external sources. Direct controller and component calls must not rely
 * on the interface hiding the source, so every entry point asks the guard explicitly.
 *
 * With the axis off the guard lets everything through: the entry points keep checking the right of the
 * analyst workspace themselves, as they did before the axis. A source that does not exist is let through
 * as well: there is nothing to protect, and the entry point answers that the source is not found.
 */
final class SourceAccessGuard
{
	public const ERROR_SOURCE_ACCESS_DENIED = 'SOURCE_ACCESS_DENIED';
	public const ERROR_EXTERNAL_DATA_ADD_DENIED = 'EXTERNAL_DATA_ADD_DENIED';

	public static function checkUse(int $sourceId, ?int $userId = null): ?UserFacingError
	{
		$service = SourceAccessService::getInstance();
		if (
			$sourceId <= 0
			|| !$service->isEnabled()
			|| !$service->sourceExists($sourceId)
			|| $service->canUse($sourceId, $userId)
		)
		{
			return null;
		}

		return self::createSourceAccessError();
	}

	public static function checkManage(int $sourceId, ?int $userId = null): ?UserFacingError
	{
		$service = SourceAccessService::getInstance();
		if (
			!$service->isEnabled()
			|| ($sourceId > 0 && !$service->sourceExists($sourceId))
			|| ($sourceId > 0 && $service->canManage($sourceId, $userId))
		)
		{
			return null;
		}

		return self::createSourceAccessError();
	}

	public static function checkAdd(?int $userId = null): ?UserFacingError
	{
		$service = SourceAccessService::getInstance();
		if (!$service->isEnabled() || $service->canAddExternalData($userId))
		{
			return null;
		}

		return new UserFacingError(
			Loc::getMessage('BICONNECTOR_SOURCE_ACCESS_GUARD_ADD_DENIED') ?? '',
			self::ERROR_EXTERNAL_DATA_ADD_DENIED,
		);
	}

	/**
	 * Identifiers of the permission axis sources available for use, or null when the permission model is off.
	 *
	 * @return int[]|null
	 */
	public static function getUsableSourceIds(?int $userId = null): ?array
	{
		$sourceAccessService = SourceAccessService::getInstance();
		if (!$sourceAccessService->isEnabled())
		{
			return null;
		}

		return $sourceAccessService->filterUsable($sourceAccessService->getAxisSourceIds(), $userId);
	}

	/**
	 * ORM filter that limits a source list to sources available for use. Empty when the permission model is off.
	 */
	public static function getUsableSourceFilter(?int $userId = null): array
	{
		$usableIds = self::getUsableSourceIds($userId);
		if ($usableIds === null)
		{
			return [];
		}

		// Sources outside the axis follow the right to add external data.
		$filter = [
			'LOGIC' => 'OR',
			'@ID' => $usableIds ?: [0],
		];
		if (SourceAccessService::getInstance()->canAddExternalData($userId))
		{
			$filter['@TYPE'] = PermissionDictionary::getSourceTypesOutsideAxis();
		}

		return $filter;
	}

	private static function createSourceAccessError(): UserFacingError
	{
		return new UserFacingError(
			Loc::getMessage('BICONNECTOR_SOURCE_ACCESS_GUARD_SOURCE_DENIED') ?? '',
			self::ERROR_SOURCE_ACCESS_DENIED,
		);
	}
}
