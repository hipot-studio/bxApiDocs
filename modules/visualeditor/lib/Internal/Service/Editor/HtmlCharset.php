<?php

declare(strict_types=1);

namespace Bitrix\VisualEditor\Internal\Service\Editor;

final class HtmlCharset
{
	private const HEAD_BYTES = 65536;
	private const PRESCAN_BYTES = 1024;
	private const PRESCAN_WHITESPACE = "\x09\x0a\x0b\x0c\x0d \xa0";
	private const ISO_2022_JP_ESCAPES = ['(B' => 0, '(J' => 1, '(I' => 2, '$@' => 2, '$B' => 2];
	private const TABLES = [
		'windows-1251' => 'ЂЃ‚ѓ„…†‡€‰Љ‹ЊЌЋЏ' .
			'ђ‘’“”•–—' . "\u{0098}" . '™љ›њќћџ' .
			"\u{00A0}" . 'ЎўЈ¤Ґ¦§Ё©Є«¬' . "\u{00AD}" . '®Ї°±Ііґµ¶·ё№є»јЅѕї' .
			'АБВГДЕЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ' .
			'абвгдежзийклмнопрстуфхцчшщъыьэюя',
		'windows-1252' => '€' . "\u{0081}" . '‚ƒ„…†‡ˆ‰Š‹Œ' . "\u{008D}" . 'Ž' . "\u{008F}\u{0090}" .
			'‘’“”•–—˜™š›œ' . "\u{009D}" . 'žŸ' . "\u{00A0}" . '¡¢£¤¥¦§¨©ª«¬' . "\u{00AD}" .
			'®¯°±²³´µ¶·¸¹º»¼½¾¿ÀÁÂÃÄÅÆÇÈÉÊËÌÍÎÏÐÑÒÓÔÕÖ×ØÙÚÛÜÝÞß' .
			'àáâãäåæçèéêëìíîïðñòóôõö÷øùúûüýþÿ',
		'koi8-r' => '─│┌┐└┘├┤┬┴┼▀▄█▌▐' .
			'░▒▓⌠■∙√≈≤≥' . "\u{00A0}" . '⌡°²·÷' .
			'═║╒ё╓╔╕╖╗╘╙╚╛╜╝╞╟╠╡Ё╢╣╤╥╦╧╨╩╪╫╬©' .
			'юабцдефгхийклмнопярстужвьызшэщчъ' .
		'ЮАБЦДЕФГХИЙКЛМНОПЯРСТУЖВЬЫЗШЭЩЧЪ',
		'iso-8859-5' => 'ЁЂЃЄЅІЇЈЉЊЋЌ' . "\u{00AD}" . 'ЎЏ' .
			'АБВГДЕЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ' .
			'абвгдежзийклмнопрстуфхцчшщъыьэюя' .
			'№ёђѓєѕіїјљњћќ§ўџ',
		'iso-8859-15' => '¡¢£€¥Š§š©ª«¬' . "\u{00AD}" . '®¯°±²³Žµ¶·ž¹º»ŒœŸ¿' .
			'ÀÁÂÃÄÅÆÇÈÉÊËÌÍÎÏÐÑÒÓÔÕÖ×ØÙÚÛÜÝÞß' .
			'àáâãäåæçèéêëìíîïðñòóôõö÷øùúûüýþÿ',
	];
	private const ALIASES = [
		'utf8' => 'utf-8', 'unicode-1-1-utf-8' => 'utf-8',
		'cp1251' => 'windows-1251', 'x-cp1251' => 'windows-1251',
		'cp1252' => 'windows-1252', 'x-cp1252' => 'windows-1252',
		'ansi_x3.4-1968' => 'windows-1252', 'us-ascii' => 'windows-1252', 'ascii' => 'windows-1252',
		'iso_8859-1' => 'iso-8859-1', 'iso-ir-100' => 'iso-8859-1', 'latin1' => 'iso-8859-1',
		'l1' => 'iso-8859-1', 'cp819' => 'iso-8859-1',
		'iso_8859-5' => 'iso-8859-5', 'cyrillic' => 'iso-8859-5',
		'iso_8859-15' => 'iso-8859-15', 'l9' => 'iso-8859-15',
		'shift-jis' => 'shift_jis', 'sjis' => 'shift_jis', 'ms_kanji' => 'shift_jis',
		'windows-31j' => 'shift_jis', 'gbk' => 'gb2312', 'gb18030' => 'gb2312',
	];
	public static function decode(string $bytes, \Closure $parse): array
	{
		$charset = self::detect($bytes, $parse);
		if (str_starts_with($bytes, "\xFF\xFE") || str_starts_with($bytes, "\xFE\xFF"))
		{
			return [
				'text' => self::decodeUtf16($bytes, $charset === 'utf-16le'),
				'charset' => $charset,
				'multibyte' => false,
				'masked' => false,
			];
		}
		if ($charset === 'utf-8')
		{
			return ['text' => $bytes, 'charset' => $charset, 'multibyte' => false, 'masked' => false];
		}
		if ($charset === 'iso-2022-jp')
		{
			$text = self::decodeIso2022Jp($bytes);
			if ($text !== null)
			{
				return ['text' => $text, 'charset' => $charset, 'multibyte' => true, 'masked' => true];
			}
		}
		$known = $charset === 'iso-8859-1' || isset(self::TABLES[$charset]);

		return [
			'text' => self::decodeSingleByte($bytes, $known ? $charset : null),
			'charset' => $charset,
			'multibyte' => !$known,
			'masked' => false,
		];
	}

