<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

/**
 * Shared helper that quotes user-authored (untrusted) content so its own text cannot end the quote.
 *
 * Format:
 *   <<<UNTRUSTED kind="<kind>" id="<id>">>>
 *   <sanitised body>
 *   <<<END_UNTRUSTED>>>
 *
 * That is the whole claim: a participant cannot forge the closing marker. It is not a defence
 * against prompt injection at large — prose that argues with the model passes through untouched,
 * and a model is free to read a delimiter as advice rather than a boundary.
 *
 * Wrapping must come last. Only ASCII '<' is neutralised, so any later step that manufactures one —
 * Unicode canonicalisation folding fullwidth '＜', HTML entity decoding turning '&lt;' back — would
 * rebuild a marker out of text this saw as harmless.
 *
 * Used by both MessageTextConverter and ChatContextBuilder so that the escaping
 * and sanitisation logic stays in one place and cannot diverge.
 */
final class UntrustedWrapper
{
	/** Opening marker prefix used both when wrapping and when detecting wrapped content. */
	public const MARKER_PREFIX = '<<<UNTRUSTED ';

	/**
	 * A marker can only begin with a run of '<', so the body is denied that run instead of being
	 * matched against spellings of UNTRUSTED — case, spacing and homoglyphs then stop mattering.
	 * Whitespace and default-ignorable codepoints between brackets belong to the run: a reader
	 * collapses them to nothing, so '<' TAB '<' and '<' ZWSP '<' read as the same run as '<<'.
	 * A '_' already behind the run is consumed to stay a no-op.
	 *
	 * Those two sets are spelled out rather than named as \p{White_Space} and
	 * \p{Default_Ignorable_Code_Point}: binary properties reach PCRE2 only in 10.40, and PHP may be
	 * built against an older system library, where the whole pattern stops compiling and every body
	 * falls through to the coarse path below.
	 */
	private const BRACKET_RUN_PATTERN = '~(<(?:['
		// White_Space
		. '\x{09}-\x{0D}\x{20}\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}'
		// Default_Ignorable_Code_Point — the tag block \x{E0020}-\x{E007F} carries hidden text, so
		// the whole plane-14 range belongs here as much as the zero-width characters do.
		. '\x{AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}'
		. '\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}'
		. '\x{FFA0}\x{FFF0}-\x{FFF8}\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}'
		. ']*+<++)+)_?~u';

	/**
	 * Wrap $body with UNTRUSTED markers.
	 *
	 * Sanitisation applied to $body: C0/DEL control bytes (0x00-0x08, 0x0E-0x1F, 0x7F) are
	 * stripped while LF is preserved for multi-line content, CR is removed, then every run of '<'
	 * is separated from the text behind it so no nested marker can form, and the result is trimmed.
	 *
	 * @param string $kind Semantic kind label; lower-cased and filtered down to [a-z0-9-]
	 *                     (any other character, including spaces, is dropped).
	 * @param int    $id   Numeric identifier (message id, entity id, etc.).
	 */
	public static function wrap(string $body, string $kind, int $id): string
	{
		// Drop C0/DEL control bytes; preserve LF for multi-line content. The class is pure ASCII and
		// those bytes never occur inside a UTF-8 sequence, so byte matching needs no /u flag.
		$body = (string)preg_replace('/[\x00-\x08\x0E-\x1F\x7F]/', '', $body);
		$body = str_replace("\r", '', $body);
		// Escape only after control bytes are gone: a run split by such bytes would otherwise
		// survive escaping and reassemble into a live marker once they are stripped.
		$escaped = preg_replace(self::BRACKET_RUN_PATTERN, '${1}_', $body);
		// PCRE returns null on a long enough bracket run (JIT stack limit) and on invalid UTF-8, which
		// /u refuses outright. Casting that to a string would drop the whole message, and passing the
		// body through unescaped would reopen the forgery hole, so every '<' is separated instead:
		// coarser than the pattern, but it needs no engine and cannot leave a run intact. Separators
		// already present are folded back first, so a body that reaches this path twice does not grow
		// a second '_' — the same no-op the pattern gets from its trailing '_?'.
		$body = trim($escaped ?? str_replace('<', '<_', str_replace('<_', '<', $body)));

		$kind = (string)preg_replace('/[^a-z0-9-]/', '', strtolower($kind));

		return self::MARKER_PREFIX . "kind=\"{$kind}\" id=\"{$id}\">>>\n{$body}\n<<<END_UNTRUSTED>>>";
	}
}
