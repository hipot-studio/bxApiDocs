<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpToken\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Definition\ToolSet\ProductGroupCatalog;
use Bitrix\AiAssistant\McpToken\Dto\IssuedTokenDto;
use Bitrix\AiAssistant\McpToken\Dto\VerifiedTokenDto;
use Bitrix\AiAssistant\McpToken\Exception\ForbiddenException;
use Bitrix\AiAssistant\McpToken\Exception\IssueFailedException;
use Bitrix\AiAssistant\McpToken\Exception\LimitException;
use Bitrix\AiAssistant\McpToken\Exception\RateLimitException;
use Bitrix\AiAssistant\McpToken\Exception\ValidationException;
use Bitrix\AiAssistant\Model\McpTokenTable;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\AiAssistant\Rest\SignedUserAccessGate;
use Bitrix\AiAssistant\Service\McpTokenIssueService;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

/**
 * The single owner of an MCP token lifecycle: issue, verify, revoke.
 *
 * The full token value exists only in the result of issue() - the database keeps the public
 * selector and a SHA-256 fingerprint of the secret, so an owner of the box who reads the code
 * and the database still cannot reconstruct a token (Kerckhoffs). Every verification failure
 * looks the same from the outside, and anything unexpected (no CSPRNG, no database, no owner
 * admission) is a denial, never a pass.
 */
class TokenService
{
	public const TOKEN_PREFIX = 'bxmcp_';
	public const SELECTOR_LENGTH = 16;
	public const SECRET_LENGTH = 43;
	public const MAX_ACTIVE_TOKENS = 10;
	public const MAX_TITLE_LENGTH = 255;
	// The byte limit of TEXT in MySQL, not a limit on the number of tool sets.
	public const MAX_SNAPSHOT_BYTES = 65535;

	private const SECRET_BYTES = 32;
	// 12 random bytes are exactly SELECTOR_LENGTH base64url characters.
	private const SELECTOR_BYTES = 12;
	private const ISSUE_LOCK_PREFIX = 'aiassistant_mcp_token_issue_';
	private const ISSUE_LOCK_TIMEOUT = 0;
	private const SELECTOR_ATTEMPTS = 3;
	private const LAST_USED_COALESCE_SEC = 60;
	private const LAST_USED_CACHE_DIR = '/aiassistant/mcptoken/last-used/';

	private const CREATE_RATE_LIMIT = 10;
	private const CREATE_RATE_WINDOW = 3600;

	public function __construct(
		private readonly RateLimiter $rateLimiter = new RateLimiter(),
		private readonly SignedUserAccessGate $accessGate = new SignedUserAccessGate(),
		private readonly ?Feature $feature = null,
		private readonly ?ProductGroupCatalog $groupCatalog = null,
	)
	{
	}

	/**
	 * The order of the checks and the reason each reports repeat the cloud issue service, so one
	 * form shows the same message on both installations.
	 *
	 * @param int $days Lifetime from the fixed scale, {@see McpTokenIssueService::TTL_OPTIONS}
	 * @param array<mixed> $groups Product group codes the connection is issued for
	 * @throws ValidationException|ForbiddenException|LimitException|RateLimitException|IssueFailedException
	 */
	public function issue(int $userId, string $title, int $days, array $groups): IssuedTokenDto
	{
		// Issuing is the only lifecycle step behind the administrator switch and the creators
		// audience: verify and revoke must keep working for connections that are already out.
		if ($userId <= 0 || !$this->getFeature()->isBoxMcpServerEnabled() || !$this->isAdmittedEmployee($userId) || !$this->isTokenCreator($userId))
		{
			throw new ForbiddenException();
		}

		$title = trim($title);
		if ($title === '')
		{
			throw new ValidationException(ValidationException::TITLE_REQUIRED);
		}

		if (mb_strlen($title) > self::MAX_TITLE_LENGTH)
		{
			throw new ValidationException(ValidationException::TITLE_TOO_LONG);
		}

		if (!in_array($days, McpTokenIssueService::TTL_OPTIONS, true))
		{
			throw new ValidationException(ValidationException::INVALID_TTL);
		}

		$snapshot = $this->buildAccessSnapshot($groups);

		// count + insert must be one critical section: a transaction alone lets two parallel
		// issues both see nine active tokens and both insert. The hourly slot is taken inside it,
		// last of all the checks, so neither a refusal nor a lost lock spends one.
		$lockName = self::ISSUE_LOCK_PREFIX . $userId;
		if (!$this->acquireLock($lockName))
		{
			throw new RateLimitException();
		}

		try
		{
			if ($this->countActiveTokens($userId) >= self::MAX_ACTIVE_TOKENS)
			{
				throw new LimitException();
			}

			if (!$this->rateLimiter->allow('create:' . $userId, self::CREATE_RATE_LIMIT, self::CREATE_RATE_WINDOW))
			{
				throw new RateLimitException();
			}

			return $this->insertToken($userId, $title, $days, $snapshot);
		}
		finally
		{
			$this->releaseLock($lockName);
		}
	}

