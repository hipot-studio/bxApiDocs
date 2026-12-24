<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\ToolSet;

use Bitrix\AiAssistant\Definition\DefinitionRegistry;
use Bitrix\AiAssistant\Definition\Enum\MetadataType;
use Bitrix\AiAssistant\Definition\ToolManager;
use Bitrix\AiAssistant\Service\McpBiTokenService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use UnexpectedValueException;

/**
 * Effective product group of a tool set in the external MCP contour of the box (ALG-03): the
 * declaration of the tool set, or the BI tool set list of {@see McpBiTokenService}. Read only.
 */
final class ProductGroupCatalog
{
	public function __construct(private readonly DefinitionRegistry $registry)
	{
	}

	/**
	 * The single assembly of the catalog for composition roots: the registry lives inside ToolManager
	 * and is not injectable on its own.
	 */
	public static function createDefault(): self
	{
		return new self(ServiceLocator::getInstance()->get(ToolManager::class)->getRegistry());
	}

	/**
	 * The effective group of the tool set, null when it is not published to the external contour.
	 *
	 * @param string $toolSetId Composite id of the tool set: "<moduleId>.<code>"
	 * @throws UnexpectedValueException Both sources answer: a configuration error, not a precedence
	 */
	public function boxGroupOf(string $toolSetId): ?ProductGroup
	{
		return self::groupOf($toolSetId, $this->toolSet($toolSetId));
	}

	/**
	 * The same rule for a tool set the caller already holds.
	 *
	 * @param string $toolSetId Composite id of the tool set: "<moduleId>.<code>"
	 * @throws UnexpectedValueException Both sources answer: a configuration error, not a precedence
	 */
	public static function groupOf(string $toolSetId, ?BaseToolSet $toolSet): ?ProductGroup
	{
		$declared = $toolSet?->getProductGroup();
		$legacy = self::biGroups()[$toolSetId] ?? null;

		if ($declared !== null && $legacy !== null)
		{
			throw new UnexpectedValueException(
				sprintf(
					'Tool set "%s" declares product group "%s" and is listed as a BI tool set',
					$toolSetId,
					$declared->value,
				),
			);
		}

		return $declared ?? $legacy;
	}

	/**
	 * Availability at the portal level: the tool set is registered by an installed module and its
	 * required modules load. User rights are not checked here, they work when a tool is called.
	 */
	public function isAvailable(string $toolSetId): bool
	{
		$toolSet = $this->toolSet($toolSetId);
		if ($toolSet === null)
		{
			return false;
		}

		try
		{
			$toolSet->loadAdditionalRequiredModules();
		}
		catch (LoaderException)
		{
			return false;
		}

		return true;
	}

	/**
	 * The composition of the external contour of the box.
	 *
	 * @return array<string, array<int, string>> Group code -> tool set ids
	 */
	public function boxGroups(): array
	{
		$groups = [];

		foreach ($this->registry->getDefinitions() as $moduleId => $moduleDefinitions)
		{
			$codes = array_keys($moduleDefinitions->getDefinitionsByType(MetadataType::ToolSet->value));

			foreach ($codes as $code)
			{
				$toolSetId = $moduleId . '.' . $code;
				$group = $this->boxGroupOf($toolSetId);

				if ($group !== null && $this->isAvailable($toolSetId))
				{
					$groups[$group->value][] = $toolSetId;
				}
			}
		}

		return $groups;
	}

	/**
	 * @return array<string, ProductGroup>
	 */
	private static function biGroups(): array
	{
		return array_fill_keys(McpBiTokenService::TOOLSETS, ProductGroup::Bi);
	}

	private function toolSet(string $toolSetId): ?BaseToolSet
	{
		[$moduleId, $code] = array_pad(explode('.', $toolSetId, 2), 2, '');

		$definition = ($this->registry->getDefinitions()[$moduleId] ?? null)
			?->getDefinition(MetadataType::ToolSet->value, $code)
		;
		if ($definition === null)
		{
			return null;
		}

		$className = $definition->class;

		// The registry is served from cache, so the module that declared the tool set is not
		// included in this request and its class cannot be autoloaded on its own.
		if (!class_exists($className))
		{
			Loader::includeModule($moduleId);

			if (!class_exists($className))
			{
				return null;
			}
		}

		return new $className();
	}
}
