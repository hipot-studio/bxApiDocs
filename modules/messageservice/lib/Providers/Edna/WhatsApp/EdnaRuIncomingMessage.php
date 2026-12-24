<?php

namespace Bitrix\MessageService\Providers\Edna\WhatsApp;

use Bitrix\ImConnector\Input;
use Bitrix\ImConnector\Library;
use Bitrix\ImConnector\Log;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Text\Emoji;
use Bitrix\MessageService\IncomingMessage;
use Bitrix\Messageservice\Internal\Entity\IncomingMessageTable;

class EdnaRuIncomingMessage extends IncomingMessage
{
	// Identifier types of the edna contract we key the client on. The rest of the closed set
	// (WHATSAPP_PARENT_BSUID, WHATSAPP_USERNAME) and anything added later are accepted and skipped.
	private const IDENTIFIER_TYPE_PHONE = 'PHONE';
	private const IDENTIFIER_TYPE_BSUID = 'WHATSAPP_BSUID';

	// The external id is stored as is inside b_user.XML_ID ('<connector>|<external id>') and the
	// open line USER_CODE ('<connector>|<line>|<external id>@<subject>|<user>'), both varchar(255).
	// The identifiers the contract shows in its examples are 25-30 characters long, so this ceiling
	// leaves the format room to grow while a longer value would be silently truncated in those keys.
	// It bounds the external id, mark included, and not the provider value alone: it is the external
	// id that those keys are built out of, and the next layer (imconnector) checks the very same
	// length on the value it receives as the address. Measuring the value instead would let a BSUID
	// of 126-128 characters pass here and be dropped there, which is a message lost between layers.
	private const EXTERNAL_ID_MAX_LENGTH = 128;

	// The shape a provider value must have to serve as the external id, one pattern per identifier
	// kind. The BSUID pattern is wider than the values of the contract examples
	// ('US.13491208655302741918', 'US.ENT.18401208655302741918506') on purpose: the provider does not
	// describe the BSUID format at all, states that it forwards any BSUID value, and warns that the
	// feature is still changing on the Meta side. A pattern drawn from three examples would therefore
	// silently drop the messages of a client whose identifier gained one unfamiliar character, so what
	// is banned here is not everything unfamiliar but exactly what breaks our own keys and output:
	// '|' and '@' split USER_CODE and chat.id apart, ':' and '/' let the value read as a URL and the
	// CRM multifield formatter turns anything containing '://' into a link of its own making, schema
	// unchecked, and whitespace, quoting, markup and control characters belong to no identifier at all.
	// Written as allowlists rather than as a ban list because the keys of the connector user are
	// compared case- and diacritic-blind: a non-ASCII look-alike of an allowed character would merge
	// two clients into one identity. A phone is digits ('79000000000'), with an optional leading '+'
	// the stack strips further on.
	// Anchored with \z instead of $, which would otherwise accept a trailing newline as valid.
	private const BSUID_GRAMMAR = '/\A[A-Za-z0-9._-]+\z/';
	private const PHONE_GRAMMAR = '/\A\+?[0-9]+\z/';

	// The longest phone number E.164 allows, and therefore the longest digit string the scalar
	// 'subscriber.identifier' can be answering as a number (see readScalarIdentifier): both grammars
	// accept digits, the field states no kind, and a BSUID is any value at all, digits included.
	private const PHONE_MAX_DIGITS = 15;

	// Characters a rejected value cannot contain if it is to be a hint about the provider format
	// rather than a forgery: the separators of our keys, the punctuation of a URL, quoting, markup,
	// whitespace and control characters. Kept apart from the grammars above because the two answer
	// different questions - what may be used, and what is worth reporting when it may not.
	private const HOSTILE_IN_IDENTIFIER = '/[|@:\/\\\\"\'<>\s\x00-\x1F\x7F]/';

