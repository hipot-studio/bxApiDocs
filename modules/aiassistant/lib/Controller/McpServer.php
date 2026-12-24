<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\McpServer\Protocol\JsonRpcHandler;
use Bitrix\AiAssistant\McpServer\Protocol\ToolCallQuotaException;
use Bitrix\AiAssistant\McpToken\Service\RateLimiter;
use Bitrix\AiAssistant\Request\Service\Authentication\AuthenticationResultDto;
use Bitrix\AiAssistant\Request\Service\Authentication\McpTokenAuthenticator;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Web\Json;

/**
 * MCP protocol endpoint of a box installation, POST /mcp/server/.
 *
 * Raw transport, not an Engine ajax action: the Engine pre-filters (session authentication, CSRF)
 * are off and the body is plain JSON-RPC with no {status, data, errors} envelope. Nothing is
 * remembered between requests - gates and token are checked on every single one.
 */
class McpServer extends Controller
{
	public const MAX_REQUEST_BODY_BYTES = 65_536;
	public const JSON_DECODE_MAX_DEPTH = 32;
	public const REQUEST_RATE_LIMIT = 120;
	public const REQUEST_RATE_WINDOW = 60;
	public const CALL_RATE_LIMIT = 60;
	public const CALL_RATE_WINDOW = 60;

	/** Server variables that carry the bearer when the header itself does not reach PHP. */
	public const BEARER_SERVER_VARIABLES = [
		'REDIRECT_HTTP_AUTHORIZATION',
		'REMOTE_USER',
		'REDIRECT_REMOTE_USER',
	];

	protected function getDefaultPreFilters(): array
	{
		// Whatever authenticates this endpoint, it is not a portal session.
		return [
			new CloseSession(),
		];
	}

	public function handleAction(): HttpResponse
	{
		if (!$this->getFeature()->isBoxMcpServerEnabled())
		{
			// A closed gate must not be distinguishable from a path that does not exist.
			return $this->emptyResponse(404);
		}

		$request = $this->getHttpRequest();

		if (!$request->isPost())
		{
			return $this->methodNotAllowedResponse();
		}

		if (!$request->isHttps())
		{
			return $this->emptyResponse(403);
		}

		if (!$this->isOriginAllowed($request))
		{
			return $this->emptyResponse(403);
		}

		$addressLimitOutcome = $this->allowRequestFromAddress($request);
		if ($addressLimitOutcome !== RateLimiter::OUTCOME_ALLOWED)
		{
			return $addressLimitOutcome === RateLimiter::OUTCOME_CONTENDED
				? $this->emptyResponse(503)
				: $this->rateLimitedResponse();
		}

		$authenticated = $this->authenticate($request);
		if ($authenticated === null)
		{
			return $this->unauthorizedResponse();
		}

		// Account before interpreting the request. This is deliberately broader than the
		// tools/call quota: valid credentials cannot turn ping, malformed JSON, or an
		// unknown method into an unbounded CPU/memory workload.
		$requestLimitOutcome = $this->allowRequest($authenticated);
		if ($requestLimitOutcome !== RateLimiter::OUTCOME_ALLOWED)
		{
			return $requestLimitOutcome === RateLimiter::OUTCOME_CONTENDED
				? $this->emptyResponse(503)
				: $this->rateLimitedResponse();
		}

		if (!$this->isJsonContentType($request))
		{
			return $this->emptyResponse(415);
		}

		if (!$this->acceptsJson($request))
		{
			return $this->emptyResponse(406);
		}

		// HttpRequest::getInput() reads php://input in full, so the declared limit must
		// be checked before calling it. The actual-size guard below covers chunked and
		// lying clients.
		$declaredBodyStatus = $this->checkDeclaredBodyLength($request);
		if ($declaredBodyStatus !== null)
		{
			return $this->emptyResponse($declaredBodyStatus);
		}

		$handler = $this->getJsonRpcHandler();

		$decoded = $this->decodeBody($request);
		if ($decoded['tooLarge'])
		{
			return $this->emptyResponse(413);
		}

		if (!$decoded['parsed'])
		{
			return $this->jsonResponse($handler->parseError());
		}

		$message = $decoded['value'];
		if ($message instanceof \stdClass)
		{
			// The root JSON-RPC object is the handler envelope. Nested objects stay as stdClass so
			// the protocol layer can still distinguish a wire object from an empty JSON list.
			$message = (array)$message;
		}

		// This header identifies every request after initialize. It is checked before the request
		// object shape so that even a batch cannot bypass transport version negotiation. Initialize
		// itself negotiates the version and must always reach the JSON-RPC handler. An absent header
		// is not a rejection: MCP 2025-06-18 tells the server to assume 2025-03-26 for it.
		$protocolVersion = $request->getHeader('MCP-Protocol-Version');
		$isInitialize = is_array($message) && ($message['method'] ?? null) === 'initialize';
		if (!$isInitialize && !$handler->isSupportedProtocolVersion($protocolVersion === null ? null : (string)$protocolVersion))
		{
			return $this->emptyResponse(400);
		}

		if (!is_array($message) || $message === [] || array_is_list($message))
		{
			// Well-formed JSON that is not a single JSON-RPC object: a batch (removed from the
			// 2025-06-18 revision) or any other shape. Nothing failed to parse, so it is an invalid
			// Request, not a parse error.
			return $this->jsonResponse($handler->invalidRequestError());
		}

		try
		{
			$response = $handler->handle(
				$message,
				$authenticated->user->id,
				function () use ($authenticated): void {
					$limitOutcome = $this->allowToolCall($authenticated);
					if ($limitOutcome !== RateLimiter::OUTCOME_ALLOWED)
					{
						throw new ToolCallQuotaException($limitOutcome);
					}
				},
				// This endpoint is box-only, so a null snapshot here would be a token verified without
				// one; it denies everything, exactly like the empty snapshot it becomes.
				$authenticated->accessSnapshot ?? [],
			);
		}
		catch (ToolCallQuotaException $exception)
		{
			return $exception->outcome === RateLimiter::OUTCOME_CONTENDED
				? $this->emptyResponse(503)
				: $this->jsonResponse($handler->rateLimitError($message['id'] ?? null, self::CALL_RATE_WINDOW));
		}

		return $response === null
			? $this->emptyResponse(202)
			: $this->jsonResponse($response);
	}

