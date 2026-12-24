<?php

namespace Bitrix\MessageService\Providers\Edna\WhatsApp;

use Bitrix\Disk\File;
use Bitrix\ImConnector\Library;
use Bitrix\ImOpenLines\Im;
use Bitrix\ImOpenLines\Session;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\MessageService\Providers;
use Bitrix\MessageService\Providers\Constants\InternalOption;

class Sender extends Providers\Edna\Sender
{
	protected const RU_REGIONS = ['ru'];

	public const AVAILABLE_CONTENT_TYPES = [
		'image/jpeg' => 5 * 1024 * 1024,
		'image/png' => 5 * 1024 * 1024,
		'audio/aac' => 16 * 1024 * 1024,
		'audio/mp4' => 16 * 1024 * 1024,
		'audio/amr' => 16 * 1024 * 1024,
		'audio/mpeg' => 16 * 1024 * 1024,
		'audio/ogg' => 16 * 1024 * 1024,
		'video/mp4' => 16 * 1024 * 1024,
		'video/3gpp' => 16 * 1024 * 1024,
	];

	public const DOCUMENT_MAX_FILE_SIZE = 100 * 1024 * 1024;

	/**
	 * Recipient types accepted by `subscriberFilter.type` of the send method.
	 * A subscriber is addressed either by a phone number or by a WhatsApp business-scoped user id.
	 */
	private const
		RECIPIENT_TYPE_PHONE = 'PHONE',
		RECIPIENT_TYPE_BSUID = 'BSUID',
		RECIPIENT_TYPE_PARENT_BSUID = 'PARENT_BSUID';

	/** Segment telling a parent BSUID (`US.ENT.18401208655302741918506`) from a plain one. */
	private const PARENT_BSUID_SEGMENT = 'ENT';

	protected Providers\OptionManager $optionManager;
	protected Providers\SupportChecker $supportChecker;
	protected Providers\Edna\EdnaRu $utils;
	protected EmojiConverter $emoji;
	protected ConnectorLine $connectorLine;

	public function __construct(
		Providers\OptionManager $optionManager,
		Providers\SupportChecker $supportChecker,
		Providers\Edna\EdnaRu $utils,
		EmojiConverter $emoji
	)
	{
		parent::__construct($optionManager, $supportChecker, $utils);
		$this->emoji = $emoji;

		$this->connectorLine = new ConnectorLine($this->utils);
	}

	protected function getSendMessageMethod(array $messageFields): string
	{
		return Providers\Edna\Constants\Method::SEND_MESSAGE;
	}

	/**
	 * Converts message body text. Encodes emoji in the text, if there are any emoji.
	 *
	 * @param string $text
	 *
	 * @return string
	 */
	public function prepareMessageBodyForSave(string $text): string
	{
		return $this->emoji->convertEmoji($text, InternalOption::EMOJI_ENCODE);
	}

	protected function getSendMessageParams(array $messageFields): Result
	{
		$cascadeResult = new Result();
		if (is_numeric($messageFields['MESSAGE_FROM']))
		{
			$cascadeResult = $this->utils->getCascadeIdFromSubject(
				(int)$messageFields['MESSAGE_FROM'],
				static function(array $externalSubjectData, int $internalSubject)
				{
					return $externalSubjectData['id'] === $internalSubject;
				}
			);
		}
		elseif (is_string($messageFields['MESSAGE_FROM']))
		{
			$cascadeResult = $this->utils->getCascadeIdFromSubject(
				$messageFields['MESSAGE_FROM'],
				static function(array $externalSubjectData, string $internalSubject)
				{
					return $externalSubjectData['subject'] === $internalSubject;
				}
			);
		}
		else
		{
			return $cascadeResult->addError(new Error('Invalid subject id'));
		}

		if (!$cascadeResult->isSuccess())
		{
			return $cascadeResult;
		}

		$messageFields['MESSAGE_BODY'] = $this->emoji->convertEmoji($messageFields['MESSAGE_BODY'], InternalOption::EMOJI_DECODE);

		$params = [
			'requestId' => uniqid('', true),
			'cascadeId' => $cascadeResult->getData()['cascadeId'],
			'subscriberFilter' => $this->getSubscriberFilter((string)$messageFields['MESSAGE_TO']),
		];

		$params['content'] = $this->getMessageContent($messageFields);
		$result = new Result();
		$result->setData($params);

		return $result;
	}

