<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\DataProviders\History\BbCode;

/**
 * Every bb-code whose address must survive \Bitrix\Im\Text::removeBbCodes().
 *
 * The stripper rewrites each of these into its body alone, so the agent used to read "AI Демо"
 * where the sender had written a chat id, and a title search then answered with a different chat.
 * Patterns mirror the stripper's own so that a tag is lifted exactly when it would be eaten.
 *
 * Two kinds live here:
 *  - SIGNED: the tag carries an id whose signature is read from the record, never from the body;
 *  - PRESERVED: the tag carries an address with no record behind it, and travels verbatim.
 *
 * Adding a row is the whole cost of teaching the pipeline a new tag: the decoder lifts it, and
 * defuseResidualTags() neutralises its look-alikes, both from this list.
 */
class TagRegistry
{
	/**
	 * The stripper's first rule: struck-through text is deleted with its content, so no tag written
	 * inside it ever reaches the agent.
	 */
	public const DISCARDED_PATTERN = '/\[s\](.*?)\[\/s\]/i';

	/** Full-width look-alikes: a bracket that can no longer open or close a tag. */
	public const NEUTRALISED_BRACKETS = ['[' => "\u{FF3B}", ']' => "\u{FF3D}"];

	/**
	 * Tags whose body is replaced by the signature of their id.
	 *
	 * Neither pattern carries the "s" modifier, and neither does the stripper: a pair spanning two
	 * lines is not a tag for it, and lifting one would replace the sender's own lines with a
	 * signature.
	 *
	 * `pattern` matches an innermost pair (group 1 = id, group 2 = body); `boundary` walks every
	 * opener and closer so nesting of two different ids can be refused; `template` rebuilds the tag
	 * from the id and the resolved signature.
	 *
	 * A body may hold a tag-shaped literal with no id behind it — "[CHAT=oops]", "[CHAT=7x]" — which
	 * `boundary` cannot pair and the stripper does not treat as a tag either. Only the full shape of
	 * an opener nests, so such a literal stays in the body and leaves with it, signature and all.
	 */
	public const SIGNED = [
		[
			'probe' => '[USER',
			'source' => SignatureResolver::SOURCE_USER,
			'pattern' => '/\[USER=(\d+)(?: REPLACE)?\]((?:(?!\[USER=\d+(?: REPLACE)?\])(?!\[\/USER\]).)*)\[\/USER\]/i',
			'boundary' => '/\[USER=(\d+|all)(?: REPLACE)?\]|\[\/USER\]/i',
			'template' => '[USER=%d]%s[/USER]',
		],
		[
			'probe' => '[CHAT',
			'source' => SignatureResolver::SOURCE_CHAT,
			'pattern' => '/\[CHAT=(\d+)\]((?:(?!\[CHAT=\d+\])(?!\[\/CHAT\]).)*)\[\/CHAT\]/i',
			'boundary' => '/\[CHAT=(\d+)\]|\[\/CHAT\]/i',
			'template' => '[CHAT=%d]%s[/CHAT]',
		],
	];

