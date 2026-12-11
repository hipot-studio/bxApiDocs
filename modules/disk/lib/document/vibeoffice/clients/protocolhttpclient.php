<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Clients;

use Bitrix\Main\Web\Http;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\HttpHeaders;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class ProtocolHttpClient extends HttpClient implements DeadlineAwareHttpClient
{
	private ?Http\Handler $observedHandler = null;
	private array $transportDiagnostics = [];
	private bool $requestDeadlineExpired = false;
	private ?int $curlDeadlineMilliseconds = null;
	private ?int $curlConnectLimitMilliseconds = null;
	private bool $curlProxyTunnelEstablished = false;

	public function __construct(
		?array $options = null,
		private ?float $deadline = null,
	)
	{
		parent::__construct($options);
	}

	public function getRequestDeadline(): ?float
	{
		return $this->deadline;
	}

	public function setRequestDeadline(?float $deadline): void
	{
		if ($deadline !== null && !is_finite($deadline))
		{
			throw new \InvalidArgumentException('The request deadline must be finite.');
		}
		$this->deadline = $deadline;
	}

	public function hasRequestDeadlineExpired(): bool
	{
		return $this->requestDeadlineExpired;
	}

	public function resetRequestDiagnostics(): void
	{
		$this->observedHandler = null;
		$this->transportDiagnostics = [];
		$this->requestDeadlineExpired = false;
		$this->curlDeadlineMilliseconds = null;
		$this->curlConnectLimitMilliseconds = null;
		$this->curlProxyTunnelEstablished = false;
		$this->error = [];
	}

	public function query($method, $url, $entityBody = null)
	{
		$this->resetRequestDiagnostics();
		$this->request = null;
		$this->response = null;
		$completed = false;
		try
		{
			$completed = parent::query($method, $url, $entityBody);

			return $completed;
		}
		finally
		{
			try
			{
				$this->observeDeadline();
				$this->transportDiagnostics = self::unavailableDiagnostics($this->getError(), !$completed);
				$this->observeTransport();
			}
			catch (\Throwable)
			{
				// Observation must preserve the original transport result or exception.
			}
			finally
			{
				if (!$completed && $this->observedHandler instanceof Http\Socket\Handler)
				{
					$this->observedHandler->getSocket()->close();
				}
				$this->observedHandler = null;
			}
		}
	}

	protected function createHandler(RequestInterface $request, bool $async = false)
	{
		if ($this->deadline !== null)
		{
			$this->remainingMilliseconds($request);
		}

		$handler = $this->useCurl
			? $this->createCurlHandler($request, $this->deadline !== null || $async)
			: $this->createSocketHandler($request, $async);
		if ($this->deadline !== null && $this->useCurl)
		{
			$remainingMs = $this->remainingMilliseconds($request);
			$this->curlDeadlineMilliseconds = $remainingMs;
			curl_setopt($handler->getHandle(), CURLOPT_TIMEOUT_MS, $remainingMs);
			$this->curlConnectLimitMilliseconds = $this->socketTimeout > 0
				? min($this->socketTimeout * 1000, $remainingMs)
				: $remainingMs;
			curl_setopt($handler->getHandle(), CURLOPT_CONNECTTIMEOUT_MS, $this->curlConnectLimitMilliseconds);
		}

		return $this->observedHandler = $handler;
	}

	protected function createCurlHandler(RequestInterface $request, bool $async)
	{
		$handler = parent::createHandler($request, $async);
		if (!$handler instanceof Http\Curl\Handler)
		{
			throw new \LogicException('The cURL transport did not create a cURL handler.');
		}

		return $handler;
	}

	protected function createSavedDownloadCurlHandler(RequestInterface $request, bool $async): SavedDownloadCurlHandler
	{
		if ($this->sslVerify === false)
		{
			$this->contextOptions['ssl']['verify_peer_name'] = false;
			$this->contextOptions['ssl']['verify_peer'] = false;
			$this->contextOptions['ssl']['allow_self_signed'] = true;
		}
		if (!isset($this->responseBuilder))
		{
			$this->responseBuilder = new Http\ResponseBuilder();
		}

		$handler = new SavedDownloadCurlHandler($request, $this->responseBuilder, [
			'waitResponse' => $this->waitResponse,
			'bodyLengthMax' => $this->bodyLengthMax,
			'proxyHost' => $this->proxyHost,
			'proxyPort' => $this->proxyPort,
			'effectiveIp' => $this->effectiveIp,
			'contextOptions' => $this->contextOptions,
			'socketTimeout' => $this->socketTimeout,
			'streamTimeout' => $this->streamTimeout,
			'async' => $async,
			'curlLogFile' => $this->curlLogFile,
		]);
		if ($this->logger !== null)
		{
			$handler->setLogger($this->logger);
			$handler->setDebugLevel($this->debugLevel);
		}
		if ($this->shouldFetchBody !== null)
		{
			$handler->shouldFetchBody($this->shouldFetchBody);
		}

		return $handler;
	}

	protected function createPromise($handler, Http\Queue $queue)
	{
		return $handler instanceof SavedDownloadCurlHandler
			? new SavedDownloadCurlPromise($handler, $queue)
			: parent::createPromise($handler, $queue);
	}

	public function selectedHandlerProvidesFinalResponseHeaders(): bool
	{
		return $this->observedHandler instanceof ProtocolSocketHandler
			|| $this->observedHandler instanceof SavedDownloadCurlHandler;
	}

	public function selectedHandlerDecodesTransferEncoding(): bool
	{
		return $this->observedHandler instanceof SavedDownloadCurlHandler;
	}

	protected function now(): float
	{
		return hrtime(true) / 1e9;
	}

	private function remainingMilliseconds(RequestInterface $request): int
	{
		$remaining = floor(($this->deadline - $this->now()) * 1000);
		if ($remaining < 1)
		{
			$this->requestDeadlineExpired = true;
			throw new Http\ClientException($request, 'Vibeoffice opening deadline exceeded.');
		}

		return $remaining >= PHP_INT_MAX ? PHP_INT_MAX : (int)$remaining;
	}

	/** @return list<string> */
	protected function resolveSocketHost(string $host): array
	{
		return gethostbynamel($host) ?: [];
	}

	private function createSocketHandler(RequestInterface $request, bool $async): ProtocolSocketHandler
	{
		if ($this->sslVerify === false && $this->deadline === null)
		{
			$this->contextOptions['ssl']['verify_peer_name'] = false;
			$this->contextOptions['ssl']['verify_peer'] = false;
			$this->contextOptions['ssl']['allow_self_signed'] = true;
		}

		$contextOptions = $this->contextOptions;
		if ($this->sslVerify === false && $this->deadline !== null)
		{
			// A previous request without a deadline may have applied the global SSL opt-out.
			unset(
				$contextOptions['ssl']['verify_peer'],
				$contextOptions['ssl']['verify_peer_name'],
				$contextOptions['ssl']['allow_self_signed'],
			);
		}

		$handlerOptions = [
			'waitResponse' => $this->waitResponse,
			'bodyLengthMax' => $this->bodyLengthMax,
			'proxyHost' => $this->proxyHost,
			'proxyPort' => $this->proxyPort,
			'effectiveIp' => $this->effectiveIp,
			'contextOptions' => $contextOptions,
			'socketTimeout' => $this->socketTimeout,
			'streamTimeout' => $this->streamTimeout,
			'async' => $async,
			'curlLogFile' => $this->curlLogFile,
		];
		if (!isset($this->responseBuilder))
		{
			$this->responseBuilder = new Http\ResponseBuilder();
		}
		$handler = new ProtocolSocketHandler(
			$request,
			$this->responseBuilder,
			$handlerOptions,
			$this->deadline,
			$this->resolveSocketHost(...),
		);
		if ($this->logger !== null)
		{
			$handler->setLogger($this->logger);
			$handler->setDebugLevel($this->debugLevel);
		}
		if ($this->shouldFetchBody !== null)
		{
			$handler->shouldFetchBody($this->shouldFetchBody);
		}

		return $handler;
	}

	public function getTransportDiagnostics(): array
	{
		return $this->transportDiagnostics;
	}

	/**
	 * The status line the transport received for the current request, or null when it is unknown.
	 */
	public function getTransportStatus(): ?int
	{
		$status = $this->transportDiagnostics['observed_http_status'] ?? null;

		return is_int($status) && $status >= 100 && $status <= 599 ? $status : null;
	}

	public function hasEstablishedCurlProxyTunnel(): bool
	{
		return $this->curlProxyTunnelEstablished;
	}

	private function observeDeadline(): void
	{
		if ($this->observedHandler instanceof Http\Curl\Handler && $this->curlDeadlineMilliseconds !== null)
		{
			$handle = $this->observedHandler->getHandle();
			if (curl_errno($handle) !== CURLE_OPERATION_TIMEDOUT)
			{
				return;
			}
			$shorterConnectTimeout = $this->curlConnectLimitMilliseconds < $this->curlDeadlineMilliseconds
				&& curl_getinfo($handle, CURLINFO_PRETRANSFER_TIME) === 0.0;
			$this->requestDeadlineExpired = !$shorterConnectTimeout
				&& !str_starts_with(curl_error($handle), 'Operation too slow.')
				&& curl_getinfo($handle, CURLINFO_TOTAL_TIME) * 1000 >= $this->curlDeadlineMilliseconds - 1;
		}
		elseif ($this->observedHandler instanceof ProtocolSocketHandler)
		{
			$socket = $this->observedHandler->getSocket();
			$this->requestDeadlineExpired = $socket instanceof DeadlineSocketStream && $socket->hasDeadlineExpired();
		}
	}

	public static function unavailableDiagnostics(array $errors, bool $failed): array
	{
		$frameworkCode = null;
		foreach (['NETWORK', 'URI_SCHEME', 'URI_HOST', 'URI_PUNICODE', 'PRIVATE_IP', 'REDIRECT', 'MULTIPART'] as $code)
		{
			if (array_key_exists($code, $errors))
			{
				$frameworkCode = $code;

				break;
			}
		}
		$frameworkCode ??= $errors === [] ? null : 'OTHER';

		return [
			'transport_kind' => 'unknown',
			'transport_error' => !$failed ? null
				: (in_array($frameworkCode, ['URI_SCHEME', 'URI_HOST', 'URI_PUNICODE', 'REDIRECT', 'MULTIPART'], true)
					? 'protocol' : 'unknown'),
			'transport_errno' => null,
			'transport_framework_code' => $frameworkCode,
			'response_headers_received' => null,
			'observed_http_status' => null,
			'transport_dns_ms' => null,
			'transport_connect_ms' => null,
			'transport_tls_ms' => null,
			'transport_first_byte_ms' => null,
		];
	}

	private function observeTransport(): void
	{
		$handler = $this->observedHandler;
		if ($handler === null)
		{
			return;
		}
		$diagnostics = &$this->transportDiagnostics;
		if ($handler instanceof Http\Curl\Handler)
		{
			$diagnostics['transport_kind'] = 'curl';
			$handle = $handler->getHandle();
			$errno = curl_errno($handle);
			$info = curl_getinfo($handle);
			$proxyConnectStatus = curl_getinfo($handle, CURLINFO_HTTP_CONNECTCODE);
			$this->curlProxyTunnelEstablished = is_int($proxyConnectStatus)
				&& $proxyConnectStatus >= 200
				&& $proxyConnectStatus < 300;
			$diagnostics['transport_errno'] = $errno > 0 && $errno <= 65535 ? $errno : null;
			if ($diagnostics['transport_error'] !== null)
			{
				$diagnostics['transport_error'] = match ($errno)
				{
					5, 6 => 'dns',
					7 => 'connect',
					28 => 'timeout',
					35, 51, 58, 60, 77, 90 => 'tls',
					55 => 'write',
					56 => 'read',
					1, 3, 8 => 'protocol',
					default => 'unknown',
				};
			}
			$status = $info['http_code'] ?? 0;
			$diagnostics['observed_http_status'] = $status >= 100 && $status <= 599 ? $status : null;
			$diagnostics['response_headers_received'] = $diagnostics['observed_http_status'] !== null;
			$dns = $info['namelookup_time'] ?? null;
			$connect = $info['connect_time'] ?? null;
			$tls = curl_getinfo($handle, CURLINFO_APPCONNECT_TIME);
			$diagnostics['transport_dns_ms'] = self::milliseconds($dns);
			$diagnostics['transport_connect_ms'] = self::phaseMilliseconds($connect, $dns);
			$diagnostics['transport_tls_ms'] = $handler->getRequest()->getUri()->getScheme() === 'https'
				&& is_numeric($tls) && $tls > 0 ? self::phaseMilliseconds($tls, $connect) : null;
			$firstByte = $info['starttransfer_time'] ?? null;
			$diagnostics['transport_first_byte_ms'] = is_numeric($firstByte) && $firstByte > 0
				? self::milliseconds($firstByte) : null;
		}
		elseif ($handler instanceof Http\Socket\Handler)
		{
			$diagnostics['transport_kind'] = 'stream';
			$response = $handler->getResponse();
			$status = $response?->getStatusCode();
			if ($response === null && $handler instanceof ProtocolSocketHandler)
			{
				$status = $handler->getPartialResponseStatus();
			}
			$diagnostics['observed_http_status'] = $status !== null && $status >= 100 && $status <= 599
				? $status : null;
			$diagnostics['response_headers_received'] = $response !== null && $diagnostics['observed_http_status'] !== null;
		}
	}

	private static function phaseMilliseconds(mixed $end, mixed $start): ?int
	{
		return is_numeric($end) && is_numeric($start) && $end > 0 && $start >= 0 && $end >= $start
			? self::milliseconds($end - $start) : null;
	}

	private static function milliseconds(mixed $seconds): ?int
	{
		return (is_int($seconds) || is_float($seconds)) && is_finite((float)$seconds) && $seconds >= 0
			? (int)min(2147483647, floor($seconds * 1000)) : null;
	}
}

