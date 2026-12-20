<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Bitrix24;

use Bitrix\Bitrix24\Public\Command\ClosingDocuments\SaveAudienceCommand;
use Bitrix\Bitrix24\Public\Provider\ClosingDocuments\AccessProvider;
use Bitrix\Intranet\Internal\Integration\Bitrix24\Dto\ClosingDocumentsSettings;
use Bitrix\Main\Loader;

class ClosingDocuments
{
	public function getSettings(): ?ClosingDocumentsSettings
	{
		if (!$this->isAvailable())
		{
			return null;
		}

		$provider = new AccessProvider();

		if (!$provider->isFeatureEnabled())
		{
			return null;
		}

		$audience = $provider->getAudience();
		$accessCodes = [];

		foreach ($audience->users as $userId)
		{
			$accessCodes[] = 'U' . $userId;
		}

		foreach ($audience->departments as $departmentId)
		{
			$accessCodes[] = 'D' . $departmentId;
		}

		return new ClosingDocumentsSettings($audience->allEmployees, ...$accessCodes);
	}

	public function saveAudience(bool $allEmployees, array $userIds, array $departmentIds): void
	{
		if (!$this->isAvailable())
		{
			return;
		}

		(new SaveAudienceCommand($allEmployees, $userIds, $departmentIds))->run();
	}

	private function isAvailable(): bool
	{
		return Loader::includeModule('bitrix24')
			&& class_exists(AccessProvider::class)
			&& class_exists(SaveAudienceCommand::class)
		;
	}
}
