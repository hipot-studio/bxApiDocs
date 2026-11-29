<?php

declare(strict_types=1);

namespace Bitrix\Vote\Integration\Im\Autoclose;

use Bitrix\Main\Messenger\Entity\MessageInterface;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\UnprocessableMessageException;
use Bitrix\Main\Messenger\Receiver\AbstractReceiver;

final class PollAutocloseReceiver extends AbstractReceiver
{
	protected function process(MessageInterface $message): void
	{
		if (!$message instanceof PollAutocloseMessage)
		{
			throw new UnprocessableMessageException($message);
		}

		(new PollAutocloseService())->handle($message);
	}
}