final class SavedDownloadCurlHandler extends Http\Curl\Handler
{
	private int $pendingStatus = 0;
	private string $pendingHeaders = '';

	public function receiveHeaders($handle, $data)
	{
		if ($data === "\r\n" || $data === "\n")
		{
			// The response code is separate from the proxy CONNECT code, regardless of the reason phrase.
			if (($this->pendingStatus >= 200 || $this->pendingStatus === 101)
				&& $this->pendingStatus === curl_getinfo($handle, CURLINFO_RESPONSE_CODE))
			{
				$this->responseHeaders = $this->pendingHeaders;
			}
			$this->pendingStatus = 0;
			$this->pendingHeaders = '';
		}
		elseif ($this->pendingStatus !== 0)
		{
			$this->pendingHeaders .= $data;
		}
		elseif (preg_match(
			'#^HTTP/\d+(?:\.\d+)?[ \t]+([0-9]{3})(?:[ \t][^\r\n]*)?\r?\n$#D',
			$data,
			$match,
		) === 1)
		{
			$this->pendingStatus = (int)$match[1];
			$this->pendingHeaders = $data;
		}

		return strlen($data);
	}

	public function receiveBody($handle, $data)
	{
		return $this->hasSourceResponseHeaders() ? parent::receiveBody($handle, $data) : 0;
	}

