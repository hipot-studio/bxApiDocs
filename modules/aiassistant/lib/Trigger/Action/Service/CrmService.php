<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action\Service;

use Bitrix\Crm\Service\Container;

class CrmService extends BaseService
{
	private array $crmAdminStatuses = [];

	public function isUserCrmAdmin(int $userId): bool
	{
		if (!array_key_exists($userId, $this->crmAdminStatuses))
		{
			$this->crmAdminStatuses[$userId] = Container::getInstance()->getUserPermissions($userId)->admin()->isCrmAdmin();
		}

		return $this->crmAdminStatuses[$userId];
	}
}