	/**
	 * Builds the recipient filter of an outgoing message.
	 *
	 * What the outgoing path is handed is the external id restored from the chat code, so this is
	 * where it becomes a provider addressee again: the mark of its kind is taken off and the value
	 * underneath goes to the provider as the subscriber was introduced with it, with only the '+' of
	 * a phone number stripped. Anything else would not be delivered.
	 *
	 * @param string $messageTo Recipient as stored in the message fields: the external id of the
	 *                          subscriber, marked when it was built out of a BSUID.
	 *
	 * @return array{address: string, type: string}
	 */
	private function getSubscriberFilter(string $messageTo): array
	{
		$externalId = str_replace('+', '', $messageTo);

		if (mb_strpos($externalId, Constants::BSUID_EXTERNAL_ID_MARK) !== 0)
		{
			return [
				'address' => $externalId,
				'type' => self::RECIPIENT_TYPE_PHONE,
			];
		}

		$bsuid = mb_substr($externalId, mb_strlen(Constants::BSUID_EXTERNAL_ID_MARK));

		return [
			'address' => $bsuid,
			'type' => self::getBsuidRecipientType($bsuid),
		];
	}

	/**
	 * Tells a parent business-scoped user id from a plain one.
	 *
	 * Only reached for an addressee already known to be a BSUID, because the receiving side stated
	 * that kind in the external id. This last distinction does rest on the value, but on the one
	 * thing the contract does write out about it: `US.ENT.18401208655302741918506` is the documented
	 * form of a parent id, unlike the format of a BSUID as a whole, which the provider describes
	 * nowhere and lets be any value at all - a digits-only BSUID included, which is why the kind
	 * itself is no longer read out of the shape of the value.
	 *
	 * @param string $bsuid Recipient address: BSUID or parent BSUID, as the provider sent it.
	 *
	 * @return string
	 */
	private static function getBsuidRecipientType(string $bsuid): string
	{
		// The marker is read where the contract puts it - as the second segment of the value, right
		// after the prefix - and not just anywhere in it: the format of a plain BSUID is described
		// nowhere, so one carrying a segment of its own named 'ENT' further along is possible, and it
		// would then be addressed as a parent id and left undelivered. The prefix itself is not part
		// of the rule: 'US' is the only one the contract ever shows, but it never says it is the only
		// one there is, and a parent id read as a plain BSUID misses just as badly.
		// A segment that merely starts with the marker ('US.ENTITY123') is a plain BSUID. Case is not
		// part of the marker: the receiving side normalizes the identifier types and the BSUID grammar
		// takes letters in either case, so a lower-cased parent id must not pass as a plain BSUID here.
		$segments = array_map('mb_strtoupper', explode('.', $bsuid));
		if (($segments[1] ?? null) === self::PARENT_BSUID_SEGMENT)
		{
			return self::RECIPIENT_TYPE_PARENT_BSUID;
		}

		return self::RECIPIENT_TYPE_BSUID;
	}

	/**
	 * Checks if message is HSM template by message fields.
	 * We consider that it is template by mandatory text field.
	 * https://edna.docs.apiary.io/#reference/api/imouthsm
	 *
	 * @param array $messageFields Message fields.
	 *
	 * @return bool
	 */
	public function isTemplateMessage(array $messageFields): bool
	{
		if (isset($messageFields['MESSAGE_HEADERS']['template']['text']))
		{
			return true;
		}

		return false;
	}

	/**
	 * @param array $messageFields
	 * @return array{whatsappContent: array}
	 */
	protected function getMessageContent(array $messageFields): array
	{
		$whatsAppContent =
			$this->isTemplateMessage($messageFields)
				? $this->getHSMContent($messageFields)
				: $this->getSimpleMessageContent($messageFields)
		;

		return [
			'whatsappContent' => $whatsAppContent
		];
	}

	/**
	 * @param array $messageFields
	 * @return array{contentType:string, text:string}
	 */
	private function getHSMContent(array $messageFields): array
	{
		$params = [
			'contentType' => Providers\Edna\Constants\ContentType::TEXT,
			'text' => $messageFields['MESSAGE_HEADERS']['template']['text']
		];

		foreach (['header', 'footer', 'keyboard'] as $templateField)
		{
			if (
				isset($messageFields['MESSAGE_HEADERS']['template'][$templateField])
				&& count($messageFields['MESSAGE_HEADERS']['template'][$templateField]) > 0
			)
			{
				$params[$templateField] = $messageFields['MESSAGE_HEADERS']['template'][$templateField];
			}
		}

		return $this->emoji->convertEmojiInTemplate($params, InternalOption::EMOJI_DECODE);
	}

	/**
	 * @param array $messageFields
	 * @return array{contentType:string, text?:string, attachment?:array, caption?:string}
	 */
	private function getSimpleMessageContent(array $messageFields): array
	{
		$caption = trim($messageFields['MESSAGE_BODY']);
		$file = $messageFields['MESSAGE_FILES'][0] ?? null;

		return $this->buildContent($caption, is_array($file) ? $file : null);
	}

