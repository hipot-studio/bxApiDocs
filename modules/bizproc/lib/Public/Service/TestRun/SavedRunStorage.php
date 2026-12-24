<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TestRun;

use Bitrix\Bizproc\Internal\Model\TestRun\TestRunSavedTable;
use Bitrix\Bizproc\Internal\Service\TestRun\Dto\ActivityDecision;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\SavedRun;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

final class SavedRunStorage
{
	public const DATA_LIMIT = 65535;
	public const NODE_SETTINGS_LIMIT = 65535;
	private const NODE_SETTINGS_VERSION = 1;
	private const NO_RUN = '';
	private const LOCK_TIMEOUT = 3;
	private const LOGGER_ID = 'bizproc.test_run';
	private const LAST_OUTPUTS_KEY = 'lastOutputs';
	private const WRITE_ATTEMPTS = 5;
	private const WRITE_COUNT_KEY = 'writeCount';

	/** The outputs of the last completed run kept in the same data are carried over, the run may end first. */
	public function save(int $userId, int $templateId, SavedRun $run): void
	{
		$this->writeMergedData(
			$userId,
			$templateId,
			static fn(array $data): array => [
				...$run->toArray(),
				...array_intersect_key($data, [self::LAST_OUTPUTS_KEY => true]),
			],
		);
	}

	/**
	 * The outputs a completed run captured, kept next to the saved run of its owner for the pin form. A run that
	 * ended after a newer one leaves the outputs of the newer one; outputs too large to keep are dropped, so the
	 * form does not start from an older run and the saved run stays repeatable.
	 *
	 * @param array<string, array{type: string, schema: string, values: array}> $items by the keys of activity paths
	 */
	public function saveLastOutputs(int $userId, int $templateId, int $sessionId, array $items): void
	{
		$this->writeMergedData(
			$userId,
			$templateId,
			static fn(array $data): ?array =>
				($data[self::LAST_OUTPUTS_KEY]['sessionId'] ?? 0) > $sessionId
					? null
					: [...$data, self::LAST_OUTPUTS_KEY => ['sessionId' => $sessionId, 'items' => $items]]
			,
		);
	}

	/** @return array{type: string, schema: string, values: array}|null */
	public function findLastOutputs(int $userId, int $templateId, array $activityPath): ?array
	{
		return $this->findAllLastOutputs($userId, $templateId)[ActivityDecision::key($activityPath)] ?? null;
	}

	/** @return array<string, array{type: string, schema: string, values: array}> by the keys of the activity paths */
	public function findAllLastOutputs(int $userId, int $templateId): array
	{
		$items = $this->findData($userId, $templateId)[self::LAST_OUTPUTS_KEY]['items'] ?? [];

		return array_filter(
			is_array($items) ? $items : [],
			static fn(mixed $item): bool => is_string($item['type'] ?? null)
				&& is_string($item['schema'] ?? null)
				&& is_array($item['values'] ?? null)
			,
		);
	}

	/**
	 * Compare-and-set over the raw data: a run starting or ending in another hit is merged in, not overwritten.
	 * The lock of the row is not taken, a start holding it may finish the run synchronously.
	 * Every write bumps the counter in the data: a case-insensitive collation of DATA would match a change
	 * of the letter case only.
	 *
	 * @param \Closure(array): ?array $merge null - nothing to write
	 */
	private function writeMergedData(int $userId, int $templateId, \Closure $merge): void
	{
		try
		{
			$raw = $this->findRawData($userId, $templateId);
			for ($attempt = 0; $attempt < self::WRITE_ATTEMPTS; $attempt++)
			{
				$current = $this->decodeData($raw);
				$data = $merge($current);
				$encoded = $data === null ? null : $this->encodeData([
					...$data,
					self::WRITE_COUNT_KEY => (int)($current[self::WRITE_COUNT_KEY] ?? 0) + 1,
				]);
				if ($encoded === null)
				{
					return;
				}

				if ($this->writeIfUnchanged($userId, $templateId, $raw, $encoded))
				{
					return;
				}

				$raw = $this->findRawData($userId, $templateId);
				if ($raw === $encoded)
				{
					return;
				}
			}

			$this->logWriteFailure('the data kept changing');
		}
		catch (ArgumentException|SqlQueryException $exception)
		{
			$this->logWriteFailure($exception->getMessage());
		}
	}

