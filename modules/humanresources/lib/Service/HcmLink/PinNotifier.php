<?php

namespace Bitrix\HumanResources\Service\HcmLink;

interface PinNotifier
{
	public function send(int $userId, string $pin, int $taskId): bool;
}