	public function buildResponse(): Http\Response
	{
		if ($this->hasSourceResponseHeaders())
		{
			return parent::buildResponse();
		}

		// libcurl can report success on EOF before the last header line. Keep the queue's completion path intact.
		return $this->response = new Http\Response(0);
	}

	public function execute(): Http\Response
	{
		$response = parent::execute();
		if (!$this->hasSourceResponseHeaders())
		{
			throw $this->missingSourceResponseHeaders();
		}

		return $response;
	}

	public function hasSourceResponseHeaders(): bool
	{
		return $this->responseHeaders !== '';
	}

	public function missingSourceResponseHeaders(): Http\NetworkException
	{
		return new Http\NetworkException($this->request, 'Missing complete headers from the origin server.');
	}
}

final class SavedDownloadCurlPromise extends Http\Curl\Promise
{
	public function __construct(SavedDownloadCurlHandler $handler, Http\Queue $queue)
	{
		parent::__construct($handler, $queue);
	}

	public function fulfill(ResponseInterface $response): void
	{
		if (!$this->handler->hasSourceResponseHeaders())
		{
			$this->reject($this->handler->missingSourceResponseHeaders());

			return;
		}

		parent::fulfill($response);
	}
}

final class ProtocolSocketHandler extends Http\Socket\Handler
{
	private ?int $lastInterimStatus = null;

