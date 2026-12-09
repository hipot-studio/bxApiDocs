<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Template;

use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinition;
use Bitrix\Main\ArgumentException;

final class TemplateBlockMetadataPolicy
{
	/**
	 * Returns an analysis copy without literal definition descriptions.
	 *
	 * @param mixed $value
	 * @param string $context
	 * @return mixed
	 */
	public static function withoutLiteralMetadata(mixed $value, string $context): mixed
	{
		return self::transform($value, $context, static fn(mixed $item): mixed => $item, true);
	}

	/**
	 * Maps executable subtrees while preserving literal definition descriptions.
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
