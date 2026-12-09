<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Stepper;

use Bitrix\Bizproc\Workflow\Template\Fragment\Entity\TemplateFragmentTable;
use Bitrix\Bizproc\Workflow\Template\Fragment\FragmentCodec;
use Bitrix\Main\Application;
use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\Data\Storage\StorageInterface;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Update\Stepper;

class TemplateFragmentNodeCountStepper extends Stepper
{
	protected static $moduleId = 'bizproc';

	public const RESULT_KEY = 'bizproc.fragment_node_count_backfill.result';

	private const STEP_ROWS_LIMIT = 10;
	private const MAX_ATTEMPTS = 3;
	private const RESULT_TTL = 30 * 86400;
	private const MAX_SKIPPED_IDS = 100;

	private readonly StorageInterface $storage;

	public function __construct(?StorageInterface $storage = null)
	{
		$this->storage = $storage ?? ServiceLocator::getInstance()->get(PersistentStorageInterface::class);
	}

	public function execute(array &$option): bool
	{
		try
		{
			if (!$this->fragmentTableExists())
			{
				return self::FINISH_EXECUTION;
			}

			$option['count'] ??= TemplateFragmentTable::getCount();
			$rows = $this->selectRows((int)($option['lastId'] ?? 0));
		}
		catch (\Throwable $exception)
		{
			return $this->fail($option, null, $exception);
		}

		if ($rows === [])
		{
			$this->publishResult($option);

			return self::FINISH_EXECUTION;
		}

		foreach ($rows as $row)
		{
			$id = (int)$row['ID'];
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
				$option['lastId'] = $id;
				$option['steps'] = (int)($option['steps'] ?? 0) + 1;
				$option['attempts'] = 0;

				continue;
			}

			if (!$decoded->isSuccess())
			{
				$option['skipped'] = (int)($option['skipped'] ?? 0) + 1;
				if (count($option['skippedIds'] ?? []) < self::MAX_SKIPPED_IDS)
				{
					$option['skippedIds'][] = $id;
				}

				$this->logFailure('fragment id: ' . $id, new \RuntimeException('Fragment cannot be decoded'));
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

			$option['lastId'] = $id;
			$option['steps'] = (int)($option['steps'] ?? 0) + 1;
			$option['attempts'] = 0;
			unset($fragment, $decoded);
		}

		return self::CONTINUE_EXECUTION;
	}

	protected function fragmentTableExists(): bool
	{
		return Application::getConnection()->isTableExists(TemplateFragmentTable::getTableName());
	}

	protected function selectRows(int $lastId): array
	{
		return TemplateFragmentTable::query()
			->setSelect(['ID', 'NODE_COUNT'])
			->where('ID', '>', $lastId)
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::STEP_ROWS_LIMIT)
			->fetchAll()
		;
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
