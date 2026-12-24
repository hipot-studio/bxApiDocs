<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolHttpClient;
use Bitrix\Disk\Document\Vibeoffice\Clients\SavedDownloadHttpClient;
use Bitrix\Disk\Document\Vibeoffice\Clients\DeadlineAwareHttpClient;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Security\Random;
use Bitrix\Main\Web\Http\Response;
use Bitrix\Main\Web\Http\ResponseBuilder;
use Bitrix\Main\Web\Http\ResponseBuilderInterface;
use Bitrix\Main\Web\Http\Stream;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\HttpHeaders;
use Psr\Http\Message\StreamInterface;

/**
 * Downloads a saved document into a temporary file. A refused download names its cause in the error's
 * custom data (key "download"): the failure kind, the HTTP status the server answered with and the
 * framework transport code, never the URL, so the webhook diagnostic can tell a proxy refusal from a
 * lost connection without exposing the signed address.
 */
final class SavedFileDownloader
{
	public const FAILURE_TRANSPORT = 'transport';
	public const FAILURE_HTTP_STATUS = 'http_status';
	public const FAILURE_CONTENT_LENGTH = 'content_length';
	public const FAILURE_BODY_WRITE = 'body_write';
	public const FAILURE_TEMP_FILE = 'temp_file';
	public const FAILURE_CLIENT = 'client';
	public const FAILURE_DEADLINE = 'deadline';

	/** The exact body the file gateway of the platform answers a missing file with (with `application/json`). */
	private const GATEWAY_NOT_FOUND_BODY = '{"error":"not found"}';

	private const GATEWAY_NOT_FOUND = 'gateway_not_found';

	public function __construct(private readonly ?\Closure $httpClientFactory = null)
	{
	}

	public function download(string $url, ?int $requiredBytes = null, ?float $deadline = null): Result
	{
		if ($deadline !== null && !is_finite($deadline))
		{
			return $this->failure('', self::FAILURE_CLIENT);
		}
		if ($this->deadlineExpired($deadline))
		{
			return $this->failure('', self::FAILURE_DEADLINE);
		}
		try
		{
			$httpClient = $this->httpClientFactory ? ($this->httpClientFactory)() : new SavedDownloadHttpClient();
		}
		catch (\Throwable)
		{
			return $this->failure('', self::FAILURE_CLIENT);
		}
		if ($this->deadlineExpired($deadline))
		{
			return $this->failure('', self::FAILURE_DEADLINE);
		}
		if (!$httpClient instanceof HttpClient
			|| ($deadline !== null && !$httpClient instanceof DeadlineAwareHttpClient))
		{
			return $this->failure('', self::FAILURE_CLIENT);
		}

		$previousDeadline = $httpClient instanceof DeadlineAwareHttpClient ? $httpClient->getRequestDeadline() : null;
		if ($previousDeadline !== null)
		{
			if (!is_finite($previousDeadline))
			{
				return $this->failure('', self::FAILURE_CLIENT);
			}
			$deadline = $deadline === null ? $previousDeadline : min($deadline, $previousDeadline);
		}
		if ($this->deadlineExpired($deadline))
		{
			return $this->failure('', self::FAILURE_DEADLINE);
		}

		try
		{
			if ($httpClient instanceof DeadlineAwareHttpClient)
			{
				$httpClient->setRequestDeadline($deadline);
			}

			return $this->downloadWithClient($httpClient, $url, $requiredBytes, $deadline);
		}
		finally
		{
			if ($httpClient instanceof DeadlineAwareHttpClient)
			{
				$httpClient->setRequestDeadline($previousDeadline);
			}
		}
	}

	private function deadlineExpired(?float $deadline): bool
	{
		return $deadline !== null && hrtime(true) / 1e9 >= $deadline;
	}

