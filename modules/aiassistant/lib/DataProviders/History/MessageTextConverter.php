<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\DataProviders\History;

use Bitrix\AiAssistant\Core\Service\MessageParser;
use Bitrix\AiAssistant\Core\Service\UntrustedWrapper;
use Bitrix\AiAssistant\DataProviders\History\BbCode\IdPreservingDecoder;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Main\Localization\Loc;

/**
 * Converts a raw Im\V2\Message to AI-facing text according to ALG-01.
 *
 * Classification order and per-category rendering live in classify()/renderCategory();
 * EMPTY yields null so the caller can suppress the item unless it has attachments.
 */
class MessageTextConverter
{
	public const CATEGORY_SYSTEM = 'SYSTEM';
	public const CATEGORY_DELETED = 'DELETED';
	public const CATEGORY_TEXT = 'TEXT';
	public const CATEGORY_FILE = 'FILE';
	public const CATEGORY_STICKER = 'STICKER';
	public const CATEGORY_CARD = 'CARD';
	public const CATEGORY_CALL = 'CALL';
	public const CATEGORY_COMPONENT = 'COMPONENT';
	public const CATEGORY_EMPTY = 'EMPTY';

	private MessageParser $messageParser;

	private IdPreservingDecoder $bbCodeDecoder;

	public function __construct(
		?MessageParser $messageParser = null,
		?IdPreservingDecoder $bbCodeDecoder = null,
	)
	{
		$this->messageParser = $messageParser ?? new MessageParser();
		$this->bbCodeDecoder = $bbCodeDecoder ?? new IdPreservingDecoder();
	}

	/**
	 * Resolve the signatures of a whole context up front — one converter is shared by every message
	 * of a history build, and per-message resolution costs a query per newly seen id.
	 *
	 * @param string[] $rawTexts Raw message bodies, most relevant first.
	 */
	public function warmUpMentions(array $rawTexts): void
	{
		// Parsed exactly as normalize() will parse them: the parser drops a whole quote block, and
		// ids that lift() never sees would spend the budget of the messages that reach the agent.
		$this->bbCodeDecoder->warmUp(array_map(
			fn (string $rawText): string => $this->messageParser->parseText($rawText),
			$rawTexts,
		));
	}

	/**
	 * Convert a raw Im Message to AI-facing text AND return the resolved category.
	 *
	 * This performs classification and rendering in a SINGLE pass — use this when
	 * the caller also needs the category (e.g. to choose role='user' for SYSTEM,
	 * or to short-circuit on EMPTY) so that classify() is not called twice.
	 *
	 * @param bool $decodeMentions Pass false when the caller discards the text or only needs the
	 *                             category: decoding spends the per-context mention budget.
	 * @return array{category: string, text: string|null}
	 */
	public function convertWithCategory(Message $message, bool $decodeMentions = true): array
	{
		$params = $message->getParams();

		$isSystem = $message->isSystem();
		$isDeleted = $params->isSet(Params::IS_DELETED);
		$rawText = $message->getMessage() ?? '';
		$text = $this->normalize($rawText, !$isSystem && $decodeMentions, $message->getAuthorId(), !$isSystem);
		$hasFiles = $message->hasFiles();
		$hasSticker = $params->isSet(Params::STICKER_PARAMS);
		$hasAttach = $params->isSet(Params::ATTACH);
		$callId = $params->isSet(Params::CALL_ID)
			? (int)$params->get(Params::CALL_ID)->getValue()
			: 0;
		$hasComponent = $params->isSet(Params::COMPONENT_ID);

		$category = $this->classify($isSystem, $isDeleted, $text, $hasFiles, $hasSticker, $hasAttach, $callId, $hasComponent);

		if ($category === self::CATEGORY_SYSTEM)
		{
			$eventCode = ImEventCode::resolveFromMessage($message);
			$messageId = (int)$message->getId();
			$rendered = $this->renderSystemCategory($eventCode->value, $text, $messageId);
			return ['category' => $category, 'text' => $rendered];
		}

		return ['category' => $category, 'text' => $this->renderCategory($category, $text, $callId)];
	}

	/**
	 * Classify message by primitive flags/values. Order is normative per ALG-01.
	 *
	 * @param string $text   Already parsed+stripped text
	 * @param int    $callId 0 means absent
	 * @return string One of CATEGORY_* constants
	 */
	public function classify(
		bool $isSystem,
		bool $isDeleted,
		string $text,
		bool $hasFiles,
		bool $hasSticker,
		bool $hasAttach,
		int $callId,
		bool $hasComponent,
	): string
	{
		if ($isSystem)
		{
			return self::CATEGORY_SYSTEM;
		}

		if ($isDeleted)
		{
			return self::CATEGORY_DELETED;
		}

		if (trim($text) !== '')
		{
			return self::CATEGORY_TEXT;
		}

		if ($hasFiles)
		{
			return self::CATEGORY_FILE;
		}

		if ($hasSticker)
		{
			return self::CATEGORY_STICKER;
		}

		if ($hasAttach)
		{
			return self::CATEGORY_CARD;
		}

		if ($callId > 0)
		{
			return self::CATEGORY_CALL;
		}

		if ($hasComponent)
		{
			return self::CATEGORY_COMPONENT;
		}

		return self::CATEGORY_EMPTY;
	}

