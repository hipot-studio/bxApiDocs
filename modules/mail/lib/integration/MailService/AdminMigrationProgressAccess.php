<?php

declare(strict_types=1);

namespace Bitrix\Mail\Integration\MailService;

use Bitrix\Mail\Access\Model\UserModel;
use Bitrix\Mail\Public\Features\AdminMigrationProgressEarlyVisibilityFeature;
use Bitrix\Main\Config\Feature;

final class AdminMigrationProgressAccess
{
	public const EARLY_DISPLAY_OPTION = 'migration_admin_progress_early_visibility';

	public function canRead(int $userId): bool
	{
		return $userId > 0 && UserModel::createFromId($userId)->isAdmin();
	}

	public function canControl(int $userId): bool
	{
		return $this->canRead($userId);
	}

	public function isEarlyDisplayEnabled(): bool
	{
		return Feature::isEnabled(AdminMigrationProgressEarlyVisibilityFeature::class);
	}

	public function canShowProgress(bool $regularlyVisible): bool
	{
		return $regularlyVisible || $this->isEarlyDisplayEnabled();
	}
}
