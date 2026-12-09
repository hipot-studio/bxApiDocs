<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Event\UserProcesses\OnCollectStartableProcessesEvent;

use Bitrix\Main\Type\DateTime;

/**
 * A row another module offers to the catalog of processes a user can start.
 */
class StartableProcess
{
	private const DEFAULT_SORT = 500;
	private const BUTTON_ATTRIBUTE_PATTERN = '/^data-[a-z0-9]+(-[a-z0-9]+)*$/';
	private const DOCUMENT_TYPE_PARTS = 3;

	private string $description = '';
	private int $sort = self::DEFAULT_SORT;
	private string $jsExtension = '';
	private ?array $documentType = null;
	private ?DateTime $lastStartedAt = null;

	/** @var array<string, string> */
	private array $buttonAttributes = [];

	public function __construct(
		private readonly string $id,
		private readonly string $title,
		private readonly string $url,
	)
	{
	}

	public function setDescription(string $description): static
	{
		$this->description = $description;

		return $this;
	}

	public function setSort(int $sort): static
	{
		$this->sort = $sort;

		return $this;
	}

	public function setJsExtension(string $extension): static
	{
		$this->jsExtension = $extension;

		return $this;
	}

	/**
	 * The attributes reach the markup of the start button as they are, so only data attributes are
	 * taken: anything else would let a subscriber rewrite the button.
	 *
	 * @param array<string, string> $attributes
	 */
	public function setButtonAttributes(array $attributes): static
	{
		$this->buttonAttributes = array_filter(
			$attributes,
			static fn($name) => is_string($name) && preg_match(self::BUTTON_ATTRIBUTE_PATTERN, $name) === 1,
			ARRAY_FILTER_USE_KEY,
		);

		return $this;
	}

	/**
	 * The row is pinned by its document type, so only a whole triple of module, entity and type is
	 * taken: a partial one would write a foreign or an unreachable option.
	 */
	public function setDocumentType(array $documentType): static
	{
		if (!array_is_list($documentType) || count($documentType) !== self::DOCUMENT_TYPE_PARTS)
		{
			return $this;
		}

		foreach ($documentType as $part)
		{
			if (!is_string($part) || $part === '')
			{
				return $this;
			}
		}

		$this->documentType = $documentType;

		return $this;
	}

	/**
	 * What counts as a start is up to the subscriber: the catalog only shows the date.
	 */
	public function setLastStartedAt(?DateTime $date): static
	{
		$this->lastStartedAt = $date;

		return $this;
	}

	public function getId(): string
	{
		return $this->id;
	}

	public function getTitle(): string
	{
		return $this->title;
	}

	public function getDescription(): string
	{
		return $this->description;
	}

	public function getUrl(): string
	{
		return $this->url;
	}

	public function getSort(): int
	{
		return $this->sort;
	}

	public function getJsExtension(): string
	{
		return $this->jsExtension;
	}

	/**
	 * @return array<string, string>
	 */
	public function getButtonAttributes(): array
	{
		return $this->buttonAttributes;
	}

	public function getDocumentType(): ?array
	{
		return $this->documentType;
	}

	public function getLastStartedAt(): ?DateTime
	{
		return $this->lastStartedAt;
	}
}
