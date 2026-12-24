<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\AddressBook;

use Bitrix\Mail\MailMessageTable;

/**
 * The address fields of a letter keep at most 255 characters, so a long list of addressees loses its tail there.
 * Such letters get their fields read anew from the stored header, as the sending of the letter does.
 */
final class LetterAddressFields
{
	private const FIELD_LIMIT = 255;

	private const HEADER_NAMES = [
		'FIELD_FROM' => 'FROM',
		'FIELD_TO' => 'TO',
		'FIELD_CC' => 'CC',
		'FIELD_BCC' => 'BCC',
		'FIELD_REPLY_TO' => 'REPLY-TO',
	];

	/**
	 * @param list<array<string, mixed>> $letters Rows with ID and the address fields.
	 * @param string[] $fields
	 * @return list<array<string, mixed>> The same rows, the truncated fields restored from the header.
	 */
	public static function restoreTruncated(int $mailboxId, array $letters, array $fields): array
	{
		$truncated = [];
		foreach ($letters as $key => $letter)
		{
			foreach ($fields as $field)
			{
				if (mb_strlen((string)($letter[$field] ?? '')) >= self::FIELD_LIMIT)
				{
					$truncated[(int)$letter['ID']] = $key;
					break;
				}
			}
		}

		if ($truncated === [])
		{
			return $letters;
		}

		$headers = MailMessageTable::query()
			->setSelect(['ID', 'HEADER'])
			->where('MAILBOX_ID', $mailboxId)
			->whereIn('ID', array_keys($truncated))
			->exec()
		;
		foreach ($headers as $row)
		{
			$header = (string)$row['HEADER'];
			if ($header === '')
			{
				continue;
			}

			$parsedHeader = \CMailMessage::parseHeader($header, 'UTF-8');
			$key = $truncated[(int)$row['ID']];
			foreach ($fields as $field)
			{
				$name = self::HEADER_NAMES[$field] ?? null;
				if ($name === null)
				{
					continue;
				}

				$value = $parsedHeader->getHeader($name);
				$value = is_array($value) ? implode(', ', $value) : (string)$value;
				if ($value !== '')
				{
					$letters[$key][$field] = $value;
				}
			}
		}

		return $letters;
	}
}
