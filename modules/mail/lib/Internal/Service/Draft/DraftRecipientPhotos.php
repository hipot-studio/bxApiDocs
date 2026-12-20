<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Draft;

use Bitrix\Mail\Internals\Service\Mailbox\EmailNormalizer;
use Bitrix\Mail\MessageView\AvatarManager;

/**
 * Shared photos of senders for the address book recipients of a draft being opened.
 *
 * A draft keeps no link to such a photo: the link names the revision of the photo, and a photo replaced
 * or removed after saving would leave the draft with a refused image. The photos are looked up afresh
 * whenever the draft is read, one lookup for all its recipients.
 */
class DraftRecipientPhotos
{
	private const RECIPIENT_FIELDS = ['to', 'cc', 'bcc'];
	private const ADDRESS_BOOK_ENTITY = 'address_book';

	public function apply(array $snapshot): array
	{
		$emails = [];
		foreach (self::RECIPIENT_FIELDS as $field)
		{
			foreach ($snapshot[$field] ?? [] as $recipient)
			{
				if (self::needsPhoto($recipient))
				{
					$emails[] = (string)$recipient['email'];
				}
			}
		}
		if (empty($emails))
		{
			return $snapshot;
		}

		$urls = $this->fetchSenderAvatarUrls($emails);
		if (empty($urls))
		{
			return $snapshot;
		}

		$normalizer = new EmailNormalizer();
		foreach (self::RECIPIENT_FIELDS as $field)
		{
			foreach ($snapshot[$field] ?? [] as $index => $recipient)
			{
				if (!self::needsPhoto($recipient))
				{
					continue;
				}

				$address = $normalizer->normalize((string)$recipient['email']);
				if ($address !== null && isset($urls[$address]))
				{
					$snapshot[$field][$index]['avatar'] = $urls[$address];
				}
			}
		}

		return $snapshot;
	}

	/**
	 * Recipients of other sources carry their own picture in the draft.
	 */
	private static function needsPhoto(mixed $recipient): bool
	{
		return is_array($recipient)
			&& (string)($recipient['email'] ?? '') !== ''
			&& (string)($recipient['avatar'] ?? '') === ''
			&& in_array((string)($recipient['entityType'] ?? ''), ['', self::ADDRESS_BOOK_ENTITY], true);
	}

	/**
	 * @param string[] $emails
	 * @return array<string, string> Normalized address => url of the shared photo.
	 */
	protected function fetchSenderAvatarUrls(array $emails): array
	{
		return (new AvatarManager())->getSharedPhotoUrlsForAddresses($emails);
	}
}
