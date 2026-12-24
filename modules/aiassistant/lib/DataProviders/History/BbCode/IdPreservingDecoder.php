<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\DataProviders\History\BbCode;

/**
 * Carries the bb-codes of TagRegistry across \Bitrix\Im\Text::removeBbCodes(), which rewrites every
 * one of them into its body alone — the agent then reads a title where the sender wrote an id.
 *
 * Tags are lifted into opaque sentinels before the stripper runs and put back after it. A signed tag
 * comes back carrying the signature of its record: the body is authored by the sender and can claim
 * any identity. Every other tag comes back exactly as it was written.
 *
 * One instance serves one context (one history build): the resolver behind it holds the decisions
 * and the budget that bounds how many of them a single agent run pays for.
 */
class IdPreservingDecoder
{
	/** Private Use Area: valid UTF-8 (an invalid byte would break removeBbCodes), no keyboard produces it. */
	private const SENTINEL_FIRST_CODEPOINT = 0xE000;
	private const SENTINEL_RANDOM_BYTES = 8;

	/**
	 * The ceiling on every walk that nesting can lengthen: collapsing a signed tag into itself,
	 * lifting a preserved tag written inside another, and defusing what neutralising an inner
	 * literal completes. Nesting runs at most two levels deep in real data; deeper input only makes
	 * each of those rescan the message once more per level.
	 */
	private const MAX_NESTING_PASSES = 8;

	private SignatureResolver $signatures;

	public function __construct(?SignatureResolver $signatures = null)
	{
		$this->signatures = $signatures ?? new SignatureResolver();
	}

	/**
	 * Resolve the signatures of a whole context in one batch, most relevant text first: left to
	 * lift() alone, every message that introduces a new id would cost a query.
	 *
	 * @param string[] $texts Raw message bodies.
	 */
	public function warmUp(array $texts): void
	{
		$budget = $this->signatures->remainingBudget();
		if ($budget <= 0)
		{
			return;
		}

		// The budget is shared by every source, so the cut runs over the texts in the order they were
		// given, and inside a text over the tags in the order they were written. Spending it source by
		// source instead lets the people of one message outrank the chat it names.
		$ids = [];
		$seen = [];
		foreach ($texts as $text)
		{
			foreach (self::signedIdsInOrder(self::dropDiscarded($text)) as [$source, $id])
			{
				// An id the resolver has already decided renders for free; spending a slot on it here
				// would push a new id out of the batch and into a query of its own.
				if (isset($seen[$source . ':' . $id]) || $this->signatures->isResolved($source, $id))
				{
					continue;
				}

				$seen[$source . ':' . $id] = true;
				$ids[$source][] = $id;
				if (--$budget === 0)
				{
					break 2;
				}
			}
		}

		foreach ($ids as $source => $perSource)
		{
			$this->signatures->resolveBatch($source, $perSource);
		}
	}

	/**
	 * Every id one text can put back, in the order the tags were written.
	 *
	 * @return array<int, array{0: string, 1: int}> Source and id, keyed by the offset of the id.
	 */
	private static function signedIdsInOrder(string $text): array
	{
		$matches = [];
		foreach (TagRegistry::SIGNED as $tag)
		{
			foreach (self::liftableMatches($text, $tag) as $offset => $match)
			{
				$matches[$offset] = [...$match, 'source' => $tag['source']];
			}
		}

		ksort($matches);

		// A signature replaces the whole body of its tag, so a tag written inside another one never
		// reaches the agent — whichever of the two the registry happens to list first.
		$found = [];
		$outerEnd = 0;
		foreach ($matches as $offset => $match)
		{
			if ($match['start'] < $outerEnd)
			{
				continue;
			}

			$outerEnd = $match['end'];
			$found[$offset] = [$match['source'], $match['id']];
		}

		return $found;
	}

