<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Entity\McpIssuedToken;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\AiAssistant\Repository\McpIssuedTokenRepository;
use Bitrix\Intranet\Util;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

/**
 * System issue of the BI connection token: the entry point biconnector calls on every explicit
 * start of a BI scenario, plus the read-only state and the reissue for its UI. Type, scope set and
 * lifetime are fixed here and are not accepted from the caller; the token value is returned exactly
 * once, in the call that issued it.
 *
 * Not final: the availability probes are protected so tests can answer for an environment the
 * stand cannot be forced into.
 */
class McpBiTokenService
{
	public const OUTCOME_ISSUED = 'issued';
	public const OUTCOME_EXISTS = 'exists';
	public const TOOLSETS = [
		'biconnector.bi_dashboards',
		'biconnector.bi_charts',
		'biconnector.bi_datasets',
		'biconnector.bi_tables',
	];

	public const AUTH_REQUIRED = 'MCP_BI_AUTH_REQUIRED';
	public const PORTAL_MCP_DISABLED = 'MCP_BI_PORTAL_MCP_DISABLED';
	public const ADMIN_DISABLED = 'MCP_BI_ADMIN_DISABLED';
	public const SUBSCRIPTION_REQUIRED = 'MCP_BI_SUBSCRIPTION_REQUIRED';
	public const NOT_INTRANET_USER = 'MCP_BI_NOT_INTRANET_USER';
	public const TOKEN_SCOPES_DISABLED = 'MCP_BI_TOKEN_SCOPES_DISABLED';
	public const NOT_TOKEN_CREATOR = 'MCP_BI_NOT_TOKEN_CREATOR';
	public const CONSTRUCTOR_DISABLED = 'MCP_BI_CONSTRUCTOR_DISABLED';
	public const MODULE_UNAVAILABLE = 'MCP_BI_MODULE_UNAVAILABLE';
	public const UNSUPPORTED_DATABASE = 'MCP_BI_UNSUPPORTED_DATABASE';
	public const ISSUE_FAILED = 'MCP_BI_ISSUE_FAILED';

	private const BI_SCOPE = 'mcp.bi';
	private const ADMIN_SWITCH_OPTION = 'enable_bitrix_internal_mcp_server';
	private const BI_CONSTRUCTOR_OPTION = 'bitrixgpt_bi_constructor';
	private const SERVER_URL_OPTION = 'bitrix_mcp_server_url';
	private const SERVER_TRANSPORT = 'streamable-http';
	private const SERVER_AUTHORIZATION = 'Bearer';
	private const LOCK_PREFIX = 'aiassistant_mcp_bi_issue_';
	private const LOCK_TIMEOUT = 60;
	private const NAMED_LOCK_SUPPORTED_DATABASE_TYPES = ['mysql', 'pgsql'];

	private readonly McpTokenIssueService $issueService;
	private readonly McpIssuedTokenRepository $repository;
	private readonly Connection $connection;

	public function __construct(
		?McpTokenIssueService $issueService = null,
		?McpIssuedTokenRepository $repository = null,
		?Connection $connection = null,
	)
	{
		$this->issueService = $issueService ?? new McpTokenIssueService();
		$this->repository = $repository ?? new McpIssuedTokenRepository();
		$this->connection = $connection ?? Application::getConnection();
	}

	/**
	 * @return Result Data on success: outcome, token (only when issued), expiresAt in ATOM format, server
	 */
	public function issueForCurrentUser(): Result
	{
		$userId = $this->currentUserId();

		return $this->firstRefusal($userId) ?? $this->issueUnderLock($userId, false);
	}

	/**
	 * Replaces the alive BI token with a new one. Network revokes the previous token itself when it
	 * issues the next one of the same type, so nothing is revoked here.
	 *
	 * @return Result Same payload as issueForCurrentUser(), outcome is always issued
	 */
	public function reissueForCurrentUser(): Result
	{
		$userId = $this->currentUserId();

		return $this->firstRefusal($userId) ?? $this->issueUnderLock($userId, true);
	}

