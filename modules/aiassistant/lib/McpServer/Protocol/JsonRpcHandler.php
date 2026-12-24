<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpServer\Protocol;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\McpServer\ToolCatalog\InvalidCursorException;
use Bitrix\AiAssistant\McpServer\ToolCatalog\ResponseLimitException;
use Bitrix\AiAssistant\McpServer\ToolCatalog\ToolCatalog;
use Bitrix\AiAssistant\McpServer\ToolCatalog\UnknownToolException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ModuleManager;

/**
 * The five JSON-RPC methods of the MCP surface, stateless: nothing is remembered between requests,
 * every call is answered from the caller's identity and the current catalog alone.
 */
class JsonRpcHandler
{
	public const JSONRPC_VERSION = '2.0';
	public const PROTOCOL_VERSION = '2025-06-18';
	public const PREVIOUS_PROTOCOL_VERSION = '2025-03-26';
	public const SUPPORTED_PROTOCOL_VERSIONS = [self::PROTOCOL_VERSION, self::PREVIOUS_PROTOCOL_VERSION];
	public const SERVER_NAME = 'Bitrix24';
	public const MAX_LOGGED_ERROR_LENGTH = 300;

	public const ERROR_PARSE = -32700;
	public const ERROR_INVALID_REQUEST = -32600;
	public const ERROR_METHOD_NOT_FOUND = -32601;
	public const ERROR_INVALID_PARAMS = -32602;
	public const ERROR_INTERNAL = -32603;
	public const ERROR_RATE_LIMIT = -32000;
	public const ERROR_RESPONSE_LIMIT = -32001;

	public function __construct(
		private readonly ToolCatalog $toolCatalog,
		private readonly ?TracedLogger $tracedLogger = null,
	)
	{
	}

	public static function createDefault(): self
	{
		return new self(
			ToolCatalog::createDefault(),
			ServiceLocator::getInstance()->get(TracedLogger::class),
		);
	}

	/**
	 * A notification is a *valid* Request without an `id` member. An explicit `id: null` is a
	 * request (JSON-RPC 2.0) and gets an answer, and a message that is not a valid Request is not
	 * a notification at all - it is answered with -32600.
	 *
	 * @param array<string, mixed> $message decoded JSON-RPC message
	 */
	public function isNotification(array $message): bool
	{
		return $this->isValidEnvelope($message) && !array_key_exists('id', $message);
	}

	/**
	 * @param array<string, mixed> $message decoded JSON-RPC message
	 * @param callable(): void|null $beforeToolExecution runs after tool authorization and schema validation, just before run()
	 * @param array<string, array<int, string>> $accessSnapshot access granted at issue time, group code -> tool set ids;
	 *   an empty snapshot grants nothing. Passed per request and never kept on the handler.
	 * @return array<string, mixed>|null the response, or null for a notification (nothing is sent)
	 */
	public function handle(
		array $message,
		int $userId,
		?callable $beforeToolExecution = null,
		array $accessSnapshot = [],
	): ?array
	{
		if (!$this->isValidEnvelope($message))
		{
			// An id of an unusable type is never echoed back - the answer carries a null id instead.
			$id = $this->isValidId($message) ? ($message['id'] ?? null) : null;

			return $this->error($id, self::ERROR_INVALID_REQUEST, 'Invalid Request');
		}

		$isNotification = !array_key_exists('id', $message);
		$id = $message['id'] ?? null;
		$method = $message['method'];

		if (array_key_exists('params', $message) && !$this->isJsonObject($message['params']))
		{
			// Structured params only: a scalar or a positional list is not something any of these
			// methods can read, and silently reading it as "no params" would run the wrong call.
			return $isNotification ? null : $this->error($id, self::ERROR_INVALID_PARAMS, 'Invalid params');
		}

		$params = array_key_exists('params', $message)
			? $this->jsonObjectToArray($message['params'])
			: [];

		try
		{
			return match ($method)
			{
				// This method is defined as an MCP notification. An id makes it an invalid
				// JSON-RPC Request rather than a request that silently succeeds.
				'notifications/initialized' => $isNotification
					? null
					: $this->error($id, self::ERROR_INVALID_REQUEST, 'Invalid Request'),
				'initialize' => $this->handleInitialize($id, $isNotification, $params),
				'ping' => $isNotification ? null : $this->result($id, new \stdClass()),
				'tools/list' => $this->handleListTools($id, $isNotification, $params, $userId, $accessSnapshot),
				'tools/call' => $this->handleCallTool(
					$id,
					$isNotification,
					$params,
					$userId,
					$beforeToolExecution,
					$accessSnapshot,
				),
				default => $isNotification
					? null
					: $this->error($id, self::ERROR_METHOD_NOT_FOUND, 'Method not found'),
			};
		}
		catch (InvalidCursorException)
		{
			return $isNotification ? null : $this->error($id, self::ERROR_INVALID_PARAMS, 'Invalid params');
		}
		catch (ResponseLimitException)
		{
			return $isNotification ? null : $this->error($id, self::ERROR_RESPONSE_LIMIT, 'Response exceeds server limit');
		}
		catch (ToolCallQuotaException $exception)
		{
			throw $exception;
		}
		catch (\Throwable $exception)
		{
			// The client gets a bare -32603; the portal keeps the reason, without the request body. The
			// message of an arbitrary exception may quote call arguments, so it is cut short.
			$this->tracedLogger?->error(
				'MCP method {method} failed: {exceptionClass}: {error}',
				[
					'method' => $method,
					'exceptionClass' => $exception::class,
					'error' => mb_substr($exception->getMessage(), 0, self::MAX_LOGGED_ERROR_LENGTH),
				],
			);

			return $isNotification ? null : $this->error($id, self::ERROR_INTERNAL, 'Internal error');
		}
	}

