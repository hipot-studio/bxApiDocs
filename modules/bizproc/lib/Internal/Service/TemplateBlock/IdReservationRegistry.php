<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateChangeTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateSettingsTable;
use Bitrix\Main\ArgumentException;

final class IdReservationRegistry
{
	private const FAMILIES = ['In' => 'Inputs', 'Out' => 'Outputs', 'i' => 'ControlInputs', 'o' => 'ControlOutputs'];
	private const DESCRIPTOR_DEPTH = 21;
	private const OVERFLOW_PREFIX = 'history_';
	// Each JSON digest takes 35 bytes including quotes and a comma. Leave room for the row metadata.
	private const OVERFLOW_CHUNK_SIZE = 1700;
	private const MAX_CHUNK_BYTES = 60000;
	/**
	 * An identity takes at most ~800 bytes of a chunk: the longest ID, its state and DESCRIPTOR_DEPTH digests.
	 * 64 of them stay within the 60000 bytes kept below the 64 KB TEXT value of the settings row.
	 */
	private const CHUNK_SIZE = 64;
	private const HISTORY_PAGE_SIZE = 50;
	private array $rows = [];
	private array $ledgers = [];
	private array $overflowDigests = [];
	private array $overflowChanges = [];
	private ?array $publishedTemplates = null;

	public function __construct(private readonly int $templateId, array $baseline, bool $adoptHistory = true)
	{
		$overflowRows = [];
		foreach (WorkflowTemplateSettingsTable::getList(['filter' => ['=TEMPLATE_ID' => $templateId]])->fetchAll() as $row)
		{
			if (strncasecmp($row['NAME'], WorkflowTemplateSettingsTable::TEMPLATE_BLOCK_ID_RESERVES_PREFIX,
				strlen(WorkflowTemplateSettingsTable::TEMPLATE_BLOCK_ID_RESERVES_PREFIX)) !== 0)
			{
				continue;
			}
			$suffix = substr($row['NAME'], strlen(WorkflowTemplateSettingsTable::TEMPLATE_BLOCK_ID_RESERVES_PREFIX));
			if (str_starts_with(strtolower($suffix), self::OVERFLOW_PREFIX))
			{
				$overflowRows[] = $row;
				continue;
			}
			if (preg_match('/^[0-9a-f]{64}_/', $suffix) !== 1)
			{
				continue;
			}
			$ledger = json_decode($row['VALUE'], true);
			if (!is_array($ledger) || !is_string($ledger['definitionId'] ?? null)
				|| !isset(self::FAMILIES[$ledger['family'] ?? '']) || !is_int($ledger['frontier'] ?? null)
				|| $ledger['frontier'] < 0 || !is_array($ledger['issued'] ?? null))
			{
				throw new ArgumentException('Malformed template block identity ledger', 'TemplateBlocks');
			}
			$key = $this->name($ledger['definitionId'], $ledger['family']);
			if (preg_match('/^' . preg_quote(substr($key, 0, -1), '/') . '[0-9]+$/D', $row['NAME']) !== 1
				|| isset($this->rows[$row['NAME']]))
			{
				throw new ArgumentException('Invalid template block identity ledger name', 'TemplateBlocks');
			}
			foreach ($ledger['issued'] as $id => $state)
			{
				if (!in_array($state, ['active', 'reserved', 'retired'], true)
					|| $this->number($id, $ledger['family']) > $ledger['frontier'])
				{
					throw new ArgumentException('Malformed template block identity ledger entries', 'TemplateBlocks');
				}
			}
			foreach (['restorable' => 'retired', 'known' => 'active'] as $field => $state)
			{
				$ledger[$field] ??= [];
				if (!is_array($ledger[$field]))
				{
					throw new ArgumentException('Malformed template block identity ledger entries', 'TemplateBlocks');
				}
				foreach ($ledger[$field] as $id => $digests)
				{
					// A ledger written before the descriptor history kept a single digest of a retired identity.
					$digests = is_string($digests) ? [$digests] : $digests;
					if (($ledger['issued'][$id] ?? null) !== $state || !is_array($digests) || $digests === []
						|| !array_is_list($digests) || array_filter($digests, static fn($digest): bool =>
							!is_string($digest) || preg_match('/^[0-9a-f]{32}$/D', $digest) !== 1) !== [])
					{
						throw new ArgumentException(
							'Malformed template block identity ledger entries', 'TemplateBlocks',
						);
					}
					$ledger[$field][$id] = array_slice($digests, -self::DESCRIPTOR_DEPTH);
				}
			}
			if (isset($this->ledgers[$key]))
			{
				if ($this->ledgers[$key]['frontier'] !== $ledger['frontier']
					|| array_intersect_key($this->ledgers[$key]['issued'], $ledger['issued']) !== [])
				{
					throw new ArgumentException('Inconsistent template block identity ledger chunks', 'Id');
				}
				$this->ledgers[$key]['issued'] += $ledger['issued'];
				$this->ledgers[$key]['restorable'] += $ledger['restorable'];
				$this->ledgers[$key]['known'] += $ledger['known'];
			}
			else
			{
				$this->ledgers[$key] = $ledger;
			}
			$this->rows[$row['NAME']] = $row;
		}
		foreach ($this->ledgers as $key => $ledger)
		{
			if (!isset($this->rows[$key]))
			{
				throw new ArgumentException('Missing template block identity ledger base chunk', 'Id');
			}
		}
		foreach ($this->ledgers as $ledger)
		{
			foreach (self::FAMILIES as $family => $kind)
			{
				if (!isset($this->ledgers[$this->name($ledger['definitionId'], $family)]))
				{
					throw new ArgumentException('Incomplete template block identity ledger families', 'Id');
				}
			}
		}
		$this->loadOverflow($overflowRows);
		if ($this->rows !== [] || !$adoptHistory)
		{
			return;
		}
		$this->adopt($baseline, $baseline);
		$live = WorkflowTemplateTable::getByPrimary($templateId, ['select' => ['TEMPLATE']])->fetch();
		$this->adopt($live['TEMPLATE'] ?? [], $baseline);
		foreach (WorkflowTemplateDraftTable::getDraftsByTemplateId($templateId) as $draft)
		{
			$this->adopt($draft['TEMPLATE_DATA']['TEMPLATE'] ?? [], $baseline);
		}
		$this->adoptHistory($baseline);
	}

