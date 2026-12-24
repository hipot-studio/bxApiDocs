<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Async\Message;

use Bitrix\Main\Messenger\Entity\AbstractMessage;

/**
 * A job of the copy of the owner's contacts: without a user it is an access change whose new users are still to be
 * found, with a user it is a portion of the copy to that user, continued after the contact afterContactId of the owner.
 */
class ContactShareCopyMessage extends AbstractMessage
{
	/**
	 * @param string[] $previousAccessCodes
	 * @param string[] $currentAccessCodes
	 */
	public function __construct(
		public readonly int $mailboxId,
		public readonly int $ownerId,
		public readonly ?array $previousAccessCodes = [],
		public readonly ?array $currentAccessCodes = [],
		public readonly ?int $userId = null,
		public readonly ?int $afterContactId = 0,
	)
	{
	}
}