	/**
	 * @param array<mixed> $groups Requested product group codes
	 * @return string JSON, group code -> tool set ids
	 * @throws ValidationException|IssueFailedException
	 */
	private function buildAccessSnapshot(array $groups): string
	{
		if ($groups === [])
		{
			throw new ValidationException(ValidationException::SCOPES_REQUIRED);
		}

		$available = $this->getGroupCatalog()->boxGroups();

		$snapshot = [];
		foreach ($groups as $code)
		{
			// Unknown on this installation and without an available tool set are one refusal.
			if (!is_string($code) || !isset($available[$code]))
			{
				throw new ValidationException(ValidationException::INVALID_SCOPE);
			}

			$snapshot[$code] = $available[$code];
		}

		try
		{
			$encoded = Json::encode($snapshot);
		}
		catch (ArgumentException $exception)
		{
			// The snapshot itself never reaches the message.
			throw new IssueFailedException('Access snapshot could not be encoded', 0, $exception);
		}

		if (strlen($encoded) > self::MAX_SNAPSHOT_BYTES)
		{
			throw new IssueFailedException('Access snapshot does not fit the storage column');
		}

		return $encoded;
	}

	/**
	 * Fail closed: anything but a JSON object of string keys and arrays of non-empty strings is no
	 * access at all, never a subset of it.
	 *
	 * @return array<string, array<int, string>> Group code -> tool set ids
	 */
	public static function decodeAccessSnapshot(mixed $value): array
	{
		if (!is_string($value) || $value === '')
		{
			return [];
		}

		try
		{
			// Not Json::decode(): it decodes into arrays, and a JSON object of numeric keys would then
			// be indistinguishable from the list of tool set ids the snapshot must hold.
			$decoded = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
		}
		catch (\JsonException)
		{
			return [];
		}

		if (!$decoded instanceof \stdClass)
		{
			return [];
		}

		$snapshot = [];
		// A numeric property name arrives as an int key here, so it fails the string check below.
		foreach (get_object_vars($decoded) as $code => $toolSetIds)
		{
			if (!is_string($code) || $code === '' || !is_array($toolSetIds))
			{
				return [];
			}

			foreach ($toolSetIds as $toolSetId)
			{
				if (!is_string($toolSetId) || $toolSetId === '')
				{
					return [];
				}
			}

			$snapshot[$code] = $toolSetIds;
		}

		return $snapshot;
	}

	/**
	 * Returns null for every failure - unknown, revoked, expired, deactivated owner and
	 * a closed feature gate are indistinguishable to the caller.
	 */
	public function verify(string $bearer): ?VerifiedTokenDto
	{
		if (!$this->getFeature()->isBoxMcpServerEnabled())
		{
			return null;
		}

		if (!str_starts_with($bearer, self::TOKEN_PREFIX))
		{
			return $this->failUniform();
		}

		[$selector, $secret] = $this->splitTail($bearer);
		if (strlen($selector) !== self::SELECTOR_LENGTH || strlen($secret) !== self::SECRET_LENGTH)
		{
			return $this->failUniform();
		}

		try
		{
			$row = $this->loadBySelector($selector);
		}
		catch (\Throwable)
		{
			// Fail closed: a storage failure must never look like a valid token.
			return null;
		}

		// The comparison runs even for an unknown selector, against a constant dummy digest, so
		// the answer takes the same time either way.
		$candidate = $row === null ? self::dummyHash() : ($row['SECRET_HASH'] ?? self::dummyHash());
		$isSecretValid = hash_equals((string)$candidate, hash('sha256', $secret));

		if ($row === null || !$isSecretValid)
		{
			return $this->failUniform();
		}

		if ($row['REVOKED_AT'] !== null)
		{
			return null;
		}

		if ($row['EXPIRES_AT'] instanceof DateTime && $row['EXPIRES_AT']->getTimestamp() <= time())
		{
			return null;
		}

		$userId = (int)$row['USER_ID'];
		if (!$this->isAdmittedEmployeeRow($userId, $row))
		{
			return null;
		}

		$tokenId = (int)$row['ID'];
		$this->touchLastUsed($tokenId);

		return new VerifiedTokenDto($userId, $tokenId, self::decodeAccessSnapshot($row['ACCESS_SNAPSHOT'] ?? null));
	}

