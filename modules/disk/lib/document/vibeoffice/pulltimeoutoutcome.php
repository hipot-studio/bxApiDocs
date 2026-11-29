<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Main\Error;

final class PullTimeoutOutcome
{
	public const LOADING = 'pull-loading';
	public const FAILED = 'pull-timeout';
	public const MAX_RETRY_AFTER = 60;

	/**
	 * @param Error[] $errors
	 */
	public static function decide(array $errors, bool $hasValidMark, ?string $retryUrl): ?string
	{
		if (self::find($errors, OpenFailureCode::PullTimeout) !== null)
		{
			return !$hasValidMark && $retryUrl !== null && self::retryDelay($errors) !== null
				? self::LOADING
				: self::FAILED;
		}

		if ($hasValidMark && self::find($errors, OpenFailureCode::PullFailed) !== null)
		{
			return self::FAILED;
		}

		return null;
	}

	/**
	 * @param Error[] $errors
	 */
	public static function diagnostic(array $errors, bool $hasValidMark, ?string $retryUrl): ?array
	{
		$outcome = self::decide($errors, $hasValidMark, $retryUrl);
		if ($outcome === null)
		{
			return null;
		}

		$data = self::find($errors, OpenFailureCode::PullTimeout)?->getCustomData();
		$retryAfter = is_array($data) ? ($data['retryAfter'] ?? null) : null;

		return [
			'retry_scheduled' => $outcome === self::LOADING,
			'retry_reason' => match (true)
			{
				$hasValidMark => 'already_retried',
				$retryUrl === null => 'retry_target_missing',
				self::retryDelay($errors) === null => 'retry_after_unusable',
				default => 'retry_after_valid',
			},
			'retry_after_s' => is_int($retryAfter) && $retryAfter > 0 ? $retryAfter : null,
			'retry_target_available' => $retryUrl !== null,
			'open_attempt_kind' => $hasValidMark ? 'pull_retry' : 'first',
			'screen_kind' => $outcome,
		];
	}

	/**
	 * @param Error[] $errors
	 */
	public static function retryDelay(array $errors): ?int
	{
		$error = self::find($errors, OpenFailureCode::PullTimeout);
		$retryAfter = $error?->getCustomData()['retryAfter'] ?? null;
		if (!is_int($retryAfter) || $retryAfter < 1 || $retryAfter > self::MAX_RETRY_AFTER)
		{
			return null;
		}

		return $retryAfter;
	}

	/**
	 * @param Error[] $errors
	 */
	private static function find(array $errors, OpenFailureCode $code): ?Error
	{
		foreach ($errors as $error)
		{
			if ($error instanceof Error && $error->getCode() === $code->value)
			{
				return $error;
			}
		}

		return null;
	}
}
