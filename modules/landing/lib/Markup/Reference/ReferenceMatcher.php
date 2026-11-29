<?php

namespace Bitrix\Landing\Markup\Reference;

/**
 * Reference matcher of a markup package: the single place that knows in which forms a package
 * path and an image token may appear in the text of the package.
 *
 * Textual by design: the same forms work in html attributes, srcset candidates, css url() (also with the quotes
 * written as entities inside an attribute) and js strings. The intake substitutes exactly what this matcher
 * finds, so a path built at runtime is neither substituted nor recognized as a reference - such a file is
 * an orphan for the validation.
 */
class ReferenceMatcher
{
	public const TOKEN_SCHEME = 'bx-asset://';

	private const TOKEN_PATTERN = '#bx-asset://([a-z0-9][a-z0-9_-]{0,63})#';

	private const SRCSET_CANDIDATE_BOUNDS = [
		['"', ' '],
		['"', ','],
		["'", ' '],
		["'", ','],
		[',', ' '],
		[',', ','],
		[',', '"'],
		[',', "'"],
		[', ', ' '],
		[', ', ','],
		[', ', '"'],
		[', ', "'"],
	];

	// quotes of a css url in an attribute value: the SDK and the browser write `&quot;` in double quotes,
	// the SDK writes `&#39;` in single ones; the rest are the other spellings of the same quotes
	private const CSS_URL_ENTITY_QUOTES = ['&quot;', '&#34;', '&#x22;', '&#39;', '&#039;', '&apos;', '&#x27;'];

	/**
	 * Substitutes image tokens and package paths with real urls. A token is matched whole,
	 * so a listed token never touches a longer one it is a prefix of.
	 * @param array<string, string> $urlByPath
	 * @param array<string, string> $urlByToken
	 */
	public function replace(string $text, array $urlByPath, array $urlByToken): string
	{
		$text = $this->replaceTokens($text, $urlByToken);

		foreach ($this->sortByLengthDesc(array_keys($urlByPath)) as $path)
		{
			// every form carries the path; the forms go pass by pass: neighbour srcset candidates share a comma
			if (!str_contains($text, $path))
			{
				continue;
			}
			$text = str_replace(
				$this->pathForms($path),
				$this->urlForms($urlByPath[$path]),
				$text
			);
		}

		return $text;
	}

	/**
	 * Substitutes the listed image tokens only; a token is matched whole, so a listed token
	 * never touches a longer one it is a prefix of.
	 * @param array<string, string> $replacementByToken Replacement by token without the scheme.
	 */
	public function replaceTokens(string $text, array $replacementByToken): string
	{
		if (!$replacementByToken)
		{
			return $text;
		}

		return preg_replace_callback(
			self::TOKEN_PATTERN,
			static fn(array $match): string => $replacementByToken[$match[1]] ?? $match[0],
			$text
		) ?? $text;
	}

	/**
	 * @param iterable<string> $texts
	 */
	public function isPathReferenced(string $path, iterable $texts): bool
	{
		$forms = $this->pathForms($path);
		foreach ($texts as $text)
		{
			if (!str_contains($text, $path))
			{
				continue;
			}
			foreach ($forms as $form)
			{
				if (str_contains($text, $form))
				{
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Image tokens used by the texts, without the scheme, in order of appearance.
	 * @param iterable<string> $texts
	 * @return array<int, string>
	 */
	public function collectTokens(iterable $texts): array
	{
		$tokens = [];
		foreach ($texts as $text)
		{
			if (preg_match_all(self::TOKEN_PATTERN, $text, $matches))
			{
				foreach ($matches[1] as $token)
				{
					$tokens[$token] = true;
				}
			}
		}

		return array_keys($tokens);
	}

	/**
	 * @param array<int, string> $keys
	 * @return array<int, string>
	 */
	private function sortByLengthDesc(array $keys): array
	{
		usort($keys, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

		return $keys;
	}

	/**
	 * A path is written as it is or with `./` before it.
	 * @return array<int, string>
	 */
	private function pathForms(string $path): array
	{
		return [...$this->referenceForms($path), ...$this->referenceForms('./' . $path)];
	}

	/**
	 * Replacements of pathForms(), form by form: both spellings of a path give the same url.
	 * @return array<int, string>
	 */
	private function urlForms(string $url): array
	{
		$forms = $this->referenceForms($url);

		return [...$forms, ...$forms];
	}

	/**
	 * The forms a reference takes in a text: quoted, in a css url(), as a candidate of srcset and in a css url()
	 * quoted by entities.
	 * @return array<int, string>
	 */
	private function referenceForms(string $value): array
	{
		return [
			'"' . $value . '"',
			"'" . $value . "'",
			'(' . $value . ')',
			...$this->srcsetCandidateForms($value),
			...$this->cssUrlEntityQuotedForms($value),
		];
	}

	/**
	 * A candidate of srcset (data-srcset): at the start of the value or after a comma,
	 * followed by a descriptor, the next candidate or the end of the value.
	 * @return array<int, string>
	 */
	private function srcsetCandidateForms(string $value): array
	{
		$forms = [];
		foreach (self::SRCSET_CANDIDATE_BOUNDS as [$opening, $closing])
		{
			$forms[] = $opening . $value . $closing;
		}

		return $forms;
	}

	/**
	 * A css url quoted by entities inside an attribute value, such as `style="background:url(&quot;p&quot;)"`;
	 * the entities of a form are kept by its replacement.
	 * @return array<int, string>
	 */
	private function cssUrlEntityQuotedForms(string $value): array
	{
		$forms = [];
		foreach (self::CSS_URL_ENTITY_QUOTES as $quote)
		{
			$forms[] = 'url(' . $quote . $value . $quote . ')';
		}

		return $forms;
	}
}