	/** False when the row is no longer as read; a missing row is inserted, unless another hit did it first. */
	private function writeIfUnchanged(int $userId, int $templateId, ?string $raw, string $encoded): bool
	{
		if ($raw === null)
		{
			TestRunSavedTable::addInsertIgnore([
				'TEMPLATE_ID' => $templateId,
				'USER_ID' => $userId,
				'DATA' => $encoded,
				'UPDATED_AT' => new DateTime(),
				'NODE_SETTINGS' => null,
			]);

			return false;
		}

		return TestRunSavedTable::updateByFilter(
			['=TEMPLATE_ID' => $templateId, '=USER_ID' => $userId, '=DATA' => $raw],
			['DATA' => $encoded, 'UPDATED_AT' => new DateTime()],
		) > 0;
	}

	/** Null when even the run alone does not fit. */
	private function encodeData(array $data): ?string
	{
		$encoded = Json::encode($data);
		if (strlen($encoded) > self::DATA_LIMIT && isset($data[self::LAST_OUTPUTS_KEY]['items']))
		{
			$data[self::LAST_OUTPUTS_KEY]['items'] = [];
			$encoded = Json::encode($data);
		}

		return strlen($encoded) > self::DATA_LIMIT ? null : $encoded;
	}

	private function logWriteFailure(string $message): void
	{
		(new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID)?->error(
			'Saving the test run failed: {message}',
			['message' => $message],
		);
	}

	private function findRawData(int $userId, int $templateId): ?string
	{
		$row = TestRunSavedTable::getByPrimary(
			['TEMPLATE_ID' => $templateId, 'USER_ID' => $userId],
			['select' => ['DATA']],
		)->fetch();

		return $row ? (string)$row['DATA'] : null;
	}

	private function findData(int $userId, int $templateId): array
	{
		return $this->decodeData($this->findRawData($userId, $templateId));
	}

	private function decodeData(?string $raw): array
	{
		try
		{
			$data = $raw === null ? null : Json::decode($raw);
		}
		catch (ArgumentException)
		{
			return [];
		}

		return is_array($data) ? $data : [];
	}

	public function find(int $userId, int $templateId): ?SavedRun
	{
		$data = $this->findData($userId, $templateId);

		return $data === [] ? null : SavedRun::fromArray($data);
	}

	/**
	 * @param list<string> $activityPath
	 * @return array{revision: int, type: string, schema: string, settings: ?array}|null
	 */
	public function findNodeSettings(int $userId, int $templateId, array $activityPath): ?array
	{
		return $this->findAllNodeSettings($userId, $templateId)[ActivityDecision::key($activityPath)] ?? null;
	}

	/**
	 * @return array<string, array{revision: int, type: string, schema: string, settings: ?array}> by the keys
	 * of the activity paths
	 */
	public function findAllNodeSettings(int $userId, int $templateId): array
	{
		$row = TestRunSavedTable::getByPrimary(
			['TEMPLATE_ID' => $templateId, 'USER_ID' => $userId],
			['select' => ['NODE_SETTINGS']],
		)->fetch();

		return $this->decodeNodeSettings($row['NODE_SETTINGS'] ?? null);
	}

	/**
	 * Null settings reset the activity to its defaults. Data: `revision` - the new revision of the activity settings.
	 *
	 * @param list<string> $activityPath
	 */
	public function saveNodeSettings(
		int $userId,
		int $templateId,
		array $activityPath,
		int $expectedRevision,
		string $type,
		string $schema,
		?array $settings,
	): Result
	{
		$lockName = self::lockNameOf($userId, $templateId);
		if (!Application::getConnection()->lock($lockName, self::LOCK_TIMEOUT))
		{
			return (new Result())->addError(ErrorCode::SettingsChanged->createError());
		}

		try
		{
			$key = ActivityDecision::key($activityPath);
			$result = $this->writeNodeSettingsLocked($userId, $templateId, [
				$key => [
					'path' => $activityPath,
					'expectedRevision' => $expectedRevision,
					'item' => ['type' => $type, 'schema' => $schema, 'settings' => $settings],
				],
			]);
		}
		finally
		{
			Application::getConnection()->unlock($lockName);
		}

		return $result->isSuccess() ? $result->setData(['revision' => $result->getData()['revisions'][$key]]) : $result;
	}

