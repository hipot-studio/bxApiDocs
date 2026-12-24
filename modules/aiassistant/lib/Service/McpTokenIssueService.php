<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Entity\McpIssuedToken;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\AiAssistant\Repository\McpIssuedTokenRepository;
use Bitrix\AiAssistant\Request\Service\RevocationService;
use Bitrix\Bitrix24\Integration\Network\ProfileTransportFactory;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\JWT;

Loc::loadMessages(__FILE__);

final class McpTokenIssueService
{
	public const TTL_OPTIONS = [10, 30, 90, 180, 365];
	public const DEFAULT_DAYS = 30;
	public const CLAIM_MISMATCH_ERROR_CODE = 'AIASSISTANT_MCP_TOKEN_CLAIM_MISMATCH';
	public const REGISTRY_ERROR_CODE = 'AIASSISTANT_MCP_TOKEN_REGISTRY_ERROR';
	public const ISSUE_RETRY_ERROR_CODE = 'AIASSISTANT_MCP_TOKEN_ISSUE_RETRY';

	private const NETWORK_TYPE_USER = 'user';
	private const NETWORK_TYPE_BI = 'bi';
	private const DYNAMIC_CLAIM_PREFIX = 'aiassistant.dynamic_tool_set.';
	private const TOOLSET_SEPARATOR = ':';
	private const SCOPES = [
		'mcp.tasks' => ['aiassistant.mcp_tasks', 'AIASSISTANT_MCP_SCOPE_TASKS'],
		'mcp.crm' => ['aiassistant.mcp_crm', 'AIASSISTANT_MCP_SCOPE_CRM'],
		'mcp.users_chat' => ['aiassistant.mcp_users_chat', 'AIASSISTANT_MCP_SCOPE_USERS_CHAT'],
		'mcp.hr' => ['aiassistant.mcp_hr', 'AIASSISTANT_MCP_SCOPE_HR'],
		'mcp.invitations' => ['aiassistant.mcp_invitations', 'AIASSISTANT_MCP_SCOPE_INVITATIONS'],
		'mcp.mail' => ['aiassistant.mcp_mail', 'AIASSISTANT_MCP_SCOPE_MAIL'],
		'mcp.bi' => [McpBiTokenService::TOOLSETS, 'AIASSISTANT_MCP_SCOPE_BI'],
	];

	private readonly McpIssuedTokenRepository $repository;
	private readonly \Closure $networkCall;
	private readonly \Closure $audienceCheck;
	private readonly \Closure $biAvailabilityCheck;

	public function __construct(
		?McpIssuedTokenRepository $repository = null,
		?callable $networkCall = null,
		?callable $audienceCheck = null,
		?callable $biAvailabilityCheck = null,
	)
	{
		$this->repository = $repository ?? new McpIssuedTokenRepository();
		$this->networkCall = $networkCall !== null
			? \Closure::fromCallable($networkCall)
			: static function(string $method, array $parameters): array {
				Loader::requireModule('bitrix24');
				$transport = (new ProfileTransportFactory())->getTransport();
				if ($transport === null)
				{
					return ['error' => 'Network transport is unavailable'];
				}

				return (array)$transport->call($method, $parameters);
			};
		$this->audienceCheck = $audienceCheck !== null
			? \Closure::fromCallable($audienceCheck)
			: static fn(int $userId): bool => RemoteMcpFeature::getInstance()->isTokenCreator($userId);
		$this->biAvailabilityCheck = $biAvailabilityCheck !== null
			? \Closure::fromCallable($biAvailabilityCheck)
			: static fn(): bool => Option::get('biconnector', 'bitrixgpt_bi_constructor', 'N') === 'Y'
				&& Loader::includeModule('biconnector');
	}

