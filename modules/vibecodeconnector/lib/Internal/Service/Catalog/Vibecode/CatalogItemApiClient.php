<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Vibecode;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Http\Method;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItem;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Origin\ExternalApiUrlPolicy;

class CatalogItemApiClient
{
	private const CONNECT_TIMEOUT = 5;
	private const CALL_READ_TIMEOUT = 35;
	private const OPENAPI_READ_TIMEOUT = 10;
	private const CALL_BODY_LENGTH_MAX = 4 * 1024 * 1024;
	private const OPENAPI_BODY_LENGTH_MAX = 512 * 1024;

	public function __construct(
		private readonly ExternalApiUrlPolicy $urlPolicy = new ExternalApiUrlPolicy(),
		private readonly HttpClient $httpClient = new HttpClient(['disableSslVerification' => false]),
	) {
	}

	public function fetchOpenApi(CatalogItem $item, string $token): Result
	{
		$result = $this->buildApplicationUrl($item, 'openapi.json');
		if (!$result->isSuccess())
		{
			return $result;
		}

		$result = $this->send(
			Method::GET,
			$result->getData()['url'],
			$token,
			[],
			null,
			self::OPENAPI_READ_TIMEOUT,
			self::OPENAPI_BODY_LENGTH_MAX,
		);
		if (!$result->isSuccess())
		{
			return $result;
		}

		['status' => $status, 'body' => $body] = $result->getData();
		if ($status !== 200)
		{
			return (new Result())->addError(new Error("OpenAPI request failed: HTTP {$status}", 'OPENAPI_UNAVAILABLE'));
		}

		try
		{
			$document = Json::decode($body);
		}
		catch (ArgumentException)
		{
			$document = null;
		}

		if (!is_array($document))
		{
			return (new Result())->addError(new Error('OpenAPI response is not a JSON object', 'OPENAPI_INVALID'));
		}

		return (new Result())->setData(['document' => $document]);
	}

	public function call(
		CatalogItem $item,
		string $token,
		string $httpMethod,
		string $pathTemplate,
		array $inputSchema,
		array $payload,
		string $eventToken,
	): Result
	{
		$httpMethod = strtoupper($httpMethod);
		$result = $this->prepareRequest($httpMethod, $pathTemplate, $inputSchema, $payload);
		if (!$result->isSuccess())
		{
			return $result;
		}

		['path' => $path, 'body' => $payload] = $result->getData();
		$pathParts = parse_url($path);
		if ($pathParts === false || isset($pathParts['scheme']) || isset($pathParts['host']))
		{
			return (new Result())->addError(new Error(
				'Solution method path points outside the Vibecode server',
				'FOREIGN_HOST',
			));
		}

		$result = $this->buildApplicationUrl($item, ltrim($path, '/'));
		if (!$result->isSuccess())
		{
			return $result;
		}

		$headers = $eventToken === '' ? [] : ['X-Bitrix24-Event-Token' => $eventToken];
		$body = null;
		if ($payload !== null)
		{
			$headers['Content-Type'] = 'application/json';
			$body = Json::encode((object)$payload);
		}

		$result = $this->send(
			$httpMethod,
			$result->getData()['url'],
			$token,
			$headers,
			$body,
			self::CALL_READ_TIMEOUT,
			self::CALL_BODY_LENGTH_MAX,
		);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$data = $result->getData();
		$data['body'] = $this->decodeAnswer($data['body']);
		$data['errorCode'] = $this->extractErrorCode($data['status'], $data['body'], $token);

		return (new Result())->setData($data);
	}

	public function prepareRequest(string $httpMethod, string $pathTemplate, array $inputSchema, array $payload): Result
	{
		$properties = is_array($inputSchema['properties'] ?? null) ? $inputSchema['properties'] : [];

		$isDotSegment = static fn(string $segment): bool => in_array($segment, ['.', '..'], true);
		if (array_filter(preg_split('#[/\\\\]#', rawurldecode($pathTemplate)), $isDotSegment))
		{
			return (new Result())->addError(new Error('Solution method path has a dot segment', 'PATH_OUTSIDE_API'));
		}

		preg_match_all('/\{([^{}\/]+)\}/', $pathTemplate, $matches);
		$replacements = [];
		foreach (array_unique($matches[1]) as $name)
		{
			$value = $payload[$name] ?? null;
			if (is_bool($value))
			{
				$value = $value ? 'true' : 'false';
			}

			if (!isset($properties[$name]) || !is_scalar($value) || (string)$value === '')
			{
				return (new Result())->addError(new Error(
					"Path parameter \"{$name}\" has no value",
					'PATH_PARAMETER_MISSING',
				));
			}

			$decodedValue = rawurldecode((string)$value);
			if ($isDotSegment($decodedValue))
			{
				return (new Result())->addError(new Error(
					"Path parameter \"{$name}\" is a dot segment",
					'PATH_OUTSIDE_API',
				));
			}

			if (strpbrk($decodedValue, '/\\') !== false)
			{
				return (new Result())->addError(new Error(
					"Path parameter \"{$name}\" has a path separator",
					'PATH_OUTSIDE_API',
				));
			}

			$replacements['{' . $name . '}'] = rawurlencode((string)$value);
		}

		$isGet = strtoupper($httpMethod) === Method::GET;
		$query = [];
		$body = [];
		foreach ($payload as $name => $value)
		{
			$location = $properties[$name]['x-in'] ?? 'body';
			if ($location === 'path')
			{
				continue;
			}

			if ($location === 'query' || $isGet)
			{
				$query[$name] = $value;
			}
			else
			{
				$body[$name] = $value;
			}
		}

		$result = $this->buildQuery($query);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$path = strtr($pathTemplate, $replacements);
		$queryString = $result->getData()['query'];
		if ($queryString !== '')
		{
			$path .= '?' . $queryString;
		}

		return (new Result())->setData(['path' => $path, 'body' => $isGet ? null : $body]);
	}