	public function __construct(
		RequestInterface $request,
		Http\ResponseBuilderInterface $responseBuilder,
		array $options,
		private readonly ?float $deadline,
		private readonly \Closure $resolveHost,
	)
	{
		parent::__construct($request, $responseBuilder, $options);
	}

	protected function receiveHeaders(): bool
	{
		if ($this->state !== self::BODY_SENT)
		{
			return parent::receiveHeaders();
		}

		while (parent::receiveHeaders())
		{
			$status = $this->readResponseStatus();
			if ($status === null || $status >= 200 || $status === 101)
			{
				return true;
			}

			$this->lastInterimStatus = $status;
			$this->responseHeaders = '';
		}

		return false;
	}

	public function getPartialResponseStatus(): ?int
	{
		// In CONNECT_SENT these headers belong to the proxy tunnel response.
		if ($this->state !== self::BODY_SENT || ($this->deadline === null && $this->lastInterimStatus === null))
		{
			return null;
		}

		return $this->readResponseStatus() ?? $this->lastInterimStatus;
	}

	private function readResponseStatus(): ?int
	{
		$statusLine = strstr($this->responseHeaders, "\n", true);
		if ($statusLine === false)
		{
			return null;
		}

		$status = (new HttpHeaders())->parseStatus($statusLine)->getStatus();

		return $status >= 100 && $status <= 599 ? $status : null;
	}