	public function get(int $userId, string $type = McpIssuedToken::TYPE_USER): Result
	{
		$result = new Result();
		if (!(($this->audienceCheck)($userId)))
		{
			return $result->addError(new Error($this->message('AIASSISTANT_MCP_TOKEN_ACCESS_DENIED'), 403));
		}

		// An independent user connection is not a replaceable single one: the grid owns the list of
		// them, so the form is not offered the previous connection to replace. BI keeps its contract.
		$independent = $type !== McpIssuedToken::TYPE_BI && $this->isIndependentIssueEnabled();
		$connection = $independent ? null : $this->repository->findAlive($userId, $type);
		$result->setData($this->buildResponse(null, $connection, $independent));

		return $result;
	}

	public function issue(
		int $userId,
		string $title,
		int $days,
		array $scopes,
		string $type = McpIssuedToken::TYPE_USER,
	): Result
	{
		$result = new Result();
		if (!(($this->audienceCheck)($userId)))
		{
			return $result->addError(new Error($this->message('AIASSISTANT_MCP_TOKEN_ACCESS_DENIED'), 403));
		}

		$title = trim($title);
		if ($title === '')
		{
			return $result->addError(new Error($this->message('AIASSISTANT_MCP_TOKEN_TITLE_REQUIRED'), 422));
		}
		if (mb_strlen($title) > 255)
		{
			return $result->addError(new Error($this->message('AIASSISTANT_MCP_TOKEN_TITLE_TOO_LONG'), 422));
		}
		if (!in_array($days, self::TTL_OPTIONS, true))
		{
			return $result->addError(new Error($this->message('AIASSISTANT_MCP_TOKEN_INVALID_TTL'), 422));
		}
		if (!in_array($type, [McpIssuedToken::TYPE_USER, McpIssuedToken::TYPE_BI], true))
		{
			return $result->addError(new Error($this->message('AIASSISTANT_MCP_TOKEN_INVALID_TYPE'), 422));
		}
		if ($scopes === [])
		{
			return $result->addError(new Error($this->message('AIASSISTANT_MCP_TOKEN_SCOPES_REQUIRED'), 422));
		}
		foreach ($scopes as $scope)
		{
			if (!is_string($scope) || !isset(self::SCOPES[$scope]) || !$this->isScopeAvailable($scope))
			{
				return $result->addError(new Error($this->message('AIASSISTANT_MCP_TOKEN_INVALID_SCOPE'), 422));
			}
		}

		$scopes = array_values(array_unique($scopes));
		$toolsets = array_merge(...array_map(static fn(string $scope): array => (array)self::SCOPES[$scope][0], $scopes));
		$networkType = $type === McpIssuedToken::TYPE_BI ? self::NETWORK_TYPE_BI : self::NETWORK_TYPE_USER;
		$independent = $type !== McpIssuedToken::TYPE_BI && $this->isIndependentIssueEnabled();
		$parameters = [
			'ttl' => $days * 86400,
			'toolsets' => $toolsets,
			'type' => $networkType,
		];
		if ($independent)
		{
			// A boolean, not a 'Y': the network validates the flag as a boolean, and the parameter
			// is sent only in the new mode, so an old network keeps receiving the old request.
			$parameters['independent'] = true;

			try
			{
				$this->repository->assertActivityFieldExists();
			}
			catch (\Throwable $exception)
			{
				// An independent connection the registry cannot describe would be invisible to its
				// owner, so the issue refuses here, before the network mutation, instead of leaving
				// a token nobody can find. The previous scoped issue does not depend on the column
				// and keeps working on the same portal.
				$this->logWarning('MCP token registry is not ready for an independent issue', $exception);

				return $result->addError(new Error(
					$this->message(self::REGISTRY_ERROR_CODE),
					self::REGISTRY_ERROR_CODE,
				));
			}
		}

		try
		{
			$response = ($this->networkCall)('mcp.token.generate', $parameters);
		}
		catch (\Throwable)
		{
			return $result->addError(new Error($this->message('AIASSISTANT_MCP_TOKEN_NETWORK_ERROR')));
		}
		$token = $response['result']['access_token'] ?? null;
		if (!is_string($token) || $token === '')
		{
			return $result->addError(new Error($this->message('AIASSISTANT_MCP_TOKEN_NETWORK_ERROR')));
		}

		$claims = $this->decodeClaims($token);
		if (!$this->claimsMatch($claims, $toolsets))
		{
			$this->revokeIssuedToken($claims);

			return $result->addError(new Error(
				$this->message(self::CLAIM_MISMATCH_ERROR_CODE),
				self::CLAIM_MISMATCH_ERROR_CODE,
			));
		}

		try
		{
			$identityRevoked = $this->isIdentityRevoked($claims);
		}
		catch (\Throwable $exception)
		{
			// The check is mandatory, so an unreadable revocation table refuses the issue instead of
			// passing for "not revoked": otherwise a token already dead on the MCP server would be
			// stored and shown. Nothing is mutated, the secret is not returned.
			$this->logWarning('Cannot check MCP token revocation identity', $exception);
			$identityRevoked = true;
		}

		if ($identityRevoked)
		{
			return $result->addError(new Error(
				$this->message(self::ISSUE_RETRY_ERROR_CODE),
				self::ISSUE_RETRY_ERROR_CODE,
			));
		}

		$issuedToken = new McpIssuedToken(
			userId: $userId,
			title: $title,
			scopes: $scopes,
			puid: (int)$claims['puid'],
			iat: (int)$claims['iat'],
			expiresAt: DateTime::createFromTimestamp((int)$claims['exp']),
			type: $type,
			createdAt: DateTime::createFromTimestamp((int)$claims['iat']),
		);

		try
		{
			$this->repository->save($issuedToken, $independent);
		}
		catch (\Throwable)
		{
			$this->revokeIssuedToken($claims);

			return $result->addError(new Error(
				$this->message(self::REGISTRY_ERROR_CODE),
				self::REGISTRY_ERROR_CODE,
			));
		}

		$result->setData($this->buildResponse($token, $issuedToken, $independent));

		return $result;
	}