	/**
	 * Read-only state for the UI: the same refusals as the issue, no lock, no call to Network.
	 *
	 * @return Result Data on success: connection (null when no alive token) and server
	 */
	public function getForCurrentUser(): Result
	{
		$userId = $this->currentUserId();
		$refusal = $this->firstRefusal($userId);
		if ($refusal !== null)
		{
			return $refusal;
		}
		if (!$this->isNamedLockSupported())
		{
			return $this->fail(self::UNSUPPORTED_DATABASE);
		}

		$connectionPool = Application::getInstance()->getConnectionPool();
		$connectionPool->useMasterOnly(true);

		try
		{
			$alive = $this->findAliveBiToken($userId);
		}
		catch (\Throwable)
		{
			return $this->fail(self::ISSUE_FAILED);
		}
		finally
		{
			$connectionPool->useMasterOnly(false);
		}

		$result = new Result();
		$result->setData([
			'connection' => $alive === null ? null : [
				'title' => $alive->title,
				'scopes' => $alive->scopes,
				'expiresAt' => $alive->expiresAt->format(DATE_ATOM),
				'createdAt' => $alive->createdAt?->format(DATE_ATOM),
			],
			'server' => $this->server(),
		]);

		return $result;
	}

	/**
	 * The order of the checks is part of the contract: it repeats the order of the conditions the
	 * user-facing token form applies, so the system issue is never softer than the form.
	 */
	private function firstRefusal(int $userId): ?Result
	{
		if ($userId <= 0)
		{
			return $this->fail(self::AUTH_REQUIRED);
		}
		if (!$this->isPortalMcpEnabled())
		{
			return $this->fail(self::PORTAL_MCP_DISABLED);
		}
		if (!$this->isAdminMcpServerEnabled())
		{
			return $this->fail(self::ADMIN_DISABLED);
		}
		if (!$this->isMcpSubscriptionAvailable())
		{
			return $this->fail(self::SUBSCRIPTION_REQUIRED);
		}
		// The form applies the user type check only when intranet is available, and so does this.
		if ($this->isIntranetModuleAvailable() && !$this->isIntranetUser())
		{
			return $this->fail(self::NOT_INTRANET_USER);
		}
		if (!$this->isTokenScopesEnabled())
		{
			return $this->fail(self::TOKEN_SCOPES_DISABLED);
		}
		if (!$this->isTokenCreator($userId))
		{
			return $this->fail(self::NOT_TOKEN_CREATOR);
		}
		if (!$this->isBiConstructorEnabled())
		{
			return $this->fail(self::CONSTRUCTOR_DISABLED);
		}
		if (!$this->isBiModuleAvailable())
		{
			return $this->fail(self::MODULE_UNAVAILABLE);
		}

		return null;
	}

	protected function currentUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	protected function isPortalMcpEnabled(): bool
	{
		return Feature::getInstance()->isBitrixMCPEnabled();
	}

	protected function isAdminMcpServerEnabled(): bool
	{
		return Option::get('aiassistant', self::ADMIN_SWITCH_OPTION, 'N') === 'Y';
	}

	protected function isMcpSubscriptionAvailable(): bool
	{
		return RemoteMcpFeature::getInstance()->isBitrixMcpAvailableByTariff();
	}

	protected function isIntranetModuleAvailable(): bool
	{
		return Loader::includeModule('intranet');
	}

	protected function isIntranetUser(): bool
	{
		return Util::isIntranetUser();
	}

	protected function isTokenScopesEnabled(): bool
	{
		return Feature::getInstance()->isMcpTokenScopesEnabled();
	}

	protected function isTokenCreator(int $userId): bool
	{
		return RemoteMcpFeature::getInstance()->isTokenCreator($userId);
	}

	protected function isBiConstructorEnabled(): bool
	{
		return Option::get('biconnector', self::BI_CONSTRUCTOR_OPTION, 'N') === 'Y';
	}

	protected function isBiModuleAvailable(): bool
	{
		return Loader::includeModule('biconnector');
	}

	protected function findAliveBiToken(int $userId): ?McpIssuedToken
	{
		return $this->repository->findAlive($userId, McpIssuedToken::TYPE_BI);
	}

	private function isNamedLockSupported(): bool
	{
		return in_array($this->connection->getType(), self::NAMED_LOCK_SUPPORTED_DATABASE_TYPES, true);
	}

