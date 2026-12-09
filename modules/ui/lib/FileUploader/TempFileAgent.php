<?php

namespace Bitrix\UI\FileUploader;

use Bitrix\Main\Type\DateTime;

class TempFileAgent
{
	/** @deprecated The interval is set by the "idleInterval" agent setting. */
	public const AGENT_MAX_INTERVAL = 1800;
	/** @deprecated The interval is set by the "busyInterval" agent setting. */
	public const AGENT_MIN_INTERVAL = 360;

	private const AGENT_NAME = '\\' . self::class . '::clearOldRecords();';

	private const DEFAULT_SETTINGS = [
		'portion' => 500,
		'packSize' => 25,
		'budgetSeconds' => 20,
		'busyInterval' => 120,
		'idleInterval' => 1800,
	];

	private TempFileBatchRemover $remover;
	/** @var \Closure(): int */
	private \Closure $clock;
	/** @var array<string, int> */
	private array $settings;

	/**
	 * @param callable(): int|null $clock Monotonic time in nanoseconds.
	 * @param array|null $settings Agent settings; the "tempFileAgent" uploader global settings by default.
	 */
	public function __construct(
		?TempFileBatchRemover $remover = null,
		?callable $clock = null,
		?array $settings = null,
	)
	{
		$this->remover = $remover ?? new TempFileBatchRemover();
		$this->clock = $clock === null ? static fn(): int => hrtime(true) : \Closure::fromCallable($clock);
		$this->settings = self::normalizeSettings($settings ?? self::getGlobalSettings());
	}

	public static function clearOldRecords(): string
	{
		(new self())->run();

		return self::AGENT_NAME;
	}

	/**
	 * Removes expired rows in packs until the portion or the time budget is used up,
	 * then sets a short agent interval if a tail may remain.
	 */
	public function run(): void
	{
		$portion = $this->settings['portion'];
		$budget = $this->settings['budgetSeconds'] * 1_000_000_000;
		$expired = new DateTime();
		$expired->add('-1 days');

		$startedAt = ($this->clock)();
		$removed = 0;
		$tailLeft = false;
		$failedIds = [];
		while ($removed < $portion)
		{
			$size = min($this->settings['packSize'], $portion - $removed);
			$tempFiles = $this->fetchExpired($expired, $size, $failedIds);
			$packFailedIds = array_keys($this->remover->removeCollection($tempFiles));
			$failedIds = array_merge($failedIds, $packFailedIds);
			// Failed rows stay in the table and are excluded from the next packs, so they do not use up the portion.
			$removed += $tempFiles->count() - count($packFailedIds);

			$tailLeft = $tempFiles->count() === $size;
			if (!$tailLeft || ($this->clock)() - $startedAt >= $budget)
			{
				break;
			}
		}

		$this->updateInterval($tailLeft ? $this->settings['busyInterval'] : $this->settings['idleInterval']);
	}

	/**
	 * @param int[] $excludedIds
	 */
	private function fetchExpired(DateTime $expired, int $limit, array $excludedIds): EO_TempFile_Collection
	{
		$filter = ['<CREATED_AT' => $expired->toString()];
		if ($excludedIds)
		{
			$filter['!@ID'] = $excludedIds;
		}

		return TempFileTable::getList([
			'filter' => $filter,
			'limit' => $limit,
			'order' => ['CREATED_AT' => 'ASC'],
		])->fetchCollection();
	}

	private function updateInterval(int $interval): void
	{
		$agent = \CAgent::getList(['ID' => 'DESC'], [
			'MODULE_ID' => 'ui',
			'=NAME' => self::AGENT_NAME,
		])->fetch();

		if ($agent && (int)$agent['AGENT_INTERVAL'] !== $interval)
		{
			\CAgent::update($agent['ID'], ['AGENT_INTERVAL' => $interval]);
		}
	}

	private static function getGlobalSettings(): array
	{
		$settings = Configuration::getGlobalSettings()['tempFileAgent'] ?? [];

		return is_array($settings) ? $settings : [];
	}

	/**
	 * @return array<string, int> A missing or non-positive value falls back to its default.
	 */
	private static function normalizeSettings(array $settings): array
	{
		$result = [];
		foreach (self::DEFAULT_SETTINGS as $key => $default)
		{
			$value = (int)($settings[$key] ?? 0);
			$result[$key] = $value > 0 ? $value : $default;
		}

		return $result;
	}
}