	protected function createSocket(array $options): Http\Socket\Stream
	{
		if ($this->deadline === null)
		{
			return parent::createSocket($options);
		}

		$proxyHost = (string)($options['proxyHost'] ?? '');
		$proxyPort = (int)($options['proxyPort'] ?? 80);
		$contextOptions = $options['contextOptions'] ?? [];
		$uri = $this->request->getUri();

		if ($proxyHost !== '')
		{
			$host = $proxyHost;
			$port = $proxyPort;
			$contextOptions['ssl']['peer_name'] = $uri->getHost();
		}
		else
		{
			$host = $uri->getHost();
			$port = $uri->getPort();
			if (isset($options['effectiveIp']) && $options['effectiveIp'] instanceof \Bitrix\Main\Web\IpAddress)
			{
				$contextOptions['ssl']['peer_name'] = $host;
				$host = $options['effectiveIp']->get();
			}
		}

		return new DeadlineSocketStream(
			$host,
			$port,
			[
				'socketTimeout' => $options['socketTimeout'] ?? null,
				'streamTimeout' => $options['streamTimeout'] ?? null,
				'contextOptions' => $contextOptions,
				'async' => $options['async'] ?? null,
			],
			$this->deadline,
			$this->resolveHost,
		);
	}
}

final class DeadlineSocketStream extends Http\Socket\Stream
{
	private const CONNECT_TIMEOUT = 'Socket connection timeout has been reached.';
	private const READ_TIMEOUT = 'Stream reading timeout has been reached.';

	private bool $deadlineExpired = false;
	private bool $timeoutLimitedByDeadline = false;
	private bool $endOfStream = false;
	private string $pendingLine = '';

	public function __construct(
		private readonly string $host,
		private readonly int $port,
		array $options,
		private readonly float $deadline,
		private readonly \Closure $resolveHost,
	)
	{
		parent::__construct('tcp://' . $host . ':' . $port, $options);
	}

	public function hasDeadlineExpired(): bool
	{
		return $this->deadlineExpired;
	}

