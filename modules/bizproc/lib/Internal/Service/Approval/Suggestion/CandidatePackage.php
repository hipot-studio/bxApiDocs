<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Suggestion;

use Bitrix\Bizproc\Internal\Service\Approval\Suggestion\Dto\Candidate;
use Bitrix\Main\Security\Sign\TimeSigner;

/**
 * The candidates of the statistics as the form keeps them while the model is thinking.
 *
 * The answer of the model names the candidates by labels only, so the server has to know the very candidates
 * the labels were given to - and remembers nothing between the two requests. The candidates travel with the
 * form instead, signed for the employee and the document type they were built for and for a short while;
 * a package of another employee, of another type, stale or changed on the way is no package at all.
 */
class CandidatePackage
{
	public const SALT = 'bizproc.approval.suggestions';
	public const LIFETIME = '+10 minutes';

	/**
	 * @param Candidate[] $candidates in the order of their labels
	 * @param string $typeKey the document type the candidates were built for, as `implode('@', $type)`
	 */
	public function sign(array $candidates, int $userId, string $typeKey): string
	{
		$payload = [
			'userId' => $userId,
			'typeKey' => $typeKey,
			'candidates' => array_map(
				static fn(Candidate $candidate): array => $candidate->toArray(),
				array_values($candidates),
			),
		];

		return (new TimeSigner())->sign(
			(string)json_encode($payload, JSON_UNESCAPED_UNICODE),
			self::LIFETIME,
			self::SALT,
		);
	}

	/**
	 * @return Candidate[]|null the candidates in the order of their labels; null when the signature is not ours,
	 *                          has expired, or the package belongs to another employee or another type
	 */
	public function unsign(string $package, int $userId, string $typeKey): ?array
	{
		if ($package === '' || $userId <= 0)
		{
			return null;
		}

		try
		{
			$value = (new TimeSigner())->unsign($package, self::SALT);
		}
		catch (\Exception)
		{
			// a signature that does not match, a stale one and a malformed package are refused alike
			return null;
		}

		$payload = json_decode((string)$value, true);
		if (
			!is_array($payload)
			|| ($payload['userId'] ?? null) !== $userId
			|| ($payload['typeKey'] ?? null) !== $typeKey
			|| !is_array($payload['candidates'] ?? null)
		)
		{
			return null;
		}

		$candidates = [];
		foreach ($payload['candidates'] as $candidate)
		{
			if (!is_array($candidate))
			{
				return null;
			}

			$candidates[] = Candidate::fromArray($candidate);
		}

		return $candidates;
	}
}