	// How long one reporting slot stays taken, and how many slots the reported values are spread
	// over: the record of a possibly changed format goes into the journal of the kernel regardless
	// of the debug option, and the webhook it comes from is public, so a stream of rejections is
	// collapsed to a few records per hour rather than one per hit (see claimReportSlot - the count
	// is what sequential handling yields, not a ceiling enforced against concurrent hits).
	private const REPORT_TTL = 3600;
	private const REPORT_SLOTS = 16;
	private const REPORT_CACHE_DIR = '/messageservice/edna_whatsapp_rejected_bsuid';

	public static function sendMessageToChat(array $message): void
	{
		$message = self::prepareMessageFields($message);

		// Compared with an empty string rather than by empty(), which would also reject '0': both
		// grammars accept it as an identifier, and the rest of the path carries it as a value.
		if (($message['address'] ?? '') === '')
		{
			// Incoming message without a usable external identifier (see prepareMessageFields):
			// nothing to deliver, do not create a chat/session. It is already logged there.
			if (isset($message['internalId']))
			{
				self::confirmSendingMessage($message['internalId']);
			}

			return;
		}

		$portal = new Input($message);
		$portal->reception();

		self::confirmSendingMessage($message['internalId']);
	}

	public static function prepareMessageFields(array $messageFields): array
	{
		$messageFields['CONNECTOR'] = Library::ID_EDNA_WHATSAPP_CONNECTOR;

		$messageFields['imSubject'] = $messageFields['subjectId'];

		// The whole array is the webhook body, and the identifiers below are derived only from
		// 'subscriber'. Top-level 'address', 'phone' and 'bsuid' are not part of the edna payload
		// contract, so anything found there was supplied by the caller and must not survive:
		// a stray 'phone' would ride along a BSUID-only subscriber and reach the CRM card as the
		// client's number, and a pre-set 'address' would make sendMessageToChat() start a session
		// for a payload that carries no identifier at all.
		unset($messageFields['address'], $messageFields['phone'], $messageFields['bsuid']);

		$identifiers = self::resolveExternalIdentifiers($messageFields['subscriber'] ?? []);
		if ($identifiers === null)
		{
			// No phone (wa_id) and no BSUID: nothing to key the connector user on. Log and stop
			// without forming a message; the caller (sendMessageToChat) skips such payloads.
			Log::write(
				$messageFields,
				'ednaru_incoming',
				'Incoming WhatsApp message skipped: neither phone nor BSUID present in subscriber'
			);

			return $messageFields;
		}

		$messageFields['address'] = $identifiers['address'];
		if ($identifiers['phone'] !== null)
		{
			$messageFields['phone'] = $identifiers['phone'];
		}
		if ($identifiers['bsuid'] !== null)
		{
			$messageFields['bsuid'] = $identifiers['bsuid'];
		}

		// The visible name of the client. The contract moved it to 'displayName' and gave
		// 'userName' a new meaning, the @handle, so the handle is only a fallback here: it is
		// still better than a nameless chat, and a payload predating the contract update carries
		// nothing else. It travels on under the same 'userName' key the connector already reads.
		$messageFields['userName'] = self::extractNonEmptyString($messageFields['userInfo'], 'displayName')
			?? $messageFields['userInfo']['userName'];
		$messageFields['firstName'] = $messageFields['userInfo']['firstName'];
		$messageFields['lastName'] = $messageFields['userInfo']['lastName'];
		$messageFields['avatarUrl'] = $messageFields['userInfo']['avatarUrl'];
		$messageFields['imType'] = 'whatsapp';

		$messageFields['contentType'] = mb_strtolower($messageFields['messageContent']['type']);
		if (isset($messageFields['messageContent']['text']))
		{
			$messageFields['text'] = Emoji::decode($messageFields['messageContent']['text']);
		}

		if (isset($messageFields['messageContent']['attachment']) && is_array($messageFields['messageContent']['attachment']))
		{
			$messageFields['attachmentUrl'] = $messageFields['messageContent']['attachment']['url'];
			$messageFields['attachmentName'] = $messageFields['messageContent']['attachment']['name'];
		}

		if (isset($messageFields['messageContent']['caption']) && !is_null($messageFields['messageContent']['caption']))
		{
			$messageFields['caption'] = Emoji::decode($messageFields['messageContent']['caption']);
		}
		
		return $messageFields;
	}