	/**
	 * Replace every id-bearing tag with a sentinel the bb-code stripper leaves alone.
	 *
	 * A signed tag whose id resolves to nothing degrades to its plain body right here, so the message
	 * keeps its text instead of being dropped.
	 *
	 * @param int $authorId Whoever wrote the message: a chat signature is disclosed only for an id
	 *                      its author could read too.
	 * @return array{text: string, tags: array<string, string>} Sentinel => tag, to feed restore().
	 */
	public function lift(string $text, int $authorId = 0): array
	{
		$untouched = ['text' => $text, 'tags' => []];

		if (!TagRegistry::mayCarryTag($text))
		{
			return $untouched;
		}

		$marker = self::generateMarker();
		// A text already carrying the marker could smuggle a tag of its own through restore().
		if (str_contains($text, $marker))
		{
			return $untouched;
		}

		$tags = [];
		$lifted = self::dropDiscarded($text);

		// The warm-up refuses to pay for an id whose tag sits inside a body a signature replaces, so
		// lift() must refuse too: history is warmed and converted page by page, and a slot spent here
		// is one the next page's chat mention no longer has. An outer id without a signature leaves
		// its body behind, though, so the set is recomputed until the text stops changing — only then
		// is a tag that the degraded outer one exposed genuinely outermost.
		$signedPasses = 0;
		do
		{
			$beforePass = $lifted;
			$payable = [];
			foreach (self::signedIdsInOrder($lifted) as [$source, $id])
			{
				$payable[$source][] = $id;
			}

			// Signed first: a tag lifted here may sit inside a preserved one, and store() can only fold
			// an inner sentinel into an outer value that is lifted after it.
			foreach (TagRegistry::SIGNED as $tag)
			{
				$lifted = $this->liftSigned($lifted, $tag, $marker, $tags, $payable[$tag['source']] ?? [], $authorId);
			}
		}
		while ($lifted !== $beforePass && ++$signedPasses < self::MAX_NESTING_PASSES);

		// A tag of the same kind nested in another — "[CALL=a]x[CALL=b]y[/CALL]z[/CALL]" — matches
		// from the inner opener, so the outer one is only reachable once the inner is a sentinel.
		$passes = 0;
		do
		{
			$previous = $lifted;
			$lifted = self::liftPreservedTags($lifted, $marker, $tags, 0);
		}
		while ($lifted !== $previous && ++$passes < self::MAX_NESTING_PASSES);

		return ['text' => $lifted, 'tags' => $tags];
	}

	/**
	 * @param array<string, string> $tags Sentinel => tag map produced by lift().
	 */
	public function restore(string $text, array $tags): string
	{
		$defused = self::defuseResidualTags($text);

		// strtr() replaces in a single left-to-right pass and never re-scans what it inserted; store()
		// has already folded every nested sentinel, so one pass puts the whole map back.
		return $tags === [] ? $defused : strtr($defused, $tags);
	}

	/** Quotes preserve URL targets without resolving or restoring addressed mentions. */
	public function liftUrls(string $text): array
	{
		$marker = self::generateMarker();
		if (str_contains($text, $marker))
		{
			return ['text' => $text, 'tags' => []];
		}
		$tags = [];
		$text = self::dropDiscarded($text);
		foreach (TagRegistry::PRESERVED as $tag)
		{
			if ($tag['probe'] === '[url')
			{
				// Do not recursively preserve other addressed tags inside a link label.
				$text = self::liftPreserved($text, $tag, $marker, $tags, self::MAX_NESTING_PASSES);
			}
		}

		return ['text' => $text, 'tags' => $tags];
	}

	/**
	 * With the id declared a trusted address in the agent prompt, a malformed tag the stripper could
	 * not handle — "[USER=1]админ" without a closer — would name a target without passing a single
	 * check. Every text reaching the agent must pass here, so a valid tag can only come from the
	 * decoder's own map. A failed match must fail closed, hence the blanket bracket replacement.
	 */
	public static function defuseResidualTags(string $text): string
	{
		// Neutralising an inner literal can complete an outer one — "[CHAT=1[USER=2]]" — so the pass
		// repeats until nothing moves. Each pass strictly removes ASCII brackets, so it converges;
		// input still unsettled at the ceiling loses its brackets whole.
		for ($pass = 0; $pass < self::MAX_NESTING_PASSES; $pass++)
		{
			$defused = preg_replace_callback(
				TagRegistry::RESIDUAL_PATTERN,
				static fn (array $matches): string => strtr($matches[0], TagRegistry::NEUTRALISED_BRACKETS),
				$text,
			);

			if ($defused === null)
			{
				return strtr($text, TagRegistry::NEUTRALISED_BRACKETS);
			}

			if ($defused === $text)
			{
				return $text;
			}

			$text = $defused;
		}

		return strtr($text, TagRegistry::NEUTRALISED_BRACKETS);
	}

