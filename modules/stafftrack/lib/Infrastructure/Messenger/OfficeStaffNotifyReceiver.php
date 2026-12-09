<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Messenger;

use Bitrix\Main\Messenger\Entity\MessageInterface;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\UnprocessableMessageException;
use Bitrix\Main\Messenger\Receiver\AbstractReceiver;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeStaffNotifier;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeStaffNotifyMessage;

class OfficeStaffNotifyReceiver extends AbstractReceiver
{
	protected function process(MessageInterface $message): void
	{
		if (!$message instanceof OfficeStaffNotifyMessage)
		{
			throw new UnprocessableMessageException($message);
		}

		$this->notifier()->deliver($message);
	}

	protected function notifier(): OfficeStaffNotifier
	{
		return new OfficeStaffNotifier();
	}
}