	/**
	 * Selects the external connector identifier for an incoming subscriber.
	 *
	 * Phone always wins as the external id; the BSUID is used only when the phone is absent, and then
	 * the external id states that kind (Constants::BSUID_EXTERNAL_ID_MARK) instead of leaving it to be
	 * guessed from the shape of the value further on. The BSUID is always carried further when present,
	 * even if the phone was chosen as the external id, and it travels unmarked: the mark belongs to
	 * the key, not to the identifier of the client, which is what reaches the CRM card.
	 *
	 * Both values are validated here, before either of them may become the external
	 * id: an identifier is only as trustworthy as the payload it came from, no matter which type
	 * it was read under. The mandatory scalar field is read when the typed list left us with no
	 * usable identifier - not merely with no identifier of the kinds we key the client on: a list
	 * whose only phone is written in a shape we cannot key on says just as little about the client
	 * as a list holding no phone at all, and the mandatory field is what the contract keeps for
	 * exactly that case. It is also asked for the phone alone when the list gave a BSUID and no
	 * phone: the phone is the key an existing client already has, so taking the BSUID instead would
	 * give that client a second identity. Returns null when neither identifier is left (invalid
	 * incoming payload).
	 *
	 * @param array $subscriber Subscriber object from the edna webhook payload.
	 * @return array{address: string, phone: ?string, bsuid: ?string}|null Address is the external id,
	 *         marked when it was built out of the BSUID; phone and bsuid are the values as they came.
	 */
	private static function resolveExternalIdentifiers(array $subscriber): ?array
	{
		[$phone, $bsuid] = self::dropUnusableIdentifiers($subscriber, self::readTypedIdentifiers($subscriber));

		if ($phone === null && $bsuid === null)
		{
			[$phone, $bsuid] = self::dropUnusableIdentifiers($subscriber, self::readScalarIdentifier($subscriber));
		}
		elseif ($phone === null)
		{
			// Only a value read as a phone is taken, and never the BSUID itself repeated in the
			// mandatory field: a digits-only BSUID short enough to pass for a number would otherwise
			// be keyed and answered as that number.
			[$scalarPhone] = self::readScalarIdentifier($subscriber);
			if ($scalarPhone !== null && $scalarPhone !== $bsuid)
			{
				$phone = $scalarPhone;
			}
		}

		if ($phone !== null)
		{
			// A phone is the external id as it came: the mark is what tells the two kinds apart, and
			// a number never begins with it, so there is nothing to state here.
			$address = $phone;
		}
		elseif ($bsuid !== null)
		{
			$address = Constants::BSUID_EXTERNAL_ID_MARK . $bsuid;
		}
		else
		{
			return null;
		}

		return [
			'address' => $address,
			'phone' => $phone,
			'bsuid' => $bsuid,
		];
	}

	/**
	 * Drops the identifiers that cannot be used as they came, recording each refusal.
	 *
	 * An identifier is the addressee itself, so an unusable value cannot be converted into a usable
	 * one without losing the ability to reply. It counts as no identifier at all - which is also
	 * what lets the caller ask the mandatory scalar field for a second answer.
	 *
	 * @param array $subscriber Subscriber object from the edna webhook payload.
	 * @param array{0: ?string, 1: ?string} $identifiers Phone and BSUID as they were read.
	 * @return array{0: ?string, 1: ?string} The same pair with the unusable values replaced by null.
	 */
	private static function dropUnusableIdentifiers(array $subscriber, array $identifiers): array
	{
		[$phone, $bsuid] = $identifiers;

		if ($phone !== null && !self::isValidExternalId($phone, self::PHONE_GRAMMAR))
		{
			self::logRejectedIdentifier($subscriber, 'phone');

			$phone = null;
		}

		if ($bsuid !== null && !self::isValidExternalId($bsuid, self::BSUID_GRAMMAR, Constants::BSUID_EXTERNAL_ID_MARK))
		{
			self::logRejectedBsuid($subscriber, $bsuid);

			$bsuid = null;
		}

		return [$phone, $bsuid];
	}

