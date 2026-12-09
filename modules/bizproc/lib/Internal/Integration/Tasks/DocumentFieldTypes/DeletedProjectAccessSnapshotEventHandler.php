<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Integration\Tasks\DocumentFieldTypes;

use Bitrix\Intranet\Settings\Tools\ToolsManager;
use Bitrix\Main\Loader;
use Bitrix\Socialnetwork\Collab\CollabFeature;
use Bitrix\Socialnetwork\Helper;
use Bitrix\Socialnetwork\Item\Workgroup\Type;
use Bitrix\Socialnetwork\UserToGroupTable;
use Bitrix\Socialnetwork\WorkgroupSiteTable;
use Bitrix\Socialnetwork\WorkgroupTable;

class DeletedProjectAccessSnapshotEventHandler
{
	public function __construct(private readonly ?DeletedProjectAccessSnapshotRepository $repository = null)
	{
	}

	public static function onSocNetGroupDelete(int $groupId): void
	{
		try
		{
			(new self())->capture($groupId);
		}
		catch (\Throwable)
		{
			// The deletion must continue; a missing snapshot is always hidden.
		}
	}

	public function capture(int $groupId): void
	{
		if ($groupId <= 0 || !Loader::includeModule('socialnetwork'))
		{
			return;
		}

		$project = $this->loadProject($groupId);
		if (
			$project === null
			|| ($project['PROJECT'] ?? null) !== 'Y'
			|| !$this->isProjectSelectionAvailable($project)
		)
		{
			return;
		}

		$siteIds = $this->loadSites($groupId);
		if ($siteIds === [])
		{
			return;
		}

		$memberIds = $this->loadMemberIds($groupId);
		if ($memberIds === [])
		{
			return;
		}

		($this->repository ?? new DeletedProjectAccessSnapshotRepository())
			->save($groupId, $memberIds, $siteIds, time())
		;
	}

	protected function loadProject(int $projectId): ?array
	{
		return WorkgroupTable::query()
			->setSelect(['PROJECT', 'SCRUM_MASTER_ID', 'TYPE'])
			->where('ID', $projectId)
			->setLimit(1)
			->exec()
			->fetch() ?: null;
	}

	protected function loadSites(int $projectId): array
	{
		$result = WorkgroupSiteTable::query()
			->setSelect(['SITE_ID'])
			->where('GROUP_ID', $projectId)
			->exec()
		;

		$siteIds = [];
		while ($row = $result->fetch())
		{
			$siteIds[] = (string)$row['SITE_ID'];
		}

		return $siteIds;
	}

	protected function loadMemberIds(int $projectId): array
	{
		$result = UserToGroupTable::query()
			->setSelect(['USER_ID'])
			->where('GROUP_ID', $projectId)
			->whereIn('ROLE', UserToGroupTable::getRolesMember())
			->exec()
		;

		$memberIds = [];
		while ($row = $result->fetch())
		{
			$memberIds[] = (int)$row['USER_ID'];
		}

		return $memberIds;
	}

	protected function isProjectSelectionAvailable(array $project): bool
	{
		if (
			($project['TYPE'] ?? null) === Type::Collab->value
			&& !CollabFeature::isFeatureEnabledInPortalSettings()
			&& !\Bitrix\Socialnetwork\V2\Feature::isNewProjectsOn()
		)
		{
			return false;
		}

		if (
			\Bitrix\Socialnetwork\V2\Feature::isNewProjectsOn()
			&& !Helper\Feature::isFeatureEnabled(Helper\Feature::PROJECTS_GROUPS)
			&& !Helper\Feature::canTurnOnTrial(Helper\Feature::PROJECTS_GROUPS)
		)
		{
			return false;
		}

		if (!Loader::includeModule('intranet'))
		{
			return true;
		}

		$toolId = empty($project['SCRUM_MASTER_ID']) ? 'projects' : 'scrum';

		return ToolsManager::getInstance()->checkAvailabilityByToolId($toolId);
	}
}