	private function authenticate(HttpRequest $request): ?AuthenticationResultDto
	{
		$token = $this->extractBearerToken($request);
		if ($token === null)
		{
			return null;
		}

		try
		{
			return $this->getAuthenticator()->authenticate($token);
		}
		catch (\Throwable $exception)
		{
			// Every reason is the same answer: 401 without details. The reason is still kept for the
			// portal - never the bearer or any part of it, which would put a credential in the log.
			$this->getTracedLogger()->error(
				'MCP authentication failed: {exceptionClass}: {error}',
				[
					'exceptionClass' => $exception::class,
					'error' => mb_substr($exception->getMessage(), 0, JsonRpcHandler::MAX_LOGGED_ERROR_LENGTH),
				],
			);

			return null;
		}
	}

	/**
	 * The credential does not always reach PHP as a header. The shipped .htaccess of the product
	 * moves it into a server variable itself - `RewriteRule .* - [E=REMOTE_USER:%{HTTP:Authorization}]` -
	 * so on Apache HTTP_AUTHORIZATION stays empty while the bearer sits in REMOTE_USER; an internal
	 * rewrite additionally prefixes such a variable with REDIRECT_. The same order is already used by
	 * the cloud filter of the module and by the JWT receiver of `microservice`.
	 *
	 * None of these variables can be forged by a client: a header of the same name arrives as HTTP_*
	 * and never overwrites them. A portal with NTLM keeps a login in REMOTE_USER, which simply does
	 * not match the Bearer pattern and is skipped.
	 */
	private function extractBearerToken(HttpRequest $request): ?string
	{
		$candidates = [(string)($request->getHeader('Authorization') ?? '')];

		$server = $request->getServer();
		foreach (self::BEARER_SERVER_VARIABLES as $variable)
		{
			$candidates[] = (string)($server->get($variable) ?? '');
		}

		foreach ($candidates as $candidate)
		{
			if (preg_match('/^Bearer +([^[:space:]]+)$/iD', $candidate, $matches) === 1)
			{
				return $matches[1];
			}
		}

		return null;
	}

	private function allowToolCall(AuthenticationResultDto $authenticated): string
	{
		$tokenId = $authenticated->tokenId;
		if ($tokenId === null)
		{
			return RateLimiter::OUTCOME_EXHAUSTED;
		}

		return $this->getRateLimiter()->allowWithOutcome('call:' . $tokenId, self::CALL_RATE_LIMIT, self::CALL_RATE_WINDOW);
	}

