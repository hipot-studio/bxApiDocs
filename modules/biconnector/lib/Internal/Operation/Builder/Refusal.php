<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder;

use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Integration\Superset\Integrator\ActAsFailure;
use Bitrix\BIConnector\Integration\Superset\Integrator\SourceError;
use Bitrix\BIConnector\Integration\Superset\Integrator\Request\IntegratorResponse;
use Bitrix\BIConnector\Superset\Logger\AiToolsLogger;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Refusals the builder operations share, worded as the refusals of the MCP tools
 * (BiToolBehaviour) so that a tool answers the same on either path.
 *
 * The structural part of a refusal travels in Result::getData(), never in the custom data of the error.
 */
final class Refusal
{
	public const UNAVAILABLE_DASHBOARD_MESSAGE =
		'Dashboard is temporarily unavailable. Try again in a moment, or pick another report.'
	;
	public const UNAVAILABLE_BI_MESSAGE =
		'The BI request could not be completed right now: the BI service may be busy or still syncing. '
		. 'Try again in a moment.'
	;
	public const REQUEST_REJECTED_MESSAGE = 'The BI request was rejected. Check the request arguments and try again.';
	private const REASON_RIGHTS_TARIFF = 'rightsTariff';
	// Longest refusal the API composes is a couple of sentences plus a value list.
	private const MAX_REFUSAL_LENGTH = 500;
	// Integrator\Sender::parseJsonResponse() wraps a body it could not decode into an error of its own.
	private const UNPARSED_RESPONSE_PREFIX = 'Could not parse server response';
	// A newer BI service marks a chart refused for its query with the type and the text under extra.query_error.
	private const QUERY_ERROR_TYPES = [
		'SYNTAX_ERROR',
		'COLUMN_DOES_NOT_EXIST_ERROR',
		'TABLE_DOES_NOT_EXIST_ERROR',
		'SCHEMA_DOES_NOT_EXIST_ERROR',
	];

	/**
	 * The client's arguments are refused by a helper that describes the refusal in the custom data
	 * of its error; that description moves into the data of the result.
	 */
	public static function invalidArgument(Result $refused): Result
	{
		$error = $refused->getErrors()[0];
		$payload = $error->getCustomData();

		$result = (new Result())
			->addError(new Error($error->getMessage(), FailureCode::InvalidArgument->value))
			->setData(is_array($payload) ? $payload : [])
		;

		return self::withSourceError($result, $refused->getData()['sourceError'] ?? null);
	}

	public static function error(FailureCode $code, string $message): Result
	{
		return (new Result())->addError(new Error($message, $code->value));
	}

	public static function withSourceError(Result $result, ?array $sourceError): Result
	{
		if ($sourceError === null)
		{
			return $result;
		}

		$code = $result->getError()?->getCode();
		$sourceError = in_array($code, [FailureCode::AccessDenied->value, FailureCode::FeatureDisabled->value], true)
			? null
			: $sourceError
		;

		return $result->setData(array_replace(
			$result->getData(), ['sourceError' => SourceError::normalize($sourceError)],
		));
	}

	/**
	 * A recognized `400` keeps its refusal class and the API message;
	 * anything else is masked as a temporarily unavailable dashboard.
	 */
	public static function integratorFailure(IntegratorResponse $response, array $context): Result
	{
		$errors = $response->getErrors();
		$actAsRefusal = self::actAsFailure($errors, $context);
		if ($actAsRefusal !== null)
		{
			return self::withSourceError($actAsRefusal, $response->getSourceError());
		}
		$rejection = self::requestRejected($errors, $context);
		if ($rejection !== null)
		{
			return self::withSourceError($rejection, $response->getSourceError());
		}

		$message = trim(($errors[0] ?? null)?->getMessage() ?? '');
		if (
			$response->getStatus() !== IntegratorResponse::STATUS_BAD_REQUEST
			|| !self::isRecognizedRefusal($message)
		)
		{
			return self::withSourceError(self::unavailableDashboard($errors, $context), $response->getSourceError());
		}

		AiToolsLogger::logWarning($errors, $context);

		return self::withSourceError(self::error(FailureCode::DomainRule, $message), $response->getSourceError());
	}

