<?php

namespace Bitrix\Sign\Service;

use Bitrix\Main;
use Bitrix\Sign\Config;
use Bitrix\Sign\Debug;
use Bitrix\Sign\Type;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class ApiService
{
	private const LICENSE_TOKEN_HEADER = 'X-Sign-License-Token';
	private const CLIENT_ID_HEADER = 'X-Sign-Client-Id';
	private const CLIENT_TOKEN_HEADER = 'X-Sign-Client-Token';
	private const BATCH_SIZE = 10;
	private const MAX_GET_REDIRECTS = 5;

	private string $apiEndpoint;
	private int $timeout;

	private array $headers = [];
	private ?Main\Web\HttpHeaders $ownedRequestHeaders = null;
	private ?array $observedRequestHost = null;
	private ?array $nextBatchHost = null;

	/**
	 * @param int $timeout seconds to wait for the connection to the service
	 * @param int|null $streamTimeout seconds the answer of the service may be silent for. `setTimeout()`
	 *        of the http client covers the connection alone, so for a route that answers only when the
	 *        work on the side of the service is over this is the one bound on how long a call may take.
	 *        The default of the platform is kept when it is not given.
	 * @param Main\Web\HttpClient|null $httpClient Transport override for tests; production builds its own.
	 * @param array|null $batchRedirectOptions Batch-only redirect policy for an injected transport.
	 */
	public function __construct(
		string $apiEndpoint,
		int $timeout = 30,
		private ?LoggerInterface $logger = null,
		private readonly ?int $streamTimeout = null,
		private readonly ?Main\Web\HttpClient $httpClient = null,
		private readonly ?array $batchRedirectOptions = null,
	)
	{
		$this->apiEndpoint = $apiEndpoint;
		$this->timeout = $timeout;
		$this->logger ??= Container::instance()->getLogger('Api');
	}

	/**
	 * @param string $endpoint
	 * @param array<string|int, string|int> $requestParams
	 *
	 * @return Main\Result
	 */
	public function get(string $endpoint, ?array $requestParams = null): Main\Result
	{
		if ($requestParams !== null)
		{
			$endpoint .= '?' . http_build_query($requestParams);
		}

		return $this->requestWithClient($endpoint);
	}

	public function post(string $endpoint, array $data = []): Main\Result
	{
		return $this->requestWithClient($endpoint, 'POST', $data);
	}

	/** @param array<string|int, string> $endpoints */
	public function getBatch(array $endpoints): Main\Result
	{
		$result = new Main\Result();
		$results = [];
		if ($endpoints === [])
		{
			return $result->setData(['results' => []]);
		}

		try
		{
			$preparation = $this->prepareClient();
			$http = $preparation->isSuccess() ? $this->createHttpClient() : null;
		}
		catch (\Throwable)
		{
			$preparation = $this->connectionError();
		}
		if (!$preparation->isSuccess())
		{
			foreach ($endpoints as $key => $endpoint)
			{
				$results[$key] = (new Main\Result())->addErrors($preparation->getErrors());
			}

			return $result->addErrors($preparation->getErrors())->setData(['results' => $results]);
		}

		$options = $this->batchRedirectOptions ?? [];
		$globalOptions = Main\Config\Configuration::getValue('http_client_options');
		$options += is_array($globalOptions) ? $globalOptions : [];
		$followRedirects = true;
		$redirectMax = self::MAX_GET_REDIRECTS;
		if (isset($options['redirect']))
		{
			$followRedirects = (bool)$options['redirect'];
			if (isset($options['redirectMax']))
			{
				$redirectMax = intval($options['redirectMax']);
			}
		}

		$currentHeaders = $http->getRequestHeaders();
		$headers = new Main\Web\HttpHeaders($currentHeaders->getHeaders());
		if (
			$this->httpClient !== null
			&& $currentHeaders === $this->ownedRequestHeaders
			&& $currentHeaders->get('Host', true) === $this->observedRequestHost
		)
		{
			$headers->delete('Host');
			if ($this->nextBatchHost !== null)
			{
				$headers->set('Host', $this->nextBatchHost);
			}
		}
		$headers->delete('Content-Length');
		$headers->set('Content-Type', 'application/json');
		foreach ($this->headers as $name => $value)
		{
			$headers->set($name, $value);
		}
		$initialHost = $headers->get('Host', true);
		foreach (array_chunk($endpoints, self::BATCH_SIZE, true) as $chunk)
		{
			$pending = [];
			foreach ($chunk as $key => $endpoint)
			{
				$pending[$key] = ['url' => $this->apiEndpoint . $endpoint, 'redirects' => 0];
			}
			while ($pending !== [])
			{
				$promises = [];
				foreach ($pending as $key => $request)
				{
					try
					{
						$uri = new Main\Web\Uri($request['url']);
						$requestHeaders = clone $headers;
						if ($request['redirects'] > 0)
						{
							$requestHeaders->delete('Host');
						}
						$promises[$key] = $http->sendAsyncRequest(
							new Main\Web\Http\Request('GET', $uri, $requestHeaders->getHeaders()),
						);
					}
					catch (\Throwable)
					{
						$results[$key] = $this->connectionError();
					}
				}

				$redirects = [];
				foreach ($promises as $key => $promise)
				{
					try
					{
						$response = $promise->wait();
						$location = $response->getHeaderLine('Location');
						if ($followRedirects && $location !== '')
						{
							if ($pending[$key]['redirects'] >= $redirectMax)
							{
								$results[$key] = $this->connectionError();
							}
							else
							{
								$redirects[$key] = [
									'url' => $this->resolveRedirectUrl($location, $pending[$key]['url']),
									'redirects' => $pending[$key]['redirects'] + 1,
								];
							}
						}
						else
						{
							$results[$key] = $this->parseResponse(
								(string)$response->getBody(), $response->getStatusCode(), $response,
							);
						}
					}
					catch (\Throwable)
					{
						$results[$key] = $this->connectionError();
					}
				}
				$pending = $redirects;
			}
		}
		$this->rememberBatchRequestHost($initialHost);

		$ordered = [];
		foreach ($endpoints as $key => $endpoint)
		{
			$ordered[$key] = $results[$key];
			$result->addErrors($results[$key]->getErrors());
		}

		return $result->setData(['results' => $ordered]);
	}

	private function resolveRedirectUrl(string $location, string $base): string
	{
		$uri = (new Main\Web\Uri($location))->resolveRelativeUri(new Main\Web\Uri($base));
		$path = $uri->getPath();
		$normalized = '';
		// Uri resolves the authority and relative path but retains RFC 3986 dot segments.
		while ($path !== '')
		{
			if (str_starts_with($path, '../') || str_starts_with($path, './'))
			{
				$path = substr($path, strpos($path, '/') + 1);
			}
			elseif (str_starts_with($path, '/./') || $path === '/.')
			{
				$path = '/' . substr($path, 3);
			}
			elseif (str_starts_with($path, '/../') || $path === '/..')
			{
				$path = '/' . substr($path, 4);
				$lastSlash = strrpos($normalized, '/');
				$normalized = $lastSlash === false ? '' : substr($normalized, 0, $lastSlash);
			}
			elseif ($path === '.' || $path === '..')
			{
				$path = '';
			}
			else
			{
				$nextSlash = strpos($path, '/', $path[0] === '/' ? 1 : 0);
				$normalized .= $nextSlash === false ? $path : substr($path, 0, $nextSlash);
				$path = $nextSlash === false ? '' : substr($path, $nextSlash);
			}
		}
		$uri->setPath($normalized);

		return (string)$uri;
	}

	private function request(
		string $endpoint,
		string $method = 'GET',
		array $data = []
	): Main\Result
	{
		$url = $this->apiEndpoint . $endpoint;

		$http = $this->createHttpClient();
		$data = !empty($data) ? Main\Web\Json::encode($data) : "";
		$previousHeaders = $this->getInjectedRequestHeaders();
		try
		{
			$http->query($method, $url, $data);
		}
		finally
		{
			$this->rememberLegacyRequestHost($previousHeaders, $url);
		}

		return $this->parseResponse($http->getResult(), $http->getStatus(), $http->getResponse());
	}

	private function getInjectedRequestHeaders(): ?Main\Web\HttpHeaders
	{
		try
		{
			return $this->httpClient?->getRequestHeaders();
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function rememberLegacyRequestHost(?Main\Web\HttpHeaders $previousHeaders, string $url): void
	{
		$headers = $this->getInjectedRequestHeaders();
		if ($previousHeaders === null || $headers === null || $headers === $previousHeaders)
		{
			return;
		}
		try
		{
			$observedHost = $headers->get('Host', true);
			$effectiveUrl = $this->httpClient->getEffectiveUrl();
			$redirected = is_string($effectiveUrl) && $effectiveUrl !== '' && $effectiveUrl !== $url;
			$this->ownedRequestHeaders = $headers;
			$this->observedRequestHost = $observedHost;
			$this->nextBatchHost = $redirected ? null : $observedHost;
		}
		catch (\Throwable)
		{
			// Optional transport diagnostics must not change the legacy query outcome.
		}
	}

	private function rememberBatchRequestHost(?array $initialHost): void
	{
		$headers = $this->getInjectedRequestHeaders();
		if ($headers === null)
		{
			return;
		}
		try
		{
			$observedHost = $headers->get('Host', true);
			$this->ownedRequestHeaders = $headers;
			$this->observedRequestHost = $observedHost;
			$this->nextBatchHost = $initialHost;
		}
		catch (\Throwable)
		{
			// Keep the fully drained batch result when optional header observation fails.
		}
	}

	private function createHttpClient(): Main\Web\HttpClient
	{
		$http = ($this->httpClient ?? new Main\Web\HttpClient())
			->setTimeout($this->timeout)
			->setHeader('Content-Type', 'application/json')
		;
		if ($this->streamTimeout !== null)
		{
			$http->setStreamTimeout($this->streamTimeout);
		}
		foreach ($this->headers as $name => $value)
		{
			$http->setHeader($name, $value);
		}

		return $http;
	}

	private function parseResponse(string $data, int $status, ?ResponseInterface $response): Main\Result
	{
		$result = new Main\Result;
		$errorHandler = new ErrorHandler();

		if (
			in_array($status, [0, 407], true)
			|| !$data
			|| $response === null
			|| ($response->hasHeader('Content-Length') && (int)$response->getHeaderLine('Content-Length') === 0)
		)
		{
			return $result->addError(
				$this->getDefaultErrorWithCode(Type\Api\TransportErrorCode::CLIENT_CONNECTION_ERROR)
			);
		}

		try
		{
			$data = Main\Web\Json::decode($data);
		}
		catch (Main\ArgumentException $exception)
		{
			return $result->addError($this->getDefaultErrorWithCode(Type\Api\TransportErrorCode::INCORRECT_JSON));
		}

		$this->getLogger()->debug('api raw response {' . Debug\SecretMaskingFormatter::PLACEHOLDER_DUMP . '}', [Debug\SecretMaskingFormatter::PLACEHOLDER_DUMP => $data]);

		$data = is_array($data) ? $data : [];
		foreach ((array)($data['errors'] ?? []) as $error)
		{
			$result->addError($errorHandler->handleParsedError((array)$error));
		}
		if (!$result->isSuccess())
		{
			return $result;
		}

		if ($status !== 200)
		{
			return $result->addError(
				$this->getDefaultErrorWithCode(Type\Api\TransportErrorCode::INCORRECT_HTTP_STATUS)
			);
		}

		$data = $data['data'] ?? null;
		if (!is_array($data))
		{
			return $result->addError($this->getDefaultErrorWithCode(Type\Api\TransportErrorCode::INCORRECT_DATA));
		}

		return $result->setData($data);
	}

	private function requestWithClient(string $endpoint, string $method = 'GET', array $data = []): Main\Result
	{
		$result = $this->prepareClient();
		if (!$result->isSuccess())
		{
			return $result;
		}

		return $this->request($endpoint, $method, $data);
	}

	private function prepareClient(): Main\Result
	{
		if (!$this->isRegistered())
		{
			$result = $this->register();
			if (!$result->isSuccess())
			{
				return $result;
			}
			$clientData = $result->getData();
			if (empty($clientData['token']) || empty($clientData['id']))
			{
				return $result->addError(
					$this->getDefaultErrorWithCode(Type\Api\TransportErrorCode::INCORRECT_REGISTER_RESPONSE)
				);
			}

			Config\Storage::instance()
				->setClientToken($clientData['token'])
				->setClientId($clientData['id'])
			;
		}

		$this->setHeader(self::CLIENT_ID_HEADER, Config\Storage::instance()->getClientId());
		$this->setHeader(self::CLIENT_TOKEN_HEADER, Config\Storage::instance()->getClientToken());

		return new Main\Result();
	}

	private function requestWithLicense(string $endpoint, string $method = 'GET', array $data = []): Main\Result
	{
		$this->setHeader(self::LICENSE_TOKEN_HEADER, Config\Storage::instance()->getLicenseToken());
		return $this->request($endpoint, $method, $data);
	}

	private function isRegistered(): bool
	{
		$clientId = Config\Storage::instance()->getClientId();
		$clientToken = Config\Storage::instance()->getClientToken();

		return !empty($clientId) && !empty($clientToken);
	}

	private function register(): Main\Result
	{
		$data = [];
		if (!\Bitrix\Main\Context::getCurrent()->getRequest()->isHttps())
		{
			$data['callbackUri'] = Config\Storage::instance()->makeCallbackUri();
		}

		return $this->requestWithLicense(
			'v1/client.register',
			'POST',
			$data
		);
	}

	private function setHeader(string $name, string $value): self
	{
		$this->headers[$name] = $value;
		return $this;
	}

	/**
	 * Get error with default localized error message with code
	 *
	 * @param Type\Api\TransportErrorCode $code Error code
	 *
	 * @return Main\Error
	 */
	private function getDefaultErrorWithCode(Type\Api\TransportErrorCode $code): Main\Error
	{
		$message = (new ErrorHandler())->getDefaultError($code->value);
		return new Main\Error($message, $code->value);
	}

	/**
	 * @return LoggerInterface
	 */
	public function getLogger(): LoggerInterface
	{
		return $this->logger ?: new NullLogger();
	}

	private function connectionError(): Main\Result
	{
		return (new Main\Result())->addError(
			$this->getDefaultErrorWithCode(Type\Api\TransportErrorCode::CLIENT_CONNECTION_ERROR),
		);
	}
}