	/**
	 * Tags carried through verbatim: their address has no record to check it against, and the text
	 * beside it is the sender's own wording rather than a name any lookup could correct.
	 *
	 * Each pattern splits the tag into its own literals and the body between them (group 1 = opener,
	 * 2 = body, 3 = closer; a self-closing tag has the opener alone). Only the literals travel as
	 * written: addresses cannot shape an addressed tag (URL brackets exclude its syntax), while a body may — and
	 * a body lifted verbatim would carry an unchecked "[CHAT=…]" past every check inside a preserved
	 * tag of its own.
	 *
	 * Only the url pattern carries the "s" modifier, and so does the stripper's own url rule: for
	 * every other name a pair spanning two lines is not a tag on either side.
	 *
	 * `[url]` without an address is absent on purpose — there the body IS the address, so the
	 * stripper loses nothing. So are `[IMG]` and `[RATING]`, which the stripper turns into a
	 * localised placeholder that reads better than the raw code.
	 */
	public const PRESERVED = [
		// Both spellings of a link to a message, and the one to a chat with an anchor.
		[
			'probe' => '[dialog',
			'pattern' => '/(\[dialog=(?:chat\d+|\d+:\d)(?: message=\d+)?\])((?:(?!\[dialog=).)*?)(\[\/dialog\])/i',
		],
		[
			'probe' => '[context',
			'pattern' => '/(\[context=(?:chat\d+|\d+:\d+)\/\d+\])((?:(?!\[context=).)*?)(\[\/context\])/i',
		],
		// An open-line session as the messenger writes it: the stripper reads only a numeric chat id and
		// leaves this one alone, so it travels as written.
		['probe' => '[CHAT=imol', 'pattern' => '/(\[CHAT=imol\|\d+\])((?:(?!\[CHAT=).)*?)(\[\/CHAT\])/i'],
		// Balanced URL brackets cover array queries and IPv6; no addressed tag can hide inside them.
		['probe' => '[url', 'pattern' => '/(\[url\s*=\s*(?:[^\[\]]++|\[[^\[\]\s=]*\])+\])((?:(?!\[url\s*=).)*?)(\[\/url\])/is'],
		['probe' => '[PCH', 'pattern' => '/(\[PCH=\d+\])((?:(?!\[PCH=).)*?)(\[\/PCH\])/i'],
		['probe' => '[CALL', 'pattern' => '/(\[CALL(?:=[^\[\]\r\n]+)?\])((?:(?!\[CALL).)*?)(\[\/CALL\])/i'],
		['probe' => '[SEND', 'pattern' => '/(\[SEND(?:=[^\[\]\r\n]+)?\])((?:(?!\[SEND).)*?)(\[\/SEND\])/i'],
		['probe' => '[PUT', 'pattern' => '/(\[PUT(?:=[^\[\]\r\n]+)?\])((?:(?!\[PUT).)*?)(\[\/PUT\])/i'],
		// Self-closing: the stripper replaces it with a localised "[Attachment]" and drops the id.
		['probe' => '[ATTACH', 'pattern' => '/(\[ATTACH=\d+\])/i'],
	];

	/** url lives in its own alternative of RESIDUAL_PATTERN: only its rule allows a space before "=". */
	private const NAMES = '(?:USER|CHAT|dialog|context|PCH|CALL|SEND|PUT|ATTACH)';

	/** Missing on purpose: ATTACH is self-closing, and url has a bare form — "[url]…[/url]" — no row lifts. */
	private const PAIRED_NAMES = '(?:USER|CHAT|dialog|context|PCH|CALL|SEND|PUT)';

	/** An address may carry a balanced pair of brackets: the stripper takes "[url=http://[::1]/]". */
	private const RESIDUAL_VALUE = '[^\[\]]*(?:\[[^\[\]]*\][^\[\]]*)*';

	/**
	 * Literals that outlived the stripper — an unclosed tag, an unbalanced nesting. With the id
	 * declared a trusted address in the agent prompt, such a literal would name a target without
	 * passing a single check, so every one of them is neutralised.
	 *
	 * An opener is neutralised only when it carries an address: a bare "[SEND]" names no target, so
	 * matching it would buy nothing and would swallow ordinary prose — "[call] daily", "[url]".
	 *
	 * The spacing follows the stripper: it accepts "[url = …]" and nothing else with a space, so
	 * "[CALL = daily]" is prose on both sides and stays as written. The exception is a spaced tag
	 * whose value is an id — "[USER =5]Иванов". The stripper ignores it too, but the reader here is
	 * a model told that a tag from the history is a trusted address, and an id is exactly what it
	 * would address. Prose does not put a bare number there, so only that shape is taken; the
	 * lifting pattern stays spaceless, or the two would disagree about which tags exist.
	 *
	 * The last two alternatives hold the floor: a value shape no pattern reads — "[CHAT=1[a[b]c]d]" —
	 * still opens a tag, so the opener itself is neutralised even when its value cannot be parsed.
	 */
	public const RESIDUAL_PATTERN = '/\[\/' . self::PAIRED_NAMES . '\]'
		. '|\[url\s*=' . self::RESIDUAL_VALUE . '\]'
		. '|\[' . self::NAMES . '=' . self::RESIDUAL_VALUE . '\]'
		. '|\[' . self::NAMES . '\s*=\s*\d+\s*\]'
		. '|\[url\s*=|\[' . self::NAMES . '=/i'
	;

	public static function mayCarryTag(string $text): bool
	{
		return str_contains($text, '[');
	}
}