	/**
	 * Revocation is immediate and irreversible: the fingerprint is dropped right away, the
	 * metadata stays visible until the retention agent removes the row.
	 */
	public function revoke(int $tokenId, int $byUserId): Result
	{
		$result = new Result();

		if ($tokenId <= 0 || $byUserId <= 0)
		{
			return $result->addError(new Error('Token not found', 'MCP_TOKEN_NOT_FOUND'));
		}

		$row = McpTokenTable::getList([
			'filter' => ['=ID' => $tokenId],
			'select' => ['ID', 'USER_ID', 'REVOKED_AT'],
			'limit' => 1,
		])->fetch();

		if (!$row)
		{
			return $result->addError(new Error('Token not found', 'MCP_TOKEN_NOT_FOUND'));
		}

		if ((int)$row['USER_ID'] !== $byUserId && !$this->isAdmin($byUserId))
		{
			// Do not disclose another employee's token id through this endpoint. Administrators
			// still take the branch above and may revoke any token on the portal.
			return $result->addError(new Error('Token not found', 'MCP_TOKEN_NOT_FOUND'));
		}

		$alreadyRevoked = $row['REVOKED_AT'] !== null;
		if (!$alreadyRevoked)
		{
			$updateResult = McpTokenTable::update($tokenId, [
				'REVOKED_AT' => new DateTime(),
				'SECRET_HASH' => null,
			]);

			if (!$updateResult->isSuccess())
			{
				return $result->addErrors($updateResult->getErrors());
			}
		}

		// The repeated call stays a success as it was; a caller that must tell the two apart reads the flag.
		return $result->setData(['id' => $tokenId, 'alreadyRevoked' => $alreadyRevoked]);
	}

	/**
	 * Best-effort, outside any transaction: a write failure here must not affect the request.
	 * Writes are coalesced into a 60-second window so a busy client does not hammer the row.
	 */
	public function touchLastUsed(int $tokenId): void
	{
		if ($tokenId <= 0)
		{
			return;
		}

		if (!$this->claimLastUsedUpdate($tokenId))
		{
			return;
		}

		try
		{
			$this->updateLastUsed($tokenId);
		}
		catch (\Throwable)
		{
			// Last-used is telemetry, not a decision input.
		}
	}

	protected function updateLastUsed(int $tokenId): void
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(McpTokenTable::getTableName());
		$lastUsed = $helper->quote('LAST_USED_AT');
		$now = new DateTime();
		$threshold = (new DateTime())->add('-' . self::LAST_USED_COALESCE_SEC . ' seconds');

