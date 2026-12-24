<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpServer\ToolCatalog;

use Bitrix\AiAssistant\Definition\ToolManager;
use Bitrix\AiAssistant\Exceptions\AccessDeniedException;
use Bitrix\AiAssistant\Exceptions\DefinitionException;
use Bitrix\AiAssistant\Exceptions\ValidationException;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Web\Json;

/**
 * Flattens the tool index into one MCP catalog and resolves a flat tool name back to the
 * four coordinates a call needs. Tools are always listed and executed under the token owner.
 */
class ToolCatalog
{
	public const MAX_LIST_TOOLS = 100;
	public const MAX_LIST_BYTES = 1_048_576;
	public const MAX_TOOL_RESULT_BYTES = 524_288;
	public const MAX_CURSOR_LENGTH = 4_096;

	public function __construct(
		private readonly ToolIndexProvider $indexProvider,
		private readonly ToolManager $toolManager,
		private readonly TracedLogger $tracedLogger,
	)
	{
	}

	public static function createDefault(): self
	{
		return new self(
			ServiceLocator::getInstance()->get(ToolIndexProvider::class),
			ServiceLocator::getInstance()->get(ToolManager::class),
			ServiceLocator::getInstance()->get(TracedLogger::class),
		);
	}

	/**
	 * A name is a function of the module and the tool alone, so the same class registered in several
	 * definitions is one catalog entry with several coordinates behind it. Two *different* classes
	 * claiming one name is a registration bug: the loser is dropped from the catalog entirely - it
	 * is neither listed nor callable - and logged, because silently answering a call with the wrong
	 * implementation is worse than not offering the tool.
	 *
	 * Who owns a name is decided from the full registry pool, the same one resolve() uses, and never
	 * from what this user happens to see. A name whose owner is not available to the caller is left
	 * out completely: offering the loser under it would list something tools/call refuses to run.
	 *
	 * The snapshot of the connection narrows the coordinates of the owner and nothing else: who owns a
	 * name is still decided from the full pool, so a name this connection may not reach is dropped
	 * rather than handed over to the class that lost it.
	 *
	 * @param array<string, array<int, string>> $accessSnapshot group code -> tool set ids; empty grants nothing
	 * @return array{tools: array<int, array{name: string, description: string, inputSchema: object}>, registry: array<string, array<int, array{moduleId: string, type: string, definition: string, toolName: string, className: string}>>}
	 */
	public function buildCatalog(int $userId, array $accessSnapshot = []): array
	{
		$candidatesByName = $this->indexProvider->buildNameCandidates();
		$this->reportNameCollisions($candidatesByName);

		$visibleByName = [];
		foreach ($this->indexProvider->build($userId) as $entry)
		{
			$visibleByName[$this->indexProvider->buildToolName($entry['moduleId'], $entry['name'])][] = $entry;
		}

		$tools = [];
		$registry = [];

		foreach ($visibleByName as $name => $entries)
		{
			$owner = $candidatesByName[$name][0] ?? null;
			$ownerEntries = $owner === null ? [] : array_values(array_filter(
				$entries,
				fn(array $entry): bool => $entry['className'] === $owner['className']
					&& $this->indexProvider->isAllowedBySnapshot($entry, $accessSnapshot),
			));
			if ($ownerEntries === [])
			{
				// The name belongs to a class this caller cannot list, or to coordinates outside the
				// snapshot, so nothing is offered under it. resolve() answers null for the same name.
				continue;
			}

			$registry[$name] = array_map(
				static fn(array $entry): array => [
					'moduleId' => $entry['moduleId'],
					'type' => $entry['type'],
					'definition' => $entry['definition'],
					'toolName' => $entry['name'],
					'className' => $entry['className'],
				],
				$ownerEntries,
			);

			$tools[] = [
				// A digits-only name is an integer array key, and the wire contract is a string.
				'name' => (string)$name,
				'description' => $ownerEntries[0]['description'],
				'inputSchema' => $ownerEntries[0]['inputSchema'],
			];
		}

		usort($tools, static fn(array $first, array $second): int => strcmp($first['name'], $second['name']));
		ksort($registry, SORT_STRING);

		return ['tools' => $tools, 'registry' => $registry];
	}

