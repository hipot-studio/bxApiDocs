<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\AiAssistant\RemoteMcp\Contract\McpSelectionContract;
use Bitrix\AiAssistant\RemoteMcp\Context\ContextProvider;
use Bitrix\AiAssistant\RemoteMcp\Dto\CopilotMcpAuth;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerWithAuthDto;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\AiAssistant\RemoteMcp\Repository\McpSelectionRepository;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\CopilotChat;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Throwable;

class McpSelectionService
{
	private const REASON_FEATURE_DISABLED = 'feature_disabled';
	private const REASON_TARIFF = 'tariff';
	private const REASON_AUTHORIZATION_REVOKED = 'authorization_revoked';

	private const ERROR_CHAT_NOT_FOUND = 'CHAT_NOT_FOUND';
	private const ERROR_CHAT_ACCESS_DENIED = 'CHAT_ACCESS_DENIED';
	private const ERROR_NOT_COPILOT_CHAT = 'NOT_COPILOT_CHAT';
	private const ERROR_MCP_AUTH_IDS_INVALID = 'MCP_AUTH_IDS_INVALID';
	private const ERROR_MCP_AUTH_NOT_AVAILABLE = 'MCP_AUTH_NOT_AVAILABLE';
	private const ERROR_MCP_FEATURE_UNAVAILABLE = 'MCP_FEATURE_UNAVAILABLE';
	private const ERROR_PERSISTENCE_FAILED = 'PERSISTENCE_FAILED';

	public function __construct(
		private readonly McpSelectionRepository $repository,
		private readonly ContextProvider $contextProvider,
		private ?MessageMcpSelectionValidator $validator = null,
	)
	{
	}

	public function get(int $userId, int $chatId): Result
	{
		$chatValidation = $this->validateChat($userId, $chatId);
		if (!$chatValidation->isSuccess())
		{
			return $chatValidation;
		}

		if ($this->isRemoteMcpLocked())
		{
			return $this->buildSuccessResult(
				McpSelectionContract::STATUS_UNAVAILABLE,
				reason: $this->mapFeatureLockReason($this->getRemoteMcpLockReason()),
			);
		}

		try
		{
			$authIds = $this->repository->get($userId, $chatId);
		}
		catch (Throwable)
		{
			return $this->buildPersistenceErrorResult();
		}

		if ($authIds === [])
		{
			return $this->buildSuccessResult(McpSelectionContract::STATUS_EMPTY);
		}

		$auths = [];
		$availableAuthIds = [];
		$serverAuths = $this->contextProvider->getSelectedAuthInfoList($userId, $authIds);
		foreach ($authIds as $index => $authId)
		{
			$auth = $this->buildAvailableAuth($serverAuths[$index] ?? null);
			if ($auth !== null)
			{
				$auths[] = $auth;
				$availableAuthIds[] = $authId;
			}
		}

		if (count($auths) !== count($authIds))
		{
			try
			{
				$this->repository->replaceIfMatches(
					$userId,
					$chatId,
					$authIds,
					$availableAuthIds,
				);
			}
			catch (Throwable)
			{
				return $this->buildPersistenceErrorResult();
			}

			return $this->buildSuccessResult(
				McpSelectionContract::STATUS_UNAVAILABLE,
				$auths,
				self::REASON_AUTHORIZATION_REVOKED,
			);
		}

		return $this->buildSuccessResult(McpSelectionContract::STATUS_SELECTED, $auths);
	}

