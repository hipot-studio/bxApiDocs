<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Entity;

/**
 * Frame overlay styling carried by a frame block (NodeType::Frame). Each field is an optional override;
 * a null field falls back to the shared default when serialised into the node.frame* section. The agent
 * contract (DTO-01) lets the agent set frameColorName/frameContent (plus title) and the optional
 * frameCollapsed/frameZOrder; frameTextAlign and frameSeparatorPosition keep their defaults.
 *
 * Collapse and stacking state (frameCollapsed, frameZOrder, frameExpandedSize, frameCollapsedMembers) is
 * written by the editor; the agent contract carries frameCollapsed and frameZOrder as optional fields, and the
 * agent write derives the other two from them. A node saved before these keys existed reads them as defaults.
 */
final class FrameData
{
	public const DEFAULT_COLOR_NAME = 'grey';
	public const DEFAULT_TEXT_ALIGN = 'none';
	public const DEFAULT_SEPARATOR_POSITION = 100;
	public const DEFAULT_CONTENT = '';
	public const DEFAULT_CONTENT_FILES = [];
	public const DEFAULT_COLLAPSED = false;
	public const DEFAULT_Z_ORDER = -1;
	public const Z_ORDER_LIMIT = 64;

	/**
	 * @param array{width: int, height: int}|null $expandedSize
	 * @param list<non-empty-string>|null $collapsedMembers
	 */
	public function __construct(
		public readonly ?string $colorName = null,
		public readonly ?string $textAlign = null,
		public readonly ?int $separatorPosition = null,
		public readonly ?string $content = null,
		public readonly ?array $contentFiles = null,
		public readonly ?bool $collapsed = null,
		public readonly ?int $zOrder = null,
		public readonly ?array $expandedSize = null,
		public readonly ?array $collapsedMembers = null,
	)
	{
	}

	public static function createFromNode(array $node): self
	{
		return new self(
			isset($node['frameColorName']) && is_string($node['frameColorName']) ? $node['frameColorName'] : null,
			isset($node['frameTextAlign']) && is_string($node['frameTextAlign']) ? $node['frameTextAlign'] : null,
			isset($node['frameSeparatorPosition']) && is_int($node['frameSeparatorPosition']) ? $node['frameSeparatorPosition'] : null,
			isset($node['frameContent']) && is_string($node['frameContent']) ? $node['frameContent'] : null,
			isset($node['frameContentFiles']) && is_array($node['frameContentFiles']) ? $node['frameContentFiles'] : null,
			isset($node['frameCollapsed']) && is_bool($node['frameCollapsed']) ? $node['frameCollapsed'] : null,
			self::normalizeZOrder($node['frameZOrder'] ?? null),
			self::normalizeExpandedSize($node['frameExpandedSize'] ?? null),
			self::normalizeCollapsedMembers($node['frameCollapsedMembers'] ?? null),
		);
	}

	/**
	 * @return array{
	 *     frameColorName: string,
	 *     frameTextAlign: string,
	 *     frameSeparatorPosition: int,
	 *     frameContent: string,
	 *     frameContentFiles: array,
	 *     frameCollapsed: bool,
	 *     frameZOrder: int,
	 *     frameExpandedSize: array{width: int, height: int}|null,
	 *     frameCollapsedMembers: list<non-empty-string>,
	 * }
	 */
	public function toNodeArray(): array
	{
		return [
			'frameColorName' => $this->colorName ?? self::DEFAULT_COLOR_NAME,
			'frameTextAlign' => $this->textAlign ?? self::DEFAULT_TEXT_ALIGN,
			'frameSeparatorPosition' => $this->separatorPosition ?? self::DEFAULT_SEPARATOR_POSITION,
			'frameContent' => $this->content ?? self::DEFAULT_CONTENT,
			'frameContentFiles' => $this->contentFiles ?? self::DEFAULT_CONTENT_FILES,
			'frameCollapsed' => $this->collapsed ?? self::DEFAULT_COLLAPSED,
			'frameZOrder' => $this->zOrder ?? self::DEFAULT_Z_ORDER,
			'frameExpandedSize' => $this->expandedSize,
			'frameCollapsedMembers' => $this->collapsedMembers ?? [],
		];
	}

	private static function normalizeZOrder(mixed $value): ?int
	{
		if (!is_int($value) || $value === 0 || abs($value) > self::Z_ORDER_LIMIT)
		{
			return null;
		}

		return $value;
	}

	/**
	 * @return array{width: int, height: int}|null
	 */
	private static function normalizeExpandedSize(mixed $value): ?array
	{
		if (!is_array($value))
		{
			return null;
		}

		$width = $value['width'] ?? null;
		$height = $value['height'] ?? null;
		if (!is_int($width) || !is_int($height) || $width <= 0 || $height <= 0)
		{
			return null;
		}

		return ['width' => $width, 'height' => $height];
	}

	/**
	 * @return list<non-empty-string>|null
	 */
	private static function normalizeCollapsedMembers(mixed $value): ?array
	{
		if (!is_array($value))
		{
			return null;
		}

		return array_values(array_filter(
			$value,
			static fn(mixed $member): bool => is_string($member) && $member !== '',
		));
	}
}
