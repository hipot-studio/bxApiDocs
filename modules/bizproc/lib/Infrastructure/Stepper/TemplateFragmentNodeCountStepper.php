<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Stepper;

use Bitrix\Bizproc\Workflow\Template\Fragment\Entity\TemplateFragmentTable;
use Bitrix\Bizproc\Workflow\Template\Fragment\FragmentCodec;
use Bitrix\Bizproc\Workflow\Template\Fragment\Limits;
use Bitrix\Main\Application;
use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\Data\Storage\StorageInterface;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Update\Stepper;

class TemplateFragmentNodeCountStepper extends Stepper
{
	protected static $moduleId = 'bizproc';

	public const RESULT_KEY = 'bizproc.fragment_node_count_backfill.result';

	private const STEP_ROWS_LIMIT = 10;
	private const MAX_ATTEMPTS = 3;
	private const RESULT_TTL = 30 * 86400;
	private const MAX_SKIPPED_IDS = 100;
	/**
	 * The codec ceiling holds for the serialized envelope; with the compression of the portal on, the stored form
	 * may exceed it by the zlib overhead (compressBound), so only a row larger than that is never worth reading.
	 */
	private const MAX_STORED_FRAGMENT_BYTES = Limits::MAX_ENVELOPE_BYTES
		+ (Limits::MAX_ENVELOPE_BYTES >> 12)
		+ (Limits::MAX_ENVELOPE_BYTES >> 14)
		+ (Limits::MAX_ENVELOPE_BYTES >> 25)
		+ 13
	;

	/**
	 * Bytes of FRAGMENT as stored, per run: LENGTH in MySQL, OCTET_LENGTH in PostgreSQL. With the compression
	 * of the portal on, this is the compressed form, not the serialized one the codec ceiling is measured on.
	 */
	protected const STEP_BYTES_LIMIT = 2 * 1024 * 1024;
	/** Wall-clock seconds per run, counted from the start of execute(). */
	protected const STEP_TIME_LIMIT = 5.0;

	private readonly StorageInterface $storage;

	public function __construct(?StorageInterface $storage = null)
	{
		$this->storage = $storage ?? ServiceLocator::getInstance()->get(PersistentStorageInterface::class);
	}

	public function execute(array &$option): bool
	{
		$startedAt = $this->currentTime();

		try
		{
			if (!$this->fragmentTableExists())
			{
				return self::FINISH_EXECUTION;
			}

			$horizonFixed = (int)($option['upperId'] ?? 0) > 0;
			$upperId = $horizonFixed ? (int)$option['upperId'] : $this->selectUpperId();
			$rows = $horizonFixed ? $this->selectRows((int)($option['lastId'] ?? 0), $upperId) : [];
		}
		catch (\Throwable $exception)
		{
			return $this->fail($option, null, $exception);
		}

		if ($upperId === null)
		{
			$this->publishResult($option);

			return self::FINISH_EXECUTION;
		}

		if (!$horizonFixed)
		{
			// The run that fixes the horizon touches no row: the agent stores it before the first update.
			$option['upperId'] = $upperId;

			return self::CONTINUE_EXECUTION;
		}

		if ($rows === [])
		{
			$this->publishResult($option);

			return self::FINISH_EXECUTION;
		}

		$processed = 0;
		$spentBytes = 0;
		foreach ($rows as $row)
		{
			$id = (int)$row['ID'];
			if ($this->timeIsUp($startedAt, $processed))
			{
				return self::CONTINUE_EXECUTION;
			}

			try
			{
				$size = $this->selectFragmentSize($id);
			}
			catch (\Throwable $exception)
			{
				return $this->fail($option, $id, $exception);
			}

			if ($this->timeIsUp($startedAt, $processed))
			{
				return self::CONTINUE_EXECUTION;
			}

			if ($size === null)
			{
				$this->advance($option, $id);
				$processed++;

				continue;
			}

			if ($size > self::MAX_STORED_FRAGMENT_BYTES)
			{
				$this->skip($option, $id, 'Fragment exceeds the envelope ceiling');
				$this->advance($option, $id);
				$processed++;

				continue;
			}

			if ($processed > 0 && $spentBytes + $size > self::STEP_BYTES_LIMIT)
			{
				return self::CONTINUE_EXECUTION;
			}

			$spentBytes += $size;
			try
			{
				$fragment = $this->selectFragment($id);
				$decoded = $fragment === null ? null : FragmentCodec::decode($fragment);
			}
			catch (\Throwable $exception)
			{
				return $this->fail($option, $id, $exception);
			}

			if ($decoded === null)
			{
				$this->advance($option, $id);
				$processed++;

				continue;
			}

			if (!$decoded->isSuccess())
			{
				$this->skip($option, $id, 'Fragment cannot be decoded');
			}
			else
			{
				$nodeCount = count($decoded->getData()['nodes']);
				if ($nodeCount !== (int)$row['NODE_COUNT'])
				{
					try
					{
						$this->updateNodeCount($id, $nodeCount);
						$option['corrected'] = (int)($option['corrected'] ?? 0) + 1;
					}
					catch (\Throwable $exception)
					{
						return $this->fail($option, $id, $exception);
					}
				}
			}

			$this->advance($option, $id);
			$processed++;
			unset($fragment, $decoded);
		}

		return self::CONTINUE_EXECUTION;
	}

