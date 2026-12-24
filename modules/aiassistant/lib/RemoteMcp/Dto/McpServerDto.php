<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Dto;

use Bitrix\AiAssistant\RemoteMcp\Enum\McpAuthType;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpSourceType;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpTransportType;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Main\Web\Uri;

/**
 * DTO for transferring MCP server data
 */
final class McpServerDto
{
	public function __construct(
		public readonly ?int $id,
		#[NotEmpty]
		public readonly string $name,
		public readonly ?string $description,
		#[NotEmpty]
		public readonly string $serverUrl,
		#[NotEmpty]
		public readonly McpTransportType $transportType,
		#[NotEmpty]
		public readonly McpAuthType $authType,
		public readonly ?McpToolCollection $capabilities,
		public readonly ?string $internalCode,
		public readonly ?bool $isActive,
		#[NotEmpty]
		public readonly McpSourceType $sourceType,
		public readonly ?string $provider,
		public readonly ?string $iconUrl,
		public readonly ?int $marketAppId,
		public readonly ?int $createdBy,
		public readonly ?DateTime $createdAt,
		public readonly ?DateTime $updatedAt,
	)
	{
	}

	/**
	 * Create DTO from HTTP request
	 */
	public static function createFromRequest(HttpRequest $request, int $userId): self
	{
		$now = new DateTime();

		// Try to get data from JSON first, fallback to form data
		$jsonData = $request->getJsonList()->toArray();
		$data = !empty($jsonData) ? $jsonData : [];

		return new self(
			id: $data['id'] ?? ($request->get('id') ? (int)$request->get('id') : null),
			name: (string)($data['name'] ?? $request->get('name')),
			description: $data['description'] ?? ($request->get('description') ? (string)$request->get('description') : null),
			serverUrl: (string)($data['serverUrl'] ?? $request->get('serverUrl')),
			transportType: McpTransportType::from((string)($data['transportType'] ?? $request->get('transportType'))),
			authType: McpAuthType::from((string)($data['authType'] ?? $request->get('authType'))),
			capabilities: ($data['capabilities'] ?? $request->get('capabilities')) ? McpToolCollection::createFromArray((array)($data['capabilities'] ?? $request->get('capabilities'))) : null,
			internalCode: $data['internalCode'] ?? $request->get('internalCode'),
			isActive: self::normalizeBoolean(
				$data['isActive'] ?? $request->get('isActive'),
				true,
			),
			sourceType: McpSourceType::from((string)($data['sourceType'] ?? $request->get('sourceType'))),
			provider: $data['provider'] ?? ($request->get('provider') ? (string)$request->get('provider') : null),
			iconUrl: $data['iconUrl'] ?? ($request->get('iconUrl') ? (string)$request->get('iconUrl') : null),
			marketAppId: null,
			createdBy: $userId,
			createdAt: $now,
			updatedAt: $now,
		);
	}

	/**
	 * Create DTO from array data
	 */
	public static function createFromArray(array $params): self
	{
		$now = new DateTime();

		return new self(
			id: $params['id'] ?? null,
			name: $params['name'],
			description: $params['description'] ?? null,
			serverUrl: $params['serverUrl'],
			transportType: McpTransportType::from($params['transportType']),
			authType: McpAuthType::from($params['authType']),
			capabilities: isset($params['capabilities']) ? McpToolCollection::createFromArray($params['capabilities']) : null,
			internalCode: $params['internalCode'] ?? null,
			isActive: self::normalizeBoolean($params['isActive'] ?? null, true),
			sourceType: McpSourceType::from($params['sourceType']),
			provider: $params['provider'] ?? null,
			iconUrl: $params['iconUrl'] ?? null,
			marketAppId: $params['marketAppId'] ?? null,
			createdBy: $params['createdBy'] ?? null,
			createdAt: $params['createdAt'] ?? $now,
			updatedAt: $params['updatedAt'] ?? $now,
		);
	}

	/**
	 * Convert to array
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'name' => $this->name,
			'description' => $this->description ?? '',
			'serverUrl' => $this->serverUrl,
			'transportType' => $this->transportType->value,
			'authType' => $this->authType->value,
			'capabilities' => $this->capabilities?->toArray() ?? [],
			'internalCode' => $this->internalCode,
			'isActive' => $this->isActive,
			'sourceType' => $this->sourceType->value,
			'provider' => $this->provider ?? '',
			'iconUrl' => $this->getIconUrl(),
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt?->format('Y-m-d H:i:s'),
			'updatedAt' => $this->updatedAt?->format('Y-m-d H:i:s'),
		];
	}

	/**
	 * Create a copy with changed fields
	 */
	public function copyWith(array $changes): self
	{
		$transportType = $changes['transportType'] ?? $this->transportType;
		if (!$transportType instanceof McpTransportType)
		{
			$transportType = McpTransportType::from((string)$transportType);
		}

		$authType = $changes['authType'] ?? $this->authType;
		if (!$authType instanceof McpAuthType)
		{
			$authType = McpAuthType::from((string)$authType);
		}

		$sourceType = $changes['sourceType'] ?? $this->sourceType;
		if (!$sourceType instanceof McpSourceType)
		{
			$sourceType = McpSourceType::from((string)$sourceType);
		}

		return new self(
			id: $changes['id'] ?? $this->id,
			name: $changes['name'] ?? $this->name,
			description: $changes['description'] ?? $this->description,
			serverUrl: $changes['serverUrl'] ?? $this->serverUrl,
			transportType: $transportType,
			authType: $authType,
			capabilities: isset($changes['capabilities']) ? McpToolCollection::createFromArray($changes['capabilities']) : $this->capabilities,
			internalCode: $changes['internalCode'] ?? $this->internalCode,
			isActive: $changes['isActive'] ?? $this->isActive,
			sourceType: $sourceType,
			provider: $changes['provider'] ?? $this->provider,
			iconUrl: $changes['iconUrl'] ?? $this->iconUrl,
			marketAppId: array_key_exists('marketAppId', $changes) ? $changes['marketAppId'] : $this->marketAppId,
			createdBy: $changes['createdBy'] ?? $this->createdBy,
			createdAt: array_key_exists('createdAt', $changes)
				? $this->normalizeDateTime($changes['createdAt'])
				: $this->createdAt,
			updatedAt: array_key_exists('updatedAt', $changes)
				? $this->normalizeDateTime($changes['updatedAt'])
				: $this->updatedAt,
		);
	}

	private function normalizeDateTime(mixed $value): ?DateTime
	{
		if ($value === null)
		{
			return null;
		}

		if ($value instanceof DateTime)
		{
			return $value;
		}

		if (!is_string($value) || ($timestamp = strtotime($value)) === false)
		{
			throw new \InvalidArgumentException('Invalid server date value');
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

	private function getIconUrl(): string
	{
		return $this->iconUrl
			? Uri::urnDecode($this->iconUrl)
			: '/bitrix/components/bitrix/aiassistant.remote.mcp.server.list/templates/.default/assets/b.png';
	}
}