	/**
	 * A revision the server speaks is confirmed back to the client; anything else - a legacy revision
	 * that is no longer supported, or garbage - is answered with the current one.
	 */
	public function negotiateProtocolVersion(mixed $requested): string
	{
		return is_string($requested) && in_array($requested, self::SUPPORTED_PROTOCOL_VERSIONS, true)
			? $requested
			: self::PROTOCOL_VERSION;
	}

	/**
	 * MCP 2025-06-18 defines the missing header as 2025-03-26, so an absent version is accepted and
	 * only a version that was actually sent can be refused.
	 *
	 * @param string|null $version the header value, or null when the client sent no header
	 */
	public function isSupportedProtocolVersion(?string $version): bool
	{
		return in_array($version ?? self::PREVIOUS_PROTOCOL_VERSION, self::SUPPORTED_PROTOCOL_VERSIONS, true);
	}

	public function rateLimitError(mixed $id, int $retryAfterSeconds): array
	{
		return $this->error($id, self::ERROR_RATE_LIMIT, 'Rate limit exceeded', ['retryAfter' => $retryAfterSeconds]);
	}

	public function parseError(): array
	{
		return $this->error(null, self::ERROR_PARSE, 'Parse error');
	}

	public function invalidRequestError(mixed $id = null): array
	{
		return $this->error($id, self::ERROR_INVALID_REQUEST, 'Invalid Request');
	}

	/**
	 * A tools/call without an `id` is a notification, and it is deliberately not executed: a tool run
	 * has side effects and consumes the call quota, so it is never started for a message the client
	 * cannot be told the outcome of.
	 *
	 * @param array<string, mixed> $params
	 * @param array<string, array<int, string>> $accessSnapshot group code -> tool set ids
	 */
	private function handleCallTool(
		mixed $id,
		bool $isNotification,
		array $params,
		int $userId,
		?callable $beforeToolExecution,
		array $accessSnapshot,
	): ?array
	{
		if ($isNotification)
		{
			return null;
		}

		$name = $params['name'] ?? null;
		if (!is_string($name) || $name === '')
		{
			return $this->error($id, self::ERROR_INVALID_PARAMS, 'Invalid params');
		}

		if (array_key_exists('arguments', $params) && !$this->isJsonObject($params['arguments']))
		{
			// Running the tool with no arguments because the client sent a broken shape would be a
			// different call than the one that was asked for.
			return $this->error($id, self::ERROR_INVALID_PARAMS, 'Invalid params');
		}

		$arguments = array_key_exists('arguments', $params)
			? $this->normalizeToolArguments($params['arguments'])
			: [];
		try
		{
			$result = $beforeToolExecution === null
				? $this->toolCatalog->callTool($userId, $name, $arguments, $accessSnapshot)
				: $this->toolCatalog->callToolWithQuota($userId, $name, $arguments, $beforeToolExecution, $accessSnapshot);

			return $this->result($id, $result);
		}
		catch (UnknownToolException)
		{
			return $this->error($id, self::ERROR_INVALID_PARAMS, 'Unknown tool');
		}
	}

