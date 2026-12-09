<?php

namespace Bitrix\UI\DataGrid;

/**
 * An action on the selected rows the data source runs, see {@see GroupActionDataSource}.
 * The grid draws its control, asks the question when there is one and runs the action
 * in steps with a progress bar.
 */
final class GroupAction
{
	/**
	 * @param GroupActionControl|null $control what the action asks for before it runs
	 * @param string|null $icon a name of the Outline icon set of ui.icon-set
	 * @param bool $dangerous the action destroys data, as a deletion does
	 * @param string|bool $confirm a question to confirm first; true asks the common one
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $title,
		public readonly ?GroupActionControl $control = null,
		public readonly ?string $icon = null,
		public readonly bool $dangerous = false,
		public readonly string|bool $confirm = false,
	)
	{
	}

	public function toArray(): array
	{
		$result = [
			'id' => $this->id,
			'title' => $this->title,
		];

		if ($this->icon !== null)
		{
			$result['icon'] = $this->icon;
		}

		if ($this->dangerous)
		{
			$result['dangerous'] = true;
		}

		if ($this->control !== null)
		{
			$result['control'] = $this->control->toArray();
		}

		if ($this->confirm !== false && $this->confirm !== '')
		{
			$result['confirm'] = $this->confirm;
		}

		return $result;
	}
}