	private function downloadWithClient(
		HttpClient $httpClient,
		string $url,
		?int $requiredBytes,
		?float $deadline,
	): Result
	{
		$tmpFile = \CTempFile::getFileName(Random::getString(16));
		if (!CheckDirPath($tmpFile))
		{
			return $this->failure($tmpFile, self::FAILURE_TEMP_FILE);
		}

		$httpClient->setRedirect(false);
		$previousResponse = $httpClient->getResponse();
		if ($httpClient instanceof ProtocolHttpClient)
		{
			$httpClient->resetRequestDiagnostics();
		}

		$property = new \ReflectionProperty(HttpClient::class, 'responseBuilder');
		$previousBuilder = $property->isInitialized($httpClient) ? $property->getValue($httpClient) : null;
		if (!$previousBuilder instanceof ResponseBuilderInterface)
		{
			$previousBuilder = null;
		}
		$attempt = new DownloadAttempt($requiredBytes, $deadline);
		$decorator = new CountingResponseBuilder(
			$previousBuilder ?? new ResponseBuilder(),
			$attempt,
			$httpClient instanceof ProtocolHttpClient ? $httpClient : null,
		);

		$downloaded = false;
		try
		{
			$httpClient->setResponseBuilder($decorator);
			try
			{
				$downloaded = $httpClient->download($url, $tmpFile) === true;
			}
			catch (\Throwable)
			{
				$downloaded = false;
			}
		}
		finally
		{
			$httpClient->setResponseBuilder($previousBuilder ?? new ResponseBuilder());
		}

		$clientStatus = $httpClient->getStatus();
		$protocolHttpClient = $httpClient instanceof ProtocolHttpClient ? $httpClient : null;
		$transportStatus = $protocolHttpClient?->getTransportStatus();
		$finalStatus = $transportStatus !== null && $transportStatus >= 200
			? $transportStatus : $clientStatus;
		$lengthMatches = ($attempt->expectedBytes === null || $attempt->receivedBytes === $attempt->expectedBytes)
			&& ($requiredBytes === null || $attempt->receivedBytes === $requiredBytes);
		$validDownload = $downloaded
			&& $finalStatus === 200
			&& $attempt->responseCreated
			&& $attempt->headerError === null
			&& !$attempt->writeFailed
			&& !$attempt->copyFailed
			&& $lengthMatches
			&& is_file($tmpFile);
		$deadlineExpired = $attempt->deadlineExpired
			|| ($httpClient instanceof DeadlineAwareHttpClient && $httpClient->hasRequestDeadlineExpired())
			|| ($validDownload && $this->deadlineExpired($deadline));

		if (!$validDownload || $deadlineExpired)
		{
			// An aborted body leaves the client without a status. The headers of this attempt still carry it;
			// cURL builds no response before the first body byte, so then only the transport knows it.
			if (!$downloaded && $previousResponse !== null && $httpClient->getResponse() === $previousResponse)
			{
				$clientStatus = 0;
			}
			$status = $transportStatus !== null && $transportStatus >= 200
				? $transportStatus
				: ($clientStatus >= 100 ? $clientStatus : ($attempt->responseStatus ?? $transportStatus ?? 0));

			return $this->failure(
				$tmpFile,
				// Length and write failures can abort the transport; an exhausted deadline is still retryable.
				match (true)
				{
					$attempt->headerError !== null => self::FAILURE_CONTENT_LENGTH,
					$attempt->writeFailed || $attempt->copyFailed => self::FAILURE_BODY_WRITE,
					$status >= 200 && $status !== 200 => self::FAILURE_HTTP_STATUS,
					$deadlineExpired => self::FAILURE_DEADLINE,
					$status < 200 || (!$attempt->responseCreated && $transportStatus === null) => self::FAILURE_TRANSPORT,
					$clientStatus < 100 => self::FAILURE_TRANSPORT,
					!$lengthMatches => self::FAILURE_CONTENT_LENGTH,
					default => self::FAILURE_TEMP_FILE,
				},
				$status >= 100 && $status <= 599 ? $status : null,
				$httpClient->getError(),
				$status === 404 && $attempt->responseStatus === 404 && self::isGatewayNotFound($httpClient),
			);
		}

		$result = new Result();
		$result->setData([
			'file' => $tmpFile,
			'status' => 200,
			'expectedBytes' => $attempt->expectedBytes,
			'receivedBytes' => $attempt->receivedBytes,
		]);

		return $result;
	}

	/**
	 * The diagnostic fields of a refused download: kind, observed HTTP status and transport code, or none.
	 *
	 * @return array{download_failure?: mixed, observed_http_status?: mixed, transport_framework_code?: mixed}
	 */
	public static function failureDiagnostic(Result $download): array
	{
		$fields = ($download->getErrors()[0] ?? null)?->getCustomData()['download'] ?? null;

		return is_array($fields)
			? array_intersect_key($fields, array_flip(['download_failure', 'observed_http_status', 'transport_framework_code']))
			: [];
	}

	/**
	 * Whether the file gateway of the platform answered that the file does not exist. It does so only for a link it
	 * verified, so no repeat of the download can find the file. Any other 404 (a proxy without a route, a server
	 * that does not mount the path) proves nothing about the file, as a refused link, a server error or a lost
	 * connection does not.
	 */
	public static function isMissingFile(Result $download): bool
	{
		$fields = self::failureDiagnostic($download);

		return ($fields['download_failure'] ?? null) === self::FAILURE_HTTP_STATUS
			&& ($fields['observed_http_status'] ?? null) === 404
			&& (($download->getErrors()[0] ?? null)?->getCustomData()['download'][self::GATEWAY_NOT_FOUND] ?? false) === true;
	}

