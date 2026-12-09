<?php

namespace Bitrix\UI\DataGrid;

/**
 * A shortcut the cells of a column offer: an empty cell shows it in place of the value,
 * a filled one beside the value when it is marked always.
 */
final class QuickAction
{
	/**
	 * @param string|null $title the client names editor actions by the editor when it is empty
	 * @param string|null $icon a name of the Outline icon set of ui.icon-set
	 * @param bool $visible shown in an empty cell at all times, not only on hover
	 */
	public function __construct(
		public readonly string $id,
		public readonly QuickActionTarget $target,
		public readonly ?string $title = null,
		public readonly ?string $icon = null,
		public readonly bool $always = false,
		public readonly bool $visible = false,
	)
	{
	}

	public function toArray(): array
	{
		$result = [
			'id' => $this->id,
			'target' => $this->target->value,
		];

		if ($this->title !== null && $this->title !== '')
		{
			$result['title'] = $this->title;
		}

		if ($this->icon !== null)
		{
			$result['icon'] = $this->icon;
		}

		if ($this->always)
		{
			$result['always'] = true;
		}

		if ($this->visible)
		{
			$result['visible'] = true;
		}

		return $result;
	}
}
