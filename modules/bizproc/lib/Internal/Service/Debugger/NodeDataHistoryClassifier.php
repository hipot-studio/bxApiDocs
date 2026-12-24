<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Debugger;

use Bitrix\Bizproc\Internal\Entity\Debugger\DebugSession;
use Bitrix\Bizproc\Internal\Exception\Debugger\PersistenceException;
use Bitrix\Bizproc\Internal\Model\Debugger\DebugSessionTable;
use Bitrix\Bizproc\Internal\Model\Debugger\DebugTraceTable;
use Bitrix\Main\Application;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Web\Json;

final class NodeDataHistoryClassifier
{
	private const NODE_DATA_KEYS = [
		'values', 'issues', 'source', 'collect_failed', 'unobserved', 'unobserved_truncated', 'variable', 'value',
	];
	private const BATCH_SIZE = 100;
	private const CACHE_TTL = 3600;
	private static array $classifications = [];
	private static int $revisionReads = 0;

	public function hasUnprovenNodeData(DebugSession $session): bool
	{
		foreach ($session->getTraces() as $trace)
		{
			if (self::hasNodeData($trace->getData() ?? []))
			{
				return true;
			}
		}
		$id = $session->getId();
		if ($id === null)
		{
			return false;
		}
		$revision = self::readRevision($id);
		if ($revision === null)
		{
			return true;
		}
		$memo = self::$classifications[$id] ?? null;
		if (($memo['revision'] ?? null) === $revision)
		{
			return $memo['hasNodeData'];
		}

		$cache = Cache::createInstance();
		$key = 'v1-' . $id . '-' . hash('sha256', $revision);
		$directory = '/bizproc/node-data-history/' . substr(hash('sha256', (string)$id), 0, 2) . '/' . $id;
		if ($cache->initCache(self::CACHE_TTL, $key, $directory))
		{
			$cached = $cache->getVars();
			if (is_array($cached) && is_bool($cached['hasNodeData'] ?? null))
			{
				self::remember($id, $revision, $cached['hasNodeData']);

				return $cached['hasNodeData'];
			}
		}

		$hasNodeData = $this->classifyStoredRows($id);
		if (self::readRevision($id) !== $revision)
		{
			return true;
		}
		self::remember($id, $revision, $hasNodeData);
		if ($cache->startDataCache(self::CACHE_TTL, $key, $directory))
		{
			$cache->endDataCache(['hasNodeData' => $hasNodeData]);
		}

		return $hasNodeData;
	}

	private static function remember(int $id, string $revision, bool $hasNodeData): void
	{
		if (count(self::$classifications) >= 128 && !isset(self::$classifications[$id]))
		{
			unset(self::$classifications[array_key_first(self::$classifications)]);
		}
		self::$classifications[$id] = ['revision' => $revision, 'hasNodeData' => $hasNodeData];
	}

	/**
	 * @internal How many times a revision has been read in this hit: a writer of the traces compares the counts
	 * taken around its change to tell whether anything could have classified the history the change left half done.
	 */
	public static function countRevisionReads(): int
	{
		return self::$revisionReads;
	}

	private static function readRevision(int $sessionId): ?string
	{
		self::$revisionReads++;
		$row = DebugSessionTable::query()->setSelect(['METADATA'])->where('ID', $sessionId)->fetch();
		if (!$row)
		{
			return null;
		}
		$raw = (string)($row['METADATA'] ?? '');
		$metadata = $raw === '' ? [] : Json::decode($raw);
		$revision = is_array($metadata) ? ($metadata[DebugSession::NODE_TRACE_REVISION_METADATA_KEY] ?? null) : null;

		return is_string($revision) && preg_match('/^[a-f0-9]{32}$/D', $revision) === 1
			? $revision
			: 'legacy-' . hash('sha256', $raw);
	}

	private function classifyStoredRows(int $sessionId): bool
	{
		$last = DebugTraceTable::query()
			->setSelect(['ID'])->where('DEBUG_SESSION_ID', $sessionId)
			->setOrder(['ID' => 'DESC'])->setLimit(1)->fetch()
		;
		$lastId = (int)($last['ID'] ?? 0);
		$afterId = 0;
		while ($afterId < $lastId)
		{
			$rows = DebugTraceTable::query()
				->setSelect(['ID', 'DATA'])->where('DEBUG_SESSION_ID', $sessionId)
				->where('ID', '>', $afterId)->where('ID', '<=', $lastId)
				->setOrder(['ID' => 'ASC'])->setLimit(self::BATCH_SIZE)->exec()
			;
			$previousId = $afterId;
			while ($row = $rows->fetch())
			{
				$afterId = (int)$row['ID'];
				$data = ($row['DATA'] ?? '') === '' ? [] : Json::decode($row['DATA']);
				if ($data !== null && (!is_array($data) || self::hasNodeData($data)))
				{
					return true;
				}
			}
			if ($afterId === $previousId)
			{
				break;
			}
		}

		return false;
	}

	private static function hasNodeData(array $data): bool
	{
		return array_intersect_key($data, array_flip(self::NODE_DATA_KEYS)) !== [];
	}

	/** @internal The caller holds the transaction that changes the traces. */
	public static function invalidateSessions(array $sessionIds): void
	{
		$sessionIds = array_values(array_unique(array_filter(array_map('intval', $sessionIds))));
		sort($sessionIds);
		foreach (array_chunk($sessionIds, self::BATCH_SIZE) as $chunk)
		{
			$rows = DebugSessionTable::query()->setSelect(['ID', 'METADATA'])->whereIn('ID', $chunk)->exec();
			while ($row = $rows->fetch())
			{
				$id = (int)$row['ID'];
				$raw = $row['METADATA'];
				$metadata = ($raw ?? '') === '' ? [] : Json::decode($raw);
				if (!is_array($metadata))
				{
					throw PersistenceException::saveError();
				}
				$revision = bin2hex(random_bytes(16));
				$metadata[DebugSession::NODE_TRACE_REVISION_METADATA_KEY] = $revision;
				$next = Json::encode($metadata);
				$comparison = $raw === null
					? '?# IS NULL'
					: (Application::getConnection()->getType() === 'mysql' ? 'BINARY ?# = BINARY ?' : '?# = ?');
				$args = $raw === null ? ['METADATA'] : ['METADATA', $raw];
				$expression = new SqlExpression(
					'CASE WHEN ' . $comparison . ' THEN ? ELSE ?# END',
					...array_merge($args, [$next, 'METADATA']),
				);
				$result = DebugSessionTable::update($id, ['METADATA' => $expression]);
				if (!$result->isSuccess() || self::readRevision($id) !== $revision)
				{
					throw PersistenceException::saveError();
				}
			}
		}
	}
}
