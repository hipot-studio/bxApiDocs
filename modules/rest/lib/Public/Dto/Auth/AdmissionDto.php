<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Dto\Auth;

use Bitrix\Main\ArgumentException;
use Bitrix\Rest\Internal\Service\Admission\AdmissionCheck;

/**
 * VERDICT_NONE appears only in toArray(); on input "no check granted access" is null.
 */
final class AdmissionDto
{
	public const VERDICT_NONE = 'none';

	/** @var list<AdmissionLiftedDenialDto> */
	public readonly array $liftedDenials;

	/**
	 * @param string|null $verdict
	 * @param array<AdmissionLiftedDenialDto> $liftedDenials
	 *
	 * @throws ArgumentException
	 */
	public function __construct(
		public readonly ?string $verdict,
		array $liftedDenials = [],
	)
	{
		if ($verdict !== null && AdmissionCheck::tryFrom($verdict) === null)
		{
			throw new ArgumentException('Unknown admission verdict code', 'verdict');
		}

		foreach ($liftedDenials as $denial)
		{
			if (!$denial instanceof AdmissionLiftedDenialDto)
			{
				throw new ArgumentException('Lifted denial must be an AdmissionLiftedDenialDto', 'liftedDenials');
			}
		}

		$this->liftedDenials = array_values($liftedDenials);
	}

	/**
	 * Returns the admission outcome as a plain array in the authorization log format.
	 *
	 * @return array{
	 *     verdict: string,
	 *     liftedDenials: list<array{deniedBy: string, reason: string, module: string|null}>
	 * }
	 */
	public function toArray(): array
	{
		return [
			'verdict' => $this->verdict ?? self::VERDICT_NONE,
			'liftedDenials' => array_map(
				static fn(AdmissionLiftedDenialDto $denial): array => $denial->toArray(),
				$this->liftedDenials,
			),
		];
	}
}
