<?php

declare(strict_types=1);

namespace Bitrix\Mail\Helper\Mailbox;

final class OAuthTransactionState
{
	public static function isActive(object $connection): ?bool
	{
		if (is_callable([$connection, 'isTransactionActive']))
		{
			return $connection->isTransactionActive();
		}
		if (is_callable([$connection, 'getTransactionLevel']))
		{
			return $connection->getTransactionLevel() > 0;
		}

		return null;
	}
}