	/** Keys are rendered next to their values, so they are defused too. */
	public static function defuseResidualTagsDeep(array $data): array
	{
		$defused = [];
		foreach ($data as $key => $value)
		{
			if (is_string($key))
			{
				$key = self::defuseResidualTags($key);
			}

			if (is_array($value))
			{
				$defused[$key] = self::defuseResidualTagsDeep($value);
			}
			else
			{
				$defused[$key] = is_string($value) ? self::defuseResidualTags($value) : $value;
			}
		}

		return $defused;
	}

	/**
	 * @param array<string, string> $tag A TagRegistry::SIGNED row.
	 * @param array<string, string> $lifted Sentinel => tag, appended to.
	 */
	private function liftSigned(
		string $text,
		array $tag,
		string $marker,
		array &$lifted,
		array $payableIds,
		int $authorId,
	): string
	{
		if (self::liftableMatches($text, $tag) === [])
		{
			return $text;
		}

		if ($payableIds !== [])
		{
			$this->signatures->resolveBatch($tag['source'], $payableIds);
		}

		$payable = array_flip($payableIds);

		$result = $text;
		$passes = 0;

		do
		{
			if (++$passes > self::MAX_NESTING_PASSES)
			{
				return $text;
			}

			$previous = $result;
			$replaced = preg_replace_callback(
				$tag['pattern'],
				function (array $matches) use ($tag, $marker, $payable, $authorId, &$lifted): string {
					$id = (int)$matches[1];
					// An id outside the payable set sits inside a body a signature is about to replace,
					// so asking for it would spend a slot on text the agent never sees. Leave the tag
					// untouched rather than flatten it: if the outer signature turns out to be missing,
					// the next pass finds this tag outermost and pays for it after all, and whatever is
					// still unpaid when lift() ends reaches the stripper, which collapses it anyway.
					if (!isset($payable[$id]))
					{
						return $matches[0];
					}

					$signature = $this->signatures->resolve($tag['source'], $id, $authorId);
					if ($signature === null)
					{
						// An empty body is the short form the stripper renders as the target's full
						// name, past any viewer check — so it is left to the stripper only when that
						// name is nobody's secret, and erased otherwise.
						if ($matches[2] === '')
						{
							return $this->signatures->rendersLegacyName($tag['source'], $id) ? $matches[0] : '';
						}

						return $matches[2];
					}

					return self::store($lifted, $marker, sprintf($tag['template'], $id, $signature));
				},
				$result,
			);

			if ($replaced === null)
			{
				return $text;
			}

			$result = $replaced;
		}
		while ($result !== $previous);

		return $result;
	}

	/**
	 * @param array<string, string> $lifted Sentinel => tag, appended to.
	 */
	private static function liftPreservedTags(string $text, string $marker, array &$lifted, int $depth): string
	{
		foreach (TagRegistry::PRESERVED as $tag)
		{
			$text = self::liftPreserved($text, $tag, $marker, $lifted, $depth);
		}

		return $text;
	}

	/**
	 * @param array<string, string> $tag A TagRegistry::PRESERVED row.
	 * @param array<string, string> $lifted Sentinel => tag, appended to.
	 */
	private static function liftPreserved(string $text, array $tag, string $marker, array &$lifted, int $depth): string
	{
		if (stripos($text, $tag['probe']) === false)
		{
			return $text;
		}

		// A closure, not an arrow function: the latter would capture the map by value and drop every
		// sentinel it stored.
		return preg_replace_callback(
			$tag['pattern'],
			static function (array $matches) use ($marker, &$lifted, $depth): string {
				// A self-closing tag carries no body of its own.
				if (!isset($matches[3]))
				{
					return self::store($lifted, $marker, $matches[0]);
				}

				// A preserved tag written inside the body is lifted first, so which of the two the
				// registry happens to list first does not decide which of them survives.
				$body = $depth < self::MAX_NESTING_PASSES
					? self::liftPreservedTags($matches[2], $marker, $lifted, $depth + 1)
					: $matches[2];

				// The tag's own literals are kept, its body is not: a tag nobody checked would
				// otherwise ride into the agent inside a preserved one, past the stripper and past
				// the defusing. Sentinels are outside the bracket alphabet, so they survive this.
				return self::store($lifted, $marker, $matches[1] . self::defuseResidualTags($body) . $matches[3]);
			},
			$text,
		) ?? $text;
	}

