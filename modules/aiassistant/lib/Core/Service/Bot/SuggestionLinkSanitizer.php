<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Bot;

/**
 * Server-side guard for LLM-provided suggestion links: allows internal relative paths
 * and allow-listed external http(s) hosts, rejects everything else.
 */
final class SuggestionLinkSanitizer
{
	/** @var list<string> External hosts allowed for absolute http(s) links. */
	private array $allowedHosts;

	/**
	 * @param list<string> $allowedHosts
	 */
	public function __construct(array $allowedHosts = [])
	{
		$this->allowedHosts = array_map('strtolower', $allowedHosts);
	}

	public function sanitize(string $link): ?string
	{
		$link = trim($link);
		if ($link === '')
		{
			return null;
		}

		if (preg_match('/[\x00-\x1F\x7F]/', $link) === 1)
		{
			return null;
		}

		if (str_starts_with($link, '/'))
		{
			// Reject protocol-relative '//host' and '/\host' (browsers treat '\' as '/'): open redirect.
			return (isset($link[1]) && ($link[1] === '/' || $link[1] === '\\')) ? null : $link;
		}

		$parts = parse_url($link);
		if ($parts === false)
		{
			return null;
		}

		$scheme = strtolower((string)($parts['scheme'] ?? ''));
		if (!in_array($scheme, ['http', 'https'], true))
		{
			return null;
		}

		$host = strtolower((string)($parts['host'] ?? ''));
		if (($host === '') || !in_array($host, $this->allowedHosts, true))
		{
			return null;
		}

		return $link;
	}
}
