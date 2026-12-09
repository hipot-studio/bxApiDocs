<?php

namespace Bitrix\Main\Localization\Internal;

/**
 * Reads messages of the PHP language file by its tokens, the file is never executed.
 * Supported statements: $MESS['CODE'] = <value>; and $MESS = [<code> => <value>, ...];
 * where the value is a string literal, a heredoc, a nowdoc, a defined $MESS['CODE'] or their concatenation;
 * declare(...); and the guard of direct access if (...) die(); are skipped.
 * Any other code makes the file unreadable: its messages differ from the ones the server gets by including it.
 *
 * @internal
 */
final class PhpLangFileParser
{
	private const IGNORED_TOKENS = [T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML];
	private const ESCAPES = [
		'n' => "\n",
		't' => "\t",
		'r' => "\r",
		'v' => "\v",
		'e' => "\e",
		'f' => "\f",
		'\\' => '\\',
		'$' => '$',
		'"' => '"',
	];

	private array $tokens = [];
	private int $position = 0;
	private array $messages = [];

	/**
	 * @param string $content Content of the PHP file.
	 * @return array|null Message texts by codes or null if the file has unsupported code.
	 */
	public static function parse(string $content): ?array
	{
		$parser = new self($content);
		try
		{
			return $parser->parseStatements();
		}
		catch (\UnexpectedValueException)
		{
			return null;
		}
	}

	private function __construct(string $content)
	{
		foreach (token_get_all($content) as $token)
		{
			if (is_array($token) && in_array($token[0], self::IGNORED_TOKENS, true))
			{
				continue;
			}
			// the closing tag ends the statement like a semicolon
			$this->tokens[] = (is_array($token) && $token[0] === T_CLOSE_TAG) ? ';' : $token;
		}
	}

	private function parseStatements(): array
	{
		while ($this->position < count($this->tokens))
		{
			if ($this->accept(';'))
			{
				continue;
			}
			if ($this->accept(T_DECLARE))
			{
				$this->skipParentheses();
				$this->expect(';');

				continue;
			}
			if ($this->accept(T_IF))
			{
				$this->skipExitGuard();

				continue;
			}

			$this->expect(T_VARIABLE, '$MESS');
			if ($this->accept('['))
			{
				$code = $this->parseCode();
				$this->expect(']');
				$this->expect('=');
				$this->messages[$code] = $this->parseValue();
			}
			else
			{
				$this->expect('=');
				$this->messages = $this->parseArray();
			}
			$this->expect(';');
		}

		return $this->messages;
	}

	/**
	 * Skips the guard of direct access: if (<condition>) die(); or return; with optional braces.
	 */
	private function skipExitGuard(): void
	{
		$this->skipParentheses();
		$hasBraces = $this->accept('{');
		if (!$this->accept(T_RETURN))
		{
			$this->expect(T_EXIT);
			if ($this->position < count($this->tokens) && $this->is($this->tokens[$this->position], '('))
			{
				$this->skipParentheses();
			}
		}
		$this->expect(';');
		if ($hasBraces)
		{
			$this->expect('}');
		}
	}

	private function skipParentheses(): void
	{
		$this->expect('(');
		$depth = 1;
		while ($depth > 0)
		{
			$token = $this->next();
			if ($this->is($token, '('))
			{
				$depth++;
			}
			elseif ($this->is($token, ')'))
			{
				$depth--;
			}
		}
	}

	private function parseArray(): array
	{
		if ($this->accept(T_ARRAY))
		{
			$this->expect('(');
			$end = ')';
		}
		else
		{
			$this->expect('[');
			$end = ']';
		}

		$messages = [];
		while (!$this->accept($end))
		{
			$code = $this->parseCode();
			$this->expect(T_DOUBLE_ARROW);
			$messages[$code] = $this->parseValue();

			if (!$this->accept(','))
			{
				$this->expect($end);

				break;
			}
		}

		return $messages;
	}

	private function parseCode(): string|int
	{
		$token = $this->next();
		if ($this->is($token, T_LNUMBER))
		{
			return self::parseInteger($token[1]);
		}
		if ($this->is($token, T_CONSTANT_ENCAPSED_STRING))
		{
			return self::unquote($token[1]);
		}

		throw new \UnexpectedValueException();
	}