	/**
	 * Reads the phone and the BSUID from the typed identifier list of the edna contract.
	 *
	 * The list is authoritative whenever it states the kind of a value we key the client on, so a
	 * phone or a BSUID found in it outranks the scalar 'subscriber.identifier', save for a phone the
	 * scalar field holds next to a BSUID-only list (see resolveExternalIdentifiers). Types outside the
	 * pair are skipped silently, both the remaining ones of the closed set and any added later. An
	 * empty answer here is not the end of the road: the list is sent just "when present", so the
	 * caller falls back to the mandatory scalar field.
	 *
	 * @param array $subscriber Subscriber object from the edna webhook payload.
	 * @return array{0: ?string, 1: ?string} Phone and BSUID, each null when absent.
	 */
	private static function readTypedIdentifiers(array $subscriber): array
	{
		$identifiers = $subscriber['identifiers'] ?? null;
		if (!is_array($identifiers))
		{
			return [null, null];
		}

		$phone = null;
		$bsuid = null;

		foreach ($identifiers as $identifier)
		{
			if (!is_array($identifier))
			{
				continue;
			}

			$value = self::extractNonEmptyString($identifier, 'value');
			$type = self::extractNonEmptyString($identifier, 'type');
			if ($value === null || $type === null)
			{
				continue;
			}

			// The set of types is closed by the contract, so there is nothing to gain from
			// depending on how the provider cases them.
			$type = mb_strtoupper($type);
			if ($type === self::IDENTIFIER_TYPE_PHONE)
			{
				$phone ??= $value;
			}
			elseif ($type === self::IDENTIFIER_TYPE_BSUID)
			{
				$bsuid ??= $value;
			}
		}

		return [$phone, $bsuid];
	}

	/**
	 * Reads the phone or the BSUID from the scalar 'subscriber.identifier'.
	 *
	 * This single field is the only one the contract keeps mandatory, and since the update it may
	 * hold either a phone or a BSUID with no type stated next to it. So here, and only here, the kind
	 * is decided by the value itself - there is nothing else to decide it by. The phone is tried
	 * first: it is what this field carried in every payload the connector has ever received, and a
	 * number and a BSUID can look alike, because a BSUID is any value the provider chose to send.
	 * Whatever is not a phone is offered as a BSUID and still has to pass the BSUID grammar in
	 * resolveExternalIdentifiers(), so a value belonging to neither kind is rejected and logged there
	 * like any unusable identifier.
	 *
	 * Everything downstream is spared this guess: the kind chosen here is written into the external
	 * id as a mark, so the outgoing side reads it instead of guessing again from the same value. That
	 * is also what makes a wrong guess here worth guarding against - it does not stay inside the
	 * portal. Read as a phone, a BSUID keys the client on the very number it spells and is answered
	 * as that number, so the reply reaches whoever owns it.
	 *
	 * @param array $subscriber Subscriber object from the edna webhook payload.
	 * @return array{0: ?string, 1: ?string} Phone and BSUID, each null when absent.
	 */
	private static function readScalarIdentifier(array $subscriber): array
	{
		$value = self::extractNonEmptyString($subscriber, 'identifier');
		if ($value === null)
		{
			return [null, null];
		}

		if (self::isPhoneNumber($value))
		{
			return [$value, null];
		}

		return [null, $value];
	}

