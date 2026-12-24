<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Bot;

use Bitrix\AiAssistant\Core\Message\SourceData;

final class SourceMarkerConverter
{
	/**
	 * Visible label of each marker is the source host stripped of `www.` and
	 * its rightmost segment (the TLD); when the host cannot be derived, the
	 * numeric id is shown instead. Non-numeric ids are left untouched —
	 * the IM frontend's inline-source-link.js only recognizes `\d+`.
	 *
	 * @param array<SourceData> $sources
	 */
	public function convert(string $text, array $sources = []): string
	{
		$hostsById = [];
		foreach ($sources as $source)
		{
			if (!$source instanceof SourceData)
			{
				continue;
			}

			$host = $this->extractHost($source->url);
			if ($host !== null)
			{
				$hostsById[$source->id] = $host;
			}
		}

		$converted = preg_replace_callback(
			'/\[sourceId:(\d+)\]/u',
			static function (array $m) use ($hostsById): string {
				$id = $m[1];
				$visible = $hostsById[$id] ?? $id;

				return "[source={$id}]{$visible}[/source]";
			},
			$text,
		);

		return $converted ?? $text;
	}

	public function strip(string $text): string
	{
		$stripped = preg_replace('/\[source=(\d+)](.*?)\[\/source]/is', '$2', $text);

		return $stripped ?? $text;
	}

	private function extractHost(string $url): ?string
	{
		if ($url === '')
		{
			return null;
		}

		$host = parse_url($url, PHP_URL_HOST);
		if (!is_string($host) || $host === '')
		{
			return null;
		}

		$host = preg_replace('/^www\./i', '', $host);
		if (!is_string($host) || $host === '')
		{
			return null;
		}

		// Drop the rightmost segment (TLD) for a compact IM label.
		// Multi-part TLDs (.co.uk) are intentionally not parsed.
		$lastDot = strrpos($host, '.');
		if ($lastDot === false)
		{
			return $host;
		}

		$trimmed = substr($host, 0, $lastDot);

		return $trimmed === '' ? null : $trimmed;
	}
}
