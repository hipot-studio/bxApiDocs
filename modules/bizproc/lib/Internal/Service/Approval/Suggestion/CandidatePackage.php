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
 *
 * The package also carries the version of the selection that built its candidates, so that the answer to a
 * package of an older selection is not given thresholds the current one no longer makes
 * ({@see AiRuleReconciler}). A package without the version is of {@see self::LEGACY_VERSION}.
 */
class CandidatePackage
{
	public const SALT = 'bizproc.approval.suggestions';
	public const LIFETIME = '+10 minutes';
	/** the selection without thresholds on identifiers and on fields following the time of the decisions */
	public const VERSION = 2;
	/** the selection of a package without a version */
	public const LEGACY_VERSION = 1;

	/**
	 * @param Candidate[] $candidates in the order of their labels
	 * @param string $typeKey the document type the candidates were built for, as `implode('@', $type)`
	 */
	public function sign(array $candidates, int $userId, string $typeKey): string
	{
		$payload = [
			'userId' => $userId,
			'typeKey' => $typeKey,
			'version' => self::VERSION,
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
		return $this->read($package, $userId, $typeKey)['candidates'] ?? null;
	}

	/**
	 * @return array{candidates: Candidate[], version: int}|null the candidates in the order of their labels and
	 *         the version of the selection that built them; null for the same reasons as {@see self::unsign()}
	 */
	public function read(string $package, int $userId, string $typeKey): ?array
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

		$version = $payload['version'] ?? null;

		return [
			'candidates' => $candidates,
			'version' => is_int($version) && $version > 0 ? $version : self::LEGACY_VERSION,
		];
	}
}
