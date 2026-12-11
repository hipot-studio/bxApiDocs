<?php

declare(strict_types=1);

namespace Bitrix\Rest\V3\Realisation\Field;

use Bitrix\Main\Error;
use Bitrix\Main\SystemException;
use Bitrix\Rest\V3\Exception\Internal\InternalException;
use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;

/**
 * Turns the exception a legacy API of main leaves in the application into the error of the request.
 *
 * Only the messages main gives for invalid input of the call become validation errors, as plain text. Any other
 * exception may carry texts of handlers of other modules, of the database or of the file system, so it becomes
 * an internal error: its text goes to the log and never to the client.
 *
 * @internal
 */
final class ApplicationErrors
{
	/**
	 * Forgets the exception an earlier code left in the application. Called right before a call to main,
	 * so that a failure of the call is told by the exception of its own only.
	 */
	public static function reset(): void
	{
		global $APPLICATION;

		$APPLICATION->ResetException();
	}

	/**
	 * @param array<string, string> $fieldByCode DTO properties by the ids main gives its messages about invalid input
	 * @param string|null $fieldOfMessagesWithoutId DTO property of the messages main gives without an id, for a call
	 *     whose only such messages are about invalid input; null leaves them internal
	 * @param string $failure description of the operation for the log
	 */
	public static function toException(
		array $fieldByCode,
		?string $fieldOfMessagesWithoutId,
		string $failure,
	): RestException
	{
		global $APPLICATION;

		$exception = $APPLICATION->GetException();
		$APPLICATION->ResetException();

		if (!$exception instanceof \CApplicationException)
		{
			return new InternalException(new SystemException($failure));
		}

		$errors = [];
		if ($exception instanceof \CAdminException)
		{
			$errors = self::toValidationErrors($exception->GetMessages(), $fieldByCode, $fieldOfMessagesWithoutId);
		}

		if (empty($errors))
		{
			return new InternalException(new SystemException($failure . ' ' . self::describe($exception)));
		}

		return new RequestValidationException($errors);
	}

	/**
	 * @return Error[] none when a message is not one of the expected ones
	 */
	private static function toValidationErrors(
		mixed $messages,
		array $fieldByCode,
		?string $fieldOfMessagesWithoutId,
	): array
	{
		if (!is_array($messages))
		{
			return [];
		}

		$errors = [];
		foreach ($messages as $message)
		{
			$field = is_array($message) ? self::resolveField($message, $fieldByCode, $fieldOfMessagesWithoutId) : null;
			if ($field === null)
			{
				return [];
			}

			$errors[] = new Error(self::toPlainText((string)($message['text'] ?? '')), $field);
		}

		return $errors;
	}

	private static function resolveField(array $message, array $fieldByCode, ?string $fieldOfMessagesWithoutId): ?string
	{
		$code = $message['id'] ?? null;
		if ($code === null || $code === false || $code === '')
		{
			return $fieldOfMessagesWithoutId;
		}

		return is_string($code) ? ($fieldByCode[$code] ?? null) : null;
	}

	/**
	 * main escapes some of its messages for HTML and leaves others raw.
	 */
	private static function toPlainText(string $text): string
	{
		return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	private static function describe(\CApplicationException $exception): string
	{
		if (!$exception instanceof \CAdminException || !is_array($exception->GetMessages()))
		{
			$code = $exception->GetID();

			return (is_string($code) && $code !== '' ? "[{$code}] " : '') . $exception->GetString();
		}

		$descriptions = [];
		foreach ($exception->GetMessages() as $message)
		{
			$code = $message['id'] ?? null;
			$descriptions[] = (is_string($code) && $code !== '' ? "[{$code}] " : '') . ($message['text'] ?? '');
		}

		return implode(' ', $descriptions);
	}
}