	/**
	 * Tells whether a value with no kind stated next to it is a phone number.
	 *
	 * Digits alone do not say so: the identifiers of the contract examples are longer than any phone
	 * number, and a digits-only BSUID is allowed by a provider that describes no BSUID format at all.
	 * So the length has the deciding word, taken from the one standard both sides do follow: E.164
	 * caps a number at 15 digits, which every number edna has ever sent fits with room to spare, and
	 * a longer digit string is no phone - reading it as one would address a stranger.
	 *
	 * @param string $value Value of the scalar 'subscriber.identifier'.
	 * @return bool
	 */
	private static function isPhoneNumber(string $value): bool
	{
		if (preg_match(self::PHONE_GRAMMAR, $value) !== 1)
		{
			return false;
		}

		// The grammar leaves at most the one leading '+' to take off, and it is no digit of the number.
		return mb_strlen(ltrim($value, '+')) <= self::PHONE_MAX_DIGITS;
	}

	/**
	 * Tells whether a provider value may be used as the external connector id as is.
	 *
	 * The external id has to keep the provider addressee intact: the operator's reply is addressed by
	 * the value restored from chat.id, so an id it cannot be read back out of (a hash, a token) would
	 * leave the answer undeliverable. Hence the value is validated rather than converted, and the only
	 * thing put around it is a reversible mark of its kind: usable means it both matches the grammar
	 * the contract gives for its kind and survives the keys built around it, b_user.XML_ID and the open
	 * line USER_CODE, which are split back by '|' and '@' and are varchar(255). A value the provider
	 * really sent always passes; anything else is rejected.
	 *
	 * @param string $value
	 * @param string $grammar Pattern of the identifier kind the value was read under.
	 * @param string $mark Kind mark the external id of this identifier kind carries, if any: it takes
	 *                     its share of the length the keys leave for the external id.
	 * @return bool
	 */
	private static function isValidExternalId(string $value, string $grammar, string $mark = ''): bool
	{
		return mb_strlen($mark . $value) <= self::EXTERNAL_ID_MAX_LENGTH
			&& preg_match($grammar, $value) === 1;
	}

	/**
	 * Records a rejected BSUID, reporting a value that may be a BSUID of an unknown format regardless
	 * of the debug option.
	 *
	 * Our BSUID grammar rests on three examples while the provider describes no format, so the day it
	 * changes on the Meta side this rejection is the only trace of it - and behind the debug option
	 * that trace exists nowhere, leaving the messages of such a client to look like a silent loss.
	 * A value that could not be an identifier at all is a different story: it is a forgery or plain
	 * garbage, telling us nothing about the format, and webhooks are cheap enough to send in a stream,
	 * so those stay in the debug journal alone. For the same reason even a value that does look like
	 * an identifier is only reported while a reporting slot is free.
	 *
	 * @param array $subscriber Subscriber object from the edna webhook payload.
	 * @param string $value Value rejected as a BSUID.
	 * @return void
	 */
	private static function logRejectedBsuid(array $subscriber, string $value): void
	{
		if (
			self::isIdentifierOfUnknownFormat($value)
			&& self::claimReportSlot($value)
		)
		{
			AddMessage2Log(
				'Incoming WhatsApp message: BSUID rejected as external identifier, the value may be a'
				. ' BSUID of a format changed on the provider side: ' . $value,
				'messageservice'
			);
		}

		self::logRejectedIdentifier($subscriber, 'BSUID');
	}

	/**
	 * Tells whether a rejected value looks like an identifier whose format we do not know yet.
	 *
	 * Two things have to hold for that. The value carries nothing that no identifier could carry,
	 * and it is short enough to be one: a value over the ceiling of the external id is no sign of a
	 * changed format, because an identifier of that length contradicts the contract as well as the
	 * keys built around it, so its rejection says nothing worth reporting on its own. Measured the
	 * way the rejection itself was, mark included, so that the ceiling is one and the same number
	 * in both places.
	 *
	 * @param string $value Value rejected as a BSUID.
	 * @return bool
	 */
	private static function isIdentifierOfUnknownFormat(string $value): bool
	{
		return mb_strlen(Constants::BSUID_EXTERNAL_ID_MARK . $value) <= self::EXTERNAL_ID_MAX_LENGTH
			&& preg_match(self::HOSTILE_IN_IDENTIFIER, $value) !== 1;
	}