	/**
	 * @param string $caption Operator text.
	 * @param array|null $file File metadata (link, name, mime, type) or null for a text message.
	 * @return array{contentType:string, text?:string, attachment?:array, caption?:string}
	 */
	private function buildContent(string $caption, ?array $file): array
	{
		if ($file === null || empty($file['link']))
		{
			return [
				'contentType' => Constants::CONTENT_TYPE_TEXT,
				'text' => $caption,
			];
		}

		$fileName = (string)($file['name'] ?? '');

		$attachment = $this->resolveAttachment($file['link']);
		if ($attachment === null)
		{
			return [
				'contentType' => Constants::CONTENT_TYPE_TEXT,
				'text' => $this->buildFileFallbackText($caption, $fileName, (string)$file['link']),
			];
		}

		if ($attachment['contentType'] === Constants::CONTENT_TYPE_TEXT)
		{
			// Send the short public link (~xxx), not the long resolved im.file.php URL.
			return [
				'contentType' => Constants::CONTENT_TYPE_TEXT,
				'text' => $this->buildFileFallbackText($caption, $fileName, (string)$file['link']),
			];
		}

		$attachmentData = ['url' => $attachment['url']];
		// Edna renders the name as a caption for image/audio; only document and video accept a file name.
		if (in_array($attachment['contentType'], [Constants::CONTENT_TYPE_DOCUMENT, Constants::CONTENT_TYPE_VIDEO], true))
		{
			$attachmentData['name'] = (string)($file['name'] ?? '');
		}

		$content = [
			'contentType' => $attachment['contentType'],
			'attachment' => $attachmentData,
		];
		if ($caption !== '')
		{
			$content['caption'] = $caption;
		}

		return $content;
	}

	/**
	 * Resolves a short file link into a public download URL and its Edna content type.
	 *
	 * @param string $link
	 * @return array{url:string, contentType:string}|null
	 */
	protected function resolveAttachment(string $link): ?array
	{
		if (!Loader::includeModule('disk'))
		{
			return null;
		}

		$fileUri = \CBXShortUri::GetUri($link);
		if (!$fileUri)
		{
			return null;
		}

		$parsedUrl = parse_url($fileUri['URI']);
		$queryParams = [];
		parse_str($parsedUrl['query'] ?? '', $queryParams);
		if (!isset($queryParams['FILE_ID']))
		{
			return null;
		}

		$diskFile = File::getById((int)$queryParams['FILE_ID']);
		if (!$diskFile)
		{
			return null;
		}

		return [
			'url' => $fileUri['URI'],
			'contentType' => $this->determineContentType($diskFile),
		];
	}

	/**
	 * Builds the fallback text for a file that cannot be sent as a native
	 * attachment: the client sees the operator caption (if any) and the file
	 * name with its link.
	 */
	private function buildFileFallbackText(string $caption, string $name, string $url): string
	{
		$fileLine = $name !== '' ? $name . ': ' . $url : $url;

		return $caption !== '' ? $caption . "\n" . $fileLine : $fileLine;
	}

	private function determineContentType(File $diskFile): string
	{
		$file = $diskFile->getFile();
		$mime = is_array($file) && isset($file['CONTENT_TYPE']) ? (string)$file['CONTENT_TYPE'] : '';

		return self::resolveContentType($mime, (int)$diskFile->getSize(), (string)$diskFile->getName());
	}

	/**
	 * Maps a file to an Edna content type. Only whitelisted image/audio/video
	 * (within their size limits) and whitelisted document MIME types are sent
	 * natively; everything else falls back to a text link.
	 */
	public static function resolveContentType(string $mime, int $size, string $fileName): string
	{
		$mime = self::normalizeMime($mime);

		if (isset(self::AVAILABLE_CONTENT_TYPES[$mime]))
		{
			return $size <= self::AVAILABLE_CONTENT_TYPES[$mime]
				? self::mediaContentTypeByMime($mime)
				: Constants::CONTENT_TYPE_TEXT
			;
		}

		if (self::isSupportedDocument($mime, $fileName) && $size <= self::DOCUMENT_MAX_FILE_SIZE)
		{
			return Constants::CONTENT_TYPE_DOCUMENT;
		}

		return Constants::CONTENT_TYPE_TEXT;
	}

	/**
	 * Normalizes a MIME type for whitelist comparison: drops parameters after ";"
	 * (e.g. "text/plain; charset=utf-8" -> "text/plain") and lowercases it.
	 */
	private static function normalizeMime(string $mime): string
	{
		$semicolon = strpos($mime, ';');
		if ($semicolon !== false)
		{
			$mime = substr($mime, 0, $semicolon);
		}

		return mb_strtolower(trim($mime));
	}