		$connection->queryExecute(
			"UPDATE {$table} SET {$lastUsed} = " . $helper->convertToDbDateTime($now)
			. ' WHERE ' . $helper->quote('ID') . ' = ' . $tokenId
			. " AND ({$lastUsed} IS NULL OR {$lastUsed} <= " . $helper->convertToDbDateTime($threshold) . ')'
		);
	}

	/**
	 * Shared cache is a best-effort telemetry marker, never an authorization cache. Cache failures
	 * merely skip the write; revocation and owner admission still always read their live sources.
	 */
	protected function claimLastUsedUpdate(int $tokenId): bool
	{
		try
		{
			$cache = Cache::createInstance();
			$key = 'mcp_token_last_used_' . $tokenId;
			if ($cache->initCache(self::LAST_USED_COALESCE_SEC, $key, self::LAST_USED_CACHE_DIR))
			{
				return false;
			}

			// Cache misses race across PHP-FPM workers. A zero-wait lock is only taken once per TTL,
			// rechecks the shared marker while held, and never sits on an authentication request.
			$connection = Application::getConnection();
			$lockName = 'aiassistant_mcp_last_used_' . $tokenId;
			if (!$connection->lock($lockName, 0))
			{
				return false;
			}

			try
			{
				if ($cache->initCache(self::LAST_USED_COALESCE_SEC, $key, self::LAST_USED_CACHE_DIR))
				{
					return false;
				}
				if (!$cache->startDataCache(self::LAST_USED_COALESCE_SEC, $key, self::LAST_USED_CACHE_DIR))
				{
					return false;
				}

				$cache->endDataCache(true);

				return true;
			}
			finally
			{
				$connection->unlock($lockName);
			}
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	public static function dummyHash(): string
	{
		return hash('sha256', '');
	}

	/**
	 * @return array{0: string, 1: string} selector and secret; the secret alphabet contains '_',
	 *   so the split is positional and not by separator.
	 */
	private function splitTail(string $bearer): array
	{
		$tail = substr($bearer, strlen(self::TOKEN_PREFIX));
		if (strlen($tail) <= self::SELECTOR_LENGTH || $tail[self::SELECTOR_LENGTH] !== '_')
		{
			return ['', ''];
		}

		return [
			substr($tail, 0, self::SELECTOR_LENGTH),
			substr($tail, self::SELECTOR_LENGTH + 1),
		];
	}

	/**
	 * A rejection decided before the digest comparison still pays for one, so a malformed bearer is
	 * not distinguishable from a wrong secret by skipping the digest work entirely. Failures are
	 * deliberately not counted per IP: behind a shared NAT one prober's attempts would lock out
	 * every valid client on the same address.
	 */
	private function failUniform(): null
	{
		hash_equals(self::dummyHash(), self::dummyHash());

		return null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function loadBySelector(string $selector): ?array
	{
		$row = McpTokenTable::getList([
			'filter' => ['=SELECTOR' => $selector],
			'select' => [
				'ID', 'USER_ID', 'SECRET_HASH', 'EXPIRES_AT', 'REVOKED_AT', 'ACCESS_SNAPSHOT',
				'USER_ACTIVE' => 'USER.ACTIVE',
				'USER_BLOCKED' => 'USER.BLOCKED',
				'USER_CONFIRM_CODE' => 'USER.CONFIRM_CODE',
				'USER_LAST_LOGIN' => 'USER.LAST_LOGIN',
				'USER_LAST_ACTIVITY_DATE' => 'USER.LAST_ACTIVITY_DATE',
				'USER_EXTERNAL_AUTH_ID' => 'USER.EXTERNAL_AUTH_ID',
			],
			'limit' => 1,
		])->fetch();

		return $row ?: null;
	}

	private function insertToken(int $userId, string $title, int $days, string $accessSnapshot): IssuedTokenDto
	{
		$secret = $this->generateSecret();
		$dateCreate = new DateTime();
		$expiresAt = (new DateTime())->add('+' . $days . ' days');

		$lastError = null;
		for ($attempt = 0; $attempt < self::SELECTOR_ATTEMPTS; $attempt++)
		{
			$selector = $this->generateSelector();

			try
			{
				$addResult = $this->addTokenRow([
					'USER_ID' => $userId,
					'TITLE' => $title,
					'SELECTOR' => $selector,
					'SECRET_HASH' => hash('sha256', $secret),
					'DATE_CREATE' => $dateCreate,
					'EXPIRES_AT' => $expiresAt,
					'ACCESS_SNAPSHOT' => $accessSnapshot,
				]);
			}
			catch (DuplicateEntryException $exception)
			{
				// Only a duplicate selector may be retried; any other storage failure is not a
				// collision and must not be hidden behind a second attempt. The kernel raises this
				// one from the driver error code, so it holds for MySQL and PgSQL alike and does not
				// depend on the wording or the locale of the message.
				$lastError = $exception;

				continue;
			}

			if (!$addResult->isSuccess())
			{
				throw new IssueFailedException('Token could not be stored');
			}

			return new IssuedTokenDto(
				id: (int)$addResult->getId(),
				userId: $userId,
				title: $title,
				token: self::TOKEN_PREFIX . $selector . '_' . $secret,
				dateCreate: $dateCreate,
				expiresAt: $expiresAt,
			);
		}

		throw new IssueFailedException('Token could not be stored', 0, $lastError);
	}

	/** @param array<string, mixed> $fields */
	protected function addTokenRow(array $fields): AddResult
	{
		return McpTokenTable::add($fields);
	}

	/**
	 * random_bytes only: it is the guaranteed CSPRNG and throws instead of degrading, unlike
	 * Main\Security\Random::getBytes which falls back to a pseudo-random generator.
	 */
	protected function generateSecret(): string
	{
		return $this->randomToken(self::SECRET_BYTES, self::SECRET_LENGTH);
	}

	/** The selector is public, but it is drawn from the same CSPRNG as the secret. */
	protected function generateSelector(): string
	{
		return $this->randomToken(self::SELECTOR_BYTES, self::SELECTOR_LENGTH);
	}

	/** base64url keeps the value inside the SELECTOR/token alphabet of the column. */
	private function randomToken(int $bytes, int $length): string
	{
		try
		{
			$random = $this->randomBytes($bytes);
		}
		catch (\Throwable $exception)
		{
			throw new IssueFailedException('No cryptographically secure randomness available', 0, $exception);
		}

		return substr(rtrim(strtr(base64_encode($random), '+/', '-_'), '='), 0, $length);
	}

	/**
	 * @throws \Random\RandomException when the platform has no CSPRNG - issuing then fails closed.
	 */
	protected function randomBytes(int $length): string
	{
		return random_bytes($length);
	}

	private function countActiveTokens(int $userId): int
	{
		return McpTokenTable::getCount([
			'=USER_ID' => $userId,
			'=REVOKED_AT' => null,
			[
				'LOGIC' => 'OR',
				['=EXPIRES_AT' => null],
				['>EXPIRES_AT' => new DateTime()],
			],
		]);
	}

	protected function isAdmittedEmployee(int $userId): bool
	{
		if (!$this->accessGate->canAuthorize($userId))
		{
			return false;
		}

		return $this->isIntranetUser($userId);
	}

	/** The creators audience gates the issue alone; a token already out outlives it. */
	protected function isTokenCreator(int $userId): bool
	{
		return RemoteMcpFeature::getInstance()->isTokenCreator($userId);
	}

	/** @param array<string, mixed> $tokenRow */
	protected function isAdmittedEmployeeRow(int $userId, array $tokenRow): bool
	{
		if (!$this->accessGate->canAuthorizeRow([
			'ACTIVE' => $tokenRow['USER_ACTIVE'] ?? null,
			'BLOCKED' => $tokenRow['USER_BLOCKED'] ?? null,
			'CONFIRM_CODE' => $tokenRow['USER_CONFIRM_CODE'] ?? null,
			'LAST_LOGIN' => $tokenRow['USER_LAST_LOGIN'] ?? null,
			'LAST_ACTIVITY_DATE' => $tokenRow['USER_LAST_ACTIVITY_DATE'] ?? null,
			'EXTERNAL_AUTH_ID' => $tokenRow['USER_EXTERNAL_AUTH_ID'] ?? null,
		]))
		{
			return false;
		}

		return $this->isIntranetUser($userId);
	}

	/** Extranet membership remains a live intranet check with its existing cache. */
	protected function isIntranetUser(int $userId): bool
	{
		return Loader::includeModule('intranet') && \Bitrix\Intranet\Util::isIntranetUser($userId);
	}

	protected function isAdmin(int $userId): bool
	{
		return PortalAdmin::isAdmin($userId);
	}

	protected function acquireLock(string $lockName): bool
	{
		return Application::getConnection()->lock($lockName, self::ISSUE_LOCK_TIMEOUT);
	}

	protected function releaseLock(string $lockName): void
	{
		Application::getConnection()->unlock($lockName);
	}

	private function getFeature(): Feature
	{
		return $this->feature ?? Feature::getInstance();
	}

	private function getGroupCatalog(): ProductGroupCatalog
	{
		return $this->groupCatalog ?? ProductGroupCatalog::createDefault();
	}
}