	/**
	 * @param array<string, mixed> $params
	 * @param array<string, array<int, string>> $accessSnapshot group code -> tool set ids
	 */
	private function handleListTools(
		mixed $id,
		bool $isNotification,
		array $params,
		int $userId,
		array $accessSnapshot,
	): ?array
	{
		if ($isNotification)
		{
			return null;
		}

		if (
			array_key_exists('cursor', $params)
			&& (!is_string($params['cursor']) || $params['cursor'] === '')
		)
		{
			return $this->error($id, self::ERROR_INVALID_PARAMS, 'Invalid params');
		}

		return $this->result($id, $this->toolCatalog->listTools($userId, $params['cursor'] ?? null, $accessSnapshot));
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function handleInitialize(mixed $id, bool $isNotification, array $params): ?array
	{
		if (!$this->isValidInitializeParams($params))
		{
			return $isNotification ? null : $this->error($id, self::ERROR_INVALID_PARAMS, 'Invalid params');
		}

		return $isNotification ? null : $this->result($id, $this->buildInitializeResult($params));
	}

	/**
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	private function buildInitializeResult(array $params): array
	{
		return [
			'protocolVersion' => $this->negotiateProtocolVersion($params['protocolVersion'] ?? null),
			'capabilities' => [
				'tools' => new \stdClass(),
			],
			'serverInfo' => [
				'name' => self::SERVER_NAME,
				'version' => $this->getModuleVersion(),
			],
		];
	}

	/**
	 * Validate the required initialize request fields without interpreting optional capability
	 * extensions, whose schemas belong to the capabilities that define them.
	 *
	 * @param array<string, mixed> $params
	 */
	private function isValidInitializeParams(array $params): bool
	{
		if (
			!array_key_exists('protocolVersion', $params)
			|| !is_string($params['protocolVersion'])
			|| !array_key_exists('capabilities', $params)
			|| !$this->isJsonObject($params['capabilities'])
			|| !array_key_exists('clientInfo', $params)
			|| !$this->isJsonObject($params['clientInfo'])
		)
		{
			return false;
		}

		$clientInfo = $this->jsonObjectToArray($params['clientInfo']);

		return array_key_exists('name', $clientInfo)
			&& is_string($clientInfo['name'])
			&& array_key_exists('version', $clientInfo)
			&& is_string($clientInfo['version'])
			&& (!array_key_exists('title', $clientInfo) || is_string($clientInfo['title']));
	}

	private function getModuleVersion(): string
	{
		return (string)(ModuleManager::getVersion('aiassistant') ?? '');
	}

	/**
	 * @param array<string, mixed> $message
	 */
	private function isValidEnvelope(array $message): bool
	{
		return ($message['jsonrpc'] ?? null) === self::JSONRPC_VERSION
			&& is_string($message['method'] ?? null)
			&& $message['method'] !== ''
			&& $this->isValidId($message);
	}

	/**
	 * The MCP 2025-06-18 schema defines RequestId as string | integer, so an id is only usable as
	 * null, a string or an int. An array or an object reflected back into the response would be a
	 * shape the client never asked for, and a numeric literal PHP cannot hold as an int decodes to a
	 * rounded float that could not be echoed back losslessly - neither is a valid Request.
	 *
	 * @param array<string, mixed> $message
	 */
	private function isValidId(array $message): bool
	{
		if (!array_key_exists('id', $message))
		{
			return true;
		}

		$id = $message['id'];

		return $id === null || is_string($id) || is_int($id);
	}

	/**
	 * Objects decoded from the wire retain stdClass, which distinguishes `{}` from `[]`. An
	 * associative array is accepted for direct handler callers that have already normalized it.
	 */
	private function isJsonObject(mixed $value): bool
	{
		return $value instanceof \stdClass || (is_array($value) && !array_is_list($value));
	}

	/**
	 * @param array<string, mixed>|\stdClass $object
	 * @return array<string, mixed>
	 */
	private function jsonObjectToArray(array|\stdClass $object): array
	{
		return $object instanceof \stdClass ? get_object_vars($object) : $object;
	}

	/**
	 * Tool implementations and their schema validators consume PHP arrays. The outer arguments
	 * value has already passed isJsonObject(), so only this execution path recursively converts
	 * nested wire objects; initialize validation deliberately retains its original shapes instead.
	 *
	 * @param array<string, mixed>|\stdClass $arguments
	 * @return array<string, mixed>
	 */
	private function normalizeToolArguments(array|\stdClass $arguments): array
	{
		$normalized = [];
		foreach ($arguments as $key => $value)
		{
			$normalized[$key] = $this->normalizeNestedJsonValue($value);
		}

		return $normalized;
	}

	private function normalizeNestedJsonValue(mixed $value): mixed
	{
		if ($value instanceof \stdClass)
		{
			return $this->normalizeToolArguments($value);
		}

		if (is_array($value))
		{
			$normalized = [];
			foreach ($value as $key => $item)
			{
				$normalized[$key] = $this->normalizeNestedJsonValue($item);
			}

			return $normalized;
		}

		return $value;
	}

	private function result(mixed $id, mixed $result): array
	{
		return [
			'jsonrpc' => self::JSONRPC_VERSION,
			'id' => $id,
			'result' => $result,
		];
	}

	private function error(mixed $id, int $code, string $message, ?array $data = null): array
	{
		$error = ['code' => $code, 'message' => $message];
		if ($data !== null)
		{
			$error['data'] = $data;
		}

		return [
			'jsonrpc' => self::JSONRPC_VERSION,
			'id' => $id,
			'error' => $error,
		];
	}
}