	private function parseValue(): string
	{
		$value = $this->parseOperand();
		while ($this->accept('.'))
		{
			$value .= $this->parseOperand();
		}

		return $value;
	}

	private function parseOperand(): string
	{
		$token = $this->next();
		if ($this->is($token, T_CONSTANT_ENCAPSED_STRING))
		{
			return self::unquote($token[1]);
		}
		if ($this->is($token, T_START_HEREDOC))
		{
			return $this->parseHeredoc($token[1]);
		}
		if ($this->is($token, T_VARIABLE, '$MESS'))
		{
			$this->expect('[');
			$code = $this->parseCode();
			$this->expect(']');
			if ($this->accept('='))
			{
				// chained assignment: $MESS['A'] = $MESS['B'] = 'text';
				$this->messages[$code] = $this->parseValue();
			}
			if (!isset($this->messages[$code]))
			{
				throw new \UnexpectedValueException();
			}

			return $this->messages[$code];
		}

		throw new \UnexpectedValueException();
	}

	private function parseHeredoc(string $start): string
	{
		$text = '';
		$token = $this->next();
		if ($this->is($token, T_ENCAPSED_AND_WHITESPACE))
		{
			$text = $token[1];
			$token = $this->next();
		}
		if (!$this->is($token, T_END_HEREDOC))
		{
			// interpolated variables or expressions
			throw new \UnexpectedValueException();
		}

		// the closing marker is indented by the same whitespace as every line of the text
		$indent = substr($token[1], 0, strspn($token[1], " \t"));
		$text = (string)preg_replace('/\r?\n\z/', '', $text);
		if ($indent !== '')
		{
			$text = (string)preg_replace('/^' . preg_quote($indent, '/') . '/m', '', $text);
		}

		$isNowdoc = str_contains($start, "'");

		return $isNowdoc ? $text : self::unescape($text, false);
	}

	/**
	 * Converts the integer literal the way PHP does: decimal, 0x hexadecimal, 0b binary, 0 or 0o octal,
	 * with _ separators.
	 */
	private static function parseInteger(string $literal): int
	{
		$literal = (string)preg_replace('/^0o/i', '0', str_replace('_', '', $literal));

		return intval($literal, 0);
	}

	private static function unquote(string $literal): string
	{
		// the binary string prefix b'text' does not change the value
		$literal = ltrim($literal, 'bB');
		$text = substr($literal, 1, -1);
		if ($literal[0] === "'")
		{
			return (string)preg_replace("/\\\\([\\\\'])/", '$1', $text);
		}

		return self::unescape($text, true);
	}

	private static function unescape(string $text, bool $isQuoted): string
	{
		return (string)preg_replace_callback(
			'/\\\\(?:([0-7]{1,3})|x([0-9A-Fa-f]{1,2})|u\{([0-9A-Fa-f]+)\}|(.))/s',
			static function (array $match) use ($isQuoted): string
			{
				if ($match[1] !== '')
				{
					return chr(octdec($match[1]) & 0xFF);
				}
				if ($match[2] !== '')
				{
					return chr(hexdec($match[2]));
				}
				if ($match[3] !== '')
				{
					return (string)mb_chr(hexdec($match[3]), 'UTF-8');
				}

				$char = $match[4];
				// a heredoc keeps the escaped double quote as is
				if (!isset(self::ESCAPES[$char]) || (!$isQuoted && $char === '"'))
				{
					return $match[0];
				}

				return self::ESCAPES[$char];
			},
			$text,
		);
	}

	private function accept(string|int $type): bool
	{
		if ($this->position < count($this->tokens) && $this->is($this->tokens[$this->position], $type))
		{
			$this->position++;

			return true;
		}

		return false;
	}

	private function expect(string|int $type, ?string $value = null): void
	{
		if (!$this->is($this->next(), $type, $value))
		{
			throw new \UnexpectedValueException();
		}
	}

	private function next(): array|string
	{
		if ($this->position >= count($this->tokens))
		{
			throw new \UnexpectedValueException();
		}

		return $this->tokens[$this->position++];
	}

	private function is(array|string $token, string|int $type, ?string $value = null): bool
	{
		if (is_string($token))
		{
			return $token === $type;
		}

		return $token[0] === $type && ($value === null || $token[1] === $value);
	}
}
