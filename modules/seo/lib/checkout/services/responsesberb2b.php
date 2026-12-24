<?php

namespace Bitrix\Seo\Checkout\Services;

use Bitrix\Main\Error;
use Bitrix\Seo\Checkout\Response;

/**
 * Unwraps the seoproxy envelope {data, errors: {code, message, retryAfter?}} of checkout.sberb2b.* methods.
 */
class ResponseSberb2b extends Response
{
	public const TYPE_CODE = 'sberb2b';

	public const ERROR_EMPTY_RESPONSE = 'SBERB2B_EMPTY_RESPONSE';
	public const ERROR_UNKNOWN = 'SBERB2B_ERROR';
	public const ERROR_RATE_LIMIT = 'SBERB2B_RATE_LIMIT';
	public const ERROR_REAUTH_REQUIRED = 'SBERB2B_REAUTH_REQUIRED';
	public const ERROR_SERVER_ERROR = 'SBERB2B_SERVER_ERROR';
	public const ERROR_TRANSPORT = 'SBERB2B_TRANSPORT';
	public const ERROR_NOT_CONFIGURED = 'SBERB2B_NOT_CONFIGURED';

	public function parse($data)
	{
		if (!is_array($data) || (!array_key_exists('data', $data) && empty($data['errors'])))
		{
			$this->addError(new Error('Empty response from seoproxy', self::ERROR_EMPTY_RESPONSE));

			return;
		}

		$error = $this->extractError($data['errors'] ?? null);
		if ($error)
		{
			$this->addError($error);
		}

		$this->setData(is_array($data['data'] ?? null) ? $data['data'] : []);
	}

	public function getErrorCode(): ?string
	{
		$error = $this->getErrors()[0] ?? null;
		if (!$error)
		{
			return null;
		}

		$code = (string)$error->getCode();

		return $code !== '' ? $code : null;
	}

	/**
	 * Seconds to wait before the next call, passed by seoproxy with the rate limit error.
	 */
	public function getRetryAfter(): ?int
	{
		foreach ($this->getErrors() as $error)
		{
			$customData = $error->getCustomData();
			if (is_array($customData) && isset($customData['retryAfter']))
			{
				return (int)$customData['retryAfter'];
			}
		}

		return null;
	}

	private function extractError(mixed $errors): ?Error
	{
		if (empty($errors) || !is_array($errors))
		{
			return null;
		}

		if (array_is_list($errors))
		{
			$errors = is_array($errors[0]) ? $errors[0] : [];
		}

		$retryAfter = $errors['retryAfter'] ?? null;
		$customData = is_numeric($retryAfter) && (int)$retryAfter >= 0 ? ['retryAfter' => (int)$retryAfter] : null;

		return new Error(
			(string)($errors['message'] ?? 'Sber API error'),
			(string)($errors['code'] ?? self::ERROR_UNKNOWN) ?: self::ERROR_UNKNOWN,
			$customData,
		);
	}
}
