<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Component\GridKit;

final class RowActions
{
	public const APART = 'apart';

	/** @var list<array<string, mixed>> */
	private array $items = [];

	/**
	 * @param array<string, mixed> $extra
	 */
	public function add(string $id, string $text, ?string $href = null, ?string $icon = null, array $extra = []): self
	{
		$this->items[] = array_filter(
			[
				'id' => $id,
				'text' => $text,
				'href' => $href,
				'icon' => $icon,
			] + $extra,
			static fn($value) => $value !== null,
		);

		return $this;
	}

	public function apart(string $id, string $text, bool $irreversible = false, ?string $icon = null): self
	{
		$item = ['id' => $id, 'text' => $text, 'section' => self::APART];
		if ($icon !== null)
		{
			$item['icon'] = $icon;
		}
		if ($irreversible)
		{
			$item['design'] = 'alert';
		}
		$this->items[] = $item;

		return $this;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function toArray(): array
	{
		return $this->items;
	}

	/**
	 * @param string[] $bulkActions
	 * @param array<string, string> $extra
	 * @return array<string, string>
	 */
	public static function rowAttributes(array $bulkActions, string $title, array $extra = []): array
	{
		return [
			'data-bulk-actions' => implode(',', $bulkActions),
			'data-title' => $title,
		] + $extra;
	}
}