	public static function encode(string $text, string $charset, bool $identityFallback = false): ?string
	{
		if (!mb_check_encoding($text, 'UTF-8'))
		{
			return null;
		}
		if ($identityFallback)
		{
			return self::encodeSingleByte($text, null);
		}
		$charset = self::canonical($charset);
		if ($charset === 'utf-8')
		{
			return $text;
		}
		if ($charset === 'utf-16le' || $charset === 'utf-16be')
		{
			return null;
		}
		if ($charset === 'iso-8859-1' || isset(self::TABLES[$charset]))
		{
			return self::encodeSingleByte($text, $charset);
		}

		return preg_match('/[^\x00-\x7F]/', $text) === 1 ? null : $text;
	}

	public static function isAscii(string $text): bool
	{
		return preg_match('/[^\x00-\x7F]/', $text) === 0;
	}

	public static function encodeChange(string $text, string $source, array $file, \Closure $parse): ?string
	{
		$bytes = $file['masked']
			? self::encodeMaskedHtml($text)
			: self::encode($text, $file['charset'], $file['multibyte'])
		;
		if ($bytes === null || (!$file['masked'] && self::isAscii($bytes)))
		{
			return $bytes;
		}
		$reread = self::decode($bytes, $parse);
		if ($file['charset'] === 'utf-8' && self::isAscii($source)
			&& $reread['charset'] !== $file['charset'] && !$reread['multibyte'])
		{
			$bytes = self::encode($text, $reread['charset']);
			if ($bytes === null)
			{
				return null;
			}
			$reread = self::decode($bytes, $parse);
		}

		return $reread['text'] === $text ? $bytes : null;
	}

	public static function canEncodePayload(array $operations, string $source, array $elements): bool
	{
		foreach ($operations as $operation)
		{
			$element = is_int($operation['id']) ? ($elements[$operation['id']] ?? null) : null;
			foreach (['html', 'name', 'value'] as $field)
			{
				$payload = $operation[$field] ?? null;
				if (!is_string($payload))
				{
					continue;
				}
				if ($operation['type'] === 'setInnerHTML' && $payload === $operation['html'] && $element !== null
					&& !$element['isVoid'] && $element['closeStart'] >= $element['openEnd'])
				{
					$before = substr($source, $element['openEnd'], $element['closeStart'] - $element['openEnd']);
					$payload = self::changedPart($before, $payload);
				}
				if (!self::isAscii($payload))
				{
					return false;
				}
			}
		}

		return true;
	}

	private static function changedPart(string $before, string $after): string
	{
		$start = 0;
		$tail = 0;
		$beforeLength = strlen($before);
		$afterLength = strlen($after);
		$limit = min($beforeLength, $afterLength);
		while ($start < $limit && $before[$start] === $after[$start])
		{
			$start++;
		}
		while ($tail < $limit - $start && $before[$beforeLength - $tail - 1] === $after[$afterLength - $tail - 1])
		{
			$tail++;
		}

		return substr($after, $start, $afterLength - $start - $tail);
	}

	private static function canonical(string $charset): string
	{
		$label = strtolower(trim($charset));

		return self::ALIASES[$label] ?? $label;
	}

