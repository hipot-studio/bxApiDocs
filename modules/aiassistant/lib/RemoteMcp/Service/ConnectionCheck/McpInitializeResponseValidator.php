<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service\ConnectionCheck;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Web\Json;

final class McpInitializeResponseValidator
{
	public function validate(string $responseBody): ?string
	{
		if ($responseBody === '')
		{
			return 'MCP initialize response is empty';
		}

		try
		{
			$decoded = Json::decode($responseBody);
		}
		catch (ArgumentException)
		{
			$sseMessageData = $this->extractSseMessageData($responseBody);
			if ($sseMessageData === null)
			{
				return 'MCP initialize response is not valid JSON';
			}

			try
			{
				$decoded = Json::decode($sseMessageData);
			}
			catch (ArgumentException)
			{
				return 'MCP initialize response is not valid JSON';
			}
		}

		if (!is_array($decoded))
		{
			return 'MCP initialize response has invalid format';
		}

		if (($decoded['jsonrpc'] ?? null) !== '2.0')
		{
			return 'MCP initialize response has invalid JSON-RPC version';
		}

		$result = $decoded['result'] ?? null;
		if (!is_array($result))
		{
			return 'MCP initialize response does not contain result payload';
		}

		$rawProtocolVersion = $result['protocolVersion'] ?? null;
		$negotiatedProtocolVersion = (is_scalar($rawProtocolVersion) && $rawProtocolVersion !== '')
			? (string)$rawProtocolVersion
			: null
		;
		if ($negotiatedProtocolVersion === null)
		{
			return 'MCP initialize response does not contain protocolVersion';
		}

		if (!$this->isSupportedProtocolVersion($negotiatedProtocolVersion))
		{
			return sprintf(
				'Unsupported negotiated MCP protocol version during pre-check: %s',
				$negotiatedProtocolVersion
			);
		}

		return null;
	}

	private function extractSseMessageData(string $responseBody): ?string
	{
		$normalizedBody = str_replace(["\r\n", "\r"], "\n", $responseBody);
		$events = explode("\n\n", $normalizedBody);

		foreach ($events as $event)
		{
			$eventName = null;
			$dataLines = [];

			foreach (explode("\n", $event) as $line)
			{
				if ($line === '' || str_starts_with($line, ':'))
				{
					continue;
				}

				[$field, $value] = array_pad(explode(':', $line, 2), 2, '');
				if (str_starts_with($value, ' '))
				{
					$value = substr($value, 1);
				}

				if ($field === 'event')
				{
					$eventName = $value;
				}
				elseif ($field === 'data')
				{
					$dataLines[] = $value;
				}
			}

			if ($eventName !== null && $eventName !== 'message')
			{
				continue;
			}

			$messageData = implode("\n", $dataLines);
			if ($messageData !== '')
			{
				return $messageData;
			}
		}

		return null;
	}

	private function isSupportedProtocolVersion(string $protocolVersion): bool
	{
		return in_array($protocolVersion, McpProtocolVersion::SUPPORTED, true);
	}
}
