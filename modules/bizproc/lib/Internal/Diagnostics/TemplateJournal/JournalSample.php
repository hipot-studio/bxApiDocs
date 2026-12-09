<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal;

/**
 * Journal records of one template read within the sampling limits, together with what the reading covered.
 */
final class JournalSample
{
	public const NOTE_LIMIT = 2000;

	private const TUPLE_SIZE = 8;

	/**
	 * @param list<array{id:int, workflowId:string, type:int, modified:int, actionName:string, actionTitle:string, note:string, noteHash:string}> $records
	 *     newest first; a note is cut to NOTE_LIMIT, and noteHash is the hash of its whole text when it may have
	 *     been cut, '' otherwise
	 * @param int $processCount processes whose records were read in full
	 * @param bool $truncated whether the period was not read to its start or a process was read partially
	 * @param int|null $oldestStarted start timestamp of the oldest process counted in $processCount
	 * @param bool $cacheable false - the sample is too large for the cache, and every reload of the page reads
	 *     the journal again
	 */
	public function __construct(
		public readonly array $records,
		public readonly int $processCount,
		public readonly bool $truncated,
		public readonly ?int $oldestStarted,
		public readonly int $stateQueries,
		public readonly int $trackingQueries,
		public readonly bool $cacheable = true,
	)
	{
	}

	public static function empty(): self
	{
		return new self([], 0, false, null, 0, 0);
	}

	public function withoutCache(): self
	{
		return new self(
			$this->records,
			$this->processCount,
			$this->truncated,
			$this->oldestStarted,
			$this->stateQueries,
			$this->trackingQueries,
			false,
		);
	}

	/**
	 * The form the cache keeps: every text once in a dictionary, the records as tuples of numbers that refer to it.
	 * The texts of a journal repeat a lot, so the form stays small where a list of records would not.
	 */
	public function toArray(): array
	{
		$textIndexes = [];
		$tuples = [];
		foreach ($this->records as $record)
		{
			$tuples[] = [
				$record['id'],
				$record['type'],
				$record['modified'],
				$textIndexes[$record['workflowId']] ??= count($textIndexes),
				$textIndexes[$record['actionName']] ??= count($textIndexes),
				$textIndexes[$record['actionTitle']] ??= count($textIndexes),
				$textIndexes[$record['note']] ??= count($textIndexes),
				$textIndexes[$record['noteHash'] ?? ''] ??= count($textIndexes),
			];
		}

		return [
			'texts' => array_map('strval', array_keys($textIndexes)),
			'records' => json_encode($tuples, JSON_THROW_ON_ERROR),
			'processCount' => $this->processCount,
			'truncated' => $this->truncated,
			'oldestStarted' => $this->oldestStarted,
			'stateQueries' => $this->stateQueries,
			'trackingQueries' => $this->trackingQueries,
		];
	}

	/**
	 * @return self|null null - the data is not of {@see toArray()}
	 */
	public static function fromArray(array $data): ?self
	{
		$texts = $data['texts'] ?? null;
		$tuples = is_string($data['records'] ?? null) ? json_decode($data['records'], true) : null;
		if (!is_array($texts) || !is_array($tuples))
		{
			return null;
		}

		$records = [];
		foreach ($tuples as $tuple)
		{
			if (!is_array($tuple) || count($tuple) !== self::TUPLE_SIZE)
			{
				return null;
			}

			[$id, $type, $modified, $workflowId, $actionName, $actionTitle, $note, $noteHash] = $tuple;
			$records[] = [
				'id' => (int)$id,
				'workflowId' => (string)($texts[$workflowId] ?? ''),
				'type' => (int)$type,
				'modified' => (int)$modified,
				'actionName' => (string)($texts[$actionName] ?? ''),
				'actionTitle' => (string)($texts[$actionTitle] ?? ''),
				'note' => (string)($texts[$note] ?? ''),
				'noteHash' => (string)($texts[$noteHash] ?? ''),
			];
		}

		return new self(
			$records,
			(int)($data['processCount'] ?? 0),
			(bool)($data['truncated'] ?? false),
			isset($data['oldestStarted']) ? (int)$data['oldestStarted'] : null,
			(int)($data['stateQueries'] ?? 0),
			(int)($data['trackingQueries'] ?? 0),
		);
	}
}
