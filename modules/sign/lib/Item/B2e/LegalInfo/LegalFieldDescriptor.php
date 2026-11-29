<?php

namespace Bitrix\Sign\Item\B2e\LegalInfo;

use Bitrix\Sign\Contract;
use Bitrix\Sign\Type\B2e\LegalInfo\ValueFormat;

final class LegalFieldDescriptor implements Contract\Item
{
	/**
	 * @param list<array{id: int, value: string}>|null $options
	 */
	public function __construct(
		public readonly string $code,
		public readonly ?ValueFormat $format,
		public readonly string $rawType,
		public readonly string $caption,
		public readonly bool $writable,
		public readonly ?string $signerPlaceholder,
		public readonly ?string $assigneePlaceholder,
		public readonly ?array $options,
	) {}
}