	/**
	 * A request Superset could not run as the actor is not transient: the client must not be told to retry.
	 * An outdated box is FeatureDisabled, told by ActAsFailure::OUTDATED_INSTANCE_MESSAGE from BI Builder switched
	 * off (see isOutdatedInstance()); the rights of the tables and act-as itself are AccessDenied.
	 *
	 * @param Error[] $errors
	 * @return Result|null The refusal, or null when the errors say nothing about act-as.
	 */
	public static function actAsFailure(array $errors, array $context): ?Result
	{
		$message = ActAsFailure::findMessage($errors);
		if ($message === null)
		{
			return null;
		}

		AiToolsLogger::logErrors($errors, $context);

		return self::error(
			ActAsFailure::isOutdatedInstance($errors) ? FailureCode::FeatureDisabled : FailureCode::AccessDenied,
			$message,
		);
	}

	/**
	 * The plan has BI Builder but not the BI rights. The code is FeatureDisabled as for BI Builder switched off;
	 * the marker in the data tells the two apart (see isRightsTariff()), the client text is chosen by the caller.
	 */
	public static function rightsTariff(): Result
	{
		return self::error(FailureCode::FeatureDisabled, 'The plan has no BI rights.')
			->setData(['reason' => self::REASON_RIGHTS_TARIFF])
		;
	}

	public static function isRightsTariff(Result $refused): bool
	{
		$error = $refused->getErrors()[0] ?? null;

		return $error !== null
			&& $error->getCode() === FailureCode::FeatureDisabled->value
			&& ($refused->getData()['reason'] ?? null) === self::REASON_RIGHTS_TARIFF
		;
	}

	public static function isOutdatedProxy(Result $refused): bool
	{
		$error = $refused->getErrors()[0] ?? null;

		return $error !== null
			&& $error->getCode() === FailureCode::FeatureDisabled->value
			&& $error->getMessage() === ActAsFailure::SQL_UPDATE_PROXY_MESSAGE;
	}

	/**
	 * Whether a refusal is the one of a box older than reading as the actor requires: the code is FeatureDisabled
	 * as for BI Builder switched off, while the reason and what to do about it differ.
	 */
	public static function isOutdatedInstance(Result $refused): bool
	{
		$error = $refused->getErrors()[0] ?? null;

		return $error !== null
			&& $error->getCode() === FailureCode::FeatureDisabled->value
			&& $error->getMessage() === ActAsFailure::OUTDATED_INSTANCE_MESSAGE
		;
	}

	/**
	 * A failed read of dashboard data (overview, filter values), worded as
	 * BiToolBehaviour::dashboardReadFailureException(): read as the person, a `403`/`404` is a refusal,
	 * not a dashboard to wait for.
	 */
	public static function dashboardReadFailure(IntegratorResponse $response, array $context): Result
	{
		$errors = $response->getErrors();
		if (
			ActAsFailure::findMessage($errors) === null
			&& ActAsFailure::isDashboardRefused($response)
			&& Feature::isTablePermissionsEnabled()
		)
		{
			AiToolsLogger::logErrors($errors, $context);

			return self::error(FailureCode::AccessDenied, ActAsFailure::DASHBOARD_ACCESS_DENIED_MESSAGE);
		}

		return self::integratorFailure($response, $context);
	}

	/**
	 * @param Error[] $errors
	 */
	public static function unavailableDashboard(array $errors, array $context, ?array $sourceError = null): Result
	{
		AiToolsLogger::logWarning($errors, $context);

		$result = self::error(FailureCode::Unavailable, self::UNAVAILABLE_DASHBOARD_MESSAGE);

		return self::withSourceError($result, $sourceError);
	}

	/**
	 * A failure of BI Builder or of its storage where no dashboard is to blame, as unavailableBiException()
	 * of the tools words it: a refusal of act-as keeps its own answer, see actAsFailure().
	 *
	 * @param Error[] $errors
	 */
	public static function unavailableBi(array $errors, array $context, ?array $sourceError = null): Result
	{
		$actAsRefusal = self::actAsFailure($errors, $context);
		if ($actAsRefusal !== null)
		{
			return $actAsRefusal;
		}

		AiToolsLogger::logWarning($errors, $context);

		$result = self::error(FailureCode::Unavailable, self::UNAVAILABLE_BI_MESSAGE);

		return self::withSourceError($result, $sourceError);
	}