	/**
	 * Only the events still keeping a body are read, oldest first and a page at a time, so at most one page of
	 * bodies is held. The body itself is filtered rather than HAS_SNAPSHOT: an event written before that column
	 * carries its default while holding a body.
	 */
	private function adoptHistory(array $baseline): void
	{
		$lastId = 0;
		do
		{
			$versions = WorkflowTemplateChangeTable::query()
				->setSelect(['ID', 'SNAPSHOT'])
				->where('TEMPLATE_ID', $this->templateId)
				->where('ID', '>', $lastId)
				->whereNotNull('SNAPSHOT')
				->setOrder(['ID' => 'ASC'])
				->setLimit(self::HISTORY_PAGE_SIZE)
				->exec()
			;
			$count = 0;
			while ($version = $versions->fetch())
			{
				$lastId = (int)$version['ID'];
				$count++;
				$this->adopt($version['SNAPSHOT']['TEMPLATE'] ?? [], $baseline);
			}
		}
		while ($count === self::HISTORY_PAGE_SIZE);
	}

	private function adopt(array $snapshot, array $baseline): void
	{
		foreach ($snapshot[0]['Properties']['TemplateBlocks'] ?? [] as $definitionId => $definition)
		{
			foreach (self::FAMILIES as $family => $kind)
			{
				$key = $this->name($definitionId, $family);
				if (isset($this->ledgers[$key]) && isset($this->rows[$key]))
				{
					continue;
				}
				$this->initialize($definitionId, $family);
				$baselineFields = $baseline[0]['Properties']['TemplateBlocks'][$definitionId]['Contract'][$kind] ?? [];
				$active = $this->ids($baselineFields, $family);
				foreach ($this->ids($definition['Contract'][$kind] ?? [], $family) as $id)
				{
					$this->ledgers[$key]['frontier'] = max(
						$this->ledgers[$key]['frontier'], $this->number($id, $family),
					);
					$this->ledgers[$key]['issued'][$id] = in_array($id, $active, true) ? 'active' : 'retired';
				}
			}
		}
	}

