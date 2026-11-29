<?php
declare(strict_types=1);

namespace Bitrix\Disk\Public\Command;

use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Document\OnlyOffice\Cloud\Registration;
use Bitrix\Disk\Document\OnlyOffice\Configuration;
use Bitrix\Disk\Document\Vibeoffice\Box\AutoConnectJournal;
use Bitrix\Disk\Document\Vibeoffice\Box\ConnectionGuard;
use Bitrix\Disk\UserConfiguration;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

class UnregisterCloudClientCommandHandler
{
	/**
	 * @param UnregisterCloudClientCommand $command
	 * @return array<int, Error>
	 */
	public function __invoke(UnregisterCloudClientCommand $command): array
	{
		$result = (new ConnectionGuard())->withLock(
			fn (): Result => (new Result())->addErrors($this->unregister()),
		);

		return $result->getErrors();
	}

	/**
	 * @return array<int, Error>
	 */
	private function unregister(): array
	{
		$configuration = new Configuration();
		$cloudRegistrationData = $configuration->getStoredCloudRegistrationData();

		if (!is_array($cloudRegistrationData))
		{
			AutoConnectJournal::disable();
			return [];
		}

		$serviceUrl = $cloudRegistrationData['serverHost'];
		$cloudRegistration = new Registration($serviceUrl);
		$unregisterPortalResult = $cloudRegistration->unregisterPortal();

		if ($unregisterPortalResult->isSuccess())
		{
			$configuration->resetCloudRegistration();
			UserConfiguration::resetDocumentServiceForAllUsers();
			DocumentSessionTable::deleteByService(DocumentService::OnlyOffice);
			AutoConnectJournal::disable();

			return [];
		}

		return $unregisterPortalResult->getErrors();
	}
}
