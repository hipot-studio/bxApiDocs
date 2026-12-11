<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Internal\Entity\TableLink;
use Bitrix\BIConnector\Internal\Repository\TableLinkRepository;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Installs the default table links, each batch once. The settings of the portal win: a table that already has a link
 * and a
 * preset that breaks the graph are skipped, and the batch is marked done all the same, so a link the user
 * removed does not come back. The descriptions of the tables are not read: the catalog may be incomplete on the
 * hit of an update, the list is checked by its tests.
 */
class DefaultTableLinksInstaller
{
	private const MODULE_ID = 'biconnector';
	private const MARKER_PREFIX = 'table_link_preset_';
	private const MARKER_DONE = 'Y';

	private readonly TableLinkRepository $repository;
	private readonly TableLinkGraph $graph;
	private readonly array $batches;

	/**
	 * @param array|null $batches In the shape of TableLinkPresets::getBatches(), which is the default.
	 */
	public function __construct(
		?TableLinkRepository $repository = null,
		?TableLinkGraph $graph = null,
		?array $batches = null,
	)
	{
		$this->repository = $repository ?? new TableLinkRepository();
		$this->graph = $graph ?? new TableLinkGraph($this->repository);
		$this->batches = $batches ?? TableLinkPresets::getBatches();
	}

	/**
	 * @return Result Data: ['installed' => string[], 'skipped' => array<string, string>] - the codes of the installed
	 *     tables and the skipped ones with the code of the reason.
	 */
	public function install(): Result
	{
		$installed = [];
		$skipped = [];
		foreach ($this->batches as $batch => $presets)
		{
			if ($this->isDone((string)$batch))
			{
				continue;
			}

			foreach ($presets as $preset)
			{
				$link = $this->buildLink($preset);
				$reason = $this->installLink($link);
				if ($reason === null)
				{
					$installed[] = $link->getTableCode();
				}
				else
				{
					$skipped[$link->getTableCode()] = $reason;
				}
			}

			Option::set(self::MODULE_ID, self::getMarkerName((string)$batch), self::MARKER_DONE);
		}

		return (new Result())->setData(['installed' => $installed, 'skipped' => $skipped]);
	}

	/**
	 * Removes every link and forgets every batch: the markers live as long as the links.
	 *
	 * @return Result Data: ['removed' => int].
	 */
	public function reset(): Result
	{
		$removed = $this->repository->deleteAll();
		$this->forgetBatches();

		return (new Result())->setData(['removed' => $removed]);
	}

	/**
	 * Forgets which batches are installed: the markers live as long as the table of the links.
	 */
	public function forgetBatches(): void
	{
		foreach (array_keys($this->batches) as $batch)
		{
			Option::delete(self::MODULE_ID, ['name' => self::getMarkerName((string)$batch)]);
		}
	}

	/**
	 * @return string|null The code of the reason to skip the link, null when it is saved.
	 */
	private function installLink(TableLink $link): ?string
	{
		if ($this->repository->findByTableCode($link->getTableCode()) !== null)
		{
			return TableLinkError::ALREADY_EXISTS;
		}

		$error = $this->graph->check($link->getTableCode(), $link->getParentTableCode());
		if ($error !== null)
		{
			return $error->getCode();
		}

		try
		{
			$this->repository->save($link);
		}
		catch (DuplicateEntryException)
		{
			return TableLinkError::ALREADY_EXISTS;
		}

		return null;
	}

	private function buildLink(array $preset): TableLink
	{
		$now = new DateTime();

		return new TableLink(
			(string)$preset['tableCode'],
			(string)$preset['fieldCode'],
			(string)$preset['parentTableCode'],
			(string)$preset['parentFieldCode'],
			0,
			0,
			$now,
			$now,
		);
	}

	private function isDone(string $batch): bool
	{
		return Option::get(self::MODULE_ID, self::getMarkerName($batch)) === self::MARKER_DONE;
	}

	private static function getMarkerName(string $batch): string
	{
		return self::MARKER_PREFIX . $batch;
	}
}
