<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Attachment;

use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;

/**
 * Ties the archive link of a letter to the user it was issued for. The link is a plain GET without a CSRF
 * token, so the signature is what keeps it from opening another letter or serving another user. It has no
 * expiry, like the archive links of the message view: the access to the mailbox is checked on every download.
 */
final class ArchiveLinkSignature
{
	public const ERROR_INVALID = 'ARCHIVE_LINK_INVALID';

	private const SALT = 'mail.attachment.archive';

	public function __construct(
		private readonly Signer $signer = new Signer(),
	)
	{
	}

	public function sign(int $userId, int $messageId): string
	{
		return $this->signer->getSignature($this->payload($userId, $messageId), self::SALT);
	}

	public function isValid(string $signature, int $userId, int $messageId): bool
	{
		if ($signature === '' || $userId <= 0 || $messageId <= 0)
		{
			return false;
		}

		try
		{
			return $this->signer->validate($this->payload($userId, $messageId), $signature, self::SALT);
		}
		catch (BadSignatureException)
		{
			return false;
		}
	}

	private function payload(int $userId, int $messageId): string
	{
		return $userId . '|' . $messageId;
	}
}
