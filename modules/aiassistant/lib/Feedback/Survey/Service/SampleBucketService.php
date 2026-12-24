<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Service;

use Bitrix\AiAssistant\Feedback\Survey\Config\SurveySalt;
use Bitrix\AiAssistant\Feedback\Survey\Config\SurveyVersion;

/**
 * Splits the users of the portal into a hundred equal buckets and tells whether a user belongs to
 * the sample of a survey version.
 *
 * The bucket is derived from the salt of the survey, the user and the survey version and from
 * nothing else, so the same person stays in the sample on every device and in every chat, while a
 * new version of the survey reshuffles the audience instead of asking the same people again.
 */
final class SampleBucketService
{
	public const BUCKET_COUNT = 100;

	private ?string $salt;

	public function __construct(?string $salt = null)
	{
		$this->salt = $salt;
	}

	public function isInSample(int $userId, SurveyVersion $version): bool
	{
		if ($version->samplePercent <= 0)
		{
			return false;
		}

		if ($version->samplePercent >= self::BUCKET_COUNT)
		{
			return true;
		}

		return $this->getBucket($userId, $version) < $version->samplePercent;
	}

	public function getBucket(int $userId, SurveyVersion $version): int
	{
		$key = implode(':', [$this->getSalt(), $userId, $version->code, $version->version]);

		return (int)(hexdec(substr(sha1($key), 0, 8)) % self::BUCKET_COUNT);
	}

	private function getSalt(): string
	{
		return $this->salt ??= SurveySalt::get();
	}
}
