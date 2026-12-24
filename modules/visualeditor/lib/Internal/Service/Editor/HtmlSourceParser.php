<?php

declare(strict_types=1);

namespace Bitrix\VisualEditor\Internal\Service\Editor;

final class HtmlSourceParser
{
	private const VOID_TAGS = [
		'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr',
	];
	public const RAW_TEXT_TAGS = [
		'script', 'style', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript', 'textarea', 'title',
	];
	private const P_CLOSING_TAGS = [
		'address', 'article', 'aside', 'blockquote', 'center', 'dd', 'dt', 'li', 'listing', 'plaintext',
		'summary', 'xmp', 'details', 'dialog', 'dir', 'div', 'dl', 'fieldset',
		'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hgroup',
		'hr', 'main', 'menu', 'nav', 'ol', 'p', 'pre', 'search', 'section', 'table', 'ul',
	];
	private const HEADING_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
	private const HEAD_CONTENT = [
		'base', 'basefont', 'bgsound', 'link', 'meta', 'title', 'noscript', 'noframes',
		'style', 'script', 'template', 'head',
	];
	private const SPECIAL_TAGS = [
		'address', 'applet', 'area', 'article', 'aside', 'base', 'basefont', 'bgsound',
		'blockquote', 'body', 'br', 'button', 'caption', 'center', 'col', 'colgroup', 'dd',
		'details', 'dialog', 'dir', 'div', 'dl', 'dt', 'embed', 'fieldset', 'figcaption',
		'figure', 'footer', 'form', 'frame', 'frameset', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
		'head', 'header', 'hgroup', 'hr', 'html', 'iframe', 'img', 'input', 'keygen', 'li',
		'link', 'listing', 'main', 'marquee', 'menu', 'meta', 'nav', 'noembed', 'noframes',
		'noscript', 'object', 'ol', 'p', 'param', 'plaintext', 'pre', 'script', 'search',
		'section', 'select', 'source', 'style', 'summary', 'table', 'tbody', 'td',
		'template', 'textarea', 'tfoot', 'th', 'thead', 'title', 'tr', 'track', 'ul',
		'wbr', 'xmp',
	];
	private const SCOPE_BOUNDARIES = ['applet', 'caption', 'html', 'table', 'td', 'th', 'marquee', 'object', 'template'];
	private const BUTTON_SCOPE_BOUNDARIES = [...self::SCOPE_BOUNDARIES, 'button'];
	private const LIST_SCOPE_BOUNDARIES = [...self::SCOPE_BOUNDARIES, 'ol', 'ul'];
	private const TABLE_SCOPE_BOUNDARIES = ['html', 'table', 'template'];
	private const TABLE_PARTS = ['table', 'tbody', 'thead', 'tfoot', 'tr', 'td', 'th', 'caption', 'colgroup'];
	private const TABLE_ROW_CONTEXT = [...self::TABLE_SCOPE_BOUNDARIES, 'tbody', 'thead', 'tfoot'];
	private const TABLE_CELL_CONTEXT = [...self::TABLE_ROW_CONTEXT, 'tr'];
	private const FORMATTING_TAGS = [
		'a', 'b', 'big', 'code', 'em', 'font', 'i', 'nobr', 's', 'small', 'strike', 'strong', 'tt', 'u',
	];
	private const FOREIGN_ROOT_TAGS = ['svg', 'math'];
	private const FOREIGN_BREAKOUT_TAGS = [
		'b', 'big', 'blockquote', 'body', 'br', 'center', 'code', 'dd', 'div', 'dl', 'dt', 'em',
		'embed', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'head', 'hr', 'i', 'img', 'li', 'listing',
		'menu', 'meta', 'nobr', 'ol', 'p', 'pre', 'ruby', 's', 'small', 'span', 'strong',
		'strike', 'sub', 'sup', 'table', 'tt', 'u', 'ul', 'var',
	];
	private const INTEGRATION_POINTS = [
		'foreignobject', 'desc', 'title', 'mi', 'mo', 'mn', 'ms', 'mtext', 'annotation-xml',
	];
	private const QUIRKS_PUBLIC_IDS = [
		'-//w3c//dtd html 4.0 transitional//', '-//w3c//dtd html 4.0 frameset//',
		'-//w3c//dtd html 3.2//', '-//w3c//dtd html 3.2 final//', '-//w3c//dtd html 3.2s//',
		'-//w3c//dtd html 3//', '-//w3c//dtd html 4.0//', '-//ietf//dtd html//',
		'-//ietf//dtd html 2.0//', '-//ietf//dtd html 3//', '-//ietf//dtd html 3.2//',
		'-//netscape comm. corp.//dtd html//', '-//microsoft//dtd internet explorer 3.0 html//',
		'-//w3o//dtd w3 html 3.0//', 'html',
	];
	private const QUIRKS_WITHOUT_SYSTEM_ID = ['-//w3c//dtd html 4.01 transitional//', '-//w3c//dtd html 4.01 frameset//'];
	public const HTML_WHITESPACE = "\x09\x0a\x0c\x0d ";
	public const ECMASCRIPT_WHITESPACE = '\x09-\x0d\p{Zs}\x{2028}\x{2029}\x{FEFF}';
	private const NUMERIC_C1_REPLACEMENTS = [
		0x20ac, 0x81, 0x201a, 0x192, 0x201e, 0x2026, 0x2020, 0x2021,
		0x2c6, 0x2030, 0x160, 0x2039, 0x152, 0x8d, 0x17d, 0x8f,
		0x90, 0x2018, 0x2019, 0x201c, 0x201d, 0x2022, 0x2013, 0x2014,
		0x2dc, 0x2122, 0x161, 0x203a, 0x153, 0x9d, 0x17e, 0x178,
	];
	private const TEXT_REFERENCE_PATTERN = '&(#[xX][0-9a-fA-F]+|#[0-9]+);?|&([a-zA-Z][a-zA-Z0-9]*)(;?)';
	private const LEGACY_REFERENCES = ' AElig AMP Aacute Acirc Agrave Aring Atilde Auml COPY Ccedil ETH Eacute Ecirc'
		. ' Egrave Euml GT Iacute Icirc Igrave Iuml LT Ntilde Oacute Ocirc Ograve Oslash Otilde Ouml QUOT REG THORN'
		. ' Uacute Ucirc Ugrave Uuml Yacute aacute acirc acute aelig agrave amp aring atilde auml brvbar ccedil cedil'
		. ' cent copy curren deg divide eacute ecirc egrave eth euml frac12 frac14 frac34 gt iacute icirc iexcl'
		. ' igrave iquest iuml laquo lt macr micro middot nbsp not ntilde oacute ocirc ograve ordf ordm oslash otilde'
		. ' ouml para plusmn pound quot raquo reg sect shy sup1 sup2 sup3 szlig thorn times uacute ucirc ugrave uml'
		. ' uuml yacute yen yuml ';

