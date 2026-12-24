<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Request\Service\Authentication;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Entity\McpIssuedToken;
use Bitrix\AiAssistant\Exceptions\AccessDeniedException;
use Bitrix\AiAssistant\Exceptions\InvalidArgumentException;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Repository\McpIssuedTokenRepository;
use Bitrix\AiAssistant\Request\Dto\AuthenticatedUserDto;
use Bitrix\AiAssistant\Request\Service\RevocationService;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;
use Bitrix\Main\Web\JWT;
use Bitrix\Main\Web\JWK;
use Bitrix\AiAssistant\Option\Service\OptionService;
use DomainException;
use UnexpectedValueException;

Loc::loadMessages(__FILE__);

final class JwtUserAuthenticator implements UserAuthenticatorInterface
{
	protected const CLOCK_SKEW_SECONDS = 15; // seconds allowed for clock difference
	private const HTTP_TIMEOUT_SECONDS = 5;
	private const SOCKET_TIMEOUT_SECONDS = 5;
	private const JWKS_CACHE_TTL = 300; // seconds to keep JWKS cache
	private const CLAIM_USER_ID = 'puid';
	private const CLAIM_MCP = 'mcp';
	private const SUPPORTED_ALGORITHMS = ['RS256', 'RS512'];
	private const ACTIVITY_UPDATE_INTERVAL = 300; // seconds between two actual activity writes
	private const BACKFILL_MCP_CLAIM = 'aiassistant.bitrix_mcp';
	private const BACKFILL_TOKEN_LIFETIME = 10 * 86400; // the only lifetime the manual issue used
	private const BACKFILL_TITLE_MESSAGE = 'AIASSISTANT_MCP_TOKEN_BACKFILLED_TITLE';

	protected array $jwksCache = [];
	protected ?string $jwksCacheUrl = null; // cached URL reference
	private int $jwksFetchedAt = 0;
	private int $originalLeeway = 0;

	/**
	 * Cloud branch of UserAuthenticatorInterface: the JWT validation below, wrapped in the common
	 * result. There is no token id in this branch - the cloud has no local token row.
	 * @throws InvalidArgumentException
	 */
	public function authenticate(string $bearer): AuthenticationResultDto
	{
		return new AuthenticationResultDto($this->authenticateUser($bearer));
	}

	/**
	 * Resolve authenticated user from JWT token.
	 * Performs full validation (signature, time claims, audience, revocation, active user) and returns DTO.
	 * @throws InvalidArgumentException
	 */
	public function authenticateUser(string $token): AuthenticatedUserDto
	{
		return $this->withTemporaryLeeway(function () use ($token): AuthenticatedUserDto {
			$unsafeClaims = $this->decodeJwtPayloadUnsafe($token);
			$this->checkRevocation(false, $unsafeClaims);

			$payload = $this->decodeAndVerify($token);
			$this->validateTimeClaims($payload); // exp + nbf checks
			$this->validateIatClaim($payload); // iat presence enforced
			$this->validateAudience($payload);
			$this->checkRevocation(true, $payload);

			$userId = $this->ensureUserIdClaim($payload);
			$this->assertActiveUserExists($userId);
			$mcpClaim = $this->extractMcpClaim($payload);
			$this->recordActivity($payload, $userId);

			return new AuthenticatedUserDto($userId, $mcpClaim);
		});
	}

	/**
	 * Temporarily adjust JWT leeway for clock skew handling.
	 * Restores original leeway after callback execution.
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 * @throws InvalidArgumentException
	 */
	private function withTemporaryLeeway(callable $callback): mixed
	{
		$this->originalLeeway = JWT::$leeway;
		JWT::$leeway = self::CLOCK_SKEW_SECONDS;
		try
		{
			return $callback();
		}
		catch (DomainException|UnexpectedValueException|AccessDeniedException $e)
		{
			throw new InvalidArgumentException('Invalid JWT token: ' . $e->getMessage(), previous: $e);
		}
		finally
		{
			JWT::$leeway = $this->originalLeeway;
		}
	}

