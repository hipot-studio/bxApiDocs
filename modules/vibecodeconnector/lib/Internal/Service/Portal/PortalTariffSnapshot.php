<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Portal;

use Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24\PortalTariffProvider;

final readonly class PortalTariffSnapshot
{
	private function __construct(
		public string $code,
		public string $family,
	) {
	}

	public static function fromCode(string $current): self
	{
		$code = PortalTariffProvider::normalizeCode($current);

		return new self($code, PortalTariffProvider::getFamily($code));
	}

	public function toArray(): array
	{
		return [
			'code' => $this->code,
			'family' => $this->family,
		];
	}
}