	private static function detect(string $bytes, \Closure $parse): string
	{
		if (str_starts_with($bytes, "\xFF\xFE"))
		{
			return 'utf-16le';
		}
		if (str_starts_with($bytes, "\xFE\xFF"))
		{
			return 'utf-16be';
		}
		$validUtf8 = mb_check_encoding($bytes, 'UTF-8');
		if (str_starts_with($bytes, "\xEF\xBB\xBF") && $validUtf8)
		{
			return 'utf-8';
		}
		$declared = self::metaCharset($bytes, $parse);
		if ($declared !== null && $declared !== 'utf-8')
		{
			return $declared;
		}
		if ($validUtf8)
		{
			return 'utf-8';
		}

		return self::guessSingleByteCharset($bytes);
	}

	private static function guessSingleByteCharset(string $bytes): string
	{
		$high = 0;
		$cyrillic = 0;
		$upperHalf = 0;
		$length = min(strlen($bytes), self::HEAD_BYTES);
		for ($i = 0; $i < $length; $i++)
		{
			$byte = ord($bytes[$i]);
			if ($byte < 0x80)
			{
				continue;
			}
			$high++;
			if ($byte >= 0xC0 || in_array($byte, [0xA8, 0xB8, 0xA3, 0xB3], true))
			{
				$cyrillic++;
			}
			if ($byte >= 0xE0)
			{
				$upperHalf++;
			}
		}
		if ($high === 0 || $cyrillic / $high < 0.9)
		{
			return 'windows-1252';
		}

		return $upperHalf >= $cyrillic / 2 ? 'windows-1251' : 'koi8-r';
	}

	private static function decodeSingleByte(string $bytes, ?string $charset): string
	{
		$table = self::decodeTable($charset);
		$text = '';
		$length = strlen($bytes);
		for ($i = 0; $i < $length; $i++)
		{
			$text .= $table[ord($bytes[$i])];
		}

		return $text;
	}

	private static function decodeIso2022Jp(string $bytes): ?string
	{
		if (!self::isAscii($bytes))
		{
			return null;
		}
		$masked = $bytes;
		$state = 0;
		$length = strlen($bytes);
		for ($index = 0; $index < $length; $index++)
		{
			$byte = $bytes[$index];
			if ($byte === "\x1b")
			{
				$escape = substr($bytes, $index + 1, 2);
				if (isset(self::ISO_2022_JP_ESCAPES[$escape]))
				{
					$state = self::ISO_2022_JP_ESCAPES[$escape];
					$index += 2;
				}

				continue;
			}
			if ($state === 2 || ($state === 1 && ($byte === '\\' || $byte === '~')))
			{
				$masked[$index] = chr(ord($byte) | 0x80);
			}
		}

		return self::decodeSingleByte($masked, null);
	}

	private static function encodeMaskedHtml(string $text): ?string
	{
		$bytes = self::encodeSingleByte($text, null);

		return $bytes === null ? null : $bytes & str_repeat("\x7f", strlen($bytes));
	}

	private static function encodeSingleByte(string $text, ?string $charset): ?string
	{
		$table = array_flip(self::decodeTable($charset));
		$chars = mb_str_split($text, 1, 'UTF-8');
		$bytes = '';
		foreach ($chars as $char)
		{
			if (!isset($table[$char]))
			{
				return null;
			}
			$bytes .= chr($table[$char]);
		}

		return $bytes;
	}

	private static function decodeTable(?string $charset): array
	{
		static $tables = [];
		$key = $charset ?? 'identity';
		if (isset($tables[$key]))
		{
			return $tables[$key];
		}
		$table = [];
		for ($byte = 0; $byte < 128; $byte++)
		{
			$table[$byte] = chr($byte);
		}
		if ($charset === null)
		{
			for ($byte = 128; $byte < 256; $byte++)
			{
				$table[$byte] = mb_chr($byte, 'UTF-8');
			}
		}
		else
		{
			$high = self::highTable($charset);
			foreach (mb_str_split($high, 1, 'UTF-8') as $index => $char)
			{
				$table[$index + 128] = $char;
			}
		}
		return $tables[$key] = $table;
	}

