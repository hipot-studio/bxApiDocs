<?php

namespace Bitrix\UI\DataGrid;

final class Field
{
	public const MAX_LINES = 3;

	public readonly bool $editable;
	public readonly bool $viewer;
	/** @var EnumOption[] */
	public readonly array $options;
	/** @var CurrencyOption[] */
	public readonly array $currencies;
	public readonly int $lines;
	public readonly ?string $view;
	private array|\Closure $params;
	/** @var array<string, EnumOption>|null */
	private ?array $optionIndex = null;

	/**
	 * @param EnumOption[] $options variants of an enum field and stages of a stage field, in their order
	 * @param CurrencyOption[] $currencies currencies a money field accepts
	 * @param bool $multiple the value is a list of values of the type
	 * @param FieldFilter|null $filter the page filter field a click on the value narrows the list by;
	 *   a column without it offers no such click
	 * @param string|null $renderer the client component of a custom field
	 * @param int $lines lines of text a cell may take, from 1 to {@see self::MAX_LINES}
	 * @param string|\BackedEnum|null $view one of the looks the type offers, such as {@see UserView}
	 * @param QuickAction|null $quickAction a shortcut the cells offer
	 * @param array|\Closure $params data the client module of a custom type needs, passed as it is;
	 *   a closure returning the array defers building it until the schema goes to the client
	 * @param bool $hidden the column is out of the grid until the user turns it on in the column settings
	 * @param ColumnSection|null $section the group of the column in the column settings
	 * @param bool $groupable the rows can be grouped by the values of the field ({@see GroupedDataSource})
	 * @param string|null $emptyGroupTitle the name of the group of the rows without a value, such as «No project»
	 * @param Aggregate|null $aggregate the total of the field the header of a group shows under it
	 * @param bool $viewer a file of the field opens in ui.viewer, by the attributes of {@see Value::file()} or
	 *   else by its address and name; a picture shows itself as the icon of the file. Only for {@see CellType::File}
	 * @param string|null $hint what the sign beside the title of the column tells on hover and on focus; plain text
	 * @param bool $hintHtml the hint is markup of the module itself, shown as it is: whatever the module puts in it
	 *   from users or other sources it encodes on its own ({@see \Bitrix\Main\Text\HtmlFilter::encode()})
	 * @param bool $locked the user cannot hide the column: it stays in the grid whatever $hidden and the settings say
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $title,
		public readonly CellType $type,
		public readonly bool $sortable = false,
		public readonly ?int $width = null,
		bool $editable = false,
		array $options = [],
		array $currencies = [],
		public readonly bool $multiple = false,
		public readonly ?FieldFilter $filter = null,
		public readonly ?string $renderer = null,
		int $lines = 1,
		string|\BackedEnum|null $view = null,
		public readonly ?QuickAction $quickAction = null,
		array|\Closure $params = [],
		public readonly bool $hidden = false,
		public readonly ?ColumnSection $section = null,
		public readonly bool $groupable = false,
		public readonly ?string $emptyGroupTitle = null,
		public readonly ?Aggregate $aggregate = null,
		bool $viewer = false,
		public readonly ?string $hint = null,
		public readonly bool $hintHtml = false,
		public readonly bool $locked = false,
	)
	{
		$this->viewer = $viewer && $type === CellType::File;
		$this->params = $params;
		$this->view = $view instanceof \BackedEnum ? (string)$view->value : $view;
		$this->editable = $editable && $type->isEditable() && !$multiple;
		$this->lines = min(max(1, $lines), self::MAX_LINES);
		$this->options = array_values($options);
		$this->currencies = array_values($currencies);
	}

	public function getParams(): array
	{
		if ($this->params instanceof \Closure)
		{
			$this->params = (array)($this->params)();
		}

		return $this->params;
	}

	public function getOption(string $id): ?EnumOption
	{
		if ($this->optionIndex === null)
		{
			$this->optionIndex = [];
			foreach ($this->options as $option)
			{
				// the first of the options with one id wins, as the search through the list found it
				$this->optionIndex[$option->id] ??= $option;
			}
		}

		return $this->optionIndex[$id] ?? null;
	}

	public function acceptsCurrency(string $currency): bool
	{
		if (empty($this->currencies))
		{
			return $currency !== '';
		}

		foreach ($this->currencies as $option)
		{
			if ($option->id === $currency)
			{
				return true;
			}
		}

		return false;
	}

	public function toArray(): array
	{
		$result = [
			'id' => $this->id,
			'title' => $this->title,
			'type' => $this->type->value,
			'sortable' => $this->sortable,
		];

		if ($this->width !== null)
		{
			$result['width'] = $this->width;
		}

		if ($this->editable)
		{
			$result['editable'] = true;
		}

		if (!empty($this->options))
		{
			$result['options'] = array_map(static fn(EnumOption $option) => $option->toArray(), $this->options);
		}

		if (!empty($this->currencies))
		{
			$result['currencies'] = array_map(static fn(CurrencyOption $option) => $option->toArray(), $this->currencies);
		}

		if ($this->multiple)
		{
			$result['multiple'] = true;
		}

		if ($this->filter !== null)
		{
			$result['filter'] = $this->filter->toArray();
		}

		if ($this->renderer !== null)
		{
			$result['renderer'] = $this->renderer;
		}

		if ($this->lines > 1)
		{
			$result['lines'] = $this->lines;
		}

		if ($this->view !== null && $this->view !== '')
		{
			$result['view'] = $this->view;
		}

		if ($this->quickAction !== null)
		{
			$result['quickAction'] = $this->quickAction->toArray();
		}

		if ($this->hidden)
		{
			$result['hidden'] = true;
		}

		if ($this->section !== null)
		{
			$result['section'] = $this->section->toArray();
		}

		if ($this->groupable)
		{
			$result['groupable'] = true;
		}

		if ($this->emptyGroupTitle !== null && $this->emptyGroupTitle !== '')
		{
			$result['emptyGroupTitle'] = $this->emptyGroupTitle;
		}

		if ($this->aggregate !== null)
		{
			$result['aggregate'] = $this->aggregate->value;
		}

		if ($this->viewer)
		{
			$result['viewer'] = true;
		}

		if ($this->hint !== null && $this->hint !== '')
		{
			$result['hint'] = $this->hint;
			if ($this->hintHtml)
			{
				$result['hintHtml'] = true;
			}
		}

		if ($this->locked)
		{
			$result['locked'] = true;
		}

		$params = $this->getParams();
		if (!empty($params))
		{
			$result['params'] = $params;
		}

		return $result;
	}
}
