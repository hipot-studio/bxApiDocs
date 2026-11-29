<?php

declare(strict_types=1);

namespace Bitrix\Vote\Integration\Im;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

final class PollResumeDeadline
{
	public static function canonicalize(?string $value): Result
	{
		if ($value === null)
		{
			return (new Result())->setData(['deadline' => null, 'canonical' => null]);
		}
		if (preg_match(
			'/^[0-9]{4}-[0-9]{2}-[0-9]{2}[Tt](?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]'
			. '(?:\.[0-9]+)?(?:[Zz]|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])$/D',
			$value,
		) !== 1)
		{
			return self::invalid();
		}
		try
		{
			$moment = new \DateTimeImmutable($value);
			$errors = \DateTimeImmutable::getLastErrors();
			if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
			{
				return self::invalid();
			}
		}
		catch (\Exception)
		{
			return self::invalid();
		}
		$deadline = DateTime::createFromTimestamp($moment->getTimestamp());

		return (new Result())->setData([
			'deadline' => $deadline,
			'canonical' => gmdate('Y-m-d\TH:i:s\Z', $deadline->getTimestamp()),
		]);
	}

	public static function validate(?DateTime $deadline, DateTime $now): Result
	{
		if ($deadline !== null && (
			$deadline->getTimestamp() <= $now->getTimestamp()
			|| $deadline->getTimestamp() > (clone $now)->add('1Y')->getTimestamp()
		))
		{
			return self::invalid();
		}

		return new Result();
	}

	private static function invalid(): Result
	{
		Loc::loadMessages(__DIR__ . '/ImVote.php');

		return (new Result())->addError(new Error(
			Loc::getMessage('VOTE_INTEGRATION_IM_DEADLINE_INVALID'),
			'DEADLINE_INVALID',
			['field' => 'deadline'],
		));
	}
}
