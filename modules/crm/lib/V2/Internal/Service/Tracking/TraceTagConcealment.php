<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Tracking;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Tracking\Internals\TraceEntityTable;
use Bitrix\Crm\V2\Internal\Entity\Tracking\Trace;
use Bitrix\Crm\V2\Internal\Entity\Tracking\TracePage;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment;
use Bitrix\Crm\V2\Public\Entity\Item\Utm;

/**
 * The UTM tags of a trace without the ones closed to the reader: the tags of a trace are the values of the
 * fields `UTM_*` of the items it brought, so a tag goes when its field is closed to the reader in an item the
 * trace is read through. Nothing is read for an administrator, with the switch off and on a portal that
 * configured nothing.
 *
 * @internal
 */
final class TraceTagConcealment
{
	/** The field of an item each tag of a trace is a copy of. */
	private const FIELD_OF_TAG = [
		'source' => 'UTM_SOURCE',
		'medium' => 'UTM_MEDIUM',
		'campaign' => 'UTM_CAMPAIGN',
		'content' => 'UTM_CONTENT',
		'term' => 'UTM_TERM',
	];

	/** The parameter of the query of an address a tag is read from: `utm_` and the tag. */
	private const TAG_PARAMETER_PREFIX = 'utm_';

	/**
	 * The traces of one item, cut by the pipeline of the item.
	 *
	 * @param Trace[] $traces
	 * @return Trace[]
	 */
	public function withoutClosedTagsOfItem(array $traces, int $entityTypeId, int $entityId, int $readerId): array
	{
		if (!self::carriesTags($traces) || !(new LegacyHistoryGuard())->mayCloseAnythingTo($readerId))
		{
			return $traces;
		}

		$factory = Container::getInstance()->getFactory($entityTypeId);
		$categoryId = $factory?->isCategoriesSupported() ? $factory->getItemCategoryId($entityId) : null;
		$closedTags = $this->closedTags([[$entityTypeId, $categoryId]], $readerId);

		return array_map(fn (Trace $trace): Trace => self::withoutTags($trace, $closedTags), $traces);
	}

	/**
	 * A trace read by itself is cut by every entity type of the items it is bound to, by the union over the
	 * pipelines of each: the item it is read through is not named.
	 */
	public function withoutClosedTagsOfTrace(Trace $trace, int $readerId): Trace
	{
		if (
			$trace->id === null
			|| !self::carriesTags([$trace])
			|| !(new LegacyHistoryGuard())->mayCloseAnythingTo($readerId)
		)
		{
			return $trace;
		}

		$rows = TraceEntityTable::query()
			->setSelect(['ENTITY_TYPE_ID'])
			->where('TRACE_ID', $trace->id)
			->setGroup(['ENTITY_TYPE_ID'])
			->fetchAll()
		;
		$owners = array_map(static fn (array $row): array => [(int)$row['ENTITY_TYPE_ID'], null], $rows);

		return self::withoutTags($trace, $this->closedTags($owners, $readerId));
	}

	/**
	 * @param list<array{0: int, 1: int|null}> $owners the entity type and the pipeline of every item
	 * @return array<string, true> the tags closed to the reader
	 */
	private function closedTags(array $owners, int $readerId): array
	{
		$concealment = new LegacyRowConcealment();
		$closedTags = [];
		foreach ($owners as [$entityTypeId, $categoryId])
		{
			$closedKeys = $concealment->closedRowKeys($entityTypeId, $categoryId, $readerId);
			foreach (self::FIELD_OF_TAG as $tag => $fieldName)
			{
				if (isset($closedKeys[$fieldName]))
				{
					$closedTags[$tag] = true;
				}
			}
		}

		return $closedTags;
	}

