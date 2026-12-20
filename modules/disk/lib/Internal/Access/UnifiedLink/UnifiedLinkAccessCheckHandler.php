<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Access\UnifiedLink;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Internal\Service\UnifiedLink\Configuration;
use Bitrix\Disk\Internal\Repository\UnifiedLinkAccessRepository;

class UnifiedLinkAccessCheckHandler extends ChainableAccessCheckHandler
{
	protected UnifiedLinkUserAccessResolver $userAccessResolver;

	public function __construct(
		int $userId,
		private readonly bool $fresh = false,
		private readonly array $snapshot = [],
		private readonly bool $structural = false,
	)
	{
		$this->userAccessResolver = new UnifiedLinkUserAccessResolver($userId);
	}

	protected function doCheck(BaseObject $baseObject): UnifiedLinkAccessLevel
	{
		return $this->userAccessResolver->canUseUnifiedLink($baseObject)
			? $this->getAccessLevelForObject($baseObject)
			: UnifiedLinkAccessLevel::Denied
		;
	}

	protected function doCheckCollection(array $baseObjects): array
	{
		$objectIds = array_keys($baseObjects);
		$result = [];
		$accessLevels = UnifiedLinkAccessRepository::getByObjectIds($objectIds);

		foreach ($baseObjects as $objectId => $baseObject)
		{
			if (!$this->userAccessResolver->canUseUnifiedLink($baseObject))
			{
				continue;
			}

			$result[$objectId] = $accessLevels[$objectId] ?? $this->getDefaultAccessLevel($baseObject);
		}

		return $result;
	}

	protected function getAccessSource(): UnifiedLinkAccessSource
	{
		return UnifiedLinkAccessSource::UnifiedLink;
	}

	protected function getAccessLevelForObject(BaseObject $baseObject): UnifiedLinkAccessLevel
	{
		$id = (int)$baseObject->getId();
		$level = $this->fresh
			? ($this->snapshot['levels'][$id] ?? null)
			: UnifiedLinkAccessRepository::getByObjectId($id)
		;

		return $level
			?? $this->getDefaultAccessLevel($baseObject)
		;
	}

	/**
	 * The level by default is meant for working on the content of the object. For a structural change -
	 * trash, move, rename, add - it counts no higher than Read: such a right comes only from a level the owner
	 * set explicitly or from another source of access.
	 */
	protected function getDefaultAccessLevel(BaseObject $baseObject): UnifiedLinkAccessLevel
	{
		$level = Configuration::getDefaultAccessLevelForObject($baseObject);

		if ($this->structural && $level->value > UnifiedLinkAccessLevel::Read->value)
		{
			return UnifiedLinkAccessLevel::Read;
		}

		return $level;
	}
}
