<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\SettingsHub\Navigation;

use InvalidArgumentException;

/** @internal */
final readonly class NavigationMetadata
{
	private string $title;
	private ?string $description;
	private string $searchText;

	public function __construct(string $title, ?string $description, string $searchText)
	{
		if (trim($title) === '')
		{
			throw new InvalidArgumentException('Navigation title must not be empty.');
		}

		$this->title = $title;
		$this->description = $description === '' ? null : $description;
		$this->searchText = $searchText;
	}

	public static function fromSources(
		string $title,
		?string $optionKey,
		?string $note,
		?string $why,
	): self
	{
		$description = null;
		foreach ([$why, $note, $optionKey] as $source)
		{
			if ($source !== null && $source !== '')
			{
				$description = $source;

				break;
			}
		}

		$searchSources = array_filter(
			[$title, $optionKey, $note, $why],
			static fn (?string $source): bool => $source !== null && $source !== '',
		);

		return new self($title, $description, implode(' ', $searchSources));
	}

	/** @return array{title: string, description: ?string, searchText: string} */
	public function toArray(): array
	{
		return [
			'title' => $this->title,
			'description' => $this->description,
			'searchText' => $this->searchText,
		];
	}
}