	protected function fragmentTableExists(): bool
	{
		return Application::getConnection()->isTableExists(TemplateFragmentTable::getTableName());
	}

	protected function selectUpperId(): ?int
	{
		$row = TemplateFragmentTable::query()
			->setSelect(['ID'])
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : (int)$row['ID'];
	}

	protected function selectRows(int $lastId, int $upperId): array
	{
		return TemplateFragmentTable::query()
			->setSelect(['ID', 'NODE_COUNT'])
			->where('ID', '>', $lastId)
			->where('ID', '<=', $upperId)
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::STEP_ROWS_LIMIT)
			->fetchAll()
		;
	}

	/**
	 * Measured one row at a time, right before the decision on it: a size in the batch selection would make
	 * MySQL load the external BLOB pages of every row of the batch, including the ones a quota defers.
	 */
	protected function selectFragmentSize(int $id): ?int
	{
		$row = TemplateFragmentTable::query()
			->setSelect(['FRAGMENT_SIZE'])
			->registerRuntimeField(new ExpressionField(
				'FRAGMENT_SIZE',
				Application::getConnection()->getSqlHelper()->getLengthFunction('%s'),
				['FRAGMENT'],
				['data_type' => 'integer'],
			))
			->where('ID', $id)
			->fetch()
		;

		return $row === false ? null : (int)$row['FRAGMENT_SIZE'];
	}

	protected function selectFragment(int $id): ?string
	{
		$row = TemplateFragmentTable::query()
			->setSelect(['FRAGMENT'])
			->where('ID', $id)
			->fetch()
		;

		return $row === false ? null : (string)$row['FRAGMENT'];
	}

	protected function updateNodeCount(int $id, int $nodeCount): void
	{
		$result = TemplateFragmentTable::update($id, ['NODE_COUNT' => $nodeCount]);
		if (!$result->isSuccess())
		{
			throw new \RuntimeException('Fragment node count update failed');
		}
	}

	protected function currentTime(): float
	{
		return microtime(true);
	}

	/** The first row of a run is always processed, so every run moves the cursor. */
	private function timeIsUp(float $startedAt, int $processed): bool
	{
		return $processed > 0 && $this->currentTime() - $startedAt >= self::STEP_TIME_LIMIT;
	}

	private function advance(array &$option, int $id): void
	{
		$option['lastId'] = $id;
		$option['steps'] = (int)($option['steps'] ?? 0) + 1;
		$option['attempts'] = 0;
	}

	private function skip(array &$option, int $id, string $reason): void
	{
		$option['skipped'] = (int)($option['skipped'] ?? 0) + 1;
		if (count($option['skippedIds'] ?? []) < self::MAX_SKIPPED_IDS)
		{
			$option['skippedIds'][] = $id;
		}

		$this->logFailure('fragment id: ' . $id, new \RuntimeException($reason));
	}

	private function fail(array &$option, ?int $id, \Throwable $exception): bool
	{
		$location = $id === null
			? 'after fragment id: ' . (int)($option['lastId'] ?? 0)
			: 'fragment id: ' . $id
		;
		$this->logFailure($location, $exception);
		$option['attempts'] = (int)($option['attempts'] ?? 0) + 1;
		if ($option['attempts'] < self::MAX_ATTEMPTS)
		{
			return self::CONTINUE_EXECUTION;
		}

		$this->publishResult($option, $id, failed: true);

		return self::FINISH_EXECUTION;
	}

	private function publishResult(array $option, ?int $failedId = null, bool $failed = false): void
	{
		$stored = $this->storage->set(self::RESULT_KEY, [
			'status' => $failed || (int)($option['skipped'] ?? 0) > 0 ? 'needs_attention' : 'success',
			'scanned' => (int)($option['steps'] ?? 0),
			'corrected' => (int)($option['corrected'] ?? 0),
			'skipped' => (int)($option['skipped'] ?? 0),
			'skippedIds' => $option['skippedIds'] ?? [],
			'failedId' => $failedId,
			'failedAfterId' => $failed && $failedId === null ? (int)($option['lastId'] ?? 0) : null,
			'upperId' => isset($option['upperId']) ? (int)$option['upperId'] : null,
			'completedAt' => time(),
		], self::RESULT_TTL);
		if (!$stored)
		{
			throw new \RuntimeException('Fragment node count backfill result could not be stored');
		}
	}

	private function logFailure(string $location, \Throwable $exception): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog(
			new \RuntimeException('Fragment node count backfill failed, ' . $location, 0, $exception),
		);
	}
}