	public function reserve(string $definitionId, string $family): string
	{
		if (!isset(self::FAMILIES[$family]) || $definitionId === '')
		{
			throw new ArgumentException('Invalid template block identity family', 'family');
		}
		$key = $this->initialize($definitionId, $family);
		$next = $this->ledgers[$key]['frontier'] + 1;
		if (!is_int($next))
		{
			throw new ArgumentException('Template block identity frontier exhausted', 'family');
		}
		$id = $family . (in_array($family, ['In', 'Out'], true) ? '_' : '') . $next;
		$this->ledgers[$key]['frontier'] = $next;
		$this->ledgers[$key]['issued'][$id] = 'reserved';
		$this->persist();

		return $id;
	}

	public function merge(array $old, array $candidate, bool $restoring = false): void
	{
		foreach ($candidate[0]['Properties']['TemplateBlocks'] ?? [] as $definitionId => $definition)
		{
			foreach (self::FAMILIES as $family => $kind)
			{
				$key = $this->initialize($definitionId, $family);
				$oldFields = $old[0]['Properties']['TemplateBlocks'][$definitionId]['Contract'][$kind] ?? [];
				$before = $this->ids($oldFields, $family);
				$after = $this->ids($definition['Contract'][$kind] ?? [], $family);
				foreach ($after as $id)
				{
					$digests = $this->ledgers[$key]['known'][$id] ?? $this->ledgers[$key]['restorable'][$id] ?? [];
					if (in_array($id, $before, true))
					{
						$digests = $this->remember($key, $id, $digests, $this->digest($oldFields, $id, $family));
					}
					else
					{
						$state = $this->ledgers[$key]['issued'][$id] ?? null;
						if ($state !== 'reserved' && !($restoring && $state !== null)
							&& !($state === 'active' && $this->isPublishedIdentity($definitionId, $kind, $family, $id))
							&& !($state === 'retired' && $this->isUnchangedRetiredIdentity(
								$key, $id, $definition['Contract'][$kind], $family))
							&& (isset($old[0]['Properties']['TemplateBlocks'][$definitionId]) || isset($this->rows[$key])))
						{
							throw new ArgumentException('Template block identity was not reserved or is retired', 'Id');
						}
					}
					$this->ledgers[$key]['frontier'] = max($this->ledgers[$key]['frontier'], $this->number($id, $family));
					$this->ledgers[$key]['issued'][$id] = 'active';
					$this->ledgers[$key]['known'][$id] = $this->remember(
						$key, $id, $digests, $this->digest($definition['Contract'][$kind], $id, $family),
					);
					unset($this->ledgers[$key]['restorable'][$id]);
				}
				foreach (array_diff($before, $after) as $id)
				{
					$this->retire($key, $id, $oldFields, $family);
				}
			}
		}
		foreach ($old[0]['Properties']['TemplateBlocks'] ?? [] as $definitionId => $definition)
		{
			if (isset($candidate[0]['Properties']['TemplateBlocks'][$definitionId]))
			{
				continue;
			}
			foreach (self::FAMILIES as $family => $kind)
			{
				$key = $this->initialize($definitionId, $family);
				foreach ($this->ids($definition['Contract'][$kind], $family) as $id)
				{
					$this->retire($key, $id, $definition['Contract'][$kind], $family);
				}
			}
		}
		$this->persist();
	}

	/**
	 * A retired identity comes back only with a descriptor it was saved with while active: that is the same
	 * element returned by the history of the editor, never a new element on an issued ID.
	 */
	private function isUnchangedRetiredIdentity(string $key, string $id, array $fields, string $family): bool
	{
		$digest = $this->digest($fields, $id, $family);

		return isset($this->overflowDigests[$key][$id][$digest])
			|| in_array($digest, $this->ledgers[$key]['restorable'][$id] ?? [], true);
	}

