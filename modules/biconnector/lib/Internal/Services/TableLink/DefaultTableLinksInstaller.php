<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Access\Table\PermissionCacheResetNotifier;
use Bitrix\BIConnector\Integration\Crm\DynamicTableCodes;
use Bitrix\BIConnector\Internal\Entity\TableLink;
use Bitrix\BIConnector\Internal\Repository\TableLinkRepository;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Installs the default table links, each batch once. The settings of the portal win: a table that already has a link,
 * a preset that breaks the graph and a preset TableLinkPresetGuard refuses are skipped, and the batch is marked done
 * all the same, so a link the user removed does not come back. The guard judges each preset by its child, so the links
 * people set on other tables do not hold a preset back. The descriptions of the tables are not read: the
 * catalog may be incomplete on the hit of an update, the list is checked by its tests.
 */
class DefaultTableLinksInstaller
{
	private const MODULE_ID = 'biconnector';
	private const MARKER_PREFIX = 'table_link_preset_';
	private const MARKER_DONE = 'Y';

	private readonly TableLinkRepository $repository;
	private readonly TableLinkGraph $graph;
	private readonly array $batches;
	private readonly array $templates;
	private readonly \Closure $smartProcessTypeIds;
	private readonly TableLinkPresetGuard $guard;

	/**
	 * @param array|null $batches In the shape of TableLinkPresets::getBatches(), which is the default.
	 * @param array|null $templates In the shape of TableLinkPresets::getTemplates(), which is the default; only the
	 *     templates of the batches above are expanded.
	 * @param \Closure|null $smartProcessTypeIds Returns the entity type ids of the smart processes of the portal.
	 */
	public function __construct(
		?TableLinkRepository $repository = null,
		?TableLinkGraph $graph = null,
		?array $batches = null,
		?array $templates = null,
		?\Closure $smartProcessTypeIds = null,
		?TableLinkPresetGuard $guard = null,
	)
	{
		$this->repository = $repository ?? new TableLinkRepository();
		$this->graph = $graph ?? new TableLinkGraph($this->repository);
		$this->batches = $batches ?? TableLinkPresets::getBatches();
		$this->templates = $templates ?? TableLinkPresets::getTemplates();
		$this->smartProcessTypeIds = $smartProcessTypeIds ?? DynamicTableCodes::getSmartProcessEntityTypeIds(...);
		$this->guard = $guard ?? new TableLinkPresetGuard($this->repository, $this->batches);
	}

	/**
	 * @return Result Data: ['installed' => string[], 'skipped' => array<string, string>] - the codes of the installed
	 *     tables and the skipped ones with the code of the reason.
	 */
	public function install(): Result
	{
		$installed = [];
		$skipped = [];
		$snapshot = null;
		$graph = null;
		try
		{
			foreach ($this->batches as $batch => $presets)
			{
				if ($this->isDone((string)$batch))
				{
					continue;
				}

				// a template may stand for a link per smart process: the links are read once for the whole run, not
				// for each preset
				$snapshot ??= new TableLinkSnapshot($this->repository->findAll());
				$graph ??= new TableLinkGraph($snapshot);

				$links = array_map(
					$this->buildLink(...),
					[...$presets, ...$this->expandTemplates((string)$batch)],
				);
				$refusals = $this->guard->findRefusals(self::getParentByTable($links));
				foreach ($links as $link)
				{
					$reason = $this->installLink($link, $refusals[$link->getTableCode()] ?? null, $snapshot, $graph);
					if ($reason === null)
					{
						$snapshot->put($link);
						$installed[] = $link->getTableCode();
					}
					else
					{
						$skipped[$link->getTableCode()] = $reason;
					}
				}

				Option::set(self::MODULE_ID, self::getMarkerName((string)$batch), self::MARKER_DONE);
			}
		}
		finally
		{
			// A new link narrows the rows of its table for every role, even when its batch fails to be marked: the next
			// run finds the link in place and would not ask for the reset.
			if ($installed !== [])
			{
				PermissionCacheResetNotifier::notifyChanged();
			}
		}

		return (new Result())->setData(['installed' => $installed, 'skipped' => $skipped]);
	}

	/**
	 * Installs the link of the product rows of a smart process created after the batch of the template: the process is
	 * new, so nobody has decided anything about its tables yet. Neither the flag nor TableLinkPresetGuard is asked;
	 * a table that already has a link and a link that breaks the graph are skipped. The reset of the rights cache is
	 * left to the caller, which knows when its transaction is over.
	 *
	 * @param int $entityTypeId Entity type id of the smart process.
	 *
	 * @return Result Data: ['installed' => string[], 'skipped' => array<string, string>].
	 */
	public function installSmartProcessLink(int $entityTypeId): Result
	{
		$link = $this->buildLink(TableLinkPresets::buildSmartProcessLink($entityTypeId));
		$reason = $this->installLink($link, null, $this->repository, $this->graph);
		if ($reason !== null)
		{
			return (new Result())->setData(['installed' => [], 'skipped' => [$link->getTableCode() => $reason]]);
		}

		return (new Result())->setData(['installed' => [$link->getTableCode()], 'skipped' => []]);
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
		if ($removed > 0)
		{
			PermissionCacheResetNotifier::notifyChanged();
		}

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
	 * @param string|null $refusal The reason of the guard to skip the link, if any.
	 * @param TableLinkRepository $reader Where the link is looked up; it is saved to the repository of the installer.
	 * @param TableLinkGraph $graph The graph over the same reader.
	 *
	 * @return string|null The code of the reason to skip the link, null when it is saved.
	 */
	private function installLink(
		TableLink $link,
		?string $refusal,
		TableLinkRepository $reader,
		TableLinkGraph $graph,
	): ?string
	{
		if ($reader->findByTableCode($link->getTableCode()) !== null)
		{
			return TableLinkError::ALREADY_EXISTS;
		}

		if ($refusal !== null)
		{
			return $refusal;
		}

		$error = $graph->check($link->getTableCode(), $link->getParentTableCode());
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

	/**
	 * The presets the templates of the batch stand for on this portal right now.
	 */
	private function expandTemplates(string $batch): array
	{
		$presets = [];
		foreach ($this->templates[$batch] ?? [] as $template)
		{
			if ($template === TableLinkPresets::TEMPLATE_SMART_PROCESS)
			{
				foreach (($this->smartProcessTypeIds)() as $entityTypeId)
				{
					$presets[] = TableLinkPresets::buildSmartProcessLink((int)$entityTypeId);
				}
			}
		}

		return $presets;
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

	/**
	 * @param TableLink[] $links
	 *
	 * @return array<string, string>
	 */
	private static function getParentByTable(array $links): array
	{
		$parentByTable = [];
		foreach ($links as $link)
		{
			$parentByTable[$link->getTableCode()] = $link->getParentTableCode();
		}

		return $parentByTable;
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
