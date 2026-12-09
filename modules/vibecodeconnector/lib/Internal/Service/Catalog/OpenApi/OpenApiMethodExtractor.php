<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\OpenApi;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;

final class OpenApiMethodExtractor
{
	public const METHOD_JSON_BYTES_MAX = 1_048_576;
	public const METHOD_ARRAYS_MAX = 5000;
	public const METHOD_SCALARS_MAX = 30000;
	private const LIST_JSON_BYTES_MAX = 8 * 1_048_576;
	private const JSON_BYTES_PER_UNIT_MAX = 6;

	private const HTTP_METHODS = ['get', 'put', 'post', 'delete', 'patch'];
	private const PARAMETER_LOCATIONS = ['path', 'query'];
	private const JSON_CONTENT_TYPE = 'application/json';
	private const RESOLVED_SIZE_MAX = 16 * 1024 * 1024;
	private const ARRAY_SIZE = 64;
	private const BUILT_ARRAYS_MAX = 40000;
	private const REF_RESOLUTIONS_MAX = 16000;
	private const REF_LENGTH_MAX = 512;
	private const REF_DEPTH_MAX = 32;
	private const MEMORY_GROWTH_MAX = 24 * 1024 * 1024;
	private const COPIED_ELEMENT_MEMORY = 64;
	private const DURATION_MAX_NS = 500_000_000;

	private int $resolvedSize = 0;
	private int $resolvedRefs = 0;
	private int $builtArrays = 0;
	private int $memoryAtStart = 0;
	private int $startedAt = 0;
	private int $processorTimeAtStart = 0;

	public function extract(array $document): Result
	{
		$version = $document['openapi'] ?? null;
		$paths = $document['paths'] ?? null;
		if (!is_string($version) || !str_starts_with($version, '3.') || !is_array($paths))
		{
			return (new Result())->addError(new Error('Document is not an OpenAPI 3.x description', 'OPENAPI_INVALID'));
		}

		$this->resolvedSize = 0;
		$this->resolvedRefs = 0;
		$this->builtArrays = 0;
		$this->memoryAtStart = memory_get_usage();
		$this->startedAt = hrtime(true);
		$this->processorTimeAtStart = $this->getProcessorTime();
		$methods = [];
		$listLength = 0;
		try
		{
			foreach ($paths as $path => $pathItem)
			{
				if (!is_array($pathItem))
				{
					continue;
				}

				foreach (self::HTTP_METHODS as $httpMethod)
				{
					$operation = $pathItem[$httpMethod] ?? null;
					if (!is_array($operation) || ($operation['x-vibe-expose'] ?? null) === false)
					{
						continue;
					}

					$id = strtoupper($httpMethod) . ' ' . $path;
					$isAsync = ($operation['x-vibe-async'] ?? null) === true;
					$idempotent = $operation['x-vibe-idempotent'] ?? null;
					$title = $this->findTitle($operation) ?? $id;
					$this->countBuiltArray();
					$methodStartSize = $this->resolvedSize;
					$this->countResolvedSize(strlen($id) + strlen($title));
					$parameters = $this->buildInputSchema($document, $pathItem['parameters'] ?? [], $operation);
					if ($parameters === null)
					{
						continue;
					}
					$method = [
						'id' => $id,
						'title' => $title,
						'parameters' => $parameters,
						'response' => $isAsync
							? $this->findCallbackResultSchema($document, $operation['callbacks'] ?? [])
							: $this->findResponseSchema($document, $operation['responses'] ?? []),
						'async' => $isAsync,
						'idempotent' => is_bool($idempotent) ? $idempotent : $httpMethod === 'get',
					];
					if ($isAsync && is_int($operation['x-vibe-timeout-seconds'] ?? null))
					{
						$method['timeoutSeconds'] = $operation['x-vibe-timeout-seconds'];
					}
					$fits =
						$this->canEncodeWithinBudget($this->resolvedSize - $methodStartSize)
						&& self::fitsMethodLimit($method)
					;
					if (!$fits)
					{
						continue;
					}
					$listLength += strlen(Json::encode($method, 0)) + 1;
					if ($listLength > self::LIST_JSON_BYTES_MAX)
					{
						break 2;
					}
					$methods[] = $method;
				}
			}
		}
		catch (\OverflowException)
		{
			return (new Result())->addError(new Error(
				'Document references expand beyond the limit',
				'OPENAPI_INVALID',
			));
		}

		return (new Result())->setData(['methods' => $methods]);
	}

	private function findTitle(array $operation): ?string
	{
		foreach (['summary', 'operationId'] as $key)
		{
			if (is_string($operation[$key] ?? null))
			{
				return $operation[$key];
			}
		}

		return null;
	}

