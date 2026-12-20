<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

final class ResetTransportResult extends Result
{
	public function __construct(Result $result, private readonly ?string $retryAfter)
	{
		parent::__construct();
		$this->setData($result->getData());
		$this->addErrors($result->getErrors());
	}

	public function getRetryAfter(): ?string
	{
		return $this->retryAfter;
	}

	public static function validateRetryAfter(mixed $value): ?string
	{
		if (!is_string($value) || strlen($value) > 64)
		{
			return null;
		}
		if (preg_match('/\A[0-9]+\z/', $value) === 1)
		{
			return $value;
		}
		$datePattern = '/\A[A-Za-z]{3}, [0-9]{2} [A-Za-z]{3} [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT\z/';
		if (preg_match($datePattern, $value) !== 1)
		{
			return null;
		}
		$format = 'D, d M Y H:i:s \\G\\M\\T';
		try
		{
			$date = new DateTime($value, $format, new \DateTimeZone('GMT'));
		}
		catch (\Bitrix\Main\ObjectException)
		{
			return null;
		}

		return $date->format($format) === $value ? $value : null;
	}
}