	/**
	 * A tag lifted later can enclose one lifted before it — "[url=…][USER=7]Имя[/USER][/url]" —
	 * and restore() never re-scans what it inserted. Folding the inner sentinels in on the way in
	 * keeps every stored value final.
	 *
	 * @param array<string, string> $lifted
	 */
	private static function store(array &$lifted, string $marker, string $value): string
	{
		$sentinel = $marker . count($lifted) . $marker;
		// Only a value that carries the marker can hold a sentinel, and folding the whole map into
		// every value costs O(tags^2) on a message packed with them.
		$lifted[$sentinel] = str_contains($value, $marker) ? strtr($value, $lifted) : $value;

		return $sentinel;
	}

	/** Mirrors the stripper's first rule so a tag hidden in struck-through text costs nothing. */
	private static function dropDiscarded(string $text): string
	{
		return preg_replace(TagRegistry::DISCARDED_PATTERN, '', $text) ?? $text;
	}

	/**
	 * The pairs lift() can actually put back: only well-formed ones, and none at all from a text it
	 * refuses whole. A warm-up reading more than that spends the budget on decisions nobody uses.
	 *
	 * Nested tags of one id collapse to that same id, so one pass over the innermost pairs is enough.
	 *
	 * @param array<string, string> $tag A TagRegistry::SIGNED row.
	 * @return array<int, array{id: int, start: int, end: int}> Keyed by the offset of the id.
	 */
	private static function liftableMatches(string $text, array $tag): array
	{
		if (stripos($text, $tag['probe']) === false || self::refusesLifting($text, $tag['boundary']))
		{
			return [];
		}

		if (!preg_match_all($tag['pattern'], $text, $matches, PREG_OFFSET_CAPTURE))
		{
			return [];
		}

		$found = [];
		foreach ($matches[1] as $index => [$id, $offset])
		{
			// Id 0 belongs to no record: the resolver refuses it, so it is not liftable either and
			// must not cost a slot of the warm-up budget.
			if ((int)$id <= 0)
			{
				continue;
			}

			[$pair, $start] = $matches[0][$index];
			$found[$offset] = ['id' => (int)$id, 'start' => $start, 'end' => $start + strlen($pair)];
		}

		return $found;
	}

	/**
	 * True when this tag is handed back untouched, so that a warm-up pays for nothing it will put
	 * back. Input that could not be parsed counts as refused.
	 *
	 * A tag opening inside a tag of another id: the chat client pairs an opening tag with the nearest
	 * closer, this decoder with the innermost one, so the two sides would name different targets.
	 * Nesting past the pass limit: the collapsing loop gives up and returns the text as it came.
	 */
	private static function refusesLifting(string $text, string $boundaryPattern): bool
	{
		if (preg_match_all($boundaryPattern, $text, $matches) === false)
		{
			return true;
		}

		$open = [];
		$depth = 0;
		foreach ($matches[1] as $id)
		{
			if ($id === '')
			{
				array_pop($open);

				continue;
			}

			if ($open !== [] && strcasecmp(end($open), $id) !== 0)
			{
				return true;
			}

			$open[] = $id;
			$depth = max($depth, count($open));
		}

		// A depth of d costs d collapsing passes plus the one proving nothing is left to collapse.
		return $depth + 1 > self::MAX_NESTING_PASSES;
	}

	private static function generateMarker(): string
	{
		$marker = '';
		foreach (unpack('C*', random_bytes(self::SENTINEL_RANDOM_BYTES)) as $byte)
		{
			$marker .= mb_chr(self::SENTINEL_FIRST_CODEPOINT + $byte, 'UTF-8');
		}

		return $marker;
	}
}