	public function connect(): void
	{
		$this->remainingSeconds(self::CONNECT_TIMEOUT);
		$addresses = filter_var($this->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
			? [$this->host] : ($this->resolveHost)($this->host);
		$connectDeadline = $this->socketTimeout > 0
			? min($this->deadline, hrtime(true) / 1e9 + $this->socketTimeout) : $this->deadline;
		$this->remainingConnectTime($connectDeadline);
		if ($addresses === [])
		{
			throw new \RuntimeException('Could not resolve socket host.');
		}

		$contextOptions = $this->contextOptions;
		$contextOptions['ssl']['peer_name'] ??= rtrim($this->host, '.');
		$context = stream_context_create($contextOptions);
		foreach ($addresses as $address)
		{
			$socket = $this->connectAddress($address, $context, $connectDeadline);
			if ($socket === null)
			{
				continue;
			}
			if (!stream_set_blocking($socket, !$this->async))
			{
				fclose($socket);

				continue;
			}
			$this->resource = $socket;
			$this->applyRemainingStreamTimeout(self::CONNECT_TIMEOUT);

			return;
		}

		throw new \RuntimeException('Socket connection error.');
	}

	/**
	 * @param resource $context
	 * @return resource|null
	 */
	private function connectAddress(string $address, $context, float $connectDeadline)
	{
		$endpoint = 'tcp://' . $address . ':' . $this->port;
		$socket = @stream_socket_client(
			$endpoint,
			$errno,
			$error,
			$this->remainingConnectTime($connectDeadline),
			STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
			$context,
		);
		if (!is_resource($socket))
		{
			return null;
		}
		if ($this->async)
		{
			return $socket;
		}
		try
		{
			$connected = $this->waitForConnection($socket, $connectDeadline);
			if ($connected === true)
			{
				return $socket;
			}
		}
		finally
		{
			if (($connected ?? null) !== true)
			{
				fclose($socket);
			}
		}
		if ($connected === false)
		{
			return null;
		}

		// Native connect can poll a descriptor that select cannot handle and can retry interrupted waits.
		$timeout = ceil($this->remainingConnectTime($connectDeadline) * 1000) / 1000;
		$socket = @stream_socket_client($endpoint, $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);
		if (!is_resource($socket))
		{
			$this->remainingConnectTime($connectDeadline);

			return null;
		}

		return $socket;
	}

	/** @param resource $socket */
	private function waitForConnection($socket, float $connectDeadline): ?bool
	{
		$remaining = $this->remainingConnectTime($connectDeadline);
		$seconds = (int)floor($remaining);
		$microseconds = max(1, (int)floor(($remaining - $seconds) * 1_000_000));
		$read = null;
		$write = [$socket];
		$except = [$socket];
		$ready = @stream_select($read, $write, $except, $seconds, $microseconds);
		if ($ready === 0)
		{
			$this->deadlineExpired = $connectDeadline === $this->deadline;
			throw new \RuntimeException(self::CONNECT_TIMEOUT);
		}

		if (stream_socket_get_name($socket, true) !== false)
		{
			return true;
		}

		return $ready === false ? null : false;
	}

	private function remainingConnectTime(float $connectDeadline): float
	{
		$remaining = $connectDeadline - hrtime(true) / 1e9;
		if ($remaining <= 0.0)
		{
			$this->deadlineExpired = $connectDeadline === $this->deadline;
			throw new \RuntimeException(self::CONNECT_TIMEOUT);
		}

		return $remaining;
	}

	public function enableCrypto(bool $enable = true)
	{
		if (!is_resource($this->resource))
		{
			return false;
		}
		$wasBlocking = $this->getMetadata('blocked');
		// A blocking handshake uses the socket creation timeout regardless of stream_set_timeout().
		if ($wasBlocking && !$this->setBlocking(false))
		{
			return false;
		}
		$handshakeDeadline = $this->socketTimeout > 0
			? min($this->deadline, hrtime(true) / 1e9 + $this->socketTimeout) : $this->deadline;
		try
		{
			$result = false;
			$canSelect = true;
			while (hrtime(true) / 1e9 < $handshakeDeadline)
			{
				$result = parent::enableCrypto($enable);
				if ($result !== 0)
				{
					break;
				}
				$canSelect = $this->waitForHandshake($handshakeDeadline, $canSelect);
			}
			if (hrtime(true) / 1e9 >= $handshakeDeadline)
			{
				$this->deadlineExpired = $handshakeDeadline === $this->deadline;

				return false;
			}

			return $result === true;
		}
		finally
		{
			if ($wasBlocking && is_resource($this->resource))
			{
				$this->setBlocking();
			}
		}
	}

	public function write(string $string): int
	{
		$this->applyRemainingStreamTimeout('Stream writing timeout has been reached.');

		set_error_handler(static function ($errno, $errstr): never {
			throw new \RuntimeException($errstr);
		});
		try
		{
			$result = Http\Stream::write($string);
		}
		finally
		{
			restore_error_handler();
		}

		if ($this->timedOut())
		{
			throw new \RuntimeException('Stream writing timeout has been reached.');
		}

		return $result;
	}

	public function eof(): bool
	{
		return !is_resource($this->resource) || ($this->endOfStream && $this->pendingLine === '');
	}

	public function gets()
	{
		if (!is_resource($this->resource))
		{
			return false;
		}
		while (!$this->endOfStream)
		{
			$this->applyRemainingStreamTimeout(self::READ_TIMEOUT);
			// Consume buffered bytes or request one byte to allow at most one network read.
			$length = max(2, $this->getMetadata('unread_bytes') + 1);
			$fragment = fgets($this->resource, $length);
			if ($this->timedOut())
			{
				throw new \RuntimeException(self::READ_TIMEOUT);
			}
			if ($fragment === false)
			{
				$this->endOfStream = (bool)$this->getMetadata('eof');
				if (!$this->endOfStream)
				{
					return false;
				}
				break;
			}
			$this->pendingLine .= $fragment;
			if (str_ends_with($fragment, "\n"))
			{
				break;
			}
		}
		$line = $this->pendingLine;
		$this->pendingLine = '';

		return $line !== '' ? $line : false;
	}

	public function read(int $length): string
	{
		if ($length <= 0 || !is_resource($this->resource) || $this->endOfStream)
		{
			return '';
		}

		$this->applyRemainingStreamTimeout(self::READ_TIMEOUT);
		try
		{
			$result = Http\Stream::read($length);
		}
		finally
		{
			if ($this->timedOut())
			{
				throw new \RuntimeException(self::READ_TIMEOUT);
			}
		}
		if ($result === '')
		{
			$this->endOfStream = (bool)$this->getMetadata('eof');
		}

		return $result;
	}

	public function timedOut(): bool
	{
		if (hrtime(true) / 1e9 >= $this->deadline)
		{
			$this->deadlineExpired = true;

			return true;
		}
		if (is_resource($this->resource) && $this->getMetadata('timed_out'))
		{
			$this->deadlineExpired = $this->timeoutLimitedByDeadline;

			return true;
		}

		return false;
	}

	/** @return bool Whether select is available for the next wait. */
	private function waitForHandshake(float $handshakeDeadline, bool $canSelect): bool
	{
		if ($canSelect)
		{
			$remaining = $handshakeDeadline - hrtime(true) / 1e9;
			if ($remaining <= 0)
			{
				return true;
			}
			// PHP does not expose whether OpenSSL needs a read or a write. Retry periodically for writes.
			$microseconds = max(1, (int)floor(min($remaining, 0.05) * 1_000_000));
			$read = [$this->resource];
			$write = null;
			$except = null;
			if (@stream_select($read, $write, $except, 0, $microseconds) !== false)
			{
				return true;
			}
		}

		// On platforms with a descriptor limit in select, continue the non-blocking handshake by polling.
		$remaining = $handshakeDeadline - hrtime(true) / 1e9;
		$microseconds = (int)floor(min($remaining, 0.01) * 1_000_000);
		if ($microseconds > 0)
		{
			usleep($microseconds);
		}

		return false;
	}

	private function applyRemainingStreamTimeout(string $timeoutMessage): void
	{
		$remaining = $this->remainingSeconds($timeoutMessage);
		$timeout = min($remaining, $this->streamTimeout > 0 ? $this->streamTimeout : INF);
		$this->timeoutLimitedByDeadline = $timeout === $remaining;
		if (is_resource($this->resource))
		{
			$seconds = (int)floor($timeout);
			$microseconds = (int)floor(($timeout - $seconds) * 1_000_000);
			stream_set_timeout($this->resource, $seconds, $seconds === 0 ? max(1, $microseconds) : $microseconds);
		}
	}

	private function remainingSeconds(string $timeoutMessage): float
	{
		$remaining = $this->deadline - hrtime(true) / 1e9;
		if ($remaining <= 0.0)
		{
			$this->deadlineExpired = true;
			throw new \RuntimeException($timeoutMessage);
		}

		return $remaining;
	}
}