	private function buildInputSchema(array $document, mixed $pathParameters, array $operation): ?array
	{
		$properties = [];
		$required = [];

		$parameters = [];
		foreach ([$pathParameters, $operation['parameters'] ?? null] as $levelParameters)
		{
			foreach (is_array($levelParameters) ? $levelParameters : [] as $parameter)
			{
				$parameter = is_array($parameter) ? $this->resolve($document, $parameter) : [];
				$name = $parameter['name'] ?? null;
				$location = $parameter['in'] ?? null;
				if (is_string($name) && is_string($location))
				{
					$parameters[$location . ' ' . $name] = $parameter;
				}
			}
		}
		foreach ($parameters as $parameter)
		{
			$name = $parameter['name'];
			$location = $parameter['in'];
			if (in_array($location, ['header', 'cookie'], true) && ($parameter['required'] ?? false) === true)
			{
				return null;
			}
			if (!in_array($location, self::PARAMETER_LOCATIONS, true))
			{
				continue;
			}
			$isFormExploded = ($parameter['style'] ?? 'form') === 'form' && ($parameter['explode'] ?? true) !== false;
			if (isset($properties[$name]) || ($location === 'query' && !$isFormExploded))
			{
				return null;
			}

			$schema = $this->resolve($document, is_array($parameter['schema'] ?? null) ? $parameter['schema'] : []);
			$this->countBuiltArray(count($schema));
			$schema['x-in'] = $location;
			$properties[$name] = $schema;
			if ($location === 'path' || ($parameter['required'] ?? false) === true)
			{
				$required[] = $name;
			}
		}

		$requestBody =
			is_array($operation['requestBody'] ?? null)
				? $this->resolve($document, $operation['requestBody'])
				: []
		;
		$hasJsonBody = isset($requestBody['content'][self::JSON_CONTENT_TYPE]);
		if (!$hasJsonBody && ($requestBody['required'] ?? false) === true)
		{
			return null;
		}
		$body = $this->findJsonSchema($document, $requestBody);
		if ($hasJsonBody && !$this->isObjectSchema($body))
		{
			return null;
		}
		if (is_array($body['properties'] ?? null))
		{
			foreach ($body['properties'] as $name => $schema)
			{
				if (isset($properties[$name]))
				{
					return null;
				}
				if (is_array($schema))
				{
					$this->countBuiltArray(count($schema));
					$schema = [...$schema, 'x-in' => 'body'];
				}
				$properties[$name] = $schema;
			}
			$bodyRequired = is_array($body['required'] ?? null) ? $body['required'] : [];
			$required = array_merge($required, array_values(array_filter($bodyRequired, 'is_string')));
		}

		$this->countBuiltArray(count($required));

		return [
			'type' => 'object',
			'properties' => $this->addArgumentTitles($properties, $operation['x-vibe-l10n'] ?? null),
			'required' => array_values(array_unique($required)),
		];
	}

	private function isObjectSchema(array $schema): bool
	{
		foreach (['allOf', 'oneOf', 'anyOf'] as $key)
		{
			if (array_key_exists($key, $schema))
			{
				return false;
			}
		}

		return
			array_key_exists('type', $schema)
				? $schema['type'] === 'object'
				: is_array($schema['properties'] ?? null)
		;
	}

	private function addArgumentTitles(array $properties, mixed $translations): array
	{
		foreach (is_array($translations) ? $translations : [] as $locale => $translation)
		{
			$arguments = is_array($translation) ? ($translation['arguments'] ?? null) : null;
			foreach (is_array($arguments) ? $arguments : [] as $name => $argument)
			{
				$this->countResolvedSize(strlen((string)$name));
				$title = is_array($argument) ? ($argument['title'] ?? null) : null;
				if (!is_string($title) || !is_array($properties[$name] ?? null))
				{
					continue;
				}

				$this->countResolvedSize(strlen((string)$locale) + strlen($title));
				$this->countBuiltArray(count($properties[$name]));
				if (!is_array($properties[$name]['x-vibe-titles'] ?? null))
				{
					$properties[$name]['x-vibe-titles'] = [];
				}
				$properties[$name]['x-vibe-titles'][$locale] = $title;
			}
		}

		return $properties;
	}

	private function findResponseSchema(array $document, mixed $responses): array
	{
		if (!is_array($responses))
		{
			return [];
		}

		$successCodes = array_filter(
			array_map('strval', array_keys($responses)),
			static fn(string $code) => str_starts_with($code, '2'),
		);
		if (!$successCodes)
		{
			return [];
		}

		$response = $responses[min($successCodes)];

		return is_array($response) ? $this->findJsonSchema($document, $this->resolve($document, $response)) : [];
	}