	/**
	 * Read only view of the selection for the callers that run while the user waits for their
	 * response — a chat load above all. Unlike get() it never writes: it takes no lock, reconciles
	 * nothing and refreshes no token against an external endpoint. The client keeps a single
	 * connection, so only the first stored one is resolved and described.
	 *
	 * The price of reading without a refresh is the one MessageMcpSelectionValidator documents: an
	 * expired but refreshable authorization counts as available here, and the refresh happens later,
	 * when the context is assembled. The chat is not revalidated either — the selection is keyed by
	 * the user, so a reader only ever sees their own choice, and the caller has already resolved the
	 * chat for that user.
	 *
	 * @return Result with data {status: string, auths: list<CopilotMcpAuth>, reason?: string}
	 */
	public function getWithoutRefresh(int $userId, int $chatId): Result
	{
		if ($userId <= 0 || $chatId <= 0)
		{
			return $this->buildSuccessResult(McpSelectionContract::STATUS_EMPTY);
		}

		// An option lookup, and while it holds nothing can be selected at all: the portals that keep
		// the feature off never pay for the storage read.
		if ($this->isRemoteMcpLocked())
		{
			return $this->buildSuccessResult(
				McpSelectionContract::STATUS_UNAVAILABLE,
				reason: $this->mapFeatureLockReason($this->getRemoteMcpLockReason()),
			);
		}

		try
		{
			$authIds = $this->repository->peek($userId, $chatId);
		}
		catch (Throwable)
		{
			return $this->buildPersistenceErrorResult();
		}

		if ($authIds === [])
		{
			return $this->buildSuccessResult(McpSelectionContract::STATUS_EMPTY);
		}

		$authId = $authIds[0];
		$unavailableReason = $this->getValidator()->getUnavailableReasonWithoutTokenRefresh($userId, $authId);

		// An unavailable authorization still describes itself while it exists, so the client can name
		// the connection it has to reconnect instead of showing an empty selection.
		$auth = $this->buildAuth($this->contextProvider->getSelectedAuthInfoWithoutRefresh($userId, $authId));
		if ($auth === null)
		{
			return $this->buildSuccessResult(
				McpSelectionContract::STATUS_UNAVAILABLE,
				reason: self::REASON_AUTHORIZATION_REVOKED,
			);
		}

		if ($unavailableReason !== null)
		{
			return $this->buildSuccessResult(McpSelectionContract::STATUS_UNAVAILABLE, [$auth], $unavailableReason);
		}

		return $this->buildSuccessResult(McpSelectionContract::STATUS_SELECTED, [$auth]);
	}

	/**
	 * @param array<mixed> $authIds
	 */
	public function save(int $userId, int $chatId, array $authIds): Result
	{
		$authIds = $this->normalizeAuthIds($authIds);
		if ($authIds === null)
		{
			return $this->buildErrorResult(
				'MCP authorization IDs are invalid.',
				self::ERROR_MCP_AUTH_IDS_INVALID,
			);
		}

		$chatValidation = $this->validateChat($userId, $chatId);
		if (!$chatValidation->isSuccess())
		{
			return $chatValidation;
		}

		if ($authIds === [])
		{
			try
			{
				$this->repository->clear($userId, $chatId);
			}
			catch (Throwable)
			{
				return $this->buildPersistenceErrorResult();
			}

			return $this->buildSuccessResult(McpSelectionContract::STATUS_EMPTY);
		}

		if ($this->isRemoteMcpLocked())
		{
			$reason = $this->mapFeatureLockReason($this->getRemoteMcpLockReason());

			return $this->buildErrorResult(
				'MCP feature is unavailable.',
				self::ERROR_MCP_FEATURE_UNAVAILABLE,
				['reason' => $reason],
			);
		}

		$auths = [];
		$serverAuths = $this->contextProvider->getSelectedAuthInfoList(
			$userId,
			$authIds,
			fn(?McpServerWithAuthDto $serverWithAuth): bool => $this->isAuthorizationAvailable($serverWithAuth),
		);
		foreach ($authIds as $index => $authId)
		{
			$auth = $this->buildAvailableAuth($serverAuths[$index] ?? null);
			if ($auth === null)
			{
				return $this->buildErrorResult(
					'MCP authorization is unavailable.',
					self::ERROR_MCP_AUTH_NOT_AVAILABLE,
					[
						'reason' => self::REASON_AUTHORIZATION_REVOKED,
						'mcpAuthId' => $authId,
					],
				);
			}

			$auths[] = $auth;
		}

		try
		{
			$this->repository->save($userId, $chatId, $authIds);
		}
		catch (Throwable)
		{
			return $this->buildPersistenceErrorResult();
		}

		return $this->buildSuccessResult(McpSelectionContract::STATUS_SELECTED, $auths);
	}

	public function clear(int $userId, int $chatId): Result
	{
		$chatValidation = $this->validateChat($userId, $chatId);
		if (!$chatValidation->isSuccess())
		{
			return $chatValidation;
		}

		try
		{
			$this->repository->clear($userId, $chatId);
		}
		catch (Throwable)
		{
			return $this->buildPersistenceErrorResult();
		}

		return $this->buildSuccessResult(McpSelectionContract::STATUS_EMPTY);
	}

