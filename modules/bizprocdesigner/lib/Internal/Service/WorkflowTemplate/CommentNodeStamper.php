<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\WorkflowTemplate;

/**
 * Puts the author and the date of the last change on comment blocks.
 *
 * The editor is not the source of these two values: whatever it sends is dropped, and the values are either
 * carried over from the previous version of the template or set to the current user and moment.
 */
final class CommentNodeStamper
{
	public const BLOCK_TYPE = 'comment';
	public const ACTIVITY_TYPE = 'CommentNode';
	public const TEXT_LIMIT = 1000;
	public const COLOR_NAMES = ['green', 'orange', 'grey', 'blue', 'purple', 'red'];
	public const DEFAULT_COLOR_NAME = 'green';

	/**
	 * The template is built from the activity of the block, so the activity decides what a comment is.
	 */
	public static function isCommentBlock(mixed $block): bool
	{
		if (!is_array($block))
		{
			return false;
		}

		$activity = $block['activity'] ?? null;

		return ($block['type'] ?? null) === self::BLOCK_TYPE
			|| (is_array($activity) && ($activity['Type'] ?? null) === self::ACTIVITY_TYPE)
		;
	}

	/**
	 * @param array[] $blocks blocks of the diagram as the editor sends them
	 * @param array $previousTemplate body of the previous version of the template
	 *
	 * @return array[]
	 */
	public function stamp(array $blocks, array $previousTemplate, int $userId, \DateTimeInterface $now): array
	{
		$previousNodes = null;

		foreach ($blocks as $index => $block)
		{
			if (!self::isCommentBlock($block))
			{
				continue;
			}

			$previousNodes ??= $this->indexPreviousNodes($previousTemplate);

			$node = is_array($block['node'] ?? null) ? $block['node'] : [];
			$node['commentText'] = mb_substr(self::toString($node['commentText'] ?? ''), 0, self::TEXT_LIMIT);
			$colorName = $node['commentColorName'] ?? null;
			$node['commentColorName'] = is_string($colorName) && in_array($colorName, self::COLOR_NAMES, true)
				? $colorName
				: self::DEFAULT_COLOR_NAME;
			unset($node['commentAuthorId'], $node['commentUpdatedAt']);

			$previous = $previousNodes[(string)($block['id'] ?? '')] ?? null;
			if ($previous !== null && $this->isSameContent($node, $previous))
			{
				$node['commentAuthorId'] = $previous['commentAuthorId'];
				$node['commentUpdatedAt'] = $previous['commentUpdatedAt'];
			}
			else
			{
				$node['commentAuthorId'] = $userId;
				$node['commentUpdatedAt'] = $now->format(DATE_ATOM);
			}

			$block['node'] = $node;
			$blocks[$index] = $block;
		}

		return $blocks;
	}

	/**
	 * @return array<string, array> nodes of the previous comments that carry a stamp, by block id
	 */
	private function indexPreviousNodes(array $template): array
	{
		$nodes = [];
		$children = $template[0]['Children'] ?? [];
		if (!is_array($children))
		{
			return $nodes;
		}

		foreach ($children as $child)
		{
			$node = is_array($child) ? ($child['Node']['node'] ?? null) : null;
			if (
				!is_array($node)
				|| (
					($child['Type'] ?? null) !== self::ACTIVITY_TYPE
					&& ($node['type'] ?? null) !== self::BLOCK_TYPE
				)
				|| !isset($node['commentAuthorId'], $node['commentUpdatedAt'])
			)
			{
				continue;
			}

			// The block id is the name of the activity in the editor; the id kept in the node wins.
			$id = (string)($child['Node']['id'] ?? $child['Name'] ?? '');
			if ($id !== '')
			{
				$nodes[$id] = $node;
			}
		}

		return $nodes;
	}

	private function isSameContent(array $node, array $previous): bool
	{
		return $node['commentText'] === self::toString($previous['commentText'] ?? '')
			&& self::toString($node['commentColorName'] ?? '') === self::toString($previous['commentColorName'] ?? '');
	}

	private static function toString(mixed $value): string
	{
		return is_scalar($value) ? (string)$value : '';
	}
}
