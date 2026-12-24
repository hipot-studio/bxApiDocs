<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Activity\Dto\NodePorts;
use Bitrix\Bizproc\Activity\Enum\ActivityPortType;
use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeEntry;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeElementType;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeKind;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;

final class ConnectionDiffBuilder
{
	private const DEFAULT_OUTPUT = 'o0';
	private const DEFAULT_INPUT = 'i0';

	/**
	 * @return TemplateChangeEntry[]
	 */
	public function diff(array $prevTemplate, array $nextTemplate): array
	{
		$prevLinks = self::indexLinks($prevTemplate);
		$nextLinks = self::indexLinks($nextTemplate);
		$removed = array_diff_key($prevLinks, $nextLinks);
		$added = array_diff_key($nextLinks, $prevLinks);

		$prevBlocks = TemplateChangeDiffBuilder::indexBlocksById($prevTemplate);
		$nextBlocks = TemplateChangeDiffBuilder::indexBlocksById($nextTemplate);

		$entries = [];
		foreach (['source', 'target'] as $sharedEnd)
		{
			foreach ($removed as $removedKey => $removedLink)
			{
				foreach ($added as $addedKey => $addedLink)
				{
					if ($removedLink[$sharedEnd] === $addedLink[$sharedEnd])
					{
						$entries[] = self::createEntry(
							TemplateChangeKind::Moved,
							$addedLink,
							$nextBlocks,
							self::describe($removedLink, $prevBlocks),
							self::describe($addedLink, $nextBlocks),
						);
						unset($removed[$removedKey], $added[$addedKey]);

						continue 2;
					}
				}
			}
		}

		foreach ($added as $link)
		{
			$entries[] = self::createEntry(
				TemplateChangeKind::Added,
				$link,
				$nextBlocks,
				null,
				self::describe($link, $nextBlocks),
			);
		}

		foreach ($removed as $link)
		{
			$entries[] = self::createEntry(
				TemplateChangeKind::Removed,
				$link,
				$prevBlocks,
				self::describe($link, $prevBlocks),
				null,
			);
		}

		return $entries;
	}

	/**
	 * @return array<string, array{
	 *     sourceBlock: string, sourcePort: string, targetBlock: string, source: string, target: string
	 * }>
	 */
	private static function indexLinks(array $template): array
	{
		$links = $template[0][NodesToTemplate::ELEMENT_PROPERTIES][NodesToTemplate::PROPERTY_LINKS] ?? [];

		$indexed = [];
		foreach (is_array($links) ? $links : [] as $link)
		{
			$source = is_array($link) ? self::readEnd($link[0] ?? null, self::DEFAULT_OUTPUT) : null;
			$target = is_array($link) ? self::readEnd($link[1] ?? null, self::DEFAULT_INPUT) : null;
			if ($source === null || $target === null)
			{
				continue;
			}

			$indexed[implode(NodesToTemplate::LINK_DELIMITER, [...$source, ...$target])] = [
				'sourceBlock' => $source[0],
				'sourcePort' => $source[1],
				'targetBlock' => $target[0],
				'source' => implode(NodesToTemplate::LINK_DELIMITER, $source),
				'target' => implode(NodesToTemplate::LINK_DELIMITER, $target),
			];
		}

		return $indexed;
	}

	/**
	 * @return array{0: string, 1: string}|null
	 */
	private static function readEnd(mixed $end, string $defaultPort): ?array
	{
		if (!is_string($end))
		{
			return null;
		}

		[$blockId, $portId] = array_pad(explode(NodesToTemplate::LINK_DELIMITER, $end, 2), 2, $defaultPort);

		return $blockId === '' ? null : [$blockId, $portId];
	}

	private static function createEntry(
		TemplateChangeKind $kind,
		array $link,
		array $blocks,
		?string $oldValue,
		?string $newValue,
	): TemplateChangeEntry
	{
		$source = $blocks[$link['sourceBlock']] ?? [];
		$sourceTitle = self::blockTitle($link['sourceBlock'], $blocks);
		$portTitle = self::portTitle($link['sourcePort'], $source);

		$path = [self::step(TemplateChangeElementType::Block, $link['sourceBlock'], $sourceTitle)];
		if ($portTitle !== null)
		{
			$path[] = self::step(TemplateChangeElementType::Port, $link['sourcePort'], $portTitle);
		}
		$path[] = self::step(
			TemplateChangeElementType::Block,
			$link['targetBlock'],
			self::blockTitle($link['targetBlock'], $blocks),
		);

		return new TemplateChangeEntry(
			TemplateChangeElementType::Connection,
			$link['sourceBlock'],
			$sourceTitle,
			$kind,
			$oldValue,
			$newValue,
			$portTitle,
			$link['source'] . '>' . $link['target'],
			elementKind: $source === [] ? null : TemplateChangeDiffBuilder::getElementKind($source),
			path: $path,
		);
	}

	private static function step(TemplateChangeElementType $type, string $id, ?string $title): array
	{
		return ['type' => $type->value, 'id' => $id, 'title' => $title];
	}

	private static function describe(array $link, array $blocks): string
	{
		$portTitle = self::portTitle($link['sourcePort'], $blocks[$link['sourceBlock']] ?? []);

		return implode(RulesDiffBuilder::PLACE_SEPARATOR, array_filter(
			[
				self::blockTitle($link['sourceBlock'], $blocks) ?? $link['sourceBlock'],
				$portTitle,
				self::blockTitle($link['targetBlock'], $blocks) ?? $link['targetBlock'],
			],
			static fn(?string $part): bool => $part !== null,
		));
	}

	private static function blockTitle(string $blockId, array $blocks): ?string
	{
		$block = $blocks[$blockId] ?? null;

		return is_array($block) ? TemplateChangeDiffBuilder::getBlockTitle($block) : null;
	}

	/**
	 * @return string|null
	 */
	private static function portTitle(string $portId, array $block): ?string
	{
		$ports = $block['Node']['ports'] ?? null;
		$outputs = 0;
		foreach (is_array($ports) ? NodePorts::fromArray($ports)->toArray() : [] as $port)
		{
			if ($port['id'] === $portId && !\CBPHelper::isEmptyValue($port['title']))
			{
				return $port['title'];
			}
			if ($port['type'] === ActivityPortType::Output->value)
			{
				$outputs++;
			}
		}

		return $outputs <= 1 ? null : BlockPartsDiffBuilder::portLabel($portId);
	}
}
