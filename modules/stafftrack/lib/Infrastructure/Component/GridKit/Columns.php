<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Component\GridKit;

final class Columns
{
	private const FLEXIBLE_COLUMN = 'TITLE';

	/** @var list<array<string, mixed>> */
	private array $columns = [];
	/** @var array<string, array{0: ?int, 1: ?int}> */
	private array $widths = [];

	public function add(
		string $id,
		string $name,
		?int $wide = null,
		?int $narrow = null,
		bool $default = true,
		?string $sort = null,
	): self
	{
		$this->columns[] = array_filter(
			[
				'id' => $id,
				'name' => $name,
				'default' => $default,
				'sort' => $sort,
				'resizeable' => false,
			],
			static fn($value) => $value !== null,
		);
		$this->widths[$id] = [$wide, $narrow ?? $wide];

		return $this;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function toArray(): array
	{
		return $this->columns;
	}

	public function css(string $wrapperSelector = '.stafftrack-gk'): string
	{
		$wide = '';
		$narrow = '';
		foreach ($this->widths as $id => [$wideWidth, $narrowWidth])
		{
			if ($id === self::FLEXIBLE_COLUMN || $wideWidth === null)
			{
				continue;
			}
			$selector = $wrapperSelector . ' .main-grid-cell-head[data-name="' . $id . '"]';
			$wide .= $selector . '{width:' . $wideWidth . 'px !important}';
			if ($narrowWidth !== null && $narrowWidth !== $wideWidth)
			{
				$narrow .= $selector . '{width:' . $narrowWidth . 'px !important}';
			}
		}

		return $wide . ($narrow === '' ? '' : '@container stafftrack-gk (max-width: 1099px){' . $narrow . '}');
	}
}
