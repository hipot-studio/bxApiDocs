<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Analytics;

use Bitrix\Main\Web\Uri;

/**
 * A link into an editor of templates that names where the editor is opened from.
 */
final class EditorLink
{
	public const PATH = '/bizprocdesigner/editor/';
	public const PARAM = 'from';

	private const PLACEHOLDER_PATTERN = '/#[A-Za-z0-9_]+#/';

	/**
	 * Returns a link into the new editor: the entry point goes first and a from among the params does not
	 * override it, the params follow it encoded.
	 *
	 * @param EntryPoint $from
	 * @param array<string, string|int> $params
	 * @return string
	 */
	public static function url(EntryPoint $from, array $params = []): string
	{
		$uri = new Uri(self::PATH);
		$uri->addParams([self::PARAM => $from->value] + $params);

		return $uri->getUri();
	}

	/**
	 * Returns an address of an editor with the entry point appended as a string, so that a placeholder like #ID#
	 * survives for a later substitution. The entry point goes before the fragment, which a browser does not send.
	 * An address that already names its entry point before the fragment is returned as it is.
	 *
	 * @param string $url
	 * @param EntryPoint $from
	 * @return string
	 */
	public static function withEntryPoint(string $url, EntryPoint $from): string
	{
		$fragmentPosition = self::fragmentPosition($url);
		$address = $fragmentPosition === null ? $url : substr($url, 0, $fragmentPosition);
		$fragment = $fragmentPosition === null ? '' : substr($url, $fragmentPosition);

		if (
			str_contains($address, '?' . self::PARAM . '=')
			|| str_contains($address, '&' . self::PARAM . '=')
		)
		{
			return $url;
		}

		$separator = str_contains($address, '?') ? '&' : '?';

		return $address . $separator . self::PARAM . '=' . $from->value . $fragment;
	}

	/**
	 * Returns the position of the first # that opens the fragment rather than a placeholder like #ID#.
	 */
	private static function fragmentPosition(string $url): ?int
	{
		$masked = preg_replace_callback(
			self::PLACEHOLDER_PATTERN,
			static fn(array $match): string => str_repeat('_', strlen($match[0])),
			$url,
		);
		$position = strpos($masked ?? $url, '#');

		return $position === false ? null : $position;
	}
}