	private function retire(string $key, string $id, array $fields, string $family): void
	{
		$digests = $this->ledgers[$key]['known'][$id] ?? $this->ledgers[$key]['restorable'][$id] ?? [];
		$this->ledgers[$key]['issued'][$id] = 'retired';
		$this->ledgers[$key]['restorable'][$id] = $this->remember($key, $id, $digests, $this->digest($fields, $id, $family));
		unset($this->ledgers[$key]['known'][$id]);
	}

	/** Keeps the latest distinct digests, the most recent last, so an unchanged descriptor rewrites nothing. */
	private function remember(string $key, string $id, array $digests, string $digest): array
	{
		if ($digests !== [] && $digests[array_key_last($digests)] === $digest)
		{
			return $digests;
		}
		$digests = array_values(array_diff($digests, [$digest]));
		$digests[] = $digest;

		if (count($digests) > self::DESCRIPTOR_DEPTH)
		{
			$evicted = array_shift($digests);
			if (!isset($this->overflowDigests[$key][$id][$evicted]))
			{
				$this->overflowDigests[$key][$id][$evicted] = true;
				$this->overflowChanges[$key][$id] = true;
			}
		}

		return $digests;
	}

	private function digest(array $fields, string $id, string $family): string
	{
		$field = in_array($family, ['In', 'Out'], true)
			? $fields[$id]
			: array_values(array_filter($fields, static fn($port): bool => ($port['Id'] ?? null) === $id))[0];

		return substr(hash('sha256', serialize($this->canonical($field))), 0, 32);
	}

	private function canonical(mixed $value): mixed
	{
		if (!is_array($value))
		{
			return $value;
		}
		if (!array_is_list($value))
		{
			ksort($value, SORT_STRING);
		}

		return array_map(fn($item) => $this->canonical($item), $value);
	}

	private function isPublishedIdentity(string $definitionId, string $kind, string $family, string $id): bool
	{
		if ($this->publishedTemplates === null)
		{
			$live = WorkflowTemplateTable::getByPrimary($this->templateId, ['select' => ['TEMPLATE']])->fetch();
			$pilot = (new \Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\PilotVersionRepository())
				->getExecutableFields($this->templateId);
			$this->publishedTemplates = [$live['TEMPLATE'] ?? [], $pilot['TEMPLATE'] ?? []];
		}
		foreach ($this->publishedTemplates as $template)
		{
			$fields = $template[0]['Properties']['TemplateBlocks'][$definitionId]['Contract'][$kind] ?? [];
			if (in_array($id, $this->ids($fields, $family), true))
			{
				return true;
			}
		}

		return false;
	}

	private function initialize(string $definitionId, string $family): string
	{
		$key = $this->name($definitionId, $family);
		$this->ledgers[$key] ??= [
			'definitionId' => $definitionId, 'family' => $family, 'frontier' => 0, 'issued' => [], 'restorable' => [],
			'known' => [],
		];

		return $key;
	}

	private function ids(array $fields, string $family): array
	{
		return in_array($family, ['In', 'Out'], true) ? array_keys($fields) : array_column($fields, 'Id');
	}

	private function number(string $id, string $family): int
	{
		$prefix = $family . (in_array($family, ['In', 'Out'], true) ? '_' : '');
		if (preg_match('/^' . $prefix . '([0-9]+)$/D', $id, $match) !== 1)
		{
			throw new ArgumentException('Invalid template block identity', 'Id');
		}

		return (int)$match[1];
	}

	private function name(string $definitionId, string $family): string
	{
		return WorkflowTemplateSettingsTable::TEMPLATE_BLOCK_ID_RESERVES_PREFIX
			. hash('sha256', $definitionId) . '_' . $family . '_0';
	}

	private function overflowName(string $ledger, string $id, int $index): string
	{
		$prefix = WorkflowTemplateSettingsTable::TEMPLATE_BLOCK_ID_RESERVES_PREFIX;

		// Older readers skip names whose suffix does not start with the definition hash.
		return $prefix . self::OVERFLOW_PREFIX . substr($ledger, strlen($prefix), -1) . $id . '_' . $index;
	}

