<?php

declare(strict_types=1);

namespace Bitrix\MessageService\Internal\Service\MaxBusiness;

use Bitrix\Main\Result;

/**
 * Transport of the MAX for business sender: the first message to a client through the open line.
 * Resolved through the service locator at the moment of a call.
 */
interface Outbound
{
	/**
	 * Opens the outgoing session of the line for the client bound to the element of CRM and writes the message
	 * of the manager to its chat. MAX is not waited for: delivery and refusal come later as events of the line.
	 *
	 * @return Result `messageId` (int) of the message in the chat of the line;
	 * the code of an error is the reason of the refusal.
	 */
	public function send(
		int $lineId,
		string $phoneE164,
		string $text,
		int $managerId,
		int $entityTypeId,
		int $entityId,
	): Result;
}
