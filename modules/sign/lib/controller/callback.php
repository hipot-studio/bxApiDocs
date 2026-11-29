<?php

namespace Bitrix\Sign\Controller;

use Bitrix\Main;
use Bitrix\Sign\Callback\MessageLogTokens;
use Bitrix\Sign\Debug;
use Bitrix\Sign\Engine;
use Bitrix\Sign\Service;

class Callback extends Controller
{
	public function getDefaultPreFilters(): array
	{
		return [
			new Engine\ActionFilter\ClientAuth(),
		];
	}

	public function handleAction(array $payload): array
	{
		$handler = Service\Container::instance()->getCallbackHandler();

		Main\Application::getInstance()->addBackgroundJob(function() use ($payload, $handler) {
			$result = $handler->execute($payload);

			self::logHandlingErrors($payload, $result);
		});

		return [];
	}

	/**
	 * The record of a failed callback names the UIDs it is about, by the same rule as the record of the handler.
	 */
	public static function logHandlingErrors(array $payload, Main\Result $result, ?Debug\Logger $logger = null): void
	{
		if ($result->isSuccess())
		{
			return;
		}

		$errorsRepresentedTextLines = [];
		foreach ($result->getErrors() as $error)
		{
			$errorCode = $error->getCode();
			$errorMessage = $error->getMessage();
			$errorsRepresentedTextLines[] = "Code: $errorCode. Message: $errorMessage";
		}
		$errorsRepresentedText = implode("\n", $errorsRepresentedTextLines);
		$tokens = MessageLogTokens::fromPayload($payload);

		$logger ??= Service\Container::instance()->getLogger('Callback');
		$logger->error("Callback handling end with errors. $tokens \n $errorsRepresentedText");
	}
}