	/**
	 * @throws AccessDeniedException
	 */
	protected function getJwks(): array
	{
		$jwksUrl = $this->getJwksUrl();
		if ($this->isJwksCacheValid($jwksUrl))
		{
			return $this->jwksCache;
		}
		$raw = $this->fetchJwks($jwksUrl);

		return $this->parseAndCacheJwks($raw, $jwksUrl);
	}

	private function decodeAndVerify(string $token): object
	{
		$header = $this->decodeJwtHeader($token);
		if (!in_array($header['alg'] ?? null, self::SUPPORTED_ALGORITHMS, true))
		{
			throw new AccessDeniedException('Unsupported JWT algorithm');
		}
		$keys = $this->getJwks();
		$payload = JWT::decode($token, $keys, self::SUPPORTED_ALGORITHMS);
		if (!$payload)
		{
			throw new AccessDeniedException('Invalid JWT payload');
		}

		return $payload;
	}

	/**
	 * Tool sets the token was issued for. Taken from the verified payload only: the scope
	 * check downstream is worth nothing on a claim nobody has authenticated.
	 */
	private function extractMcpClaim(object $payload): ?string
	{
		if (!property_exists($payload, self::CLAIM_MCP))
		{
			return null;
		}

		$claim = $payload->{self::CLAIM_MCP};
		if (!is_string($claim))
		{
			throw new AccessDeniedException('Invalid MCP claim');
		}

		return $claim;
	}

	private function ensureUserIdClaim(object $payload): int
	{
		$claimName = self::CLAIM_USER_ID;
		if (empty($payload->{$claimName}))
		{
			throw new AccessDeniedException('Missing user ID in token');
		}
		if (!$this->isIntegerInPuid($payload->{$claimName}))
		{
			throw new AccessDeniedException('Invalid user ID in token');
		}
		if ((int)$payload->{$claimName} <= 0)
		{
			throw new AccessDeniedException('User ID must be positive integer');
		}

		return (int)$payload->{$claimName};
	}

	private function isJwksCacheValid(string $url): bool
	{
		return !empty($this->jwksCache)
			&& $this->jwksCacheUrl === $url
			&& (time() - $this->jwksFetchedAt) < self::JWKS_CACHE_TTL;
	}

	private function fetchJwks(string $url): string
	{
		$http = new HttpClient([
			'timeout' => self::HTTP_TIMEOUT_SECONDS,
			'socketTimeout' => self::SOCKET_TIMEOUT_SECONDS,
			'compress' => true,
		]);
		$body = $http->get($url);
		$errors = $http->getError();
		$status = $http->getStatus();
		if ($body === false)
		{
			$errMsg = $errors ? ('HTTP client error: ' . implode('; ', $errors)) : 'Unable to fetch JWKS';
			throw new AccessDeniedException($errMsg);
		}
		if ($status !== 200)
		{
			throw new AccessDeniedException('Unable to fetch JWKS: HTTP ' . $status);
		}
		if (trim($body) === '')
		{
			throw new AccessDeniedException('Empty JWKS response');
		}

		return $body;
	}

	private function parseAndCacheJwks(string $raw, string $url): array
	{
		try
		{
			$this->jwksCache = JWK::parseKeySet($raw);
			$this->jwksCacheUrl = $url;
			$this->jwksFetchedAt = time();
		}
		catch (\UnexpectedValueException $e)
		{
			throw new AccessDeniedException('Invalid JWKS format');
		}

		return $this->jwksCache;
	}

	private function validateTimeClaims(object $payload): void
	{
		if (!isset($payload->exp))
		{
			throw new AccessDeniedException('Missing exp claim');
		}
		if (isset($payload->nbf) && !is_numeric($payload->nbf))
		{
			throw new AccessDeniedException('Invalid nbf claim');
		}
	}

	private function validateIatClaim(object $payload): void
	{
		if (!isset($payload->iat) || !is_numeric($payload->iat))
		{
			throw new AccessDeniedException('Missing iat claim');
		}
	}