	/**
	 * Takes a reporting slot for a value, telling whether the record is to be written now.
	 *
	 * The record goes into the journal of the kernel on every hit that carries such a value, and the
	 * webhook is public: a stream of rejections would otherwise be a stream of writes to a file. So
	 * a slot is taken for an hour, and the value decides only which one out of a fixed few - keying
	 * a slot on the value itself would turn a stream of differing values into a stream of cache
	 * entries, the same growth by another path, while a fixed set keeps repeats of one and the same
	 * value in one slot and therefore silent after the first record.
	 *
	 * Taking a slot is not atomic, and deliberately so: the kernel cache offers no add-if-absent, so
	 * handlers running at the very same moment can all miss the slot and all write. What the mechanism
	 * therefore guarantees is the collapse of a stream into a few records per hour, not a hard ceiling
	 * of one per slot: a burst adds at most as many records as there are handlers inside the window
	 * between the miss and the write. That is enough for what the limit is for - keeping a public
	 * webhook from turning every rejection into a line in the journal - and it is not a security
	 * boundary, so it is not worth a database lock on the receiving path of a public webhook.
	 *
	 * @param string $value Value rejected as a BSUID.
	 * @return bool
	 */
	private static function claimReportSlot(string $value): bool
	{
		// Nothing holds a slot on an installation with caching turned off, and an unlimited write
		// path behind a public webhook is worse than a missing hint: every rejection is in the debug
		// journal either way.
		if (Cache::getCacheEngineType() === 'cacheenginenone')
		{
			return false;
		}

		$slot = 'rejected_bsuid.' . (hexdec(mb_substr(md5($value), 0, 4)) % self::REPORT_SLOTS);

		$cache = Cache::createInstance();
		if ($cache->initCache(self::REPORT_TTL, $slot, self::REPORT_CACHE_DIR))
		{
			return false;
		}

		// A flag is stored, not output: this runs while the response to the webhook is being formed,
		// and there is nothing here to capture into an output buffer.
		$cache->noOutput();
		$cache->startDataCache();
		$cache->endDataCache(true);

		return true;
	}

	/**
	 * Records an identifier that cannot be used, so that a client left without a chat is explainable.
	 *
	 * @param array $subscriber Subscriber object from the edna webhook payload.
	 * @param string $kind Identifier kind the value was read under.
	 * @return void
	 */
	private static function logRejectedIdentifier(array $subscriber, string $kind): void
	{
		Log::write(
			$subscriber,
			'ednaru_incoming',
			'Incoming WhatsApp message: ' . $kind . ' rejected as external identifier'
		);
	}

	/**
	 * Reads a provider string, treating an empty one as absent.
	 *
	 * The payload is untrusted JSON: a non-scalar under a string key is not a value we can use,
	 * and '0' is a legitimate one, which is why the result is compared to '' and not to false.
	 *
	 * @param array $source
	 * @param string $key
	 * @return string|null
	 */
	private static function extractNonEmptyString(array $source, string $key): ?string
	{
		if (!isset($source[$key]) || !is_scalar($source[$key]))
		{
			return null;
		}

		$value = (string)$source[$key];

		return $value !== '' ? $value : null;
	}

	protected static function prepareBodyForSave(array $body): array
	{
		$body['messageContent']['text'] = Emoji::encode($body['messageContent']['text']);
		$body['messageContent']['caption'] = Emoji::encode($body['messageContent']['caption']);

		return $body;
	}
}