	private static function highTable(string $charset): string
	{
		if ($charset === 'iso-8859-1')
		{
			return self::TABLES['windows-1252'];
		}
		$controls = '';
		if ($charset === 'iso-8859-5' || $charset === 'iso-8859-15')
		{
			for ($byte = 128; $byte < 160; $byte++)
			{
				$controls .= mb_chr($byte, 'UTF-8');
			}
		}
		if ($charset === 'iso-8859-5' || $charset === 'iso-8859-15')
		{
			$controls .= "\u{00A0}";
		}

		return $controls . self::TABLES[$charset];
	}

	private static function decodeUtf16(string $bytes, bool $little): string
	{
		$text = '';
		$length = strlen($bytes);
		$lead = null;
		for ($i = 0; $i + 1 < $length; $i += 2)
		{
			$unit = $little
				? ord($bytes[$i]) | (ord($bytes[$i + 1]) << 8)
				: (ord($bytes[$i]) << 8) | ord($bytes[$i + 1])
			;
			if ($lead !== null)
			{
				if ($unit >= 0xDC00 && $unit <= 0xDFFF)
				{
					$text .= mb_chr(0x10000 + (($lead - 0xD800) << 10) + $unit - 0xDC00, 'UTF-8');
					$lead = null;
					continue;
				}
				$text .= "\u{FFFD}";
				$lead = null;
			}
			if ($unit >= 0xD800 && $unit <= 0xDBFF)
			{
				$lead = $unit;
			}
			else
			{
				$text .= mb_chr($unit >= 0xDC00 && $unit <= 0xDFFF ? 0xFFFD : $unit, 'UTF-8');
			}
		}
		if ($lead !== null || $length % 2 !== 0)
		{
			$text .= "\u{FFFD}";
		}

		return $text;
	}

	private static function metaCharset(string $bytes, \Closure $parse): ?string
	{
		$head = substr($bytes, 0, self::HEAD_BYTES);
		if (stripos($head, '<meta') === false)
		{
			return null;
		}
		foreach ($parse($head, self::PRESCAN_BYTES) as $element)
		{
			if ($element['tag'] === 'meta' && $element['openTagComplete'])
			{
				$declared = self::charsetInMeta($element['attributes']);
				if ($declared !== null)
				{
					return $declared;
				}
			}
		}

		return null;
	}

	private static function charsetInMeta(array $parsedAttributes): ?string
	{
		$charset = null;
		$needsPragma = null;
		$hasPragma = false;
		$seen = [];
		foreach ($parsedAttributes as $attribute)
		{
			$name = $attribute['name'];
			$value = strtolower($attribute['rawValue'] ?? '');
			if (isset($seen[$name]) || ($name === 'charset' && trim($value, self::PRESCAN_WHITESPACE) === ''))
			{
				continue;
			}
			$seen[$name] = true;
			if ($name === 'http-equiv')
			{
				$hasPragma = $value === 'content-type';
			}
			elseif ($name === 'content' && $charset === null)
			{
				$contentCharset = self::contentCharset($value);
				if ($contentCharset !== null)
				{
					$charset = self::charsetLabel($contentCharset);
					$needsPragma = true;
				}
			}
			elseif ($name === 'charset')
			{
				$charset = self::charsetLabel($value);
				$needsPragma = false;
			}
		}
		if ($charset === null || ($needsPragma && !$hasPragma))
		{
			return null;
		}

		return in_array($charset, ['latin9', 'koi8r'], true) ? null : $charset;
	}

	private static function charsetLabel(string $value): ?string
	{
		return preg_match('/^[' . self::PRESCAN_WHITESPACE . ']*([a-zA-Z0-9_.:-]+)/', $value, $label) === 1
			? self::canonical($label[1]) : null;
	}

	private static function contentCharset(string $value): ?string
	{
		if (preg_match('/charset[\x09\x0a\x0c\x0d ]*=[\x09\x0a\x0c\x0d ]*/', $value, $token, PREG_OFFSET_CAPTURE) !== 1)
		{
			return null;
		}
		$offset = $token[0][1] + strlen($token[0][0]);
		$quote = $value[$offset] ?? null;
		if ($quote === '"' || $quote === "'")
		{
			$end = strpos($value, $quote, $offset + 1);

			return $end === false ? null : substr($value, $offset + 1, $end - $offset - 1);
		}
		$length = strcspn($value, "\x09\x0a\x0c\x0d ;", $offset);

		return $length === 0 ? null : substr($value, $offset, $length);
	}
}