	/**
	 * All the items are written in one go or none: a revision of any item changed since read rejects the batch.
	 * Null settings remove the item. Data: `revisions` - the new revisions by the keys of the activity paths,
	 * 0 for a removed item.
	 *
	 * @param list<array{
	 *     path: list<string>,
	 *     type: string,
	 *     schema: string,
	 *     settings: ?array,
	 *     expectedRevision: int,
	 * }> $items
	 */
	public function saveNodeSettingsBatch(int $userId, int $templateId, array $items): Result
	{
		$changes = [];
		foreach ($items as $item)
		{
			$changes[ActivityDecision::key($item['path'])] = [
				'path' => $item['path'],
				'expectedRevision' => $item['expectedRevision'],
				'item' => $item['settings'] === null
					? null
					: ['type' => $item['type'], 'schema' => $item['schema'], 'settings' => $item['settings']],
			];
		}
		if ($changes === [])
		{
			return (new Result())->setData(['revisions' => []]);
		}

		$lockName = self::lockNameOf($userId, $templateId);
		if (!Application::getConnection()->lock($lockName, self::LOCK_TIMEOUT))
		{
			return (new Result())->addError(ErrorCode::SettingsChanged->createError());
		}

		try
		{
			return $this->writeNodeSettingsLocked($userId, $templateId, $changes);
		}
		finally
		{
			Application::getConnection()->unlock($lockName);
		}
	}

	public static function lockNameOf(int $userId, int $templateId): string
	{
		return "bizproc_test_run_{$userId}_{$templateId}";
	}

	/**
	 * The runs saved before the deadline are cleared, the node settings of their rows stay: a row is removed
	 * only when nothing else is left in it. A row busy under its lock is left for a later pass.
	 * The rows are walked by UPDATED_AT from the cursor, so the rows left with the settings only are not read again.
	 *
	 * @param array{updatedAt: int, templateId: int, userId: int}|null $cursor the last row walked, null - from
	 * the start; moved to the last row of this portion
	 * @return int the number of the rows walked
	 */
	public function clearExpiredRuns(DateTime $expiredBefore, int $limit, ?array &$cursor = null): int
	{
		$query = TestRunSavedTable::query()
			->registerRuntimeField(new ExpressionField('HAS_RUN', "CASE WHEN %s = '' THEN 0 ELSE 1 END", ['DATA']))
			->setSelect(['TEMPLATE_ID', 'USER_ID', 'UPDATED_AT', 'HAS_RUN'])
			->where('UPDATED_AT', '<', $expiredBefore)
			->setOrder(['UPDATED_AT' => 'ASC', 'TEMPLATE_ID' => 'ASC', 'USER_ID' => 'ASC'])
			->setLimit($limit)
		;
		if ($cursor !== null)
		{
			$query->where(self::afterCursorFilter($cursor));
		}

		$rows = $query->fetchAll();
		foreach ($rows as $row)
		{
			if ((int)$row['HAS_RUN'] === 1)
			{
				$this->clearExpiredRun((int)$row['USER_ID'], (int)$row['TEMPLATE_ID'], $expiredBefore);
			}
		}

		$lastRow = end($rows);
		if ($lastRow)
		{
			$cursor = [
				'updatedAt' => $lastRow['UPDATED_AT']->getTimestamp(),
				'templateId' => (int)$lastRow['TEMPLATE_ID'],
				'userId' => (int)$lastRow['USER_ID'],
			];
		}

		return count($rows);
	}

	private static function afterCursorFilter(array $cursor): ConditionTree
	{
		$updatedAt = DateTime::createFromTimestamp((int)$cursor['updatedAt']);
		$templateId = (int)$cursor['templateId'];

		return Query::filter()
			->where('UPDATED_AT', '>=', $updatedAt)
			->where(Query::filter()
				->logic(ConditionTree::LOGIC_OR)
				->where('UPDATED_AT', '>', $updatedAt)
				->where(Query::filter()
					->where('UPDATED_AT', $updatedAt)
					->where(Query::filter()
						->logic(ConditionTree::LOGIC_OR)
						->where('TEMPLATE_ID', '>', $templateId)
						->where(Query::filter()
							->where('TEMPLATE_ID', $templateId)
							->where('USER_ID', '>', (int)$cursor['userId'])
						)
					)
				)
			)
		;
	}

	private function clearExpiredRun(int $userId, int $templateId, DateTime $expiredBefore): void
	{
		$lockName = self::lockNameOf($userId, $templateId);
		if (!Application::getConnection()->lock($lockName, 0))
		{
			return;
		}

		try
		{
			$this->clearExpiredRunLocked(['TEMPLATE_ID' => $templateId, 'USER_ID' => $userId], $expiredBefore);
		}
		finally
		{
			Application::getConnection()->unlock($lockName);
		}
	}