	private function validateAudience(object $payload): void
	{
		if (!isset($payload->aud))
		{
			throw new AccessDeniedException('Missing aud claim');
		}
		$expected = $this->getCurrentPortalName();
		$claim = $payload->aud;
		$ok = false;
		if (is_string($claim))
		{
			$ok = hash_equals($expected, strtolower($claim));
		}
		elseif (is_array($claim))
		{
			foreach ($claim as $c)
			{
				if (is_string($c) && hash_equals($expected, strtolower($c)))
				{
					$ok = true;

					break;
				}
			}
		}
		if (!$ok)
		{
			throw new AccessDeniedException('Invalid audience');
		}
	}

	protected function getJwksUrl(): string
	{
		/** @var OptionService $optionService */
		$optionService = ServiceLocator::getInstance()->get(OptionService::class);
		$dto = $optionService->getData();
		$url = trim($dto->jwksUrl);
		if ($url === '')
		{
			throw new AccessDeniedException('JWKS URL not configured');
		}

		return $url;
	}

	protected function decodeJwtHeader(string $token): array
	{
		[$headerB64] = explode('.', $token);
		$headerJson = base64_decode(strtr($headerB64, '-_', '+/'));
		try
		{
			return Json::decode($headerJson) ?? [];
		}
		catch (ArgumentException)
		{
			return [];
		}
	}

	private function decodeJwtPayloadUnsafe(string $token): array
	{
		$parts = explode('.', $token);
		if (count($parts) < 2)
		{
			return [];
		}
		[, $payloadB64] = $parts;
		$payloadJson = base64_decode(strtr($payloadB64, '-_', '+/'));

		return json_decode($payloadJson, true) ?: [];
	}

	/**
	 * Unified revocation check method.
	 * @param bool $validated indicates whether claims come from verified payload (true) or unsafe decoded data (false).
	 * @param array|object $claims claims source.
	 * @throws AccessDeniedException
	 */
	private function checkRevocation(bool $validated, array|object $claims): void
	{
		// Normalize access to claims.
		$aud = is_array($claims) ? ($claims['aud'] ?? null) : ($claims->aud ?? null);
		$puid = is_array($claims) ? ($claims[self::CLAIM_USER_ID] ?? null) : ($claims->{self::CLAIM_USER_ID} ?? null);
		$iat = is_array($claims) ? ($claims['iat'] ?? null) : ($claims->iat ?? null);
		$exp = is_array($claims) ? ($claims['exp'] ?? null) : ($claims->exp ?? null);

		// For unsafe (pre-validation) we skip if required fields missing; validated must have all fields.
		if (!$validated)
		{
			if (
				(!is_string($aud) && !is_array($aud))
				|| !$this->isIntegerInPuid($puid)
				|| !is_numeric($iat)
				|| !is_numeric($exp)
			)
			{
				return; // insufficient data, will fail later if actually invalid
			}
		}
		elseif (
			(!is_string($aud) && !is_array($aud))
			|| !$this->isIntegerInPuid($puid)
			|| !is_numeric($iat)
			|| !is_numeric($exp)
		)
		{
			throw new AccessDeniedException('Invalid revocation claims');
		}

		$service = $this->getRevocationService();
		if ($service->isRevoked($this->getCurrentPortalName(), (int)$puid, (int)$iat, (int)$exp))
		{
			throw new AccessDeniedException('Token revoked');
		}
	}

	private function getRevocationService(): RevocationService
	{
		return ServiceLocator::getInstance()->get(RevocationService::class);
	}

	/**
	 * The accounting is optional: the claims are fully verified and the owner is active by now, so
	 * neither a missing registry column nor a failed write may change the authentication result.
	 *
	 * Nothing of it happens until the management readiness is confirmed: the whole new behaviour
	 * stays off before the network release. Stopping the issue with the scopes flag does not stop
	 * the accounting, the readiness option does.
	 */
	private function recordActivity(object $payload, int $userId): void
	{
		try
		{
			if (!Feature::getInstance()->isMcpTokenManagementEnabled())
			{
				return;
			}

			$repository = new McpIssuedTokenRepository();
			$iat = (int)$payload->iat;
			$stored = $repository->findByIdentity($userId, $iat);
			if ($stored !== null)
			{
				if ($this->isActivityWriteDue($stored->lastActivityAt))
				{
					$repository->updateLastActivity((int)$stored->id, new DateTime());
				}

				return;
			}

			if ($this->isBackfillableToken($payload))
			{
				$this->backfillToken($repository, $payload, $userId);
			}
		}
		catch (\Throwable $exception)
		{
			$this->logActivityFailure($exception);
		}
	}