	private static function mediaContentTypeByMime(string $mime): string
	{
		if (str_starts_with($mime, 'image/'))
		{
			return Constants::CONTENT_TYPE_IMAGE;
		}
		if (str_starts_with($mime, 'video/'))
		{
			return Constants::CONTENT_TYPE_VIDEO;
		}
		if (str_starts_with($mime, 'audio/'))
		{
			return Constants::CONTENT_TYPE_AUDIO;
		}

		return Constants::CONTENT_TYPE_DOCUMENT;
	}

	private static function isSupportedDocument(string $mime, string $fileName): bool
	{
		if (in_array($mime, Constants::DOCUMENT_MIME_TYPES, true))
		{
			return true;
		}

		if ($mime === '' || $mime === 'application/octet-stream')
		{
			$extension = mb_strtolower((string)pathinfo($fileName, PATHINFO_EXTENSION));

			return in_array($extension, Constants::DOCUMENT_EXTENSIONS, true);
		}

		return false;
	}

	protected function sendHSMtoChat(array $messageFields): Result
	{
		if (!Loader::includeModule('imopenlines') || !Loader::includeModule('imconnector'))
		{
			return (new Result())->addError(new Error('Missing modules imopenlines and imconnector'));
		}

		// Keeps the kind mark, unlike the addressee handed to the provider: what is looked up here are
		// the keys the external id was written into (b_user.XML_ID and the session USER_CODE), and
		// there it is stored marked.
		$externalChatId = str_replace('+', '', $messageFields['MESSAGE_TO']);
		$userId = $this->getImconnectorUserId($externalChatId);
		if (!$userId)
		{
			return (new Result())->addError(new Error('Missing User Id'));
		}

		$from = $messageFields['MESSAGE_FROM'];
		$lineId = $this->connectorLine->getLineId((int)$from);
		if (!$lineId)
		{
			return (new Result())->addError(new Error('Missing Line Id. Please reconfigure the open line'));
		}

		$userSessionCode = $this->getSessionUserCode($lineId, $externalChatId, $from, $userId);
		$chatId = $this->getOpenedSessionChatId($userSessionCode);
		if (!$chatId)
		{
			return (new Result())->addError(new Error('Missing Chat Id'));
		}

		$messageId = Im::addMessage([
			'TO_CHAT_ID' => $chatId,
			'MESSAGE' => $this->utils->prepareTemplateMessageText($messageFields),
			'SYSTEM' => 'Y',
			'SKIP_COMMAND' => 'Y',
			'NO_SESSION_OL' => 'Y',
			'PARAMS' => [
				'CLASS' => 'bx-messenger-content-item-ol-output'
			],
		]);

		$result = new Result();
		$resultData = $messageFields;
		$resultData['messageId'] = $messageId;
		$resultData['chatId'] = $chatId;
		$result->setData($resultData);

		if (!$messageId)
		{
			$result->addError(new Error('Error sending a message to the chat'));
		}
		return $result;
	}

	protected function getImconnectorUserId(string $externalChatId): ?string
	{
		$userXmlId = Library::ID_EDNA_WHATSAPP_CONNECTOR . '|' . $externalChatId;
		$user = \Bitrix\Main\UserTable::getRow([
			'select' => ['ID'],
			'filter' => ['=XML_ID' => $userXmlId],
		]);

		return $user ? $user['ID'] : null;
	}

	protected function getSessionUserCode(string $lineId, string $externalChatId, string $from, string $userId): string
	{
		return Library::ID_EDNA_WHATSAPP_CONNECTOR. '|'. $lineId. '|'. $externalChatId. '@'. $from. '|' . $userId;
	}

	protected function getOpenedSessionChatId(string $userSessionCode): ?string
	{
		$session = new Session();
		$sessionLoadResult = $session->getLast(['USER_CODE' => $userSessionCode]);
		if (!$sessionLoadResult->isSuccess())
		{
			return null;
		}
		$sessionData = $session->getData();
		$chatId = $sessionData['CHAT_ID'];
		$closed = $sessionData['CLOSED'] === 'Y';
		if ($closed)
		{
			return null;
		}

		return $chatId;
	}

	protected function initializeDefaultExternalSender(): Providers\ExternalSender
	{
		return new ExternalSender(
			$this->optionManager->getOption(InternalOption::API_KEY),
			RegionHelper::getApiEndPoint(),
			$this->optionManager->getSocketTimeout(),
			$this->optionManager->getStreamTimeout()
		);
	}

	private function isRuRegion(): bool
	{
		$region = \Bitrix\Main\Application::getInstance()->getLicense()->getRegion() ?? 'en';

		return in_array($region, static::RU_REGIONS, true);
	}
}