	public function getAvailableScopes(): array
	{
		$this->loadScopeMessages();
		$result = [];
		foreach (self::SCOPES as $code => [, $messageKey])
		{
			if (!$this->isScopeAvailable($code))
			{
				continue;
			}

			$result[] = [
				'code' => $code,
				'title' => (string)Loc::getMessage($messageKey),
				'description' => (string)Loc::getMessage($messageKey . '_DESC'),
			];
		}

		return $result;
	}

	private function buildResponse(?string $token, ?McpIssuedToken $connection, bool $independent): array
	{
		return [
			'token' => $token,
			'connection' => $connection === null ? null : [
				'title' => $connection->title,
				'scopes' => $connection->scopes,
				'expiresAt' => $connection->expiresAt->format(DATE_ATOM),
				'createdAt' => $connection->createdAt?->format(DATE_ATOM),
			],
			'isIndependentIssue' => $independent,
			'availableScopes' => $this->getAvailableScopes(),
			'ttlOptions' => self::TTL_OPTIONS,
			'defaultDays' => self::DEFAULT_DAYS,
		];
	}

	private function decodeClaims(string $token): ?array
	{
		$payload = explode('.', $token, 3)[1] ?? '';
		if ($payload === '')
		{
			return null;
		}

		try
		{
			$claims = (array)JWT::jsonDecode(JWT::urlsafeB64Decode($payload));
		}
		catch (\Throwable)
		{
			return null;
		}

		return $claims;
	}

