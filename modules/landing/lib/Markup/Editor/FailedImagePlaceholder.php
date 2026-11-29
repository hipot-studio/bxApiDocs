<?php

namespace Bitrix\Landing\Markup\Editor;

use Bitrix\Landing\Markup\Image\Placeholder;
use Bitrix\Landing\Markup\Reference\ReferenceMatcher;
use Bitrix\Landing\Markup\Validator;

/**
 * Static placeholder of a declared image without a file on the surface of the editor (ADR 3).
 *
 * The public surface shows a failed picture as an inline svg data uri, one for every token of the
 * aspect, so the token cannot be read back from it. The editor gets a static file of the portal with
 * the token in the query instead: the validator of the editor admits a root relative url, and the token
 * comes back from the saved page by restoreTokens(). The SDK makes root relative urls absolute and
 * escapes `&` in the attributes it sets, so the url is recognized with any `https?://host` prefix
 * and with the entity forms of `&` before the parameter; the host is not checked.
 */
final class FailedImagePlaceholder
{
	public const QUERY_PARAM = 'bx-asset';

	private const PATH_PREFIX = '/bitrix/images/landing/markup/placeholder-';
	private const EXTENSION = '.svg';
	private const ASPECTS = [Placeholder::ASPECT_LANDSCAPE, Placeholder::ASPECT_PORTRAIT, Placeholder::ASPECT_SQUARE];

	/**
	 * Root relative url of the placeholder of the aspect (resolveAspect) with the token in the query.
	 */
	public static function getUrl(string $token, string $aspect): string
	{
		return self::PATH_PREFIX . Placeholder::resolveAspect($aspect) . self::EXTENSION
			. '?' . self::QUERY_PARAM . '=' . $token;
	}

	/**
	 * Puts bx-asset://<token> back in place of every placeholder url: as issued, absolute or with
	 * the entity forms of `&`. A url of another file or with a token the validator would reject stays.
	 */
	public static function restoreTokens(string $html): string
	{
		if (!str_contains($html, self::QUERY_PARAM . '='))
		{
			return $html;
		}

		$pattern = '#(?:https?://[^/\s"\'()<>]+)?'
			. preg_quote(self::PATH_PREFIX, '#') . '(?:' . implode('|', self::ASPECTS) . ')'
			. preg_quote(self::EXTENSION, '#')
			. '\?(?:[^\s"\'()<>]*?&(?:amp;){0,2})?' . self::QUERY_PARAM . '=([^\s"\'()<>&]*)#';

		return preg_replace_callback(
			$pattern,
			static fn(array $match): string => preg_match(Validator::TOKEN_REGEX, $match[1])
				? ReferenceMatcher::TOKEN_SCHEME . $match[1]
				: $match[0],
			$html,
		) ?? $html;
	}
}
