<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal;

/**
 * Activities of a template description, flattened: the journal names an activity by its Name only,
 * wherever in the tree it sits.
 */
final class TemplateActivityCatalog
{
	/** @var array<string, TemplateActivity> */
	private array $activities = [];

	private function __construct()
	{
	}

	/**
	 * @param array $tree the TEMPLATE field of a workflow template
	 */
	public static function fromTree(array $tree): self
	{
		$catalog = new self();
		$catalog->collect($tree);

		return $catalog;
	}

	public function find(string $name): ?TemplateActivity
	{
		return $this->activities[$name] ?? null;
	}

	/**
	 * @return string[]
	 */
	public function namesOfType(string $type): array
	{
		$names = [];
		foreach ($this->activities as $activity)
		{
			if (strcasecmp($activity->type, $type) === 0)
			{
				$names[] = $activity->name;
			}
		}

		return $names;
	}

	/**
	 * @return TemplateActivity[]
	 */
	public function all(): array
	{
		return array_values($this->activities);
	}

	/**
	 * @return string[]
	 */
	public function types(): array
	{
		$types = [];
		foreach ($this->activities as $activity)
		{
			$types[mb_strtolower($activity->type)] ??= $activity->type;
		}

		return array_values($types);
	}

	private function collect(array $items): void
	{
		foreach ($items as $item)
		{
			if (!is_array($item))
			{
				continue;
			}

			$name = $this->readString($item, 'Name');
			if ($name !== '' && !isset($this->activities[$name]))
			{
				$properties = is_array($item['Properties'] ?? null) ? $item['Properties'] : [];
				$title = $this->readString($properties, 'Title');
				$this->activities[$name] = new TemplateActivity(
					$name,
					$title !== '' ? $title : $name,
					$this->readString($item, 'Type'),
				);
			}

			if (is_array($item['Children'] ?? null))
			{
				$this->collect($item['Children']);
			}
		}
	}

	private function readString(array $item, string $key): string
	{
		$value = $item[$key] ?? '';

		return is_scalar($value) ? trim((string)$value) : '';
	}
}
