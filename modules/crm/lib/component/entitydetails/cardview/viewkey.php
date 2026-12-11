<?php

namespace Bitrix\Crm\Component\EntityDetails\CardView;

use Bitrix\Crm\Entity\EntityEditorConfig;
use Bitrix\Crm\Entity\EntityEditorConfigScope;
use Bitrix\Crm\Entity\EntityEditorOptionBuilder;
use Bitrix\Main\ArgumentException;
use CCrmOwnerType;

final class ViewKey
{
	private const PULL_TAG_PREFIX = 'CRM_CARD_VIEW_';

	private function __construct(
		private readonly string $configId,
		private readonly int $entityTypeId,
		private readonly int $categoryId,
		private readonly string $scope = EntityEditorConfigScope::UNDEFINED,
		private readonly int $userScopeId = 0,
	)
	{
	}

	public static function fromConfigId(string $configId): ?self
	{
		$parsed = self::parseConfigId($configId);
		if ($parsed === null)
		{
			return null;
		}

		[$entityTypeId, $categoryId] = $parsed;

		$builtConfigId = (new EntityEditorOptionBuilder($entityTypeId))
			->setCategoryId($categoryId)
			->build()
		;
		if (mb_strtolower($builtConfigId) !== mb_strtolower($configId))
		{
			return null;
		}

		return new self($builtConfigId, $entityTypeId, $categoryId);
	}

	public static function forItem(int $entityTypeId, int $categoryId, int $userId): self
	{
		$config = EntityEditorConfig::createWithCurrentScope($entityTypeId, [
			'USER_ID' => $userId,
			'CATEGORY_ID' => $categoryId,
		]);

		$view = self::fromConfigId($config->getConfigId());
		if ($view === null)
		{
			throw new ArgumentException('Card view of this entity type is not supported', 'entityTypeId');
		}

		return $view->withScope((string)$config->getScope(), (int)$config->getUserScopeId());
	}

	public function withScope(string $scope, int $userScopeId): self
	{
		return new self(
			$this->configId,
			$this->entityTypeId,
			$this->categoryId,
			$scope,
			$scope === EntityEditorConfigScope::CUSTOM ? $userScopeId : 0,
		);
	}

	public function getConfigId(): string
	{
		return $this->configId;
	}

	public function getScope(): string
	{
		return $this->scope;
	}

	public function getUserScopeId(): int
	{
		return $this->userScopeId;
	}

	public function getPullTag(): string
	{
		return self::PULL_TAG_PREFIX . mb_strtoupper($this->configId);
	}

	public function toArray(): array
	{
		return [
			'configId' => $this->configId,
			'entityTypeId' => $this->entityTypeId,
			'categoryId' => $this->categoryId,
			'scope' => $this->scope,
			'userScopeId' => $this->userScopeId,
		];
	}

	private static function parseConfigId(string $configId): ?array
	{
		if (preg_match('/^deal_details(?:_c_([1-9]\d*))?$/iD', $configId, $matches) === 1)
		{
			return [CCrmOwnerType::Deal, (int)($matches[1] ?? 0)];
		}

		if (preg_match('/^dynamic_([1-9]\d*)_details(?:_c([1-9]\d*))?$/iD', $configId, $matches) === 1)
		{
			$entityTypeId = (int)$matches[1];
			if (!CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
			{
				return null;
			}

			return [$entityTypeId, (int)($matches[2] ?? 0)];
		}

		return null;
	}
}
