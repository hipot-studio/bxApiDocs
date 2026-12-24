<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Template;

use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinition;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockOutputService;
use Bitrix\Main\ArgumentException;

final class TemplateBlockMetadataPolicy
{
	/**
	 * Returns an analysis copy without literal definition metadata.
	 *
	 * @param mixed $value
	 * @param string $context
	 * @return mixed
	 */
	public static function withoutLiteralMetadata(mixed $value, string $context): mixed
	{
		$result = self::transform($value, $context, static fn(mixed $item): mixed => $item, true);
		if (!in_array($context, ['template', 'template-data'], true) || !is_array($result))
		{
			return $result;
		}
		$template = $context === 'template-data' ? ($result['TEMPLATE'] ?? null) : $result;
		if (!is_array($template) || ($template[0]['Type'] ?? null) !== 'NodeWorkflowActivity')
		{
			return $result;
		}
		$definitions = $template[0]['Properties']['TemplateBlocks'] ?? [];
		if (!is_array($definitions))
		{
			return $result;
		}
		foreach ($definitions as $id => $definition)
		{
			if (!self::isDefinition($definition, (string)$id, false))
			{
				return $result;
			}
		}
		self::removeMaterializedCatalogSources($template, $definitions);
		foreach ($template[0]['Properties']['TemplateBlocks'] ?? [] as $id => $definition)
		{
			$children = $definition['Children'];
			self::removeMaterializedCatalogSources($children, $definitions);
			$template[0]['Properties']['TemplateBlocks'][$id]['Children'] = $children;
		}

		if ($context === 'template-data')
		{
			$result['TEMPLATE'] = $template;

			return $result;
		}

		return $template;
	}

	/**
	 * Maps executable subtrees while preserving literal definition metadata.
	 *
	 * @param array $value
	 * @param string $context
	 * @param callable $map Recursive executable value mapper.
	 * @return array
	 */
	public static function mapExecutableValues(array $value, string $context, callable $map): array
	{
		return self::transform($value, $context, $map, false);
	}

	private static function removeMaterializedCatalogSources(array &$activities, array $definitions): void
	{
		foreach ($activities as &$activity)
		{
			if (!is_array($activity))
			{
				continue;
			}
			if (($activity['Type'] ?? '') === 'NodeSubWorkflowActivity'
				&& is_array($activity['Properties'] ?? null)
				&& self::hasExplicitMaterializedOutputs($activity['Properties'] ?? [], $definitions))
			{
				foreach ($activity['Properties']['Outputs'] as &$descriptor)
				{
					unset($descriptor['Source']);
				}
				unset($descriptor);
			}
			if (is_array($activity['Children'] ?? null))
			{
				self::removeMaterializedCatalogSources($activity['Children'], $definitions);
			}
		}
		unset($activity);
	}

	private static function hasExplicitMaterializedOutputs(array $properties, array $definitions): bool
	{
		$id = $properties['DefinitionId'] ?? null;
		$catalog = $properties['Outputs'] ?? null;
		$rules = $properties['OutputRules'] ?? null;
		if (!is_string($id) || !isset($definitions[$id]) || ($properties['TemplateBlockOutputPolicy'] ?? null) !== 1
			|| !is_array($catalog) || !is_array($rules) || ($properties['MaterializationError'] ?? '') !== '')
		{
			return false;
		}
		$contract = $definitions[$id]['Contract'];
		if (array_diff_key($catalog, $contract['Outputs']) !== []
			|| array_diff_key($contract['Outputs'], $catalog) !== [])
		{
			return false;
		}
		foreach ($catalog as $field => $descriptor)
		{
			if (!is_array($descriptor) || ($descriptor['Type'] ?? null) !== $contract['Outputs'][$field]['Type'])
			{
				return false;
			}
		}
		$ports = array_column($contract['ControlOutputs'], null, 'Id');
		if (array_diff_key($rules, $ports) !== [] || array_diff_key($ports, $rules) !== [])
		{
			return false;
		}
		foreach ($ports as $portId => $port)
		{
			if (!isset($port['Outputs'], $rules[$portId]) || !is_array($rules[$portId])
				|| array_diff_key($port['Outputs'], $rules[$portId]) !== []
				|| array_diff_key($rules[$portId], $port['Outputs']) !== [])
			{
				return false;
			}
		}
		try
		{
			TemplateBlockOutputService::validateMaterializedRules($catalog, $rules);
		}
		catch (ArgumentException)
		{
			return false;
		}

		return true;
	}

	private static function transform(mixed $value, string $context, callable $map, bool $remove): mixed
	{
		$path = match ($context)
		{
			'wire' => ['templateBlocks'],
			'template' => [0, 'Properties', 'TemplateBlocks'],
			'template-data' => ['TEMPLATE', 0, 'Properties', 'TemplateBlocks'],
			'activity-properties' => ['TemplateBlocks'],
			default => null,
		};
		if ($path === null || !is_array($value))
		{
			return $map($value);
		}
		$template = $context === 'template-data' ? ($value['TEMPLATE'] ?? null) : $value;
		if (
			in_array($context, ['template', 'template-data'], true)
			&& (
				!is_array($template)
				|| !is_array($template[0] ?? null)
				|| ($template[0]['Type'] ?? null) !== 'NodeWorkflowActivity'
			)
		)
		{
			return $map($value);
		}

		return self::transformPath($value, $path, $context === 'wire', $map, $remove);
	}

