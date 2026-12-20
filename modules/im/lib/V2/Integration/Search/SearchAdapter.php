<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\Search;

use Bitrix\Im\V2\Integration\Search\Query\MessageSearchQuery;
use Bitrix\Im\V2\Integration\Search\Result\RawWindow;
use Bitrix\Im\V2\Integration\Search\Result\SnippetSegment;
use Bitrix\Im\V2\Logger;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;

/**
 * The only place in the module where CSearch is called.
 * Write methods answer true when the call went through, false when the module is missing
 * or the call threw: the throwable is logged here and never leaves the adapter.
 */
class SearchAdapter
{
	private const MODULE_ID = 'im';
	private const LOG_TAG = 'message-search-index';
	private const READ_LOG_TAG = 'message-search-facade';
	private const DEFAULT_MAX_BODY_SIZE = 100000;

	private ?\CSearch $nativeSnapshot = null;
	private ?array $nativeInputs = null;
	private bool $readActive = false;

	public function __construct(
		private readonly SnippetParser $snippetParser = new SnippetParser(),
	)
	{
	}

	/**
	 * @return bool Whether the entry of the message stands in the index after the call.
	 *
	 * The core answers the identifier of the row it wrote, and zero or false when it wrote none: an
	 * Add() that failed on a row nothing else has created is a refusal that throws nothing at all. It
	 * is read here and not dropped: a walk that carries its cursor past such a message leaves the
	 * index without an entry nothing ever comes back for.
	 */
	public function index(int $messageId, array $entry, bool $overwrite): bool
	{
		$entryId = false;

		$isCalled = $this->run(
			static function () use ($messageId, $entry, $overwrite, &$entryId): void {
				$entryId = self::indexInServerTime($messageId, $entry, $overwrite);
			},
		);

		if (!$isCalled)
		{
			return false;
		}

		if ((int)$entryId > 0)
		{
			return true;
		}

		(new Logger(self::LOG_TAG))->log(
			"the index wrote no entry of the message {$messageId} and threw nothing, the write is refused"
		);

		return false;
	}

	public function deleteByMessageIds(array $messageIds): bool
	{
		$itemIds = array_values(array_unique(array_filter(
			array_map('intval', $messageIds),
			static fn (int $messageId): bool => $messageId > 0,
		)));
		if ($itemIds === [])
		{
			return true;
		}

		return $this->deleteByFilter(['@ITEM_ID' => $itemIds]);
	}

	public function addPermission(string $code, array $filter): bool
	{
		if (trim($code) === '' || self::hasEmptyTargets($filter))
		{
			return true;
		}

		return $this->run(static fn () => \CSearch::AddPermission(self::MODULE_ID, $code, $filter));
	}

	public function deletePermission(string $code, array $filter): bool
	{
		if (trim($code) === '' || self::hasEmptyTargets($filter))
		{
			return true;
		}

		return $this->run(static fn () => \CSearch::DeletePermission(self::MODULE_ID, $code, $filter));
	}

	public function beginRead(): bool
	{
		if ($this->readActive)
		{
			return false;
		}

		$this->nativeSnapshot = null;
		$this->nativeInputs = null;
		$this->readActive = true;

		return true;
	}

	public function endRead(): void
	{
		$this->nativeSnapshot = null;
		$this->nativeInputs = null;
		$this->readActive = false;
	}

	/**
	 * Fully consumes one public window, including raw positions skipped by the formatter.
	 * Native windows navigate fresh clones of an unread snapshot scoped to one service call.
	 *
	 * @return RawWindow|null Null when the search path is unavailable or failed.
	 */
	public function searchMessages(MessageSearchQuery $query, string $siteId, int $offset, int $size): ?RawWindow
	{
		$oneShot = !$this->readActive;
		if ($oneShot && !$this->beginRead())
		{
			return null;
		}

		try
		{
			if (!Loader::includeModule('search'))
			{
				return null;
			}

			$native = in_array(Option::get('search', 'full_text_engine', ''), ['mysql', 'pgsql'], true);
			$inputs = [$query->query, $siteId, (int)(($GLOBALS['USER'] ?? null)?->GetID() ?? 0), $query->sort->value];
			if ($native && $this->nativeSnapshot !== null)
			{
				return $this->nativeInputs === $inputs ? $this->readNativeWindow($offset, $size) : null;
			}

			$search = new \CSearch();
			if (!$native)
			{
				$search->SetOffset($offset);
				$search->SetLimit($size);
			}
			$search->Search(
				[
					'QUERY' => $query->query,
					'SITE_ID' => $siteId,
					'MODULE_ID' => self::MODULE_ID,
				],
				$query->sort->toSearchSort(),
			);

			// a broken cluster answers with an empty result and a non-zero errorno instead of throwing,
			// so without this check it would look exactly like a successful empty output
			if ((int)$search->errorno > 0)
			{
				(new Logger(self::READ_LOG_TAG))->logArray([
					'type' => 'searchFailure',
					'errorno' => (int)$search->errorno,
					'error' => (string)$search->error,
				]);

				return null;
			}

			if ($native)
			{
				$this->nativeSnapshot = $search;
				$this->nativeInputs = $inputs;

				return $this->readNativeWindow($offset, $size);
			}

			$positions = (int)$search->SelectedRowsCount();
			$records = [];
			while ($row = $search->Fetch())
			{
				$records[] = $this->buildRecord($row);
			}

			return new RawWindow($records, $positions, $size);
		}
		catch (\Throwable $exception)
		{
			$this->logThrowable($exception);

			return null;
		}
		finally
		{
			if ($oneShot)
			{
				$this->endRead();
			}
		}
	}

