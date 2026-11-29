<?php

namespace Bitrix\Sign\Item\Protocol;

use Bitrix\Sign\Contract;

final class ProtocolPage implements Contract\Item
{
	/**
	 * @param ProtocolRow[] $rows
	 */
	public function __construct(
		public readonly ProtocolHeader $header,
		public readonly array $rows,
		public readonly ?string $nextCursor,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'header' => $this->header->toArray(),
			'rows' => array_map(static fn(ProtocolRow $row): array => $row->toArray(), $this->rows),
			'nextCursor' => $this->nextCursor,
		];
	}
}
