<?php

namespace Bitrix\Sign\Debug;

/**
 * Builds the `key=value` tokens that let a text record of sign be found by the entity it is about:
 * `document.id=12 document.uid=R-AB-1C2D-3E4F-5G6H member.id=3 member.uid=<32> status.from=… status.to=…`.
 *
 * The order is fixed. An absent value leaves no token, and so does a UID that does not have its form: such a
 * value may be a secret, and the token would make the record look searchable when it is not. A status is a code;
 * one of another form may come from a callback as is, and a line break in it would draw a forged record.
 */
final class EntityLogTokens
{
	private const STATUS_PATTERN = '/^[A-Za-z0-9_]{1,32}\z/';

	public static function build(
		?int $documentId = null,
		mixed $documentUid = null,
		?int $memberId = null,
		mixed $memberUid = null,
		?string $statusFrom = null,
		?string $statusTo = null,
	): string
	{
		$tokens = [
			'document.id' => $documentId,
			'document.uid' => UidFormat::isDocumentUid($documentUid) ? $documentUid : null,
			'member.id' => $memberId,
			'member.uid' => UidFormat::isMemberUid($memberUid) ? $memberUid : null,
			'status.from' => self::isStatus($statusFrom) ? $statusFrom : null,
			'status.to' => self::isStatus($statusTo) ? $statusTo : null,
		];

		$pairs = [];
		foreach ($tokens as $key => $value)
		{
			if ($value !== null && $value !== '')
			{
				$pairs[] = $key . '=' . $value;
			}
		}

		return implode(' ', $pairs);
	}

	private static function isStatus(?string $value): bool
	{
		return $value !== null && preg_match(self::STATUS_PATTERN, $value) === 1;
	}
}
