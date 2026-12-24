<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Dto\MessageDto;

class MessageParser
{
	private const QUOTE_BLOCK_SEPARATOR_PATTERN = '/^\s*-{5,}\s*$/';
	private const INLINE_SEPARATOR_PATTERN = '/-{5,}/';
	private const QUOTE_BLOCK_AUTHOR_DATE_PATTERN = '/^(.+?)\s*\[[^]]+]\s*#\d+:\d+\/\d+\s*$/';
	private const QUOTE_BLOCK_PARTIAL_METADATA_PATTERN = '/^\s*\[[^]]+]\s*#\d+:\d+\/\d+\s*$/';

	public function parseText(string $content): string
	{
		return $this->applyPatternReplacements($content);
	}

	/**
	 * Parse and transform message content before processing
	 */
	public function parseMessage(MessageDto $messageDto): MessageDto
	{
		$originalContent = $messageDto->content;
		$parsedContent = $this->applyPatternReplacements($originalContent);

		if ($parsedContent === $originalContent)
		{
			return $messageDto;
		}

		return new MessageDto(
			id: $messageDto->id,
			chatId: $messageDto->chatId,
			authorId: $messageDto->authorId,
			type: $messageDto->type,
			content: $parsedContent,
			params: $messageDto->params,
			dateCreate: $messageDto->dateCreate,
			attachments: $messageDto->attachments,
		);
	}

	/**
	 * Apply regex pattern replacements to message content
	 * Extracts author name and wraps only the quoted content in structured format
	 * Supports multiple quote blocks in a single message
	 */
	private function applyPatternReplacements(string $content): string
	{
		$content = $this->normalizeLineEndings($content);
		$lines = explode("\n", $content);
		$result = $this->processLines($lines);

		return $this->cleanupExcessiveNewlines(implode("\n", $result));
	}

	private function normalizeLineEndings(string $content): string
	{
		return str_replace(["\r\n", "\r"], "\n", $content);
	}

	private function processLines(array $lines): array
	{
		$result = [];
		$inQuote = false;
		$quoteAuthor = null;
		$quoteContent = [];
		$textBuffer = [];

		foreach ($lines as $line)
		{
			$splitResult = $this->splitLineOnSeparator($line);

			if ($splitResult !== null)
			{
				[$beforeSeparator, $afterSeparator] = $splitResult;

				if ($beforeSeparator !== '')
				{
					if ($inQuote)
					{
						if (!empty($quoteContent))
						{
							$quoteContent[] = $beforeSeparator;
						}
					}
					else
					{
						$textBuffer[] = $beforeSeparator;
					}
				}

				if (!$inQuote)
				{
					$inQuote = true;

					if ($afterSeparator !== '')
					{
						$author = $this->extractAuthorName($afterSeparator);
						if ($author !== null)
						{
							$quoteAuthor = $author;
						}
						elseif (!$this->isPartialMetadataLine($afterSeparator))
						{
							$quoteContent[] = $afterSeparator;
						}
					}
				}
				else
				{
					$result = $this->flushQuoteBlock($result, $textBuffer, $quoteContent, $quoteAuthor);
					$textBuffer = [];
					$quoteContent = [];
					$quoteAuthor = null;
					$inQuote = false;

					if ($afterSeparator !== '')
					{
						$textBuffer[] = $afterSeparator;
					}
				}

				continue;
			}

			if ($inQuote)
			{
				$author = $this->extractAuthorName($line);
				if ($author !== null)
				{
					$quoteAuthor = $author;
					continue;
				}

				if ($this->isPartialMetadataLine($line))
				{
					continue;
				}

				if ($line !== '' || !empty($quoteContent))
				{
					$quoteContent[] = $line;
				}
			}
			else
			{
				$textBuffer[] = $line;
			}
		}

		return $this->flushRemainingContent($result, $textBuffer, $quoteContent, $quoteAuthor, $inQuote);
	}

	private function isSeparatorLine(string $line): bool
	{
		return (bool)preg_match(self::QUOTE_BLOCK_SEPARATOR_PATTERN, $line);
	}

	/**
	 * Split line if it contains a separator with text before or after it
	 * Returns [beforeSeparator, afterSeparator] or null if no separator found
	 */
	private function splitLineOnSeparator(string $line): ?array
	{
		if (!preg_match(self::INLINE_SEPARATOR_PATTERN, $line))
		{
			return null;
		}

		$parts = preg_split(self::INLINE_SEPARATOR_PATTERN, $line, 2);

		if ($parts === false || count($parts) === 1)
		{
			if ($this->isSeparatorLine($line))
			{
				return ['', ''];
			}

			return null;
		}

		return [
			trim($parts[0]),
			trim($parts[1])
		];
	}

	private function extractAuthorName(string $line): ?string
	{
		if (preg_match(self::QUOTE_BLOCK_AUTHOR_DATE_PATTERN, $line, $matches))
		{
			return trim($matches[1]);
		}

		return null;
	}

	/**
	 * Check if line is a metadata line (timestamp pattern without author name)
	 */
	private function isPartialMetadataLine(string $line): bool
	{
		return (bool)preg_match(self::QUOTE_BLOCK_PARTIAL_METADATA_PATTERN, $line);
	}

	private function flushQuoteBlock(
		array $result,
		array $textBuffer,
		array $quoteContent,
		?string $quoteAuthor
	): array
	{
		$result = $this->appendLines($result, $textBuffer);

		return $this->appendQuoteContent($result, $quoteContent, $quoteAuthor);
	}

	private function flushRemainingContent(
		array $result,
		array $textBuffer,
		array $quoteContent,
		?string $quoteAuthor,
		bool $inQuote
	): array
	{
		$result = $this->appendLines($result, $textBuffer);

		if ($inQuote)
		{
			$result = $this->appendQuoteContent($result, $quoteContent, $quoteAuthor);
		}

		return $result;
	}

	private function appendLines(array $result, array $lines): array
	{
		foreach ($lines as $line)
		{
			$result[] = $line;
		}

		return $result;
	}

	private function appendQuoteContent(array $result, array $quoteContent, ?string $quoteAuthor): array
	{
		if (empty($quoteContent))
		{
			return $result;
		}

		if ($quoteAuthor !== null)
		{
			$result[] = "[Quote by {$quoteAuthor}]";
		}
		else
		{
			$result[] = "[Quote]";
		}

		$result = $this->appendLines($result, $quoteContent);
		$result[] = "[End of quote]";

		return $result;
	}

	private function cleanupExcessiveNewlines(string $content): string
	{
		return preg_replace('/\n{3,}/', "\n\n", trim($content));
	}
}