	/**
	 * Reported from the full pool, so a collision is logged even when the losing class is the only one
	 * this caller could see. The catalog is built once per tools/list request, and every build reports
	 * again: a permanent registration bug costs one line per listing page, which is what makes it
	 * visible at all.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $candidatesByName owner first
	 */
	private function reportNameCollisions(array $candidatesByName): void
	{
		foreach ($candidatesByName as $name => $candidates)
		{
			$owner = $candidates[0];
			foreach ($candidates as $candidate)
			{
				if ($candidate['className'] === $owner['className'])
				{
					continue;
				}

				$this->tracedLogger->error(
					'MCP tool name {name} is claimed by two classes: {owner} ({ownerCoordinates}) keeps'
					. ' it, {loser} ({loserCoordinates}) is dropped from the catalog',
					[
						'name' => (string)$name,
						'owner' => $owner['className'],
						'ownerCoordinates' => $this->formatCoordinates($owner),
						'loser' => $candidate['className'],
						'loserCoordinates' => $this->formatCoordinates($candidate),
					],
				);
			}
		}
	}

	/** @param array<string, mixed> $candidate */
	private function formatCoordinates(array $candidate): string
	{
		return implode('/', [
			$candidate['moduleId'],
			$candidate['type'],
			$candidate['definition'],
			$candidate['toolName'],
		]);
	}

	/**
	 * @param array<string, array<int, string>> $accessSnapshot group code -> tool set ids; empty grants nothing
	 * @return array{tools: array<int, array{name: string, description: string, inputSchema: object}>, nextCursor?: string}
	 */
	public function listTools(int $userId, mixed $cursor = null, array $accessSnapshot = []): array
	{
		// $snapshot below is the hash of the catalog composition the cursor is bound to, not this one.
		$tools = $this->buildCatalog($userId, $accessSnapshot)['tools'];
		$names = array_column($tools, 'name');
		$snapshot = hash('sha256', Json::encode($names));
		$startIndex = $this->getCursorStartIndex($cursor, $names, $snapshot);
		$pageTools = [];
		$pageToolBytes = 0;
		$lastTakenIndex = null;
		$toolsCount = count($tools);

		for ($index = $startIndex; $index < $toolsCount; $index++)
		{
			$serializedTool = Json::encode($tools[$index]);
			$candidateToolBytes = $pageToolBytes + ($pageTools === [] ? 0 : 1) + strlen($serializedTool);
			// The budget is measured against the cursor this very tool would be handed out with, so the
			// page that is returned is the page that was measured.
			$nextCursor = $index + 1 < $toolsCount
				? $this->encodeCursor($names[$index], $snapshot)
				: null;

			if (
				count($pageTools) + 1 > self::MAX_LIST_TOOLS
				|| $this->listResultSize($candidateToolBytes, $nextCursor) > self::MAX_LIST_BYTES
			)
			{
				if ($pageTools === [])
				{
					// One oversized tool would otherwise end the walk for good: it is left out of the
					// listing and the cursor keeps moving past it.
					$this->tracedLogger->error(
						'MCP tool {name} alone exceeds the tools/list limit and is skipped',
						['name' => (string)$names[$index]],
					);

					continue;
				}

				$result = $this->buildListResult(
					$pageTools,
					$this->encodeCursor($names[$lastTakenIndex], $snapshot),
				);

				return $this->assertListResultFits($result);
			}

			$pageTools[] = $tools[$index];
			$pageToolBytes = $candidateToolBytes;
			$lastTakenIndex = $index;
		}

		return $this->assertListResultFits($this->buildListResult($pageTools, null));
	}