	/**
	 * Two independent budgets, not one per (token, IP) pair: a token stays capped no matter how many
	 * addresses it is used from, and one address stays capped across tokens. The address budget is
	 * accounted before authentication, so that guessing tokens from one address cannot buy unbounded
	 * database lookups and log writes.
	 */
	private function allowRequest(AuthenticationResultDto $authenticated): string
	{
		$tokenId = $authenticated->tokenId;
		if ($tokenId === null)
		{
			return RateLimiter::OUTCOME_EXHAUSTED;
		}

		return $this->getRateLimiter()->allowWithOutcome(
			'request:' . $tokenId,
			self::REQUEST_RATE_LIMIT,
			self::REQUEST_RATE_WINDOW,
		);
	}

	private function allowRequestFromAddress(HttpRequest $request): string
	{
		// ponytail: без trusted-proxy весь NAT делит один IP-бюджет, включая неавторизованные попытки;
		// при жалобах - резолвер доверенных прокси в main
		return $this->getRateLimiter()->allowWithOutcome(
			'request-ip:' . $this->getRemoteAddress($request),
			self::REQUEST_RATE_LIMIT,
			self::REQUEST_RATE_WINDOW,
		);
	}

	private function getRemoteAddress(HttpRequest $request): string
	{
		try
		{
			$remoteAddress = (string)($request->getRemoteAddress() ?? '');
		}
		catch (\Throwable)
		{
			$remoteAddress = '';
		}

		// Forwarded headers are intentionally not used here: main has no trusted-proxy
		// resolver, and trusting them would let a caller select its own rate-limit key.
		return $remoteAddress === '' ? 'unknown' : $remoteAddress;
	}

	/**
	 * An origin is scheme + host + effective port, and all three have to match the canonical portal
	 * address, which comes from the portal settings and never from the Host header - otherwise the
	 * check would validate the attacker's own input. Anything unparseable is a denial.
	 */
	private function isOriginAllowed(HttpRequest $request): bool
	{
		$origin = (string)($request->getHeader('Origin') ?? '');
		if ($origin === '')
		{
			return true;
		}

		$canonical = $this->canonicalOrigin();
		if ($canonical === null)
		{
			return false;
		}

		$parsed = $this->parseOrigin($origin);

		return $parsed !== null && $parsed === $canonical;
	}

	/**
	 * @return array{scheme: string, host: string, port: int}|null
	 */
	private function parseOrigin(string $origin): ?array
	{
		try
		{
			$parts = parse_url(trim($origin));
		}
		catch (\Throwable)
		{
			return null;
		}

		if (!is_array($parts))
		{
			return null;
		}

		$scheme = strtolower((string)($parts['scheme'] ?? ''));
		$host = strtolower((string)($parts['host'] ?? ''));
		if (
			$scheme === ''
			|| $host === ''
			|| isset($parts['user'])
			|| isset($parts['pass'])
			|| isset($parts['path'])
			|| isset($parts['query'])
			|| isset($parts['fragment'])
		)
		{
			// A serialized origin carries scheme://host[:port] and nothing else.
			return null;
		}

		return [
			'scheme' => $scheme,
			'host' => $host,
			'port' => (int)($parts['port'] ?? self::defaultPort($scheme)),
		];
	}

	/**
	 * @return array{scheme: string, host: string, port: int}|null
	 */
	private function canonicalOrigin(): ?array
	{
		$host = $this->getCanonicalHost();
		if ($host === '')
		{
			return null;
		}

		// The endpoint is HTTPS-only, so the canonical origin of the portal is its https form.
		return $this->parseOrigin(str_contains($host, '://') ? $host : 'https://' . $host);
	}

	private static function defaultPort(string $scheme): int
	{
		return $scheme === 'http' ? 80 : 443;
	}

	protected function getCanonicalHost(): string
	{
		if (defined('SITE_SERVER_NAME') && SITE_SERVER_NAME !== '')
		{
			return (string)SITE_SERVER_NAME;
		}

		return (string)Option::get('main', 'server_name', '');
	}

	private function isJsonContentType(HttpRequest $request): bool
	{
		$contentType = $request->getHeader('Content-Type');
		if ($contentType === null)
		{
			return false;
		}

		$parts = $this->splitHeaderValue((string)$contentType, ';');
		if ($parts === null)
		{
			return false;
		}

		$mediaType = strtolower(trim((string)array_shift($parts)));
		if ($mediaType !== 'application/json')
		{
			return false;
		}

		return $this->areValidMediaTypeParameters($parts);
	}

