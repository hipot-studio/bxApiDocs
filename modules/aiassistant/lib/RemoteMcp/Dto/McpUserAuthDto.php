<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Dto;

use Bitrix\AiAssistant\DataProviders\UserProvider;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpAuthType;
use Bitrix\AiAssistant\RemoteMcp\Enum\SharingOptionType;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Validation\Rule\NotEmpty;

/**
 * DTO for transferring MCP user authorization data
 */
final class McpUserAuthDto
{
	public function __construct(
		public readonly ?int $id,
		#[NotEmpty]
		public readonly int $userId,
		#[NotEmpty]
		public readonly int $mcpServerId,
		public readonly ?string $name,
		#[NotEmpty]
		public readonly McpAuthType $authType,
		public readonly ?array $authData,
		public readonly ?DateTime $expiresAt,
		public readonly bool $isActive,
		public readonly DateTime $createdAt,
		public readonly DateTime $updatedAt,
		public readonly ?SharingOptionType $sharingOption = null,
		public readonly ?array $selectedUsers = null,
		public readonly ?string $connectedBy = null,
		public readonly ?int $avatarId = null,
	)
	{
	}

	/**
	 * Create DTO from HTTP request
	 */
	public static function createFromRequest(HttpRequest $request, int $userId): self
	{
		$now = new DateTime();
		$expiresAt = null;
		
		if ($request->get('expiresAt'))
		{
			$expiresAtString = (string)$request->get('expiresAt');
			$expiresAt = DateTime::createFromTimestamp(strtotime($expiresAtString));
		}
		
		// Extract sharing data
		$sharingOption = null;
		if ($request->get('sharingOption'))
		{
			$sharingOptionString = (string)$request->get('sharingOption');
			$sharingOption = SharingOptionType::from($sharingOptionString);
		}
		
		$selectedUsers = null;
		if ($request->get('selectedUsers'))
		{
			$selectedUsers = (array)$request->get('selectedUsers');
		}
		
		$isActive = self::normalizeBoolean($request->get('isActive'), true);
		
		return new self(
			id: $request->get('id') ? (int)$request->get('id') : null,
			userId: $userId,
			mcpServerId: (int)$request->get('mcpServerId'),
			name: $request->get('authName'),
			authType: McpAuthType::from((string)$request->get('authType')),
			authData: $request->get('authData') ? (array)$request->get('authData') : [],
			expiresAt: $expiresAt,
			isActive: $isActive,
			createdAt: $now,
			updatedAt: $now,
			sharingOption: $sharingOption,
			selectedUsers: $selectedUsers,
		);
	}

	/**
	 * Create DTO from array data
	 */
	public static function createFromArray(array $params): self
	{
		$now = new DateTime();
		$expiresAt = null;
		
		if (!empty($params['expiresAt']))
		{
			$expiresAt = self::normalizeDateTime($params['expiresAt']);
		}
		
		// Extract sharing data
		$sharingOption = null;
		if (!empty($params['sharingOption'])) {
			if ($params['sharingOption'] instanceof SharingOptionType)
			{
				$sharingOption = $params['sharingOption'];
			}
			else
			{
				$sharingOption = SharingOptionType::from($params['sharingOption']);
			}
		}
		
		$selectedUsers = $params['selectedUsers'] ?? null;
		$createdAt = self::normalizeDateTime($params['createdAt'] ?? $now);
		$updatedAt = self::normalizeDateTime($params['updatedAt'] ?? $now);
		
		return new self(
			id: $params['id'] ?? null,
			userId: $params['userId'],
			mcpServerId: $params['mcpServerId'],
			name: $params['name'],
			authType: McpAuthType::from($params['authType']),
			authData: $params['authData'] ?? [],
			expiresAt: $expiresAt,
			isActive: self::normalizeBoolean($params['isActive'] ?? null, true),
			createdAt: $createdAt,
			updatedAt: $updatedAt,
			sharingOption: $sharingOption,
			selectedUsers: $selectedUsers,
		);
	}

