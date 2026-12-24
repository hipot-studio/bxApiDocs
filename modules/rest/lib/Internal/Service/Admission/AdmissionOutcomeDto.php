<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Admission;

final class AdmissionOutcomeDto
{
	public const VERDICT_NONE = 'none';

	/** @param list<LiftedDenialDto> $liftedDenials */
	public function __construct(
		public readonly ?AdmissionCheck $verdict,
		public readonly array $liftedDenials = [],
	)
	{
	}

	public function toArray(): array
	{
		return [
			'verdict' => $this->verdict?->value ?? self::VERDICT_NONE,
			'liftedDenials' => array_values(array_map(
				static fn(LiftedDenialDto $denial): array => $denial->toArray(),
				$this->liftedDenials,
			)),
		];
	}
}