	/**
	 * Whether a trace tells a tag: by its tags, or by the address of a page - the tracker of the site keeps the
	 * address whole, with the query the tags were read from.
	 *
	 * @param Trace[] $traces
	 */
	private static function carriesTags(array $traces): bool
	{
		foreach ($traces as $trace)
		{
			if ($trace->utm !== null)
			{
				return true;
			}

			foreach ($trace->pages as $page)
			{
				if (stripos($page->url, self::TAG_PARAMETER_PREFIX) !== false)
				{
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The address of a page without the parameters that carry a closed tag (`utm_source` and so on): the ones of its
	 * query and the ones of its fragment (`#utm_source=…`, `#/path?utm_source=…` - the pages that route by it); the
	 * rest of the address stays as it is.
	 *
	 * @param array<string, true> $closedTags
	 */
	private static function withoutTagsInAddress(string $url, array $closedTags): string
	{
		$fragmentAt = strpos($url, '#');
		$address = $fragmentAt === false ? $url : substr($url, 0, $fragmentAt);
		$address = self::withoutTagsInQuery($address, $closedTags);
		if ($fragmentAt === false)
		{
			return $address;
		}

		$fragment = substr($url, $fragmentAt + 1);
		// A fragment of a page that routes by it may start with a mark of its own: `#!utm_source=…`.
		$mark = str_starts_with($fragment, '!') ? '!' : '';
		$fragment = substr($fragment, strlen($mark));
		$fragment = str_contains($fragment, '?')
			? self::withoutTagsInQuery($fragment, $closedTags)
			// A fragment of pairs alone: read as a query, given back without the mark.
			: ltrim(self::withoutTagsInQuery('?' . $fragment, $closedTags), '?')
		;

		return $address . '#' . $mark . $fragment;
	}

	/**
	 * A part of an address without the pairs of its query that carry a closed tag. The pairs are parted by `&`, by
	 * `;` and by `&amp;` (a link escaped twice keeps it in the address); the ones kept keep their separators. A closed
	 * pair goes with the pieces after it up to the next `&`: the tracker keeps them as the value of the tag.
	 *
	 * @param array<string, true> $closedTags
	 */
	private static function withoutTagsInQuery(string $part, array $closedTags): string
	{
		$queryAt = strpos($part, '?');
		if ($queryAt === false)
		{
			return $part;
		}

		$pieces = preg_split('/(&amp;|&|;)/i', substr($part, $queryAt + 1), -1, PREG_SPLIT_DELIM_CAPTURE);
		$query = '';
		$separator = '';
		$isValueOfClosedTag = false;
		foreach (is_array($pieces) ? $pieces : [] as $index => $piece)
		{
			if ($index % 2 === 1)
			{
				$separator = $piece;

				continue;
			}

			// The tracker reads a tag up to `&`: what follows a closed one after `;` is its value too.
			if ($isValueOfClosedTag && $separator === ';')
			{
				continue;
			}

			$name = mb_strtolower(urldecode(explode('=', $piece, 2)[0]));
			$isValueOfClosedTag = str_starts_with($name, self::TAG_PARAMETER_PREFIX)
				&& isset($closedTags[substr($name, strlen(self::TAG_PARAMETER_PREFIX))])
			;
			if (!$isValueOfClosedTag)
			{
				$query .= ($query === '' ? '' : $separator) . $piece;
			}
		}

		return substr($part, 0, $queryAt) . ($query === '' ? '' : '?' . $query);
	}

	/**
	 * @param array<string, true> $closedTags
	 */
	private static function withoutTags(Trace $trace, array $closedTags): Trace
	{
		if ($closedTags === [])
		{
			return $trace;
		}

		$pages = array_map(
			static fn (TracePage $page): TracePage => new TracePage(
				self::withoutTagsInAddress($page->url, $closedTags),
				$page->title,
				$page->time,
			),
			$trace->pages,
		);
		if ($trace->utm === null)
		{
			return new Trace(
				$trace->id,
				$trace->sourceId,
				$trace->createdTime,
				$trace->isMobile,
				$pages,
				$trace->channels,
				null,
			);
		}

		$values = [
			'source' => $trace->utm->getSource(),
			'medium' => $trace->utm->getMedium(),
			'campaign' => $trace->utm->getCampaign(),
			'content' => $trace->utm->getContent(),
			'term' => $trace->utm->getTerm(),
		];
		$values = array_diff_key($values, $closedTags);
		$values = array_filter($values, static fn (?string $value): bool => $value !== null && $value !== '');

		// A trace left without tags answers null, the way a trace without tags does.
		$utm = $values === [] ? null : (new Utm())
			->setSource($values['source'] ?? null)
			->setMedium($values['medium'] ?? null)
			->setCampaign($values['campaign'] ?? null)
			->setContent($values['content'] ?? null)
			->setTerm($values['term'] ?? null)
		;

		return new Trace(
			$trace->id,
			$trace->sourceId,
			$trace->createdTime,
			$trace->isMobile,
			$pages,
			$trace->channels,
			$utm,
		);
	}
}
