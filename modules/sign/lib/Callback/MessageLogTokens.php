<?php

namespace Bitrix\Sign\Callback;

use Bitrix\Sign\Debug\EntityLogTokens;
use Bitrix\Sign\Debug\UidFormat;

/**
 * Builds the tokens of a callback record: `type=<type> document.uid=… member.uid=…`.
 *
 * The type is printed only as one of the known message types: the raw value comes from outside and may carry
 * a line break. The UIDs are read from the data of the message by its type, never through the typed getters,
 * which throw on a missing key.
 *
 * A member UID is printed only next to a document UID of its form. A legacy (v1) callback carries the hash of
 * the document, which has another form, and the hash of the member, which has the form of a member UID and is
 * the secret of the signing link.
 */
final class MessageLogTokens
{
	private const UNKNOWN_TYPE = 'unknown';

	/**
	 * Message type => [key of the document UID, key of the member UID or null].
	 */
	private const UID_KEYS = [
		Messages\DocumentStatus::Type => ['code', null],
		Messages\Member\InviteToSign::Type => ['documentUid', 'memberUid'],
		Messages\Mobile\SigningConfirm::Type => ['documentUid', 'memberUid'],
		Messages\Member\MemberStatusChanged::Type => ['documentUid', 'memberUid'],
		Messages\Member\MemberResultFile::Type => ['documentUid', 'memberUid'],
		Messages\Member\MemberResultFileReady::Type => ['documentUid', 'memberUid'],
		Messages\Member\MemberPrintVersionFile::Type => ['documentUid', 'memberUid'],
		Messages\Member\MemberPrintVersionFileReady::Type => ['documentUid', 'memberUid'],
		Messages\TimelineEvent::Type => ['documentCode', 'memberCode'],
		Messages\DocumentOperation::Type => ['documentCode', 'memberCode'],
		Messages\FieldSet::Type => ['documentCode', 'memberCode'],
		Messages\ResultFile::Type => ['documentCode', null],
		Messages\ReadyLayoutCommand::Type => ['documentCode', null],
	];

	public static function fromMessage(Message $message): string
	{
		return self::build($message::Type, $message->getData());
	}

	public static function fromPayload(array $payload): string
	{
		$data = $payload['data'] ?? null;

		return self::build($payload['type'] ?? null, is_array($data) ? $data : []);
	}

	private static function build(mixed $type, array $data): string
	{
		$keys = is_string($type) && $type !== '' ? (self::UID_KEYS[$type] ?? null) : null;
		if ($keys === null)
		{
			return 'type=' . self::UNKNOWN_TYPE;
		}

		[$documentKey, $memberKey] = $keys;
		$documentUid = $data[$documentKey] ?? null;
		$memberUid = null;
		if ($memberKey !== null && UidFormat::isDocumentUid($documentUid))
		{
			$memberUid = $data[$memberKey] ?? null;
		}

		$tokens = EntityLogTokens::build(documentUid: $documentUid, memberUid: $memberUid);

		return $tokens === '' ? 'type=' . $type : 'type=' . $type . ' ' . $tokens;
	}
}
