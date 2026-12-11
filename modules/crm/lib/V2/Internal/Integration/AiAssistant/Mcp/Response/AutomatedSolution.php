<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Response;

use Bitrix\Crm\Integration\IntranetManager;
use Bitrix\Main\Type\Contract\Arrayable;

final readonly class AutomatedSolution implements \JsonSerializable, Arrayable
{
	public function __construct(
		private int $id,
		private string $title,
		private array $entityTypeIds = [],
		private string $description = '',
		private ?string $code = null,
		private ?string $url = null,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'title' => $this->title,
			'description' => $this->description,
			'entityTypeIds' => $this->entityTypeIds,
			'code' => $this->code,
			'url' => $this->url,
		];
	}

	public function jsonSerialize(): array
	{
		return $this->toArray();
	}

	public static function tryFromArray(array $automatedSolution): ?self
	{
		$id = $automatedSolution['ID'] ?? null;
		if (!is_numeric($id) || (int)$id <= 0)
		{
			return null;
		}

		$title = $automatedSolution['TITLE'] ?? null;
		if (empty($title))
		{
			return null;
		}

		$entityTypeIds = $automatedSolution['ENTITY_TYPE_IDS'] ?? null;
		if (!is_array($entityTypeIds))
		{
			return null;
		}

		$code = (string)($automatedSolution['CODE'] ?? '');

		return new self(
			id: (int)$id,
			title: $title,
			entityTypeIds: $entityTypeIds,
			description: $automatedSolution['DESCRIPTION'] ?? '',
			code: $code !== '' ? $code : null,
			url: $code !== '' ? self::getUrl($code) : null,
		);
	}

	// the same relative address as the navigation, without the analytics parameter
	private static function getUrl(string $code): ?string
	{
		$customSection = IntranetManager::getCustomSection($code);
		$url = $customSection ? IntranetManager::getUrlForCustomSection($customSection) : null;

		return $url ? IntranetManager::getCleanUrl($url) : null;
	}
}
