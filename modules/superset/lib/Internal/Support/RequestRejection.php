<?php

namespace Bitrix\Superset\Internal\Support;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Superset\Internal\HttpStatus;
use Bitrix\Superset\Internal\RequestResult;

final class RequestRejection
{
	public const CODE = 'request_rejected';
	private const FALLBACK_MESSAGE = 'The BI request was rejected. Check the request arguments and try again.';
	private const ERROR_TYPES = [
		'SYNTAX_ERROR',
		'COLUMN_DOES_NOT_EXIST_ERROR',
		'TABLE_DOES_NOT_EXIST_ERROR',
		'SCHEMA_DOES_NOT_EXIST_ERROR',
	];
	/**
	 * The reasons of the fields of a refused dataset that are safe to tell: see findFieldReasons().
	 */
	private const FIELD_REASONS = [
		'table' => [
			'/^Dataset [^<\r\n]{1,250} already exists$/uD',
			'/^Table \[[^<\r\n]{1,250}\] could not be found, please double check your database connection, '
				. 'schema, and table name$/uD',
		],
		'database' => ['/^Database does not exist$/D'],
		'catalog' => ['/^Only the default catalog is supported for this connection$/D'],
	];

	public static function fromResponse(RequestResult $requestResult, ?array $body): ?Result
	{
		if (ActAs::isTableAccessDenied($body))
		{
			return null;
		}

		$status = $requestResult->getHttpStatus();
		$errors = $body['errors'] ?? null;
		if ($errors === null && $status === HttpStatus::UNPROCESSABLE_ENTITY)
		{
			$reason = self::findFieldReasons($body['message'] ?? null);

			return $reason === null
				? null
				: self::create($reason, $status)->setData([
					'httpStatus' => $status,
					'requestResult' => $requestResult,
					'sourceError' => SupersetSourceError::fromBody($body),
				])
			;
		}
		if (!is_array($errors) || $errors === [] || in_array($status, [401, 403, 404], true))
		{
			return null;
		}

		// Only the query error marks a fault of the query: the service refuses a dataset with the status it always
		// did, 500 included. A fault of the query is not a failure of the service and must not move the portal to
		// SUPERSET_STATUS_ERROR.
		$queryError = self::findQueryError($errors);
		if ($queryError !== null)
		{
			$declaredStatus = $status >= HttpStatus::BAD_REQUEST && $status < HttpStatus::INTERNAL_SERVER_ERROR
				? $status
				: HttpStatus::UNPROCESSABLE_ENTITY
			;

			return self::create($queryError, $declaredStatus)
				->setData([
					'httpStatus' => $declaredStatus,
					'requestResult' => $requestResult,
					'sourceError' => SupersetSourceError::fromBody($body),
				])
			;
		}

		if ($status < HttpStatus::BAD_REQUEST || $status >= HttpStatus::INTERNAL_SERVER_ERROR)
		{
			return null;
		}

		foreach ($errors as $error)
		{
			if (!is_array($error) || !in_array($error['error_type'] ?? null, self::ERROR_TYPES, true))
			{
				return null;
			}
		}

		$firstError = reset($errors);
		$message = $firstError['message'] ?? null;

		return self::create(is_string($message) ? $message : null, $requestResult->getHttpStatus())
			->setData([
				'httpStatus' => $requestResult->getHttpStatus(),
				'requestResult' => $requestResult,
				'sourceError' => SupersetSourceError::fromBody($body),
			])
		;
	}

	/** A query refusal from refresh, interpreted after the caller restored the previous source. */
	public static function fromDatasetRefresh(RequestResult $requestResult, ?array $body): ?Result
	{
		if (ActAs::isTableAccessDenied($body))
		{
			return null;
		}
		$known = self::fromResponse($requestResult, $body);
		if ($known !== null)
		{
			// The proxy prefers requestResult over httpStatus; do not send the original 500 with a query refusal.
			return self::create(
				$known->getError()?->getMessage(),
				$known->getData()['httpStatus'],
				$known->getData()['sourceError'],
			);
		}
		if ($requestResult->getHttpStatus() !== HttpStatus::INTERNAL_SERVER_ERROR)
		{
			return null;
		}
		foreach (is_array($body['errors'] ?? null) ? $body['errors'] : [] as $error)
		{
			if (
				!is_array($error) || ($error['error_type'] ?? null) !== 'GENERIC_DB_ENGINE_ERROR'
				|| !is_string($error['message'] ?? null)
			)
			{
				continue;
			}
			if (preg_match(
				'/^(?:trino error: )?TrinoUserError\(type=USER_ERROR, name=COLUMN_NOT_FOUND, '
					. 'message="(.+)"(?:, query_id=[A-Za-z0-9_]+)?\)$/D',
				$error['message'],
				$matches,
			) === 1)
			{
				return self::create(
					$matches[1], HttpStatus::UNPROCESSABLE_ENTITY, SupersetSourceError::fromBody($body),
				);
			}
		}

		return null;
	}

	/**
	 * A newer BI service keeps message and error_type of a refused query as they were and adds its type and text
	 * under extra.query_error; an earlier one does not, and the errors are then read as before.
	 */
	private static function findQueryError(array $errors): ?string
	{
		foreach ($errors as $error)
		{
			$queryError = is_array($error) && is_array($error['extra'] ?? null)
				? ($error['extra']['query_error'] ?? null)
				: null;
			if (
				is_array($queryError)
				&& in_array($queryError['type'] ?? null, self::ERROR_TYPES, true)
				&& is_string($queryError['message'] ?? null)
			)
			{
				return $queryError['message'];
			}
		}

		return null;
	}

	/**
	 * Superset refuses an invalid dataset with 422 and the reasons of its fields under `message`, without `errors`.
	 * Only the reasons below are told: they name what the caller chose (the name of the dataset, the table) and
	 * nothing it may not see. Any other reason, such as the text of an SQL error or a refused access under `sql`,
	 * keeps the previous answer.
	 */
	private static function findFieldReasons(mixed $message): ?string
	{
		if (!is_array($message) || $message === [])
		{
			return null;
		}

		$reasons = [];
		foreach ($message as $field => $texts)
		{
			if (!is_string($field) || !isset(self::FIELD_REASONS[$field]) || !is_array($texts) || $texts === [])
			{
				return null;
			}
			foreach ($texts as $text)
			{
				if (!is_string($text) || !self::isKnownReason($field, $text))
				{
					return null;
				}
			}
			$reasons[] = $field . ': ' . implode(' ', $texts);
		}

		return implode('; ', $reasons);
	}

	private static function isKnownReason(string $field, string $text): bool
	{
		foreach (self::FIELD_REASONS[$field] as $pattern)
		{
			if (preg_match($pattern, $text) === 1)
			{
				return true;
			}
		}

		return false;
	}

	public static function create(?string $message, int $httpStatus, ?array $sourceError = null): Result
	{
		$message = trim($message ?? '');
		if ($message === '' || mb_strlen($message) > 500 || strpbrk($message, "<\r\n") !== false)
		{
			$message = self::FALLBACK_MESSAGE;
		}

		return (new Result())->addError(new Error($message, self::CODE))->setData([
			'httpStatus' => $httpStatus,
			'sourceError' => $sourceError ?? SupersetSourceError::normalize(null),
		]);
	}
}
