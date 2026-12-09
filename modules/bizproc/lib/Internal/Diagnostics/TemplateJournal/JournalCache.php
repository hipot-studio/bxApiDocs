<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal;

use Bitrix\Main\Data\Cache;

/**
 * Samples of the template journal by their normalized filter.
 *
 * A key is only ever overwritten, never cleaned: cleaning a directory of the file cache writes to
 * b_cache_clean_path, and the page must not write to the database.
 *
 * A value of memcached is at most 1 MB by default, and a larger one is dropped without an error. A sample that
 * would not fit is therefore not written at all: its key holds only a mark that the sample was too large.
 */
final class JournalCache
{
	public const TTL = 600;
	public const MAX_BYTES = 1_000_000;

	private const OVERSIZED_MARK = 'oversized';

	public function __construct(
		private readonly int $maxBytes = self::MAX_BYTES,
	)
	{
	}

	public static function directory(int $templateId): string
	{
		return '/bizproc/template_journal/' . $templateId . '/';
	}

	public function get(JournalFilter $filter): ?JournalSample
	{
		$vars = $this->read($filter);

		return is_array($vars) && !isset($vars[self::OVERSIZED_MARK]) ? JournalSample::fromArray($vars) : null;
	}

	/**
	 * Whether the sample of the filter was read lately but was too large to be kept.
	 */
	public function isOversized(JournalFilter $filter): bool
	{
		$vars = $this->read($filter);

		return is_array($vars) && ($vars[self::OVERSIZED_MARK] ?? false) === true;
	}

	/**
	 * @return bool false - the sample is too large, only the mark of it is kept
	 */
	public function put(JournalFilter $filter, JournalSample $sample): bool
	{
		$vars = $sample->toArray();
		$fits = strlen(serialize($vars)) <= $this->maxBytes;

		$cache = Cache::createInstance();
		$cache->forceRewriting(true);

		if ($cache->startDataCache(self::TTL, $filter->cacheKey(), self::directory($filter->templateId)))
		{
			$cache->endDataCache($fits ? $vars : [self::OVERSIZED_MARK => true]);
		}

		return $fits;
	}

	private function read(JournalFilter $filter): mixed
	{
		$cache = Cache::createInstance();
		if (!$cache->initCache(self::TTL, $filter->cacheKey(), self::directory($filter->templateId)))
		{
			return null;
		}

		return $cache->getVars();
	}
}
