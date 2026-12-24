<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office\TariffRequest;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\LoaderException;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\DepartmentProvider;
use Bitrix\StaffTrack\Internal\Integration\Im\MessageService;
use Bitrix\StaffTrack\Internal\Integration\Main\ActiveUserFilter;

class TariffRequestChatService
{
	private const LOCK_TIMEOUT = 5;

	private MessageService $messageService;

	public function __construct(?MessageService $messageService = null)
	{
		$this->messageService = $messageService ?? new MessageService();
	}

	/**
	 * @throws LoaderException
	 */
	public function openWithAdmins(int $userId): Result
	{
		$result = new Result();

		if (!MessageService::isImModuleLoaded())
		{
			return $result->addError(new Error('IM module is not available'));
		}

		$adminIds = array_values(array_diff($this->getActiveAdminIds(), [$userId]));
		if (empty($adminIds))
		{
			return $result->addError(new Error('Portal administrators not found'));
		}

		$lockName = $this->getLockName($userId);
		$connection = Application::getConnection();
		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			return $result->addError(new Error('Offices tariff chat is being created by another request'));
		}

		try
		{
			return $this->findOrCreate($userId, $adminIds);
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	/**
	 * @return int[]
	 */
	protected function getActiveAdminIds(): array
	{
		return (new ActiveUserFilter())->filter(DepartmentProvider::getAdminIds());
	}

	/**
	 * @param int[] $adminIds
	 */
	private function findOrCreate(int $userId, array $adminIds): Result
	{
		$existingChatId = $this->messageService->findOfficesTariffChatId($userId);
		if ($existingChatId > 0)
		{
			$this->messageService->addMissingMembers($existingChatId, $adminIds);

			return (new Result())->setData(['chatId' => $existingChatId]);
		}

		return $this->messageService->createOfficesTariffChat($userId, $adminIds);
	}

	private function getLockName(int $userId): string
	{
		return 'stafftrack.offices_tariff_chat.' . $userId;
	}
}