	private function acceptsJson(HttpRequest $request): bool
	{
		$accept = $request->getHeader('Accept');
		if ($accept === null)
		{
			return true;
		}

		$mediaRanges = $this->parseAcceptRanges((string)$accept);
		if ($mediaRanges === null)
		{
			// A header that does not follow the grammar states no preference at all, so it is read as
			// the */* of an absent Accept instead of refusing a client over its own broken syntax.
			return true;
		}

		$bestSpecificity = -1;
		$bestQuality = 0.0;

		foreach ($mediaRanges as [$mediaRange, $quality])
		{
			$specificity = match ($mediaRange) {
				'application/json' => 2,
				'application/*' => 1,
				'*/*' => 0,
				default => -1,
			};
			if ($specificity < 0)
			{
				continue;
			}

			if ($specificity > $bestSpecificity)
			{
				$bestSpecificity = $specificity;
				$bestQuality = $quality;
			}
			elseif ($specificity === $bestSpecificity)
			{
				$bestQuality = max($bestQuality, $quality);
			}
		}

		return $bestSpecificity >= 0 && $bestQuality > 0.0;
	}

	/**
	 * Ranges carrying a media parameter are dropped: RFC 7231 says only the parameters before `q`
	 * describe the media type, so such a range asks for a representation this endpoint does not
	 * serve. Everything after `q` is an accept-extension and says nothing about the media type.
	 *
	 * @return array<int, array{0: string, 1: float}>|null null when the header cannot be parsed
	 */
	private function parseAcceptRanges(string $accept): ?array
	{
		$rawMediaRanges = $this->splitHeaderValue($accept, ',');
		if ($rawMediaRanges === null)
		{
			return null;
		}

		$mediaRanges = [];
		foreach ($rawMediaRanges as $rawMediaRange)
		{
			$rawMediaRange = trim($rawMediaRange);
			if ($rawMediaRange === '')
			{
				continue;
			}

			$parts = $this->splitHeaderValue($rawMediaRange, ';');
			if ($parts === null)
			{
				return null;
			}

			$mediaRange = strtolower(trim((string)array_shift($parts)));
			if (!$this->isValidMediaRange($mediaRange))
			{
				return null;
			}

			$quality = 1.0;
			$qualitySeen = false;
			$hasMediaParameters = false;
			foreach ($parts as $part)
			{
				$parameter = $this->parseMediaTypeParameter($part);
				if ($parameter === null)
				{
					return null;
				}

				[$name, $value] = $parameter;
				if ($name !== 'q')
				{
					if (!$qualitySeen)
					{
						$hasMediaParameters = true;
					}

					continue;
				}

				if ($qualitySeen || !$this->isValidQualityValue($value))
				{
					return null;
				}

				$qualitySeen = true;
				$quality = (float)$value;
			}

			if ($hasMediaParameters)
			{
				continue;
			}

			$mediaRanges[] = [$mediaRange, $quality];
		}

		return $mediaRanges;
	}

	private function splitHeaderValue(string $value, string $delimiter): ?array
	{
		$parts = [];
		$current = '';
		$inQuotes = false;
		$escaped = false;

		for ($index = 0, $length = strlen($value); $index < $length; $index++)
		{
			$character = $value[$index];
			if ($escaped)
			{
				$current .= $character;
				$escaped = false;

				continue;
			}

			if ($inQuotes && $character === '\\')
			{
				$current .= $character;
				$escaped = true;

				continue;
			}

			if ($character === '"')
			{
				$current .= $character;
				$inQuotes = !$inQuotes;

				continue;
			}

			if (!$inQuotes && $character === $delimiter)
			{
				$parts[] = $current;
				$current = '';

				continue;
			}

			$current .= $character;
		}

		if ($inQuotes || $escaped)
		{
			return null;
		}

		$parts[] = $current;

		return $parts;
	}

	private function areValidMediaTypeParameters(array $parameters): bool
	{
		foreach ($parameters as $parameter)
		{
			if ($this->parseMediaTypeParameter($parameter) === null)
			{
				return false;
			}
		}

		return true;
	}

	private function isValidMediaRange(string $mediaRange): bool
	{
		$parts = explode('/', $mediaRange);

		return count($parts) === 2
			&& ($parts[0] === '*' || $this->isValidToken($parts[0]))
			&& ($parts[1] === '*' || $this->isValidToken($parts[1]))
			&& ($parts[0] !== '*' || $parts[1] === '*');
	}

	private function parseMediaTypeParameter(string $parameter): ?array
	{
		$parts = explode('=', trim($parameter), 2);
		if (count($parts) !== 2)
		{
			return null;
		}

		$name = strtolower(trim($parts[0]));
		$value = trim($parts[1]);
		if (!$this->isValidToken($name) || !$this->isValidParameterValue($value))
		{
			return null;
		}

		return [$name, $value];
	}