	protected function validateChat(int $userId, int $chatId): Result
	{
		$result = new Result();
		$chat = $this->getChat($chatId);

		if (!$chat->isExist())
		{
			return $result->addError(new Error(
				'Chat was not found.',
				self::ERROR_CHAT_NOT_FOUND,
				[],
			));
		}

		if (!$chat->checkAccess($userId)->isSuccess())
		{
			return $result->addError(new Error(
				'Chat access is denied.',
				self::ERROR_CHAT_ACCESS_DENIED,
				[],
			));
		}

		if (!$chat instanceof CopilotChat)
		{
			return $result->addError(new Error(
				'Chat is not a Copilot chat.',
				self::ERROR_NOT_COPILOT_CHAT,
				[],
			));
		}

		return $result;
	}

	protected function getChat(int $chatId): Chat
	{
		return Chat::getInstance($chatId);
	}

	protected function isRemoteMcpLocked(): bool
	{
		return RemoteMcpFeature::getInstance()->isLocked();
	}

	protected function getRemoteMcpLockReason(): string
	{
		return RemoteMcpFeature::getInstance()->getLockReason();
	}

	protected function getValidator(): MessageMcpSelectionValidator
	{
		return $this->validator ??= ServiceLocator::getInstance()->get(MessageMcpSelectionValidator::class);
	}

	private function buildAvailableAuth(?McpServerWithAuthDto $serverWithAuth): ?CopilotMcpAuth
	{
		return $this->isAuthorizationAvailable($serverWithAuth) ? $this->buildAuth($serverWithAuth) : null;
	}

	private function buildAuth(?McpServerWithAuthDto $serverWithAuth): ?CopilotMcpAuth
	{
		$authorization = $serverWithAuth?->authorization;
		if ($authorization === null || $authorization->id === null || $authorization->id <= 0)
		{
			return null;
		}

		return new CopilotMcpAuth(
			id: $authorization->id,
			name: $authorization->name ?? $serverWithAuth->server->name,
			icon: $serverWithAuth->server->iconUrl,
		);
	}

	private function isAuthorizationAvailable(?McpServerWithAuthDto $serverWithAuth): bool
	{
		$authorization = $serverWithAuth?->authorization;

		return $serverWithAuth !== null
			&& $serverWithAuth->server->isActive === true
			&& $serverWithAuth->isAuthorized
			&& $authorization !== null
			&& $authorization->id !== null
			&& $authorization->id > 0
			&& $authorization->isValid();
	}

	/**
	 * @param array<mixed> $authIds
	 * @return list<int>|null
	 */
	private function normalizeAuthIds(array $authIds): ?array
	{
		if (
			!array_is_list($authIds)
			|| count($authIds) > McpSelectionContract::MAX_AUTH_IDS
		)
		{
			return null;
		}

		$normalizedIds = [];
		$seenIds = [];
		foreach ($authIds as $authId)
		{
			if (!is_int($authId) || $authId <= 0)
			{
				return null;
			}

			if (isset($seenIds[$authId]))
			{
				continue;
			}

			$seenIds[$authId] = true;
			$normalizedIds[] = $authId;
		}

		return $normalizedIds;
	}

	private function mapFeatureLockReason(string $reason): string
	{
		return match ($reason)
		{
			'tariff', 'tariff-vibe', 'no-subscription' => self::REASON_TARIFF,
			default => self::REASON_FEATURE_DISABLED,
		};
	}

	private function buildSuccessResult(
		string $status,
		array $auths = [],
		?string $reason = null,
	): Result
	{
		$data = [
			'status' => $status,
			'auths' => $auths,
		];

		if ($reason !== null)
		{
			$data['reason'] = $reason;
		}

		$result = new Result();
		$result->setData($data);

		return $result;
	}

	/**
	 * @param array<string, mixed> $customData
	 */
	private function buildErrorResult(string $message, string $code, array $customData = []): Result
	{
		$result = new Result();
		if ($customData !== [])
		{
			$result->setData($customData);
		}

		$result->addError(new Error($message, $code, $customData));

		return $result;
	}

	private function buildPersistenceErrorResult(): Result
	{
		return $this->buildErrorResult(
			'Unable to update MCP selection.',
			self::ERROR_PERSISTENCE_FAILED,
		);
	}
}
