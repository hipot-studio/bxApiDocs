<?php

namespace Bitrix\UI\DataGrid;

/**
 * A toggle of a cell such as pin or mute, answered by the data source.
 */
final class CellAction
{
	/**
	 * @param string|null $icon a name of the Outline icon set of ui.icon-set
	 * @param bool $reorder the action changes the order of the rows, as pinning does, so the client reloads them
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $title,
		public readonly bool $active,
		public readonly ?string $icon = null,
		public readonly bool $hoverOnly = false,
		public readonly bool $reorder = false,
	)
	{
	}

	public function toArray(): array
	{
		$result = [
			'id' => $this->id,
			'title' => $this->title,
			'active' => $this->active,
		];

		if ($this->icon !== null)
		{
			$result['icon'] = $this->icon;
		}

		if ($this->hoverOnly)
		{
			$result['hoverOnly'] = true;
		}

		if ($this->reorder)
		{
			$result['reorder'] = true;
		}

		return $result;
	}
}