	private function claimsMatch(?array $claims, array $toolsets): bool
	{
		$puid = $this->positiveIntegerClaim($claims['puid'] ?? null);
		$iat = $this->positiveIntegerClaim($claims['iat'] ?? null);
		$exp = $this->positiveIntegerClaim($claims['exp'] ?? null);
		if ($puid === null || $iat === null || $exp === null || $exp <= $iat)
		{
			return false;
		}

		$toolsets = array_values(array_unique($toolsets));
		sort($toolsets, SORT_STRING);
		$expectedClaim = self::DYNAMIC_CLAIM_PREFIX . implode(self::TOOLSET_SEPARATOR, $toolsets);

		return ($claims['mcp'] ?? null) === $expectedClaim;
	}

	/**
	 * Independent connections are issued only when the network is confirmed ready and the scoped
	 * issue itself is on: the flag pair is checked here, on the server, so hiding a button is never
	 * the only gate. Turning the scopes flag off stops the issue without bringing the replacement
	 * of already independent connections back.
	 */
	private function isIndependentIssueEnabled(): bool
	{
		$feature = Feature::getInstance();

		return $feature->isMcpTokenManagementEnabled() && $feature->isMcpTokenScopesEnabled();
	}

	/**
	 * The token identity of the fixed manual client is (PUID, IAT): a token issued in the second of
	 * an already closed one inherits its revocation on the MCP server, which keys revocation
	 * without EXP. Such a token is refused before the registry and before the secret is shown.
	 *
	 * A revoked token is not revoked again here: the record that made this identity dead already
	 * covers it on the MCP server, while writing one more of the same (AUD, PUID, IAT) could not be
	 * told apart from a neighbour sharing the second and the lifetime.
	 *
	 * The identity is second-grained, so this catches an already stored revocation and not a record
	 * written right after the check. Moving the identity to `jti` is what a strict concurrent
	 * guarantee would need.
	 */
	private function isIdentityRevoked(?array $claims): bool
	{
		return (new RevocationService())->isIdentityRevoked(
			$this->getCurrentAudience(),
			(int)$claims['puid'],
			(int)$claims['iat'],
		);
	}

	private function getCurrentAudience(): string
	{
		return (string)parse_url(UrlManager::getInstance()->getHostUrl(), PHP_URL_HOST);
	}

	private function logWarning(string $message, \Throwable $exception): void
	{
		try
		{
			ServiceLocator::getInstance()->get(TracedLogger::class)->warning(
				$message,
				['exceptionClass' => $exception::class],
			);
		}
		catch (\Throwable)
		{
			// Diagnostics must not replace the refusal the caller already gets.
		}
	}

	private function positiveIntegerClaim(mixed $claim): ?int
	{
		if (is_int($claim))
		{
			return $claim > 0 ? $claim : null;
		}
		if (!is_string($claim) || !preg_match('/^[1-9]\\d*$/D', $claim))
		{
			return null;
		}

		$value = filter_var($claim, FILTER_VALIDATE_INT);

		return $value === false ? null : $value;
	}

	private function revokeIssuedToken(?array $claims): void
	{
		$puid = $this->positiveIntegerClaim($claims['puid'] ?? null);
		$iat = $this->positiveIntegerClaim($claims['iat'] ?? null);
		$exp = $this->positiveIntegerClaim($claims['exp'] ?? null);
		if ($puid === null || $iat === null || $exp === null || $exp <= $iat)
		{
			return;
		}

		(new RevocationService())->revoke(
			$this->getCurrentAudience(),
			$puid,
			$iat,
			$exp,
		);
	}

	private function loadScopeMessages(): void
	{
		$moduleRoot = dirname(__DIR__, 2);
		foreach (['Tasks', 'Crm', 'UsersChat', 'Hr', 'Invitations', 'Mail'] as $name)
		{
			Loc::loadMessages($moduleRoot . '/lib/ToolSets/Mcp/' . $name . 'ToolSet.php');
		}
	}

	private function isScopeAvailable(string $scope): bool
	{
		return $scope !== 'mcp.bi' || ($this->biAvailabilityCheck)();
	}

	private function message(string $code): string
	{
		return (string)(Loc::getMessage($code) ?? $code);
	}
}
