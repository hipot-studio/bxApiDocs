<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Dto\Auth;

use Bitrix\Main\ArgumentException;
use Bitrix\Rest\Internal\Service\Admission\AdmissionCheck;

/**
 * The reason is one of RestAccessGrantEvent::REASON_* values.
 */
final class AdmissionLiftedDenialDto
{
	/**
	 * @param string $deniedBy
	 * @param string $reason
	 * @param string|null $module
	 *
	 * @throws ArgumentException
	 */
	public function __construct(
		public readonly string $deniedBy,
		public readonly string $reason,
		public readonly ?string $module,
	)
	{
		if (AdmissionCheck::tryFrom($deniedBy) === null)
		{
			throw new ArgumentException('Unknown admission check code of the lifted denial', 'deniedBy');
		}
	}

	/**
	 * Returns the lifted denial as a plain array in the authorization log format.
	 *
	 * @return array{deniedBy: string, reason: string, module: string|null}
	 */
	public function toArray(): array
	{
		return [
			'deniedBy' => $this->deniedBy,
			'reason' => $this->reason,
			'module' => $this->module,
		];
	}
}