	private function listResultSize(int $toolBytes, ?string $nextCursor): int
	{
		$emptyResult = Json::encode(['tools' => []]);
		$size = strlen(substr($emptyResult, 0, -2)) + $toolBytes + 2;
		if ($nextCursor !== null)
		{
			$cursorMember = Json::encode(['nextCursor' => $nextCursor]);
			$size += 1 + strlen(substr($cursorMember, 1, -1));
		}

		return $size;
	}

	/** @return array{tools: array<int, array{name: string, description: string, inputSchema: object}>, nextCursor?: string} */
	private function assertListResultFits(array $result): array
	{
		if ($this->serializedSize($result) > self::MAX_LIST_BYTES)
		{
			throw new ResponseLimitException();
		}

		return $result;
	}

	/**
	 * @param array<int, string> $names
	 */
	private function getCursorStartIndex(mixed $cursor, array $names, string $snapshot): int
	{
		if ($cursor === null)
		{
			return 0;
		}

		if (!is_string($cursor) || $cursor === '')
		{
			throw new InvalidCursorException();
		}

		$payload = $this->decodeCursor($cursor);
		if (
			!is_array($payload)
			|| !$this->hasExpectedCursorKeys($payload)
			|| ($payload['v'] ?? null) !== 1
			|| !is_string($payload['after'] ?? null)
			|| $payload['after'] === ''
			|| !is_string($payload['snapshot'] ?? null)
		)
		{
			throw new InvalidCursorException();
		}

		if (!hash_equals($snapshot, $payload['snapshot']))
		{
			// The catalog changed while the client was paginating. There is nothing to continue from,
			// so the walk restarts from the first page instead of failing the call.
			return 0;
		}

		$index = array_search($payload['after'], $names, true);
		if ($index === false || $index === count($names) - 1)
		{
			throw new InvalidCursorException();
		}

		return $index + 1;
	}

	private function decodeCursor(string $cursor): array
	{
		if (
			strlen($cursor) > self::MAX_CURSOR_LENGTH
			|| preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) !== 1
			|| strlen($cursor) % 4 === 1
		)
		{
			throw new InvalidCursorException();
		}

		$encoded = strtr($cursor, '-_', '+/');
		$encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
		$decoded = base64_decode($encoded, true);
		if (
			$decoded === false
			|| $decoded === ''
			|| rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') !== $cursor
		)
		{
			throw new InvalidCursorException();
		}

		try
		{
			$payload = Json::decode($decoded);
		}
		catch (\Throwable)
		{
			throw new InvalidCursorException();
		}

		if (!is_array($payload))
		{
			throw new InvalidCursorException();
		}

