<?php

declare(strict_types=1);

namespace Bitrix\Disk\Copy\Integration;

use Bitrix\Disk\Integration\Socialnetwork\ProjectAccessCode;

final class GroupAccessCodeMapper
{
	/** @param array<int, int> $roleIdMap */
	public function __construct(
		private readonly int $sourceGroupId,
		private readonly int $targetGroupId,
		private readonly array $roleIdMap = [],
	)
	{
	}

	public function map(string $accessCode): ?string
	{
		$sourcePrefix = 'SG' . $this->sourceGroupId;
		if ($accessCode !== $sourcePrefix && !str_starts_with($accessCode, $sourcePrefix . '_'))
		{
			return $accessCode;
		}

		$sourceRoleId = ProjectAccessCode::customRoleId($accessCode);
		if ($sourceRoleId !== null)
		{
			$targetRoleId = $this->roleIdMap[$sourceRoleId] ?? null;

			return $targetRoleId === null
				? null
				: 'SG' . $this->targetGroupId . '_R' . $targetRoleId
			;
		}

		return 'SG' . $this->targetGroupId . substr($accessCode, strlen($sourcePrefix));
	}
}
