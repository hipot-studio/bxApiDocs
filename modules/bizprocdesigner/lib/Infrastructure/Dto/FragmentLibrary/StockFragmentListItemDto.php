<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Infrastructure\Dto\FragmentLibrary;

use Bitrix\Bizproc\Workflow\Template\Fragment\Stock\StockFragment;
use JsonSerializable;

/**
 * A stock fragment as the library shows it (DTO-11). Its identifier is the code of the package and never a
 * number, which is what tells it from a fragment of the library on the client. The verdicts are constants and
 * not counted for the reader: a stock fragment belongs to the module, so nobody renames, shares or removes it,
 * the administrator included.
 *
 * The content of the package has no field here, as the envelope of a fragment of the library has none: the
 * only way out for it is the prepared insertion.
 */
final class StockFragmentListItemDto implements JsonSerializable
{
	public function __construct(
		public readonly string $id,
		public readonly string $name,
		public readonly string $description,
		public readonly int $nodeCount,
	)
	{}

	public static function fromStockFragment(StockFragment $fragment): self
	{
		return new self(
			id: $fragment->code,
			name: $fragment->name,
			description: $fragment->description,
			nodeCount: $fragment->nodeCount(),
		);
	}

	public function jsonSerialize(): array
	{
		return [
			'id' => $this->id,
			'name' => $this->name,
			'description' => $this->description,
			'nodeCount' => $this->nodeCount,
			'isStock' => true,
			'canEdit' => false,
			'canDelete' => false,
		];
	}
}