		return $payload;
	}

	private function hasExpectedCursorKeys(array $payload): bool
	{
		$keys = array_keys($payload);
		sort($keys, SORT_STRING);

		return $keys === ['after', 'snapshot', 'v'];
	}

	private function encodeCursor(string $after, string $snapshot): string
	{
		$encoded = base64_encode(Json::encode([
			'v' => 1,
			'after' => $after,
			'snapshot' => $snapshot,
		]));

		return rtrim(strtr($encoded, '+/', '-_'), '=');
	}

	/**
	 * @param array<int, array{name: string, description: string, inputSchema: object}> $tools
	 * @return array{tools: array<int, array{name: string, description: string, inputSchema: object}>, nextCursor?: string}
	 */
	private function buildListResult(array $tools, ?string $nextCursor): array
	{
		$result = ['tools' => $tools];
		if ($nextCursor !== null)
		{
			$result['nextCursor'] = $nextCursor;
		}

		return $result;
	}

	/**
	 * @param array<string, array<int, string>> $accessSnapshot group code -> tool set ids; empty grants nothing
	 * @return array{content: array<int, array{type: string, text: string}>, isError: bool}
	 * @throws UnknownToolException the name is not in the caller's catalog - a protocol error,
	 *   not a tool result
	 */
	public function callTool(int $userId, string $name, array $arguments = [], array $accessSnapshot = []): array
	{
		return $this->executeCallTool($userId, $name, $arguments, null, $accessSnapshot);
	}

	/** @param callable(): void $beforeRun */
	public function callToolWithQuota(
		int $userId,
		string $name,
		array $arguments,
		callable $beforeRun,
		array $accessSnapshot = [],
	): array
	{
		return $this->executeCallTool($userId, $name, $arguments, $beforeRun, $accessSnapshot);
	}

	private function executeCallTool(
		int $userId,
		string $name,
		array $arguments,
		?callable $beforeRun = null,
		array $accessSnapshot = [],
	): array
	{
		$coordinates = $this->indexProvider->resolve($userId, $name, null, $accessSnapshot);
		if ($coordinates === null)
		{
			throw new UnknownToolException('Unknown tool: ' . $name);
		}

		try
		{
			$result = $this->toolManager->callTool(
				$userId,
				$coordinates['type'],
				$coordinates['moduleId'],
				$coordinates['definition'],
				$coordinates['toolName'],
				$arguments,
				null,
				$beforeRun,
			);
		}
		catch (AccessDeniedException | ValidationException $exception)
		{
			// A tool saying "no" is a result of the call, not a broken protocol, and the client needs the
			// reason to fix its own request.
			return $this->buildResult($exception->getMessage(), true);
		}
		catch (DefinitionException $exception)
		{
			// Any other failure inside a tool may quote internals or call arguments, so it is reduced to
			// one neutral line, like the bare -32603 of the protocol layer.
			$this->tracedLogger->error(
				'MCP tool {name} failed: {exceptionClass}: {error}',
				[
					'name' => $name,
					'exceptionClass' => $exception::class,
					'error' => $exception->getMessage(),
				],
			);

			return $this->buildResult('Tool execution failed', true);
		}

		$response = [
			'content' => $this->toContent($result),
			'isError' => false,
		];
		if ($this->serializedSize($response) > self::MAX_TOOL_RESULT_BYTES)
		{
			return $this->buildResult('Tool result exceeds the response limit', true);
		}

		return $response;
	}

	/**
	 * ToolManager already answers with an MCP content item ({type, text, json?}) or a list of them.
	 * Wrapping that into another text item would hand the client the serialized envelope instead of
	 * the result, so only a shape that is not a content item is turned into one.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function toContent(mixed $result): array
	{
		if ($this->isContentItem($result))
		{
			return [$result];
		}

		if (is_array($result) && $result !== [] && array_is_list($result))
		{
			$items = array_filter($result, $this->isContentItem(...));
			if (count($items) === count($result))
			{
				return array_values($items);
			}
		}

		return [$this->textItem($this->stringify($result))];
	}

	private function isContentItem(mixed $value): bool
	{
		return is_array($value) && is_string($value['type'] ?? null) && $value['type'] !== '';
	}

	/**
	 * @return array{content: array<int, array{type: string, text: string}>, isError: bool}
	 */
	private function buildResult(string $text, bool $isError): array
	{
		return [
			'content' => [$this->textItem($text)],
			'isError' => $isError,
		];
	}

	/**
	 * @return array{type: string, text: string}
	 */
	private function textItem(string $text): array
	{
		return [
			'type' => 'text',
			'text' => $text,
		];
	}

	private function stringify(mixed $result): string
	{
		if (is_string($result))
		{
			return $result;
		}

		try
		{
			return Json::encode($result);
		}
		catch (\Throwable)
		{
			return '';
		}
	}

	private function serializedSize(mixed $value): int
	{
		try
		{
			return strlen(Json::encode($value));
		}
		catch (\Throwable)
		{
			// An unserializable result cannot safely be emitted either.
			return PHP_INT_MAX;
		}
	}
}