	/**
	 * Convert to array
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'userId' => $this->userId,
			'mcpServerId' => $this->mcpServerId,
			'name' => $this->name,
			'authType' => $this->authType->value,
			'authData' => $this->authData ?? [],
			'expiresAt' => $this->expiresAt?->format('Y-m-d H:i:s'),
			'isActive' => $this->isActive,
			'createdAt' => $this->createdAt->format('Y-m-d H:i:s'),
			'updatedAt' => $this->updatedAt->format('Y-m-d H:i:s'),
			'sharingOption' => $this->sharingOption?->value,
			'selectedUsers' => $this->selectedUsers,
			'connectedBy' => $this->connectedBy,
			'avatarId' => $this->avatarId,
		];
	}

	/**
	 * Create a copy with changed fields
	 */
	public function copyWith(array $changes): self
	{
		$sharingOption = $this->sharingOption;
		if (isset($changes['sharingOption']))
		{
			$sharingOption = $changes['sharingOption'] instanceof SharingOptionType
				? $changes['sharingOption']
				: SharingOptionType::from($changes['sharingOption']);
		}

		$authType = $changes['authType'] ?? $this->authType;
		if (!$authType instanceof McpAuthType)
		{
			$authType = McpAuthType::from($authType);
		}
		
		return new self(
			id: $changes['id'] ?? $this->id,
			userId: $changes['userId'] ?? $this->userId,
			mcpServerId: $changes['mcpServerId'] ?? $this->mcpServerId,
			name: $changes['name'] ?? $this->name,
			authType: $authType,
			authData: $changes['authData'] ?? $this->authData,
			expiresAt: array_key_exists('expiresAt', $changes) ? $changes['expiresAt'] : $this->expiresAt,
			isActive: $changes['isActive'] ?? $this->isActive,
			createdAt: $changes['createdAt'] ?? $this->createdAt,
			updatedAt: $changes['updatedAt'] ?? $this->updatedAt,
			sharingOption: $sharingOption,
			selectedUsers: $changes['selectedUsers'] ?? $this->selectedUsers,
			connectedBy: $changes['connectedBy'] ?? $this->connectedBy,
			avatarId: $changes['avatarId'] ?? $this->avatarId,
		);
	}

	/**
	 * Check if the authorization is expired
	 */
	public function isExpired(): bool
	{
		if ($this->expiresAt === null)
		{
			return false; // If there is no expiration date, consider it not expired
		}

		return $this->expiresAt->getTimestamp() < time();
	}

	/**
	 * Check if the authorization is valid (active and not expired)
	 */
	public function isValid(): bool
	{
		return $this->isActive && !$this->isExpired();
	}

	public function enrichWithAuthNames(UserProvider $userProvider): self
	{
		$formatedUserNames = $userProvider->getUserFormatedNames([$this->userId]);
		if ($this->userId && isset($formatedUserNames[$this->userId]))
		{
			return $this->copyWith([
				'connectedBy' => $formatedUserNames[$this->userId]['name'],
				'avatarId' => $formatedUserNames[$this->userId]['avatar'],
			]);
		}

		return $this;
	}

	private static function normalizeDateTime(mixed $value): DateTime
	{
		if ($value instanceof DateTime)
		{
			return $value;
		}

		if (!is_string($value) || ($timestamp = strtotime($value)) === false)
		{
			throw new \InvalidArgumentException('Invalid authorization date value');
		}

		return DateTime::createFromTimestamp($timestamp);
	}

	private static function normalizeBoolean(mixed $value, bool $default): bool
	{
		if ($value === null)
		{
			return $default;
		}

		if (is_string($value))
		{
			return match (strtolower(trim($value)))
			{
				'1', 'true', 'yes', 'on', 'y' => true,
				'0', 'false', 'no', 'off', 'n' => false,
				default => (bool)$value,
			};
		}

		return (bool)$value;
	}
}
