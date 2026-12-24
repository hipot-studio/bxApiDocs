<?php

namespace Bitrix\MessageService\Providers\Edna\WhatsApp;

class Constants
{
	//region Shared
	public const
		ID = 'ednaru',
		API_ENDPOINT = 'https://app.edna.ru/api/',
		API_ENDPOINT_IO = 'https://app.edna.io/api/';

	/**
	 * Mark telling what kind of identifier an external connector id was built out of: an id built
	 * out of a BSUID carries it ('bs.US.13491208655302741918'), an id built out of a phone number
	 * does not ('79000000000').
	 *
	 * The kind has to be stated rather than recognized: the provider describes no BSUID format and
	 * forwards any value, so a BSUID of digits alone is possible - and a recipient type guessed
	 * from the shape of such a value would address the reply of the operator to a phone number
	 * instead of the client. The mark travels inside the external id itself because that is the
	 * only thing about the subscriber the outgoing path is handed: the addressee is restored from
	 * the chat code.
	 *
	 * Reversible on purpose: the mark is dropped before the address is handed to the provider, so
	 * the reply is addressed by the very value the subscriber was introduced with and is delivered.
	 * A derivation the value cannot be read back out of - a hash, a token - would state the kind just
	 * as well but leave the answer with no addressee, which is why the kind is marked instead of
	 * encoded. A phone number cannot begin with it, and it is built of characters every grammar of
	 * the stack accepts, so marking is unambiguous and costs no key: an id whose value happens to
	 * start with 'bs.' as well is marked once more and unmarked once, yielding the value back.
	 *
	 * Shared by the receiving and the sending side of the provider: the two have to spell it the
	 * same way or the reply becomes undeliverable.
	 */
	public const BSUID_EXTERNAL_ID_MARK = 'bs.';

	public const
		CONTENT_TYPE_TEXT = 'TEXT',
		CONTENT_TYPE_IMAGE = 'IMAGE',
		CONTENT_TYPE_DOCUMENT = 'DOCUMENT',
		CONTENT_TYPE_VIDEO = 'VIDEO',
		CONTENT_TYPE_AUDIO = 'AUDIO';

	/* @see \Bitrix\Disk\TypeFile */
	public const CONTENT_TYPE_MAP = [
		2 => self::CONTENT_TYPE_IMAGE,
		3 => self::CONTENT_TYPE_VIDEO,
		4 => self::CONTENT_TYPE_DOCUMENT,
		5 => self::CONTENT_TYPE_DOCUMENT,
		8 => self::CONTENT_TYPE_DOCUMENT,
		9 => self::CONTENT_TYPE_AUDIO,
	];

	// WhatsApp Business accepts only this set of document MIME types.
	public const DOCUMENT_MIME_TYPES = [
		'application/pdf',
		'application/msword',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'application/vnd.ms-excel',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'application/vnd.ms-powerpoint',
		'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		'text/plain',
	];

	// Used to recognize documents when the MIME type is empty or generic (octet-stream).
	public const DOCUMENT_EXTENSIONS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt'];

	// Known Edna delivery error codes that mean the media file could not be delivered.
	public const
		MEDIA_ERROR_DOWNLOAD = 'media-download-error',
		MEDIA_ERROR_REQUEST_FAILED = 'media-request-failed';

	public const MEDIA_ERROR_CODES = [
		self::MEDIA_ERROR_DOWNLOAD,
		self::MEDIA_ERROR_REQUEST_FAILED,
	];
}