	public function parse(string $html, int $startLimit = PHP_INT_MAX, ?bool &$malformedComment = null): array
	{
		$elements = [];
		$stack = [];
		$openTags = [];
		$foreignRoots = [];
		$quirks = $this->isQuirksMode($html);
		$id = 0;
		$offset = 0;
		$htmlBytes = strlen($html);
		while (($start = strpos($html, '<', $offset)) !== false && $start < $startLimit)
		{
			$offset = $start + 1;
			$top = $stack[array_key_last($stack)] ?? null;
			$htmlRules = $top['htmlRules'] ?? true;

			if (substr($html, $start, 4) === '<!--')
			{
				$offset = $this->commentEnd($html, $start, $malformedComment);

				continue;
			}
			if (!$htmlRules && substr($html, $start, 9) === '<![CDATA[')
			{
				$offset = $this->afterDelimiter($html, ']]>', $start + 9);

				continue;
			}
			$prefix = substr($html, $start, 2);
			if ($prefix === '<!' || $prefix === '<?')
			{
				$offset = $this->afterDelimiter($html, '>', $start + 2);

				continue;
			}
			if ($prefix === '</')
			{
				$nameStart = $start + 2;
				$offset = $this->afterDelimiter($html, '>', $nameStart);
				if (preg_match('/\G[a-z][^\x09\x0a\x0c\x0d \/>]*/i', $html, $name, 0, $nameStart) !== 1)
				{
					continue;
				}
				$tag = mb_strtolower($name[0]);
				$foreignFloor = array_key_last($foreignRoots) ?? 0;
				$target = $this->closingTarget($openTags, $tag, $foreignFloor);
				if ($target !== null)
				{
					$adopt = ($foreignFloor === 0 || $target < $foreignFloor)
						&& in_array($tag, self::FORMATTING_TAGS, true)
					;
					$this->closeTag($stack, $openTags, $foreignRoots, $elements, $target, $start, $offset, $adopt);
				}

				continue;
			}
			if (preg_match('/\G[a-z][^\x09\x0a\x0c\x0d \/>]*/i', $html, $name, 0, $offset) !== 1)
			{
				continue;
			}
			$tag = mb_strtolower($name[0]);
			$nameEnd = $offset + strlen($name[0]);
			$opening = $this->readOpeningTag($html, $nameEnd);
			$offset = $opening['end'];
			$id++;
			if (!$htmlRules && in_array($tag, self::FOREIGN_BREAKOUT_TAGS, true))
			{
				$foreignRoot = array_key_last($foreignRoots);
				if ($foreignRoot !== null)
				{
					$this->popThrough($stack, $openTags, $foreignRoots, $elements, $foreignRoot, $start);
					$htmlRules = $stack[array_key_last($stack)]['htmlRules'] ?? true;
				}
			}
			if ($htmlRules)
			{
				$target = $this->implicitClosingTarget($tag, $stack, $openTags, $foreignRoots, $quirks);
				if ($target !== null)
				{
					$this->popThrough($stack, $openTags, $foreignRoots, $elements, $target, $start);
				}
			}
			$parentId = array_key_last($stack);
			$parent = $stack[$parentId] ?? null;
			$inTemplate = ($parent['inTemplate'] ?? false) || ($parent['tag'] ?? null) === 'template';
			$isVoid = $htmlRules && in_array($tag, self::VOID_TAGS, true);
			$selfClosing = $opening['selfClosing'] && ($isVoid || !$htmlRules);
			$closeStart = $isVoid || $selfClosing ? $offset : $htmlBytes;
			$end = $closeStart;
			$implied = !$isVoid && !$selfClosing;
			$rawText = !$isVoid && !$selfClosing && $htmlRules && in_array($tag, self::RAW_TEXT_TAGS, true);
			if ($rawText)
			{
				$closeStart = $this->findRawTextCloseStart($html, $offset, $tag);
				$end = $this->afterDelimiter($html, '>', $closeStart);
				$implied = $closeStart === $htmlBytes;
			}
			$elements[$id] = [
				'id' => $id,
				'tag' => $tag,
				'inTemplate' => $inTemplate,
				'isVoid' => $isVoid,
				'selfClosing' => $selfClosing,
				'parentId' => $parentId,
				'openStart' => $start,
				'openEnd' => $offset,
				'openTagComplete' => $opening['complete'],
				'closeStart' => $closeStart,
				'end' => $end,
				'implied' => $implied,
				'raw' => substr($html, $start, $offset - $start),
				'tagNameEnd' => $nameEnd,
				'attributes' => $opening['attributes'],
			];
			if ($rawText)
			{
				$offset = $end;
			}
			elseif (!$isVoid && !$selfClosing)
			{
				$entersForeign = $htmlRules && in_array($tag, self::FOREIGN_ROOT_TAGS, true);
				if ($entersForeign)
				{
					$foreignRoots[$id] = true;
				}
				$openTags[$tag][$id] = true;
				$stack[$id] = [
					'tag' => $tag,
					'htmlRules' => !$entersForeign && ($htmlRules || in_array($tag, self::INTEGRATION_POINTS, true)),
					'parentId' => $parentId,
					'inTemplate' => $inTemplate,
				];
			}
		}

		return $elements;
	}