	/** @param Error[] $errors */
	public static function requestRejected(array $errors, array $context): ?Result
	{
		foreach ($errors as $error)
		{
			if ($error->getCode() !== 'request_rejected')
			{
				continue;
			}

			AiToolsLogger::logWarning($errors, $context);
			$message = $error->getMessage();
			if (trim($message) === '' || mb_strlen($message) > 500 || strpbrk($message, "<\r\n") !== false)
			{
				$message = self::REQUEST_REJECTED_MESSAGE;
			}

			return self::error(FailureCode::InvalidArgument, $message);
		}

		return null;
	}

	/** @return array{code: string, message: string, sourceError: array}|null */
	public static function chartError(array $chart, array $context): ?array
	{
		if (!empty($chart['stats_omitted']) || ActAsFailure::isChartAccessDenied($chart))
		{
			return null;
		}

		$failure = false;
		$sourceErrors = [];
		$rejected = null;
		$queries = is_array($chart['query_result'] ?? null) ? $chart['query_result'] : [];
		foreach ([$chart, ...$queries] as $query)
		{
			if (!is_array($query))
			{
				continue;
			}
			if (
				!empty($query['error'])
				|| !empty($query['errors'])
				|| ($query['status'] ?? null) === 'failed'
				|| ($query['error_code'] ?? null) === 'chart_query_rejected'
			)
			{
				$failure = true;
				$reason = SourceError::normalize($query['reason'] ?? null);
				$sourceErrors[$reason['code']] = $reason;
			}
			if ($rejected === null && ($query['error_code'] ?? null) === 'chart_query_rejected')
			{
				$rejected = $query;
			}
		}
		$queryError = self::findChartQueryError($chart);
		if ($queryError !== null)
		{
			$failure = true;
			$rejected = ['error' => $queryError, 'reason' => $chart['reason'] ?? null];
		}
		if (!$failure)
		{
			return null;
		}
		$message = $rejected['error'] ?? null;
		if (
			!is_string($message)
			|| trim($message) === ''
			|| mb_strlen($message) > self::MAX_REFUSAL_LENGTH
			|| strpbrk($message, "<\r\n") !== false
		)
		{
			$message = 'The chart query was rejected. Check the chart configuration and dataset.';
		}

		AiToolsLogger::logWarning(
			[new Error(is_string($chart['error'] ?? null) ? $chart['error'] : 'Chart query failed')],
			$context,
		);

		$error = $rejected !== null
			? [
				'code' => 'DOMAIN_RULE',
				'message' => $message,
			]
			: ['code' => 'CHART_ERROR', 'message' => 'The chart data could not be loaded.'];
		$error['sourceError'] = $rejected !== null
			? SourceError::normalize($rejected['reason'] ?? null)
			: SourceError::normalize(count($sourceErrors) === 1 ? reset($sourceErrors) : null)
		;

		return $error;
	}

	/**
	 * The text of the query a newer BI service refused the chart for; an earlier one does not send it, and the
	 * chart is then read by its error and error_code as before.
	 */
	private static function findChartQueryError(array $chart): ?string
	{
		$queryError = is_array($chart['extra'] ?? null) ? ($chart['extra']['query_error'] ?? null) : null;
		if (
			!is_array($queryError)
			|| !in_array($queryError['type'] ?? null, self::QUERY_ERROR_TYPES, true)
			|| !is_string($queryError['message'] ?? null)
		)
		{
			return null;
		}

		return $queryError['message'];
	}

	private static function isRecognizedRefusal(string $message): bool
	{
		if ($message === '' || mb_strlen($message) > self::MAX_REFUSAL_LENGTH)
		{
			return false;
		}

		if (strpbrk($message, "<\r\n") !== false)
		{
			return false;
		}

		return !str_starts_with($message, self::UNPARSED_RESPONSE_PREFIX);
	}
}
