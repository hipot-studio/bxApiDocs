<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Component\GridKit;

use Bitrix\Main\Context;

final class Feed
{
	public const SIZE = 20;

	private const MORE_ACTION = 'more';

	private int $page;

	public function __construct(
		private readonly string $pageParam,
		private readonly int $limit = self::SIZE,
	)
	{
		$request = Context::getCurrent()->getRequest();
		$this->page = $request->get('grid_action') === self::MORE_ACTION
			? max(1, (int)$request->get($this->pageParam))
			: 1
		;
	}

	public function isMore(): bool
	{
		return $this->page > 1;
	}

	public function getPage(): int
	{
		return $this->page;
	}

	public function getOffset(): int
	{
		return ($this->page - 1) * $this->limit;
	}

	public function getLimit(): int
	{
		return $this->limit;
	}

	public function getNavParamName(): string
	{
		return $this->pageParam;
	}

	public function rollBackIfEmpty(int $rowsOnPage): bool
	{
		if ($rowsOnPage === 0 && $this->page > 1)
		{
			$this->page = 1;

			return true;
		}

		return false;
	}

	public function hasNext(int $total): bool
	{
		return $this->page * $this->limit < $total;
	}
}