	public static function normalizeAttributeName(string $name): string
	{
		return mb_strtolower($name, 'UTF-8');
	}

	public static function trimScriptWhitespace(string $value): string
	{
		$space = '[' . self::ECMASCRIPT_WHITESPACE . ']';

		return preg_replace('/^' . $space . '++|(?<!' . $space . ')' . $space . '++\z/u', '', $value) ?? $value;
	}

	public static function attributeValue(array $attribute): ?string
	{
		$value = $attribute['rawValue'];
		if ($value === null || !str_contains($value, '&'))
		{
			return $value;
		}

		return preg_replace_callback(
			'/&(#[xX][0-9a-fA-F]+|#[0-9]+);?|&([a-zA-Z][a-zA-Z0-9]*)(;|(?![a-zA-Z0-9=;]))/',
			static function (array $reference): string {
				$numeric = $reference[1];
				if ($numeric !== null)
				{
					$code = strtolower($numeric[1]) === 'x'
						? hexdec(substr($numeric, 2))
						: (int)substr($numeric, 1)
					;
					if ($code === 0 || $code > 0x10ffff || ($code >= 0xd800 && $code <= 0xdfff))
					{
						return "\u{FFFD}";
					}

					return mb_chr(self::NUMERIC_C1_REPLACEMENTS[$code - 0x80] ?? (int)$code, 'UTF-8');
				}
				if ($reference[3] === '' && !str_contains(self::LEGACY_REFERENCES, ' ' . $reference[2] . ' '))
				{
					return $reference[0];
				}

				return html_entity_decode('&' . $reference[2] . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
			},
			$value,
			flags: PREG_UNMATCHED_AS_NULL,
		) ?? $value;
	}

	/** Maps consumed reference offsets to their byte length and decoded text. */
	public static function textReferences(string $text): array
	{
		if (!str_contains($text, '&'))
		{
			return [];
		}
		preg_match_all('/' . self::TEXT_REFERENCE_PATTERN . '/',
			$text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
		$references = [];
		foreach ($matches as [[$raw, $offset], [$numeric], [$name], [$semicolon]])
		{
			$reference = self::decodeTextReference($raw, $numeric, $name, $semicolon);
			if ($reference !== null)
			{
				$references[$offset] = $reference;
			}
		}
		return $references;
	}

	/** Returns the source byte length and decoded text of a reference starting at the byte offset. */
	public static function textReferenceAt(string $text, int $offset): ?array
	{
		if (preg_match('/\G(?:' . self::TEXT_REFERENCE_PATTERN . ')/', $text, $match, PREG_UNMATCHED_AS_NULL, $offset) !== 1)
		{
			return null;
		}

		return self::decodeTextReference(...$match);
	}

	private static function decodeTextReference(string $raw, ?string $numeric, ?string $name, ?string $semicolon): ?array
	{
		if ($numeric !== null)
		{
			return [strlen($raw), self::attributeValue(['rawValue' => $raw])];
		}
		if ($semicolon === ';')
		{
			$value = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			if ($raw !== $value)
			{
				return [strlen($raw), $value];
			}
		}
		for ($length = min(strlen($name), 6); $length > 1; $length--)
		{
			$prefix = substr($name, 0, $length);
			if (str_contains(self::LEGACY_REFERENCES, ' ' . $prefix . ' '))
			{
				return [$length + 1, html_entity_decode('&' . $prefix . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8')];
			}
		}
		return null;
	}

	private function commentEnd(string $html, int $start, ?bool &$malformedComment): int
	{
		$contentStart = $start + 4;
		if (($html[$contentStart] ?? null) === '>')
		{
			return $contentStart + 1;
		}
		if (substr($html, $contentStart, 2) === '->')
		{
			return $contentStart + 2;
		}
		if ($malformedComment === false)
		{
			$malformedComment = preg_match('/--!?>/', $html, $end, offset: $contentStart) !== 1
				|| $end[0] !== '-->';
		}

		return $this->afterDelimiter($html, '-->', $contentStart);
	}

	private function afterDelimiter(string $html, string $delimiter, int $offset): int
	{
		$end = strpos($html, $delimiter, $offset);

		return $end === false ? strlen($html) : $end + strlen($delimiter);
	}

	private function isQuirksMode(string $html): bool
	{
		$space = '[' . self::ECMASCRIPT_WHITESPACE . ']+';
		if (
			preg_match('/<!doctype' . $space . '([^' . self::ECMASCRIPT_WHITESPACE . '>]*)([^>]*)>/iu', $html, $doctype)
				!== 1
			|| strtolower($doctype[1]) !== 'html'
		)
		{
			return true;
		}
		$publicPattern = '/public' . $space . '(["\'])([^"\']*)\1(?:' . $space . '(["\'])([^"\']*)\3)?/iu';
		if (preg_match($publicPattern, $doctype[2], $public) !== 1)
		{
			return false;
		}
		$publicId = strtolower($public[2]);
		foreach (self::QUIRKS_PUBLIC_IDS as $prefix)
		{
			if (str_starts_with($publicId, $prefix))
			{
				return true;
			}
		}
		foreach (self::QUIRKS_WITHOUT_SYSTEM_ID as $prefix)
		{
			if (!isset($public[4]) && str_starts_with($publicId, $prefix))
			{
				return true;
			}
		}

		return false;
	}

	private function nearestOpen(array $openTags, array $tags): ?int
	{
		$nearest = null;
		foreach ($tags as $tag)
		{
			$id = isset($openTags[$tag]) ? array_key_last($openTags[$tag]) : null;
			if ($id !== null && ($nearest === null || $id > $nearest))
			{
				$nearest = $id;
			}
		}

		return $nearest;
	}

	private function closingTarget(array $openTags, string $tag, int $foreignFloor): ?int
	{
		$nearest = $this->nearestOpen($openTags, [$tag]);
		if ($foreignFloor > 0 && $nearest !== null && $nearest >= $foreignFloor)
		{
			return $nearest;
		}

		if (in_array($tag, self::HEADING_TAGS, true))
		{
			$nearest = $this->nearestOpen($openTags, self::HEADING_TAGS);
		}
		if ($nearest === null)
		{
			return null;
		}
		$boundaries = match (true)
		{
			$tag === 'p' => self::BUTTON_SCOPE_BOUNDARIES,
			$tag === 'li' => self::LIST_SCOPE_BOUNDARIES,
			in_array($tag, ['html', 'head', 'body'], true) => [],
			$tag === 'table' => ['html'],
			in_array($tag, self::TABLE_PARTS, true) => self::TABLE_SCOPE_BOUNDARIES,
			in_array($tag, self::SPECIAL_TAGS, true),
			in_array($tag, self::FORMATTING_TAGS, true) => self::SCOPE_BOUNDARIES,
			default => self::SPECIAL_TAGS,
		};
		$floor = $this->nearestOpen($openTags, $boundaries) ?? 0;
		if ($boundaries !== [] && $boundaries !== self::SPECIAL_TAGS
			&& !in_array($tag, self::TABLE_PARTS, true))
		{
			$floor = max($floor, $foreignFloor);
		}

		return $nearest >= $floor ? $nearest : null;
	}

	private function implicitClosingTarget(
		string $tag,
		array $stack,
		array $openTags,
		array $foreignRoots,
		bool $quirks,
	): ?int
	{
		$topId = array_key_last($stack);
		$top = $stack[$topId]['tag'] ?? null;
		$target = match (true)
		{
			$top === 'head' && !in_array($tag, self::HEAD_CONTENT, true),
			in_array($tag, self::HEADING_TAGS, true) && in_array($top, self::HEADING_TAGS, true),
			$tag === 'option' && $top === 'option',
			$tag === 'optgroup' && in_array($top, ['option', 'optgroup'], true),
			in_array($tag, ['rt', 'rp'], true) && in_array($top, ['rt', 'rp'], true) => $topId,
			default => null,
		};
		$foreignFloor = array_key_last($foreignRoots) ?? 0;
		$impliedTags = match ($tag)
		{
			'li', 'a', 'button' => [$tag],
			'dd', 'dt' => ['dd', 'dt'],
			default => [],
		};
		$item = $this->nearestOpen($openTags, $impliedTags);
		if ($item !== null)
		{
			$boundaries = $tag === 'a' || $tag === 'button'
				? self::SCOPE_BOUNDARIES
				: array_diff(self::SPECIAL_TAGS, ['address', 'div', 'p'])
			;
			$floor = max($foreignFloor, $this->nearestOpen($openTags, $boundaries) ?? 0);
			if ($item >= $floor)
			{
				$target = $target === null ? $item : min($target, $item);
			}
		}
		if (in_array($tag, self::P_CLOSING_TAGS, true) && !($tag === 'table' && $quirks))
		{
			$paragraph = $this->nearestOpen($openTags, ['p']);
			$floor = max($foreignFloor, $this->nearestOpen($openTags, self::BUTTON_SCOPE_BOUNDARIES) ?? 0);
			if ($paragraph !== null && $paragraph >= $floor)
			{
				$target = $target === null ? $paragraph : min($target, $paragraph);
			}
		}
		if ($tag !== 'table' && in_array($tag, self::TABLE_PARTS, true))
		{
			$table = $this->nearestOpen($openTags, ['table']);
			$floor = max($foreignFloor, $this->nearestOpen($openTags, self::TABLE_SCOPE_BOUNDARIES) ?? 0);
			if ($table !== null && $table >= $floor)
			{
				$context = match ($tag)
				{
					'tr' => self::TABLE_ROW_CONTEXT,
					'td', 'th' => self::TABLE_CELL_CONTEXT,
					default => self::TABLE_SCOPE_BOUNDARIES,
				};
				$contextId = $this->nearestOpen($openTags, $context);
				$position = null;
				for ($id = $topId; $id !== null && $id > $contextId; $id = $stack[$id]['parentId'])
				{
					$position = $id;
				}
				if ($position !== null)
				{
					$target = $target === null ? $position : min($target, $position);
				}
			}
		}

		return $target;
	}

	private function closeTag(
		array &$stack,
		array &$openTags,
		array &$foreignRoots,
		array &$elements,
		int $target,
		int $start,
		int $end,
		bool $adopt,
	): void
	{
		$block = $adopt ? $this->nearestOpen($openTags, self::SPECIAL_TAGS) : null;
		if ($block === null || $block <= $target)
		{
			$this->popThrough($stack, $openTags, $foreignRoots, $elements, $target, $start, $end);

			return;
		}

		// A block opened inside a formatting element outlives the formatting end tag.
		for ($id = $stack[$block]['parentId']; $id !== null && $id > $target; $id = $stack[$id]['parentId'])
		{
			if (in_array($stack[$id]['tag'], self::SPECIAL_TAGS, true))
			{
				$block = $id;
			}
		}
		$parentId = $stack[$target]['parentId'];
		for ($id = $stack[$block]['parentId']; $id !== null && $id >= $target; $id = $previousId)
		{
			$previousId = $stack[$id]['parentId'];
			$this->closeElement($stack, $openTags, $foreignRoots, $elements, $id, $start, $end, $target);
		}
		$stack[$block]['parentId'] = $parentId;
		$elements[$block]['parentId'] = $parentId;
	}

	private function popThrough(
		array &$stack,
		array &$openTags,
		array &$foreignRoots,
		array &$elements,
		int $target,
		int $start,
		?int $end = null,
	): void
	{
		while (($id = array_key_last($stack)) !== null && $id >= $target)
		{
			$this->closeElement($stack, $openTags, $foreignRoots, $elements, $id, $start, $end, $target);
		}
	}

	private function closeElement(
		array &$stack,
		array &$openTags,
		array &$foreignRoots,
		array &$elements,
		int $id,
		int $start,
		?int $end,
		int $target,
	): void
	{
		$tag = $stack[$id]['tag'];
		unset($stack[$id], $openTags[$tag][$id], $foreignRoots[$id]);
		if ($openTags[$tag] === [])
		{
			unset($openTags[$tag]);
		}
		$explicit = $end !== null && $id === $target;
		$elements[$id]['closeStart'] = $start;
		$elements[$id]['end'] = $explicit ? $end : $start;
		$elements[$id]['implied'] = !$explicit;
	}

	private function findRawTextCloseStart(string $html, int $offset, string $tag): int
	{
		if ($tag === 'script')
		{
			return $this->findScriptCloseStart($html, $offset);
		}
		if (preg_match('~</' . $tag . '(?=[\x09\x0a\x0c\x0d \/>])~i', $html, $closing, PREG_OFFSET_CAPTURE, $offset))
		{
			return $closing[0][1];
		}

		return strlen($html);
	}

	private function findScriptCloseStart(string $html, int $offset): int
	{
		$escaped = false;
		$doubleEscaped = false;
		while (preg_match(
			'~<!--|-->|</?script(?=[\x09\x0a\x0c\x0d \/>])~i',
			$html,
			$match,
			PREG_OFFSET_CAPTURE,
			$offset,
		))
		{
			[$token, $start] = $match[0];
			$offset = $start + strlen($token);
			if (str_starts_with($token, '</'))
			{
				if (!$doubleEscaped)
				{
					return $start;
				}
				$doubleEscaped = false;
			}
			elseif ($token === '-->')
			{
				$escaped = false;
				$doubleEscaped = false;
			}
			elseif ($token === '<!--')
			{
				$escaped = true;
				$offset = $start + 2;
			}
			elseif ($escaped)
			{
				$doubleEscaped = true;
			}
		}

		return strlen($html);
	}

	private function readOpeningTag(string $html, int $offset): array
	{
		$attributes = [];
		$selfClosing = false;
		$complete = false;
		$length = strlen($html);
		while ($offset < $length)
		{
			$offset += strspn($html, self::HTML_WHITESPACE, $offset);
			$character = $html[$offset] ?? null;
			if ($character === null)
			{
				break;
			}
			if ($character === '>')
			{
				$offset++;
				$complete = true;

				break;
			}
			if ($character === '/')
			{
				$selfClosing = true;
				$offset++;

				continue;
			}
			$selfClosing = false;
			$start = $offset;
			if ($character === '=')
			{
				$offset++;
			}
			$offset += strcspn($html, self::HTML_WHITESPACE . '=>/', $offset);
			$rawName = substr($html, $start, $offset - $start);
			$attribute = [
				'name' => self::normalizeAttributeName($rawName),
				'start' => $start,
				'end' => $offset,
				'valueStart' => null,
				'valueEnd' => null,
				'quote' => '',
				'rawName' => $rawName,
				'rawValue' => null,
			];
			$equals = $offset + strspn($html, self::HTML_WHITESPACE, $offset);
			if (($html[$equals] ?? null) === '=')
			{
				$valueStart = $equals + 1 + strspn($html, self::HTML_WHITESPACE, $equals + 1);
				$quote = $html[$valueStart] ?? '';
				if ($quote === '"' || $quote === "'")
				{
					$valueStart++;
					$quoteEnd = strpos($html, $quote, $valueStart);
					$valueEnd = $quoteEnd === false ? $length : $quoteEnd;
					$offset = $quoteEnd === false ? $length : $quoteEnd + 1;
					$attribute['quote'] = $quote;
				}
				else
				{
					$valueEnd = $valueStart + strcspn($html, self::HTML_WHITESPACE . '>', $valueStart);
					$offset = $valueEnd;
				}
				$attribute['valueStart'] = $valueStart;
				$attribute['valueEnd'] = $valueEnd;
				$attribute['end'] = $offset;
				$attribute['rawValue'] = substr($html, $valueStart, $valueEnd - $valueStart);
			}
			$attributes[] = $attribute;
		}

		return [
			'end' => $offset,
			'complete' => $complete,
			'selfClosing' => $selfClosing,
			'attributes' => $attributes,
		];
	}
}