	private function readNativeWindow(int $offset, int $size): ?RawWindow
	{
		$capacity = $size;
		while ($capacity > 1 && $offset % $capacity !== 0)
		{
			$capacity--;
		}
		if ($capacity <= 0)
		{
			return null;
		}

		$page = intdiv($offset, $capacity) + 1;
		$search = clone $this->nativeSnapshot;
		$search->NavShowAll = false;
		$search->NavStart($capacity, false, $page);
		$total = (int)$search->NavRecordCount;
		$positions = max(0, min($capacity, $total - $offset));
		if ($offset >= $total)
		{
			return new RawWindow([], 0, $capacity, true);
		}
		if ((int)$search->NavPageNomer !== $page)
		{
			return null;
		}

		$records = [];
		while ($row = $search->Fetch())
		{
			$records[] = $this->buildRecord($row);
		}

		return new RawWindow($records, $positions, $capacity, $positions < $capacity || $offset + $positions >= $total);
	}

	private function buildRecord(array $row): SearchRecord
	{
		return new SearchRecord(
			(int)($row['ITEM_ID'] ?? 0),
			(int)($row['USER_ID'] ?? 0),
			$this->buildSnippet($row),
		);
	}

	/**
	 * @return SnippetSegment[]
	 */
	private function buildSnippet(array $row): array
	{
		$bodyFormated = (string)($row['BODY_FORMATED'] ?? '');
		if ($bodyFormated !== '')
		{
			return $this->snippetParser->parse($bodyFormated);
		}

		$body = (string)($row['BODY'] ?? '');
		if (trim($body) === '')
		{
			return [];
		}

		// safety net: the core builds BODY_FORMATED on its own, and an empty card on the path is not allowed
		(new Logger(self::READ_LOG_TAG))->log(
			'BODY_FORMATED is missing while BODY is not empty, message ' . (int)($row['ITEM_ID'] ?? 0)
		);

		return [new SnippetSegment($this->cutBody($body), false)];
	}

	private function cutBody(string $body): string
	{
		$maxBodySize = (int)Option::get('search', 'max_body_size', self::DEFAULT_MAX_BODY_SIZE);

		return $maxBodySize > 0 ? mb_substr($body, 0, $maxBodySize) : $body;
	}

	/**
	 * The dates of an entry are server time whoever is authorized while it is written. Without this the
	 * two roads of the core disagree: a first write stores the DATE_CHANGE string as it is, while a
	 * rewrite goes through CDatabase::PrepareUpdate() and CharToDateFunction(), which reads the string
	 * as the local time of the current user and subtracts his offset.
	 *
	 * @return int|false Identifier of the row of the entry; zero or false when the core wrote none.
	 */
	private static function indexInServerTime(int $messageId, array $entry, bool $overwrite)
	{
		\CTimeZone::Disable();

		try
		{
			return \CSearch::Index(self::MODULE_ID, $messageId, $entry, $overwrite);
		}
		finally
		{
			\CTimeZone::Enable();
		}
	}

	public function deleteByFilter(array $filter): bool
	{
		if (self::hasEmptyTargets($filter))
		{
			return true;
		}

		return $this->run(static fn () => \CSearch::DeleteIndex(self::MODULE_ID, $filter));
	}

	private static function hasEmptyTargets(array $filter): bool
	{
		if ($filter === [])
		{
			return true;
		}

		foreach ($filter as $value)
		{
			if (is_array($value) && $value === [])
			{
				return true;
			}
		}

		return false;
	}

	private function run(callable $operation): bool
	{
		if (!Loader::includeModule('search'))
		{
			return false;
		}

		try
		{
			$operation();
		}
		catch (\Throwable $exception)
		{
			$this->logThrowable($exception);

			return false;
		}

		return true;
	}

	private function logThrowable(\Throwable $exception): void
	{
		(new Logger(self::LOG_TAG))->logThrowable($exception);
	}
}
