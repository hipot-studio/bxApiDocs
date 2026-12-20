<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Sender\Avatar;

use Bitrix\Mail\Helper\Message;
use Bitrix\Mail\Internals\Service\Mailbox\EmailNormalizer;
use Bitrix\Main\Mail\Address;

/**
 * The one reading of the sender of a letter for the shared photo: the index, the page and the image output
 * have to agree on whose letter it is. A FROM field naming two different addresses has no sender for it,
 * otherwise a letter grounding one address could hand out the photo of the other.
 */
final class SenderAddress
{
	/**
	 * @return string|null Normalized address of the only sender; null - none or more than one.
	 */
	public static function normalize(string $fieldFrom): ?string
	{
		$normalizer = new EmailNormalizer();
		$sender = null;
		foreach (Message::parseAddressList($fieldFrom) as $candidate)
		{
			$address = new Address($candidate);
			if (!$address->validate())
			{
				continue;
			}

			$email = $normalizer->normalize($address->getEmail());
			if ($email === null)
			{
				continue;
			}

			if ($sender !== null && $sender !== $email)
			{
				return null;
			}
			$sender = $email;
		}

		return $sender;
	}
}