	private function isValidParameterValue(string $value): bool
	{
		return $this->isValidToken($value)
			|| preg_match('/^"(?:[^"\\\\]|\\\\.)*"$/D', $value) === 1;
	}

	private function isValidToken(string $value): bool
	{
		return preg_match('/^[A-Za-z0-9!#$%&\'*+\-.^_`|~]+$/D', $value) === 1;
	}

	private function isValidQualityValue(string $value): bool
	{
		return preg_match('/^(?:0(?:\.\d{0,3})?|1(?:\.0{0,3})?)$/D', $value) === 1;
	}

	/**
	 * Parsing and shape are two different failures, so the outcome has to keep them apart.
	 *
	 * @return array{parsed: bool, value: mixed, tooLarge: bool}
	 */
	private function decodeBody(HttpRequest $request): array
	{
		$body = $this->readRequestBody($request);
		if (strlen($body) > self::MAX_REQUEST_BODY_BYTES)
		{
			return ['parsed' => false, 'value' => null, 'tooLarge' => true];
		}

		if (trim($body) === '')
		{
			return ['parsed' => false, 'value' => null, 'tooLarge' => false];
		}

		try
		{
			return ['parsed' => true, 'value' => json_decode(
				$body,
				false,
				self::JSON_DECODE_MAX_DEPTH,
				JSON_THROW_ON_ERROR,
			), 'tooLarge' => false];
		}
		catch (\JsonException)
		{
			return ['parsed' => false, 'value' => null, 'tooLarge' => false];
		}
	}

	/**
	 * The production reader stops at one byte over the JSON-RPC body limit. Tests override this
	 * seam to supply FakeHttpRequest data; HttpRequest::getInput() must not be used in production
	 * because it loads php://input in full before this controller can reject it.
	 */
	protected function readRequestBody(HttpRequest $request): string
	{
		$body = file_get_contents('php://input', false, null, 0, self::MAX_REQUEST_BODY_BYTES + 1);

		return is_string($body) ? $body : '';
	}

	/**
	 * A length that is not a number is a broken request, not an oversized one, so the two failures
	 * answer differently.
	 *
	 * @return int|null the status to answer with, or null when the declared length is acceptable
	 */
	private function checkDeclaredBodyLength(HttpRequest $request): ?int
	{
		$contentLength = trim((string)($request->getHeader('Content-Length') ?? ''));
		if ($contentLength === '')
		{
			return null;
		}

		if (!preg_match('/^\d+\z/', $contentLength))
		{
			return 400;
		}

		return (int)$contentLength > self::MAX_REQUEST_BODY_BYTES ? 413 : null;
	}

	private function jsonResponse(array $payload): HttpResponse
	{
		$response = new HttpResponse();
		$response->setStatus(200);
		$response->addHeader('Content-Type', 'application/json');
		$response->addHeader('Cache-Control', 'no-store');
		$response->setContent(Json::encode($payload));

		return $response;
	}

	private function emptyResponse(int $status): HttpResponse
	{
		$response = new HttpResponse();
		$response->setStatus($status);
		$response->addHeader('Cache-Control', 'no-store');

		return $response;
	}

	private function methodNotAllowedResponse(): HttpResponse
	{
		$response = $this->emptyResponse(405);
		$response->addHeader('Allow', 'POST');

		return $response;
	}

	private function rateLimitedResponse(): HttpResponse
	{
		$response = $this->emptyResponse(429);
		$response->addHeader('Retry-After', (string)self::REQUEST_RATE_WINDOW);

		return $response;
	}

	private function unauthorizedResponse(): HttpResponse
	{
		$response = $this->emptyResponse(401);
		$response->addHeader('WWW-Authenticate', 'Bearer realm="mcp"');

		return $response;
	}

	protected function getHttpRequest(): HttpRequest
	{
		return Context::getCurrent()->getRequest();
	}

	protected function getFeature(): Feature
	{
		return Feature::getInstance();
	}

	protected function getAuthenticator(): McpTokenAuthenticator
	{
		return ServiceLocator::getInstance()->get(McpTokenAuthenticator::class);
	}

	protected function getRateLimiter(): RateLimiter
	{
		return ServiceLocator::getInstance()->get(RateLimiter::class);
	}

	protected function getJsonRpcHandler(): JsonRpcHandler
	{
		return JsonRpcHandler::createDefault();
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}
}