	private function isActivityWriteDue(?DateTime $lastActivityAt): bool
	{
		return $lastActivityAt === null
			|| (time() - $lastActivityAt->getTimestamp()) >= self::ACTIVITY_UPDATE_INTERVAL;
	}

	/**
	 * A connection of the manual issue that predates the registry. The claim alone does not tell it
	 * apart: an external OAuth client carries the same one but is issued for an hour, while the
	 * manual issue only ever used ten days. The lifetime is compared with the clock skew allowance,
	 * because the network computes exp before iat. An ambiguous lifetime is left alone, and a scoped
	 * or unknown claim is never taken for the unrestricted one.
	 */
	private function isBackfillableToken(object $payload): bool
	{
		if (($payload->{self::CLAIM_MCP} ?? null) !== self::BACKFILL_MCP_CLAIM)
		{
			return false;
		}

		$lifetime = (int)$payload->exp - (int)$payload->iat;

		return abs($lifetime - self::BACKFILL_TOKEN_LIFETIME) <= self::CLOCK_SKEW_SECONDS;
	}

	/**
	 * The dates and the access of the original issue, never extended and never widened. A parallel
	 * first request holds the identity lock, and the optional accounting is skipped rather than
	 * queued behind it. A revocation stored while the row was being written removes it again: an
	 * already closed connection must not come back to the grid.
	 */
	private function backfillToken(McpIssuedTokenRepository $repository, object $payload, int $userId): void
	{
		$iat = (int)$payload->iat;
		$exp = (int)$payload->exp;
		if (!$repository->lockIdentity($userId, $iat))
		{
			return;
		}

		try
		{
			if ($repository->findByIdentity($userId, $iat) !== null)
			{
				return;
			}

			$id = $repository->addBackfilledRecord(new McpIssuedToken(
				userId: $userId,
				title: (string)(Loc::getMessage(self::BACKFILL_TITLE_MESSAGE) ?? self::BACKFILL_TITLE_MESSAGE),
				scopes: [],
				puid: $userId,
				iat: $iat,
				expiresAt: DateTime::createFromTimestamp($exp),
				type: McpIssuedToken::TYPE_USER,
				createdAt: DateTime::createFromTimestamp($iat),
				lastActivityAt: new DateTime(),
			));

			if ($this->getRevocationService()->isRevoked($this->getCurrentPortalName(), $userId, $iat, $exp))
			{
				$repository->deleteById($id);
			}
		}
		finally
		{
			$repository->unlockIdentity($userId, $iat);
		}
	}

	private function logActivityFailure(\Throwable $exception): void
	{
		try
		{
			ServiceLocator::getInstance()->get(TracedLogger::class)->warning(
				'Cannot record MCP token activity',
				['exceptionClass' => $exception::class],
			);
		}
		catch (\Throwable)
		{
			// Diagnostics of an optional step must not break the request it belongs to.
		}
	}

	private function getCurrentPortalName(): string
	{
		$urlManager = UrlManager::getInstance();
		$hostWithSchema = $urlManager->getHostUrl();

		return (string)parse_url($hostWithSchema, PHP_URL_HOST);
	}

	protected function isIntegerInPuid(mixed $puid): bool
	{
		return is_int($puid) || (is_string($puid) && preg_match('/^-?\d+$/', $puid));
	}

	private function assertActiveUserExists(?int $userId): void
	{
		if ($userId === null)
		{
			throw new AccessDeniedException('User ID is null');
		}
		$user = UserTable::getById($userId)->fetch();
		if (!$user)
		{
			throw new AccessDeniedException('User not found');
		}
		if (($user['ACTIVE'] ?? 'N') !== 'Y')
		{
			throw new AccessDeniedException('User is inactive');
		}
	}
}
