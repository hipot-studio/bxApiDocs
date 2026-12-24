<?php

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Integration\Im\MessageService;
use Bitrix\StaffTrack\Internal\Service\Office\TariffRequest\TariffRequestChatService;

class ChatProvider
{
	public function createDepartmentHeadChat(): Result
	{
		$result = new Result();

		$chatCreateResult = MessageService::createChatWithDepartmentHead();
		if (!$chatCreateResult->isSuccess())
		{
			return $result->addErrors($chatCreateResult->getErrors());
		}

		return $result->setData($chatCreateResult->getData());
	}

	public function createOfficesTariffAdminChat(int $userId): Result
	{
		return (new TariffRequestChatService())->openWithAdmins($userId);
	}
}
