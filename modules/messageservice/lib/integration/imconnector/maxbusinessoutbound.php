<?php

declare(strict_types=1);

namespace Bitrix\MessageService\Integration\ImConnector;

use Bitrix\Crm\ItemIdentifier;
use Bitrix\ImConnector\MaxBusiness\FirstMessage;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\MessageService\Internal\Service\MaxBusiness\Outbound;

final class MaxBusinessOutbound implements Outbound
{
	public const ERROR_MODULES_NOT_LOADED = 'MAXBUSINESS_MODULES_NOT_LOADED';
	public const ERROR_ITEM_INVALID = 'MAXBUSINESS_ITEM_INVALID';

	public function send(
		int $lineId,
		string $phoneE164,
		string $text,
		int $managerId,
		int $entityTypeId,
		int $entityId,
	): Result
	{
		$result = new Result();

		if (!Loader::includeModule('imconnector') || !Loader::includeModule('crm'))
		{
			return $result->addError(new Error('imconnector or crm is not installed', self::ERROR_MODULES_NOT_LOADED));
		}

		try
		{
			$item = new ItemIdentifier($entityTypeId, $entityId);
		}
		catch (ArgumentException)
		{
			return $result->addError(new Error('The element of CRM is invalid', self::ERROR_ITEM_INVALID));
		}

		$sent = (new FirstMessage())->send($lineId, $phoneE164, $text, $managerId, $item);
		if (!$sent->isSuccess())
		{
			return $result->addErrors($sent->getErrors());
		}

		$data = $sent->getResult();

		return $result->setData(['messageId' => (int)($data['messageId'] ?? 0)]);
	}
}
