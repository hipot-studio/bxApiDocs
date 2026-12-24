<?php

namespace Bitrix\MessageService\Providers\CallbackAuth;

use Bitrix\Main\Application;
use Bitrix\MessageService\DTO;

/**
 * Answers a handler response to the provider and ends the request.
 *
 * The status line is kept for refusal and bad-request answers (a refusal is 403 with an empty
 * body); a successful or unset code keeps the HTTP default.
 */
final class Output
{
	private const REASONS = [
		400 => 'Bad Request',
		403 => 'Forbidden',
		404 => 'Not Found',
		405 => 'Method Not Allowed',
	];

	public static function statusLine(DTO\Response $response): ?string
	{
		// A response without an explicit code and every 2xx/3xx keep the HTTP default: the previous
		// scripts only ever set a status for a refusal or a bad request.
		if ($response->statusCode < 400)
		{
			return null;
		}

		$reason = self::REASONS[$response->statusCode] ?? '';

		return trim($response->statusCode . ' ' . $reason);
	}

	public static function send(DTO\Response $response): void
	{
		$statusLine = self::statusLine($response);
		if ($statusLine !== null)
		{
			\CHTTP::SetStatus($statusLine);
		}

		echo $response->body;

		Application::getInstance()->terminate();
	}
}
