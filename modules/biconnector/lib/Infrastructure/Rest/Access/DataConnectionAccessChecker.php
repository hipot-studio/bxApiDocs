<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Access;

use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionAccess;
use Bitrix\BIConnector\Internal\Operation\DataConnection\PortalIdentity;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\BitrixGptChat;
use Bitrix\Rest\V3\Mcp\Access\MethodAccessCheckerInterface;
use Bitrix\Rest\V3\Schema\MethodDescription;

class DataConnectionAccessChecker implements MethodAccessCheckerInterface
{
	public function __construct(private readonly PortalIdentity $portalIdentity = new PortalIdentity())
	{
	}

	public function canAccess(MethodDescription $methodDescription, int $userId): bool
	{
		return $this->isAvailable($userId);
	}

	public function isAvailable(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		if (!(new DataConnectionAccess())->checkUserReadiness($userId)->isSuccess())
		{
			return false;
		}

		if ($this->portalIdentity->getPortalKey() === null)
		{
			return false;
		}

		return $this->isAgentAvailable();
	}

	protected function isAgentAvailable(): bool
	{
		return BitrixGptChat::isAgentAvailable();
	}
}
