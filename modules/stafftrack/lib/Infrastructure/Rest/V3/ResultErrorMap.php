<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3;

final class ResultErrorMap
{
	/**
	 * @param string[] $notFoundCodes
	 * @param string[] $accessDeniedCodes
	 * @param array<string, string> $validationFieldByCode
	 * @param string[] $conflictCodes
	 */
	public function __construct(
		public readonly array $notFoundCodes,
		public readonly array $accessDeniedCodes,
		public readonly array $validationFieldByCode,
		public readonly array $conflictCodes,
	)
	{
	}
}