	/**
	 * Render a placeholder/text for a given category.
	 * For SYSTEM — use renderSystemCategory() instead.
	 * Returns null for EMPTY.
	 */
	public function renderCategory(string $category, string $text = '', int $callId = 0): ?string
	{
		return match ($category) {
			self::CATEGORY_TEXT => $text,
			self::CATEGORY_DELETED => '[deleted message]',
			self::CATEGORY_FILE => '[file]',
			self::CATEGORY_STICKER => '[sticker]',
			self::CATEGORY_CARD => '[card]',
			self::CATEGORY_CALL => "[call id={$callId}]",
			self::CATEGORY_COMPONENT => '[component]',
			self::CATEGORY_EMPTY => null,
			default => null,
		};
	}

	/**
	 * Render a system event wrapper with UNTRUSTED-wrapped localised text.
	 *
	 * Format: [system event=<CODE>] <<<UNTRUSTED kind="system-event" id="<id>">>>
	 *         <localised text>
	 *         <<<END_UNTRUSTED>>>
	 */
	public function renderSystemCategory(string $eventCode, string $localisedText, int $messageId): string
	{
		$wrapped = UntrustedWrapper::wrap($localisedText, 'system-event', $messageId);
		return "[system event={$eventCode}] {$wrapped}";
	}

	/**
	 * Service-only bb-codes with no user text: removeBbCodes() rewrites them into localised
	 * placeholders ("[Attachment]"/"[Rating]"), so a card-only body would emerge as TEXT. Matched on
	 * the raw bb-code (locale-independent) and stripped before the emptiness probe.
	 */
	private const SERVICE_ONLY_BBCODE_PATTERN = '/\[(?:ATTACH=[0-9]+|RATING=[1-5])\]/i';

	/**
	 * Normalise a raw message body to the plain text classify() receives.
	 *
	 * Emptiness is probed on the parseText() result BEFORE removeBbCodes() (and the "deleted"
	 * sentinel it emits is mapped back to '') so an empty/whitespace/bbcode-only/param-only body
	 * reaches its param category instead of leaking a false TEXT.
	 *
	 * @param string $rawText Value returned by Message::getMessage() (may be empty).
	 * @param int $authorId Whoever wrote the message: a chat signature is disclosed only for an id
	 *                      its author could read too.
	 */
	public function normalizeMessageText(string $rawText, int $authorId = 0, bool $decodeMentions = true): string
	{
		return $this->normalize($rawText, $decodeMentions, $authorId);
	}

	/**
	 * @param bool $decodeMentions System messages keep the flat rendering: their mentions are
	 *                             portal-generated and the body goes into an UNTRUSTED wrapper.
	 */
	private function normalize(string $rawText, bool $decodeMentions, int $authorId, bool $preserveUrls = true): string
	{
		$parsed = $this->messageParser->parseText($rawText);

		if (trim($parsed) === '')
		{
			return '';
		}

		// Probe emptiness with service-only bb-codes removed: if nothing but [ATTACH]/[RATING]
		// remains, there is no user text and the message must fall through to its param category.
		$withoutServiceCodes = (string)preg_replace(self::SERVICE_ONLY_BBCODE_PATTERN, '', $parsed);
		if (trim($withoutServiceCodes) === '')
		{
			return '';
		}

		if (!$decodeMentions)
		{
			if ($preserveUrls)
			{
				['text' => $lifted, 'tags' => $tags] = $this->bbCodeDecoder->liftUrls($parsed);

				return $this->bbCodeDecoder->restore($this->stripBbCodes(IdPreservingDecoder::defuseResidualTags($lifted)), $tags);
			}

			// A localised system body still carries user-authored fragments (a renamed chat, an
			// invited member), and restore() — where the defusing lives — is skipped on this branch.
			return IdPreservingDecoder::defuseResidualTags($this->stripBbCodes($parsed));
		}

		// removeBbCodes() strips the id out of every addressed tag, so they cross it as sentinels.
		['text' => $lifted, 'tags' => $tags] = $this->bbCodeDecoder->lift($parsed, $authorId);

		return $this->bbCodeDecoder->restore($this->stripBbCodes($lifted), $tags);
	}

	/**
	 * A body that empties out INSIDE removeBbCodes() (e.g. fully struck-through [s]…[/s] text) comes
	 * back as the localised "message deleted" sentinel. Treat it as empty so the message reaches its
	 * param category or EMPTY→skip instead of a false TEXT "deleted".
	 */
	private function stripBbCodes(string $text): string
	{
		$stripped = \Bitrix\Im\Text::removeBbCodes($text);

		return $stripped === Loc::getMessage('IM_MESSAGE_DELETE') ? '' : $stripped;
	}
}