	/** The not-found answer of the file gateway: its JSON content type and its exact body. */
	private static function isGatewayNotFound(HttpClient $httpClient): bool
	{
		try
		{
			$body = $httpClient->getResponse()?->getBody();
			if ($httpClient->getContentType() !== 'application/json' || $body === null || !$body->isSeekable())
			{
				return false;
			}
			$body->rewind();

			return $body->read(strlen(self::GATEWAY_NOT_FOUND_BODY) + 1) === self::GATEWAY_NOT_FOUND_BODY;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function failure(
		string $tmpFile,
		string $kind,
		?int $status = null,
		array $errors = [],
		bool $gatewayNotFound = false,
	): Result
	{
		if (is_file($tmpFile))
		{
			unlink($tmpFile);
		}

		return (new Result())->addError(new Error('Could not download the saved document.', 'download_failed', [
			'download' => [
				'download_failure' => $kind,
				'observed_http_status' => $status,
				'transport_framework_code' => ProtocolHttpClient::unavailableDiagnostics($errors, true)
					['transport_framework_code'],
			] + ($gatewayNotFound ? [self::GATEWAY_NOT_FOUND => true] : []),
		]));
	}
}

final class DownloadAttempt
{
	public function __construct(
		public readonly ?int $requiredBytes = null,
		public readonly ?float $deadline = null,
	)
	{
	}

	public bool $responseCreated = false;

	public ?int $responseStatus = null;

	public int $receivedBytes = 0;

	public ?int $expectedBytes = null;

	public ?string $headerError = null;

	public bool $writeFailed = false;

	public bool $copyFailed = false;

	public bool $deadlineExpired = false;
}

final class CountingResponseBuilder implements ResponseBuilderInterface
{
	public function __construct(
		private readonly ResponseBuilderInterface $delegate,
		private readonly DownloadAttempt $attempt,
		private readonly ?ProtocolHttpClient $transport = null,
	)
	{
	}

	public function createFromString(string $response): Response
	{
		// The core cURL handler can concatenate interim and final headers without a blank line.
		if (!$this->transport?->selectedHandlerProvidesFinalResponseHeaders()
			&& preg_match_all(
				'/^HTTP\/\d+(?:\.\d+)?[ \t]+[1-5][0-9]{2}(?:[ \t][^\r\n]*)?\r?$/m',
				$response,
				$statusLines,
				PREG_OFFSET_CAPTURE,
			) > 1)
		{
			$response = substr($response, $statusLines[0][array_key_last($statusLines[0])][1]);
		}

		$this->attempt->responseCreated = true;
		$this->attempt->responseStatus = null;
		$this->attempt->receivedBytes = 0;
		$this->attempt->expectedBytes = null;
		$this->attempt->headerError = null;
		$this->attempt->writeFailed = false;
		$this->attempt->copyFailed = false;
		$this->readOriginalLength(HttpHeaders::createFromString($response));
		if ($this->attempt->requiredBytes !== null && $this->attempt->expectedBytes !== null
			&& $this->attempt->expectedBytes !== $this->attempt->requiredBytes)
		{
			$this->attempt->headerError = 'unexpected_length';
		}

		$built = $this->delegate->createFromString($this->headersForBuilder($response));
		$this->attempt->responseStatus = $built->getStatusCode();
		if ($this->attempt->headerError !== null && $built->hasHeader('Content-Length'))
		{
			$built = $this->asResponse($built->withHeader('Content-Length', '0'));
		}
		elseif ($this->attempt->headerError === null && $this->attempt->expectedBytes !== null)
		{
			$built = $this->asResponse($built->withHeader('Content-Length', (string)$this->attempt->expectedBytes));
		}

		return $this->asResponse($built->withBody(new CountingStream($built->getBody(), $this->attempt)));
	}

	private function headersForBuilder(string $response): string
	{
		// libcurl has already decoded a chunked body. Leaving the header makes the stock builder decode it again.
		if ($this->transport === null || !$this->transport->selectedHandlerDecodesTransferEncoding())
		{
			return $response;
		}

		$stripped = preg_replace('/^Transfer-Encoding:[ \t]*chunked[ \t]*\r?$/mi', '', $response);

		return is_string($stripped) ? $stripped : $response;
	}

	private function readOriginalLength(HttpHeaders $headers): void
	{
		$hasTransferEncoding = $headers->has('Transfer-Encoding');
		$hasContentLength = $headers->has('Content-Length');
		if ($hasTransferEncoding && $hasContentLength)
		{
			$this->attempt->headerError = 'ambiguous';

			return;
		}
		if (!$hasContentLength)
		{
			return;
		}

		$rawValues = $headers->get('Content-Length', true);
		if (!is_array($rawValues) || $rawValues === [])
		{
			$this->attempt->headerError = 'invalid';

			return;
		}

		$unique = [];
		foreach ($rawValues as $rawValue)
		{
			$parts = explode(',', (string)$rawValue);
			if ($parts === [])
			{
				$this->attempt->headerError = 'invalid';

				return;
			}
			foreach ($parts as $part)
			{
				$part = trim($part, " \t");
				if ($part === '' || preg_match('/^\d+$/D', $part) !== 1)
				{
					$this->attempt->headerError = 'invalid';

					return;
				}
				$normalized = ltrim($part, '0');
				$number = filter_var($normalized === '' ? '0' : $normalized, FILTER_VALIDATE_INT);
				if ($number === false)
				{
					$this->attempt->headerError = 'invalid';

					return;
				}
				$unique[(int)$number] = true;
			}
		}

		if (count($unique) !== 1)
		{
			$this->attempt->headerError = 'invalid';

			return;
		}

		$this->attempt->expectedBytes = (int)array_key_first($unique);
	}

	private function asResponse(\Psr\Http\Message\MessageInterface $message): Response
	{
		if (!$message instanceof Response)
		{
			throw new \RuntimeException('The response builder returned an unexpected message.');
		}

		return $message;
	}
}

final class CountingStream extends Stream
{
	public function __construct(
		private readonly StreamInterface $innerBody,
		private readonly DownloadAttempt $attempt,
	)
	{
		if ($innerBody instanceof Stream)
		{
			parent::__construct($innerBody);
		}
		else
		{
			parent::__construct('php://temp', 'r+');
		}
	}

	public function write(string $string): int
	{
		if ($this->attempt->headerError !== null
			|| ($this->attempt->requiredBytes !== null
				&& $this->attempt->receivedBytes + strlen($string) > $this->attempt->requiredBytes))
		{
			$this->attempt->writeFailed = true;
			throw new \RuntimeException('The content length is not usable.');
		}
		if ($this->attempt->deadline !== null && hrtime(true) / 1e9 >= $this->attempt->deadline)
		{
			$this->attempt->deadlineExpired = true;
			throw new \RuntimeException('The download deadline has expired.');
		}

		try
		{
			$written = $this->innerBody->write($string);
		}
		catch (\Throwable $exception)
		{
			// The client reports a throwing write as a network failure; the flag keeps it a local one.
			$this->attempt->writeFailed = true;
			throw $exception;
		}
		if ($written !== strlen($string))
		{
			$this->attempt->writeFailed = true;
			throw new \RuntimeException('The response body was written only in part.');
		}
		$this->attempt->receivedBytes += $written;

		return $written;
	}

	public function copyTo($stream)
	{
		$copied = $this->innerBody instanceof Stream
			? $this->innerBody->copyTo($stream)
			: $this->copyForeignBody($stream);
		$size = $this->innerBody->getSize();
		if ($copied === false || ($size !== null && $copied !== $size))
		{
			$this->attempt->copyFailed = true;
		}

		return $copied;
	}

	public function getSize(): ?int
	{
		return $this->innerBody->getSize();
	}

	public function rewind(): void
	{
		$this->innerBody->rewind();
	}

	public function seek(int $offset, int $whence = SEEK_SET): void
	{
		$this->innerBody->seek($offset, $whence);
	}

	public function tell(): int
	{
		return $this->innerBody->tell();
	}

	public function eof(): bool
	{
		return $this->innerBody->eof();
	}

	public function isSeekable(): bool
	{
		return $this->innerBody->isSeekable();
	}

	public function isWritable(): bool
	{
		return $this->innerBody->isWritable();
	}

	public function isReadable(): bool
	{
		return $this->innerBody->isReadable();
	}

	public function read(int $length): string
	{
		return $this->innerBody->read($length);
	}

	public function getContents(): string
	{
		return $this->innerBody->getContents();
	}

	public function __toString(): string
	{
		return $this->innerBody->__toString();
	}

	public function close(): void
	{
		$this->innerBody->close();
	}

	public function detach()
	{
		return $this->innerBody->detach();
	}

	public function getMetadata(?string $key = null)
	{
		return $this->innerBody->getMetadata($key);
	}

	private function copyForeignBody($stream): int|false
	{
		if ($this->innerBody->isSeekable())
		{
			$this->innerBody->rewind();
		}
		$copied = 0;
		while (!$this->innerBody->eof())
		{
			$chunk = $this->innerBody->read(8192);
			if ($chunk === '')
			{
				break;
			}
			$written = fwrite($stream, $chunk);
			if ($written === false || $written !== strlen($chunk))
			{
				return false;
			}
			$copied += $written;
		}

		return $copied;
	}
}