	private function findCallbackResultSchema(array $document, mixed $callbacks): array
	{
		$result = is_array($callbacks) && is_array($callbacks['result'] ?? null)
			? $this->resolve($document, $callbacks['result'])
			: []
		;
		foreach ($result as $pathItem)
		{
			$requestBody = $pathItem['post']['requestBody'] ?? null;
			$schema = is_array($requestBody) ? $this->findJsonSchema($document, $requestBody) : [];
			if ($schema)
			{
				return $schema;
			}
		}

		return [];
	}

	private function findJsonSchema(array $document, array $container): array
	{
		$schema = $container['content'][self::JSON_CONTENT_TYPE]['schema'] ?? null;

		return is_array($schema) ? $this->resolve($document, $schema) : [];
	}

	private function resolve(array $document, array $node, array $seenRefs = [], ?bool &$changed = null): array
	{
		if (count($seenRefs) > self::REF_DEPTH_MAX)
		{
			throw new \OverflowException();
		}
		$this->countResolvedSize(self::ARRAY_SIZE + count($node));

		$ref = $node['$ref'] ?? null;
		if (is_string($ref))
		{
			if (++$this->resolvedRefs > self::REF_RESOLUTIONS_MAX || strlen($ref) > self::REF_LENGTH_MAX)
			{
				throw new \OverflowException();
			}
			$this->checkSpentResources();
			$changed = true;

			$target = in_array($ref, $seenRefs, true) ? null : $this->findByPointer($document, $ref);

			return is_array($target) ? $this->resolve($document, $target, [...$seenRefs, $ref]) : [];
		}

		$changed = false;
		foreach ($node as $key => $value)
		{
			$this->countResolvedSize(strlen((string)$key) + (is_array($value) ? 0 : strlen((string)$value)));
			if (is_array($value))
			{
				$resolved = $this->resolve($document, $value, $seenRefs, $valueChanged);
				if ($valueChanged)
				{
					$node[$key] = $resolved;
					$changed = true;
				}
			}
		}
		if ($changed)
		{
			$this->countBuiltArray();
		}

		return $node;
	}

	private function countResolvedSize(int $size): void
	{
		$this->resolvedSize += $size;
		if ($this->resolvedSize > self::RESOLVED_SIZE_MAX)
		{
			throw new \OverflowException();
		}
	}

	private function countBuiltArray(int $elementsToCopy = 0): void
	{
		if (++$this->builtArrays > self::BUILT_ARRAYS_MAX)
		{
			throw new \OverflowException();
		}
		$this->checkSpentResources($elementsToCopy * self::COPIED_ELEMENT_MEMORY);
	}

	private function canEncodeWithinBudget(int $methodSize): bool
	{
		return
			memory_get_usage() - $this->memoryAtStart + $methodSize * self::JSON_BYTES_PER_UNIT_MAX
			<= self::MEMORY_GROWTH_MAX
		;
	}

	private function checkSpentResources(int $expectedMemory = 0): void
	{
		if (
			memory_get_usage() - $this->memoryAtStart + $expectedMemory > self::MEMORY_GROWTH_MAX
			|| (
				hrtime(true) - $this->startedAt > self::DURATION_MAX_NS
				&& $this->getProcessorTime() - $this->processorTimeAtStart > self::DURATION_MAX_NS
			)
		)
		{
			throw new \OverflowException();
		}
	}

	private function getProcessorTime(): int
	{
		$usage = getrusage();

		return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000_000
			+ ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) * 1000;
	}

	private function findByPointer(array $document, string $ref): mixed
	{
		if (!str_starts_with($ref, '#/'))
		{
			return null;
		}

		$node = $document;
		foreach (explode('/', substr($ref, 2)) as $segment)
		{
			$segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
			if (!is_array($node) || !array_key_exists($segment, $node))
			{
				return null;
			}
			$node = $node[$segment];
		}

		return $node;
	}

	public static function isValidMethod(string $method): bool
	{
		return preg_match('/^(GET|PUT|POST|DELETE|PATCH) \/[^\p{Cc}]*$/Du', $method) === 1;
	}

	public static function fitsMethodLimit(array $method): bool
	{
		$arraysLeft = self::METHOD_ARRAYS_MAX;
		$scalarsLeft = self::METHOD_SCALARS_MAX;
		if (!self::fitsStructure($method, $arraysLeft, $scalarsLeft))
		{
			return false;
		}

		try
		{
			return strlen(Json::encode($method)) <= self::METHOD_JSON_BYTES_MAX;
		}
		catch (ArgumentException)
		{
			return false;
		}
	}

	private static function fitsStructure(array $node, int &$arraysLeft, int &$scalarsLeft): bool
	{
		if (--$arraysLeft < 0)
		{
			return false;
		}

		foreach ($node as $value)
		{
			if (is_array($value) ? !self::fitsStructure($value, $arraysLeft, $scalarsLeft) : --$scalarsLeft < 0)
			{
				return false;
			}
		}

		return true;
	}
}
