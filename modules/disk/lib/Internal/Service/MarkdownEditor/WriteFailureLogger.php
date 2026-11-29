<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\MarkdownEditor;

use Bitrix\Main\Application;

/**
 * Writes a technical failure of a Markdown save into the error journal of main: the stage, the id of the file, the
 * codes and the text of the failure with the name of the file, paths and e-mails masked.
 */
class WriteFailureLogger
{
	private const MAX_MESSAGES_LENGTH = 300;
	private const SEGMENT_DELIMITERS = '/(\(|\)|\[|\]|<|>|"|\'|`|: |; |\r\n|\n|\r)/u';
	private const EMAIL_PATTERN = '/[^\s@<>()\[\]"\'`,;:]+@[^\s@<>()\[\]"\'`,;:]+/u';
	private const CONTROL_CHARACTERS = '/[\p{Cc}\p{Zl}\p{Zp}]+/u';
	private const MAX_MASKED_BYTES = 4096;

	private readonly \Closure $sink;

	/**
	 * @param callable(\Throwable): void|null $sink
	 */
	public function __construct(?callable $sink = null)
	{
		$this->sink = $sink !== null
			? \Closure::fromCallable($sink)
			: static function (\Throwable $exception): void {
				Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			}
		;
	}

	/**
	 * @param string[] $codes
	 */
	public function log(
		string $stage,
		int $fileId,
		array $codes = [],
		?string $text = null,
		?string $fileName = null,
	): void
	{
		try
		{
			$parts = ['stage=' . $stage, 'fileId=' . $fileId];
			if ($codes !== [])
			{
				$parts[] = 'codes=' . implode(',', array_map('strval', $codes));
			}
			if ($text !== null && $text !== '')
			{
				$parts[] = 'messages=' . $this->mask($text, $fileName);
			}

			($this->sink)($this->createException(implode('; ', $parts)));
		}
		catch (\Throwable)
		{
			// The journal must never break the save it describes.
		}
	}

	public function mask(string $text, ?string $fileName): string
	{
		// The patterns below run over a bounded text only: the tail beyond the record is cut off anyway.
		$text = mb_strcut(mb_scrub($text, 'UTF-8'), 0, self::MAX_MASKED_BYTES, 'UTF-8');

		$fileName = $fileName !== null ? mb_scrub($fileName, 'UTF-8') : '';
		if ($fileName !== '')
		{
			$text = (string)preg_replace('/' . preg_quote($fileName, '/') . '/iu', '<name>', $text);
		}

		$segments = preg_split(self::SEGMENT_DELIMITERS, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
		foreach ($segments as $index => $segment)
		{
			if ($index % 2 === 0 && $this->isPath($segment))
			{
				$segments[$index] = '<path>';
			}
		}
		$text = implode('', $segments);

		$text = (string)preg_replace(self::EMAIL_PATTERN, '<email>', $text);
		// Line breaks and other control characters would let the text forge records of its own in the journal.
		$text = (string)preg_replace(self::CONTROL_CHARACTERS, ' ', $text);

		return mb_substr($text, 0, self::MAX_MESSAGES_LENGTH);
	}

	private function isPath(string $segment): bool
	{
		return str_contains($segment, '/')
			|| str_contains($segment, '\\')
			|| stripos(ltrim($segment), 'file:') === 0
		;
	}

	/**
	 * The trace of a record holds no arguments of any frame: the journal may be set to show them, and they carry
	 * the raw text, the name of the file and the content.
	 */
	private function createException(string $message): WriteFailedException
	{
		$ignoreArgsBefore = ini_get('zend.exception_ignore_args');
		ini_set('zend.exception_ignore_args', '1');
		try
		{
			return new WriteFailedException($message);
		}
		finally
		{
			if ($ignoreArgsBefore !== false)
			{
				ini_set('zend.exception_ignore_args', $ignoreArgsBefore);
			}
		}
	}
}