	/**
	 * The lock of the registry write is taken after the call to Network, so two concurrent calls
	 * would still issue two tokens there and leave the first one alive but unrecorded. This lock
	 * covers the whole chain instead: reading the registry, issuing and storing.
	 */
	private function issueUnderLock(int $userId, bool $replaceAlive): Result
	{
		if (!$this->isNamedLockSupported())
		{
			return $this->fail(self::UNSUPPORTED_DATABASE);
		}

		$lockKey = self::LOCK_PREFIX . $userId . '_' . McpIssuedToken::TYPE_BI;
		$connectionPool = Application::getInstance()->getConnectionPool();
		$connectionPool->useMasterOnly(true);

		try
		{
			try
			{
				$locked = $this->connection->lock($lockKey, self::LOCK_TIMEOUT);
			}
			catch (\Throwable)
			{
				return $this->fail(self::ISSUE_FAILED);
			}

			if (!$locked)
			{
				return $this->fail(self::ISSUE_FAILED);
			}

			try
			{
				$result = $this->issueWhileLocked($userId, $replaceAlive);
			}
			catch (\Throwable)
			{
				$result = $this->fail(self::ISSUE_FAILED);
			}

			try
			{
				$this->connection->unlock($lockKey);
			}
			catch (\Throwable)
			{
				// Cleanup failure must not hide an already issued one-time token.
			}

			return $result;
		}
		finally
		{
			$connectionPool->useMasterOnly(false);
		}
	}

	private function issueWhileLocked(int $userId, bool $replaceAlive): Result
	{
		// An expired record is not alive, so it needs no branch of its own: it goes to issue
		// and the new record replaces it. The reissue reads the alive record too, to be able to
		// clean up exactly it if the issue fails after the network has already revoked it.
		$alive = $this->findAliveBiToken($userId);
		if (!$replaceAlive && $alive !== null)
		{
			return $this->success(self::OUTCOME_EXISTS, null, $alive->expiresAt->format(DATE_ATOM));
		}

		$issued = $this->issueService->issue(
			$userId,
			$this->message('AIASSISTANT_MCP_BI_TOKEN_TITLE'),
			max(McpTokenIssueService::TTL_OPTIONS),
			[self::BI_SCOPE],
			McpIssuedToken::TYPE_BI,
		);
		if (!$issued->isSuccess())
		{
			if (
				$replaceAlive
				&& $alive !== null
				&& in_array($issued->getError()?->getCode(), [
					McpTokenIssueService::CLAIM_MISMATCH_ERROR_CODE,
					McpTokenIssueService::REGISTRY_ERROR_CODE,
					McpTokenIssueService::ISSUE_RETRY_ERROR_CODE,
				], true)
			)
			{
				try
				{
					// Network already revoked the previous BI token before issuing its replacement,
					// so its record is a false alive one. Only that record goes: the expired ones
					// stay until the retention edge, and no other token is touched.
					$this->repository->deleteByRevocationKey(
						$alive->puid,
						$alive->iat,
						$alive->expiresAt->getTimestamp(),
					);
				}
				catch (\Throwable)
				{
				}
			}

			return $this->fail(self::ISSUE_FAILED);
		}

		$data = $issued->getData();

		return $this->success(
			self::OUTCOME_ISSUED,
			(string)$data['token'],
			(string)$data['connection']['expiresAt'],
		);
	}

	private function success(string $outcome, ?string $token, string $expiresAt): Result
	{
		$result = new Result();
		$result->setData([
			'outcome' => $outcome,
			'token' => $token,
			'expiresAt' => $expiresAt,
			'server' => $this->server(),
		]);

		return $result;
	}

	/**
	 * The full endpoint is configured during deployment; an empty URL means it is not configured.
	 */
	private function server(): array
	{
		return [
			'url' => (string)Option::get('aiassistant', self::SERVER_URL_OPTION),
			'transport' => self::SERVER_TRANSPORT,
			'authorization' => self::SERVER_AUTHORIZATION,
		];
	}

	private function fail(string $code): Result
	{
		$result = new Result();

		return $result->addError(new Error($code, $code));
	}

	private function message(string $code): string
	{
		return (string)(Loc::getMessage($code) ?? $code);
	}
}