	private function loadOverflow(array $rows): void
	{
		$chunks = [];
		foreach ($rows as $row)
		{
			$name = $row['NAME'];
			$value = json_decode($row['VALUE'], true);
			$key = $value['ledger'] ?? null;
			$id = $value['id'] ?? null;
			$index = $value['index'] ?? null;
			$digests = $value['digests'] ?? null;
			if (strlen($row['VALUE']) > self::MAX_CHUNK_BYTES || !is_string($key) || !is_string($id)
				|| !is_int($index) || $index < 0 || !is_array($digests) || !array_is_list($digests)
				|| $digests === [] || count($digests) > self::OVERFLOW_CHUNK_SIZE
				|| !in_array($this->ledgers[$key]['issued'][$id] ?? null, ['active', 'retired'], true)
				|| $name !== $this->overflowName($key, $id, $index) || isset($this->rows[$name]))
			{
				throw new ArgumentException('Invalid template block descriptor history chunk', 'Id');
			}
			foreach ($digests as $digest)
			{
				if (!is_string($digest) || preg_match('/^[0-9a-f]{32}$/D', $digest) !== 1)
				{
					throw new ArgumentException('Invalid template block descriptor fingerprint', 'Id');
				}
			}
			$chunks[$key][$id][$index] = $digests;
			$this->rows[$name] = $row;
		}

		foreach ($chunks as $key => $identities)
		{
			foreach ($identities as $id => $identityChunks)
			{
				ksort($identityChunks, SORT_NUMERIC);
				$expectedIndex = 0;
				$history = [];
				foreach ($identityChunks as $index => $digests)
				{
					$history += array_fill_keys($digests, true);
					if ($index !== $expectedIndex++
						|| ($index < array_key_last($identityChunks) && count($digests) !== self::OVERFLOW_CHUNK_SIZE)
						|| count($history) !== $index * self::OVERFLOW_CHUNK_SIZE + count($digests))
					{
						throw new ArgumentException('Inconsistent template block descriptor history chunks', 'Id');
					}
				}
				$this->overflowDigests[$key][$id] = $history;
			}
		}
	}

	private function persist(): void
	{
		foreach ($this->ledgers as $baseName => $ledger)
		{
			$chunks = array_chunk($ledger['issued'], self::CHUNK_SIZE, true);
			foreach ($chunks === [] ? [[]] : $chunks as $index => $issued)
			{
				$name = substr($baseName, 0, -1) . $index;
				$chunk = array_replace($ledger, ['issued' => $issued]);
				foreach (['restorable', 'known'] as $field)
				{
					$chunk[$field] = array_intersect_key($ledger[$field], $issued);
					if ($chunk[$field] === [])
					{
						unset($chunk[$field]);
					}
				}
				$this->persistChunk($name, $chunk);
			}
		}
		foreach ($this->overflowChanges as $key => $identities)
		{
			foreach (array_keys($identities) as $id)
			{
				$digests = array_keys($this->overflowDigests[$key][$id]);
				foreach (array_chunk($digests, self::OVERFLOW_CHUNK_SIZE) as $index => $chunk)
				{
					$this->persistChunk($this->overflowName($key, $id, $index), [
						'ledger' => $key,
						'id' => $id,
						'index' => $index,
						'digests' => $chunk,
					]);
				}
			}
		}
		$this->overflowChanges = [];
	}

	private function persistChunk(string $name, array $chunk): void
	{
		$value = json_encode($chunk, JSON_THROW_ON_ERROR);
		if (strlen($value) > self::MAX_CHUNK_BYTES)
		{
			throw new ArgumentException('Template block identity ledger chunk is full', 'Id');
		}
		if (($this->rows[$name]['VALUE'] ?? null) === $value)
		{
			return;
		}
		$result = isset($this->rows[$name])
			? WorkflowTemplateSettingsTable::update($this->rows[$name]['ID'], ['VALUE' => $value])
			: WorkflowTemplateSettingsTable::add(['TEMPLATE_ID' => $this->templateId, 'NAME' => $name, 'VALUE' => $value]);
		if (!$result->isSuccess())
		{
			throw new \RuntimeException('Unable to persist template block identity ledger');
		}
		$this->rows[$name] = ['ID' => $this->rows[$name]['ID'] ?? $result->getId(), 'VALUE' => $value];
	}
}