	private function buildQuery(array $query): Result
	{
		$pairs = [];
		foreach ($query as $name => $value)
		{
			$isObject = $value instanceof \stdClass;
			if ($isObject)
			{
				$value = (array)$value;
			}

			if ($value === null || $value === '' || $value === [])
			{
				continue;
			}

			if (!is_array($value))
			{
				$pairs[] = [$name, $value];

				continue;
			}

			$isList = !$isObject && array_is_list($value);
			foreach ($value as $key => $item)
			{
				if (is_array($item) || is_object($item))
				{
					return (new Result())->addError(new Error(
						"Query parameter \"{$name}\" has a nested value",
						'QUERY_VALUE_NESTED',
					));
				}

				if (!$isList && $key !== $name && array_key_exists($key, $query))
				{
					return (new Result())->addError(new Error(
						"Query parameter \"{$name}\" has a property named as another query parameter",
						'QUERY_KEY_CONFLICT',
					));
				}

				if ($item !== null)
				{
					$pairs[] = [$isList ? $name : $key, $item];
				}
			}
		}

		$parts = [];
		foreach ($pairs as [$key, $value])
		{
			if (is_bool($value))
			{
				$value = $value ? 'true' : 'false';
			}

			$parts[] = rawurlencode((string)$key) . '=' . rawurlencode((string)$value);
		}

		return (new Result())->setData(['query' => implode('&', $parts)]);
	}

	private function buildApplicationUrl(CatalogItem $item, string $suffix): Result
	{
		$result = new Result();

		$url = (string)$item->getExternalApiUrl();
		if ($url === '')
		{
			return $result->addError(new Error(
				'Catalog item has no external API address',
				'APP_NOT_CALLABLE',
			));
		}

		$refusalCode = $this->urlPolicy->check($url, $item->getPairingIss());
		if ($refusalCode !== null)
		{
			return $result->addError(new Error(
				'External API address of the catalog item is not allowed',
				$refusalCode,
			));
		}

		return $result->setData(['url' => $url . $suffix]);
	}

	private function send(
		string $httpMethod,
		string $url,
		string $token,
		array $headers,
		?string $body,
		int $readTimeout,
		int $bodyLengthMax,
	): Result
	{
		$client = $this->httpClient;
		$client->clearHeaders();
		$client->setRedirect(false);
		$client->setPrivateIp(false);
		$client->setTimeout(self::CONNECT_TIMEOUT);
		$client->setStreamTimeout($readTimeout);
		$client->setBodyLengthMax($bodyLengthMax);
		$client->setHeader('X-Api-Key', $token);
		foreach ($headers as $name => $value)
		{
			$client->setHeader($name, $value);
		}

		if (!$client->query($httpMethod, $url, $body))
		{
			$reasons = [];
			foreach ($client->getError() as $code => $message)
			{
				$reasons[] = "{$code}: {$message}";
			}

			return (new Result())->addError(new Error(
				'Solution request failed: ' . implode('; ', $reasons),
				'REQUEST_FAILED',
			));
		}

		$responseHeaders = $client->getHeaders();

		return (new Result())->setData([
			'status' => (int)$client->getStatus(),
			'body' => $client->getResult(),
			'retryAfter' => $responseHeaders->get('Retry-After'),
			'proxyError' => $responseHeaders->get('X-Vibecode-Proxy-Error'),
		]);
	}

	private function extractErrorCode(int $status, mixed $body, string $token): ?string
	{
		if ($status >= 200 && $status < 300)
		{
			return null;
		}

		$error = is_array($body) ? ($body['error'] ?? null) : null;
		$code = $error instanceof \stdClass ? ($error->code ?? null) : null;
		if (!is_string($code) || !preg_match('/^[A-Z0-9_]{1,64}$/', $code) || str_contains($code, $token))
		{
			return null;
		}

		return $code;
	}

	private function decodeAnswer(string $body): mixed
	{
		if ($body === '')
		{
			return null;
		}

		try
		{
			$decoded = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
		}
		catch (\JsonException)
		{
			return $body;
		}

		return $decoded instanceof \stdClass ? get_object_vars($decoded) : $decoded;
	}
}