	private function clearExpiredRunLocked(array $primary, DateTime $expiredBefore): void
	{
		$row = TestRunSavedTable::getByPrimary(
			$primary,
			['select' => ['DATA', 'UPDATED_AT', 'NODE_SETTINGS']],
		)->fetch();
		if (
			!$row
			|| $row['DATA'] === self::NO_RUN
			|| $row['UPDATED_AT']->getTimestamp() >= $expiredBefore->getTimestamp()
		)
		{
			return;
		}

		$hasSettings = array_filter(
			$this->decodeNodeSettings($row['NODE_SETTINGS']),
			static fn(array $item): bool => $item['settings'] !== null,
		) !== [];

		if ($hasSettings)
		{
			TestRunSavedTable::update($primary, ['DATA' => self::NO_RUN]);
		}
		else
		{
			TestRunSavedTable::delete($primary);
		}
	}

	/**
	 * @param array<string, array{path: list<string>, expectedRevision: int, item: ?array}> $changes by the keys
	 * of the activity paths; a null item is removed
	 */
	private function writeNodeSettingsLocked(int $userId, int $templateId, array $changes): Result
	{
		$primary = ['TEMPLATE_ID' => $templateId, 'USER_ID' => $userId];
		$row = TestRunSavedTable::getByPrimary($primary, ['select' => ['NODE_SETTINGS']])->fetch();
		$items = $this->decodeNodeSettings($row['NODE_SETTINGS'] ?? null);

		$changedPaths = [];
		foreach ($changes as $key => $change)
		{
			if (($items[$key]['revision'] ?? 0) !== $change['expectedRevision'])
			{
				$changedPaths[] = $change['path'];
			}
		}
		if ($changedPaths !== [])
		{
			return (new Result())->addError(ErrorCode::SettingsChanged->createError(['activityPaths' => $changedPaths]));
		}

		$lastRevision = $this->lastRevisionOf($row['NODE_SETTINGS'] ?? null, $items);
		$revisions = [];
		foreach ($changes as $key => $change)
		{
			$revisions[$key] = $change['item'] === null ? 0 : ++$lastRevision;
			if ($change['item'] === null)
			{
				unset($items[$key]);
			}
			else
			{
				$items[$key] = ['revision' => $revisions[$key], ...$change['item']];
			}
		}

		$nodeSettings = Json::encode([
			'version' => self::NODE_SETTINGS_VERSION,
			'revision' => $lastRevision,
			'items' => $items,
		]);
		if (strlen($nodeSettings) > self::NODE_SETTINGS_LIMIT)
		{
			return (new Result())->addError(ErrorCode::NodeSettingsTooLarge->createError());
		}

		$writeResult = $row
			? TestRunSavedTable::update($primary, ['NODE_SETTINGS' => $nodeSettings])
			: TestRunSavedTable::add([
				...$primary,
				'DATA' => self::NO_RUN,
				'UPDATED_AT' => new DateTime(),
				'NODE_SETTINGS' => $nodeSettings,
			])
		;
		if (!$writeResult->isSuccess())
		{
			return (new Result())->addErrors($writeResult->getErrors());
		}

		return (new Result())->setData(['revisions' => $revisions]);
	}

	/**
	 * The revisions go on across the items of the row, so an item removed and saved anew never gets
	 * a revision it had before.
	 */
	private function lastRevisionOf(?string $nodeSettings, array $items): int
	{
		try
		{
			$stored = Json::decode((string)$nodeSettings)['revision'] ?? 0;
		}
		catch (ArgumentException)
		{
			$stored = 0;
		}

		return max(is_int($stored) ? $stored : 0, 0, ...array_column($items, 'revision'));
	}

	/**
	 * @return array<string, array{revision: int, type: string, schema: string, settings: ?array}>
	 */
	private function decodeNodeSettings(?string $nodeSettings): array
	{
		try
		{
			$decoded = Json::decode((string)$nodeSettings);
		}
		catch (ArgumentException)
		{
			return [];
		}

		if (
			($decoded['version'] ?? null) !== self::NODE_SETTINGS_VERSION
			|| !is_array($decoded['items'] ?? null)
		)
		{
			return [];
		}

		return array_filter($decoded['items'], $this->isNodeSettingsItem(...));
	}

	private function isNodeSettingsItem(mixed $item): bool
	{
		return
			is_int($item['revision'] ?? null)
			&& is_string($item['type'] ?? null)
			&& is_string($item['schema'] ?? null)
			&& (is_array($item['settings'] ?? null) || ($item['settings'] ?? null) === null)
		;
	}
}