	private static function transformPath(
		mixed $value,
		array $path,
		bool $wire,
		callable $map,
		bool $remove,
	): mixed
	{
		if (!is_array($value))
		{
			return $map($value);
		}
		if ($path === [])
		{
			return self::transformDefinitions($value, $wire, $map, $remove);
		}
		$boundary = array_shift($path);
		$result = [];
		foreach ($value as $key => $item)
		{
			if ($key === $boundary)
			{
				$mappedKey = array_key_first($map([$key => []]));
				$result[$mappedKey] = self::transformPath($item, $path, $wire, $map, $remove);
			}
			else
			{
				foreach ($map([$key => $item]) as $mappedKey => $mappedItem)
				{
					$result[$mappedKey] = $mappedItem;
				}
			}
		}

		return $result;
	}

	private static function transformDefinitions(array $value, bool $wire, callable $map, bool $remove): array
	{
		foreach ($value as $id => $definition)
		{
			if (!self::isDefinition($definition, (string)$id, $wire))
			{
				return $map($value);
			}
		}
		$descriptionKey = $wire ? 'description' : 'Description';
		$contractKey = $wire ? 'contract' : 'Contract';
		$result = [];
		foreach ($value as $id => $definition)
		{
			$mappedDefinition = [];
			foreach ($definition as $key => $item)
			{
				if ($key === $descriptionKey && is_string($item))
				{
					if (!$remove)
					{
						$mappedDefinition[$key] = $item;
					}
				}
				elseif ($key === $contractKey)
				{
					$mappedKey = array_key_first($map([$key => []]));
					$mappedDefinition[$mappedKey] = self::transformContract($item, $map, $remove);
				}
				else
				{
					foreach ($map([$key => $item]) as $mappedKey => $mappedItem)
					{
						$mappedDefinition[$mappedKey] = $mappedItem;
					}
				}
			}
			$mappedId = array_key_first($map([$id => []]));
			$result[$mappedId] = $mappedDefinition;
		}

		return $result;
	}

	private static function transformContract(array $contract, callable $map, bool $remove): array
	{
		foreach ($contract['ControlOutputs'] as $port)
		{
			if (!array_key_exists('Outputs', $port))
			{
				return $map($contract);
			}
		}
		$result = [];
		foreach ($contract as $key => $value)
		{
			if ($key === 'Outputs')
			{
				$mappedKey = array_key_first($map([$key => []]));
				$result[$mappedKey] = self::transformOutputCatalog($value, $map, $remove);
			}
			else
			{
				foreach ($map([$key => $value]) as $mappedKey => $mappedValue)
				{
					$result[$mappedKey] = $mappedValue;
				}
			}
		}

		return $result;
	}

	private static function transformOutputCatalog(array $catalog, callable $map, bool $remove): array
	{
		$result = [];
		foreach ($catalog as $id => $descriptor)
		{
			$mappedDescriptor = [];
			foreach ($descriptor as $key => $value)
			{
				if ($key === 'Source')
				{
					if (!$remove)
					{
						$mappedDescriptor[$key] = $value;
					}
				}
				else
				{
					foreach ($map([$key => $value]) as $mappedKey => $mappedValue)
					{
						$mappedDescriptor[$mappedKey] = $mappedValue;
					}
				}
			}
			$mappedId = array_key_first($map([$id => []]));
			$result[$mappedId] = $mappedDescriptor;
		}

		return $result;
	}

	private static function isDefinition(mixed $value, string $id, bool $wire): bool
	{
		if (!is_array($value))
		{
			return false;
		}
		if ($wire)
		{
			$value = self::savedDefinition($value);
			if ($value === null)
			{
				return false;
			}
		}
		// The widest saved shape: a structural draft keeps ports not connected yet, and its description is literal too.
		try
		{
			return TemplateBlockDefinition::fromArray($value, 'transition')->getId() === $id;
		}
		catch (ArgumentException)
		{
			return false;
		}
	}

	private static function savedDefinition(array $value): ?array
	{
		if (!is_array($value['blocks'] ?? null) || !is_array($value['connections'] ?? null))
		{
			return null;
		}
		$children = [];
		foreach ($value['blocks'] as $block)
		{
			if (!is_array($block) || !is_array($block['activity'] ?? null) || !is_string($block['type'] ?? null))
			{
				return null;
			}
			$activity = $block['activity'];
			unset($block['activity']);
			$activity['Node'] = $block;
			$children[] = $activity;
		}
		$links = [];
		foreach ($value['connections'] as $connection)
		{
			if (!is_array($connection))
			{
				return null;
			}
			foreach (['sourceBlockId', 'sourcePortId', 'targetBlockId', 'targetPortId'] as $key)
			{
				if (!is_string($connection[$key] ?? null))
				{
					return null;
				}
			}
			$links[] = [
				$connection['sourceBlockId'] . ':' . $connection['sourcePortId'],
				$connection['targetBlockId'] . ':' . $connection['targetPortId'],
			];
		}
		$definition = [
			'Id' => $value['id'] ?? null,
			'Title' => $value['title'] ?? null,
			'Children' => $children,
			'Links' => $links,
			'Contract' => $value['contract'] ?? null,
		];
		if (array_key_exists('description', $value))
		{
			$definition['Description'] = $value['description'];
		}

		return $definition;
	}
}
