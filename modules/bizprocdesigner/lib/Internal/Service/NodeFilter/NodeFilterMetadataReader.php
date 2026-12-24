<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\NodeFilter;

use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Bizproc\Public\Activity\Interface\NodeFilterMetadataProvider;
use Bitrix\Bizproc\Public\Activity\Registry\NodeFilterSourceRegistry;

/**
 * Metadata the filter form of a node is built from: the object types the filter activity offers, with the
 * sources other modules declare for the document type of the node.
 */
final class NodeFilterMetadataReader
{
	/**
	 * @return array{
	 *     entityTypeOptions: array,
	 *     filterFieldsMap: array,
	 *     documentTypeMap: array,
	 *     entityTypeBadges: array,
	 *     contextSelector?: array{
	 *         label: string,
	 *         entity: array{id: string, options?: array, dynamicLoad?: bool, dynamicSearch?: bool},
	 *         selected: string,
	 *     },
	 * }|null Null when the activity is not found or provides no filter metadata.
	 */
	public function read(
		string $filterActivityType,
		array $documentType,
		bool $onlyDynamicEntities,
		bool $includeRelatedEntityTypes,
		?string $contextActivityType,
		string $contextKey = '',
	): ?array
	{
		if (!Container::instance()->getActivitySearcherService()->includeActivityFile($filterActivityType))
		{
			return null;
		}

		$className = 'CBP' . $filterActivityType;
		if (!is_a($className, NodeFilterMetadataProvider::class, true))
		{
			return null;
		}

		$metadata = self::requestNodeFilterMetadata(
			$className,
			$documentType,
			$onlyDynamicEntities,
			$includeRelatedEntityTypes,
			$contextActivityType,
			$contextKey,
		);

		$response = self::withExternalSources(
			[
				'entityTypeOptions' => $metadata['entityTypeOptions'] ?? [],
				'filterFieldsMap' => $metadata['filterFieldsMap'] ?? [],
				'documentTypeMap' => $metadata['documentTypeMap'] ?? [],
				// Optional part of the provider contract: an implementation that names no badge for its
				// types answers the same as before, and the client reads the absence as an empty map.
				'entityTypeBadges' => $metadata['entityTypeBadges'] ?? [],
			],
			$documentType,
		);

		$contextSelector = self::normalizeContextSelector($metadata['contextSelector'] ?? null);
		if ($contextSelector !== null)
		{
			$response['contextSelector'] = $contextSelector;
		}

		return $response;
	}

	/**
	 * Document type of the object a filter record of a node selects, resolved against the same metadata its form
	 * is built from. Null when the activity or the object type is unknown.
	 */
	public function resolveObjectDocumentType(
		string $filterActivityType,
		array $nodeDocumentType,
		string $nodeType,
		array $filterSettings,
		string $contextKey = '',
	): ?array
	{
		$metadata = $this->read(
			$filterActivityType,
			$nodeDocumentType,
			onlyDynamicEntities: false,
			includeRelatedEntityTypes: true,
			contextActivityType: $nodeType,
			contextKey: $contextKey,
		);
		if ($metadata === null)
		{
			return null;
		}

		$key = ($filterSettings['targetEntityKey'] ?? '') ?: ($filterSettings['targetEntityTypeId'] ?? 0);
		$documentType = $metadata['documentTypeMap'][$key] ?? null;

		return is_array($documentType) && $documentType !== [] ? $documentType : null;
	}

	/**
	 * Sources other modules declare for the document type of the node itself. A key the provider named
	 * is left alone: the node was built around its own source of that key. Badges stay a CRM notion, so
	 * an external source gets none.
	 */
	private static function withExternalSources(array $response, array $documentType): array
	{
		$registry = self::findNodeFilterSourceRegistry();
		if ($registry === null)
		{
			return $response;
		}

		foreach ($registry->getSourcesForContext($documentType) as $sourceKey)
		{
			if (array_key_exists($sourceKey, $response['entityTypeOptions']))
			{
				continue;
			}

			$sourceMetadata = $registry->getProvider($sourceKey)?->getMetadata($documentType);
			if ($sourceMetadata === null)
			{
				continue;
			}

			$response['entityTypeOptions'][$sourceKey] = $sourceMetadata['title'] ?? '';
			$response['filterFieldsMap'][$sourceKey] = $sourceMetadata['fields'] ?? [];
			$response['documentTypeMap'][$sourceKey] = $sourceMetadata['documentType'] ?? [];
		}

		return $response;
	}

	/**
	 * The registry came with this feature, and bizproc is released independently of this module: a portal
	 * whose bizproc is older than it knows no such contract at all, and the node is answered the metadata of
	 * its own provider instead of failing every filter card with an undefined method.
	 */
	private static function findNodeFilterSourceRegistry(): ?NodeFilterSourceRegistry
	{
		if (!method_exists(Container::class, 'getNodeFilterSourceRegistry'))
		{
			return null;
		}

		return Container::instance()->getNodeFilterSourceRegistry();
	}

	private static function normalizeContextSelector(mixed $contextSelector): ?array
	{
		if (!is_array($contextSelector))
		{
			return null;
		}

		$label = $contextSelector['label'] ?? null;
		$entity = $contextSelector['entity'] ?? null;
		if (!is_string($label) || trim($label) === '' || !is_array($entity))
		{
			return null;
		}

		$entityId = $entity['id'] ?? null;
		if (!is_string($entityId) || trim($entityId) === '')
		{
			return null;
		}

		$selected = $contextSelector['selected'] ?? null;

		return [
			'label' => $label,
			'entity' => $entity,
			'selected' => is_string($selected) ? $selected : '',
		];
	}

	private static function requestNodeFilterMetadata(
		string $className,
		array $documentType,
		bool $onlyDynamicEntities,
		bool $includeRelatedEntityTypes,
		?string $contextActivityType,
		string $contextKey = '',
	): array
	{
		$parametersCount = (new \ReflectionMethod($className, 'getNodeFilterMetadata'))->getNumberOfParameters();
		if ($parametersCount >= 5)
		{
			return $className::getNodeFilterMetadata(
				$documentType,
				$onlyDynamicEntities,
				$includeRelatedEntityTypes,
				$contextActivityType,
				$contextKey,
			);
		}

		if ($parametersCount >= 4)
		{
			return $className::getNodeFilterMetadata(
				$documentType,
				$onlyDynamicEntities,
				$includeRelatedEntityTypes,
				$contextActivityType,
			);
		}

		if ($parametersCount >= 3)
		{
			return $className::getNodeFilterMetadata(
				$documentType,
				$onlyDynamicEntities,
				$includeRelatedEntityTypes,
			);
		}

		return $className::getNodeFilterMetadata($documentType, $onlyDynamicEntities);
	}
}
