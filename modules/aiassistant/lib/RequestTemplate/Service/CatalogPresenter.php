<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Service;

use Bitrix\AiAssistant\RequestTemplate\Dto\ClusterView;
use Bitrix\AiAssistant\RequestTemplate\Dto\ItemView;
use Bitrix\AiAssistant\RequestTemplate\Dto\TemplateDto;

/**
 * Turns a record into the answer of the launch contract. Every action of the catalog goes through
 * it, so the shape the messenger reads is written in one file.
 */
final class CatalogPresenter
{
	/** How much of an instruction the catalog shows before a record is opened. */
	public const PREVIEW_LENGTH = 160;

	/** @return array<string, mixed> */
	public function item(TemplateDto $dto, bool $isFavorite): array
	{
		return $this->view($dto, $isFavorite)->toArray();
	}

	/**
	 * The same record with the whole instruction: what the form of a personal record and the
	 * message of a launch need, and what a catalog of a whole portal must not carry.
	 *
	 * @return array<string, mixed>
	 */
	public function full(TemplateDto $dto, bool $isFavorite): array
	{
		return $this->view($dto, $isFavorite, $dto->instruction)->toArray();
	}

	/** @param string[] $itemIds */
	public function cluster(string $code, string $title, int $sort, array $itemIds): array
	{
		return (new ClusterView($code, $title, $sort, $itemIds))->toArray();
	}

	/**
	 * The map of the records of an answer. An object and not an array: an empty PHP array encodes
	 * as `[]`, while the contract asks for a map, and a client reading `items[id]` would break on
	 * the one portal whose catalog happens to be empty.
	 *
	 * @param array<string, array<string, mixed>> $views key of the record -> its view
	 */
	public function items(array $views): object
	{
		return (object)$views;
	}

	private function view(TemplateDto $dto, bool $isFavorite, ?string $instruction = null): ItemView
	{
		return new ItemView(
			id: $dto->key,
			version: $dto->version,
			type: $dto->type,
			title: $dto->title,
			instructionPreview: $this->preview($dto->instruction),
			isNew: $dto->isNew,
			isFavorite: $isFavorite,
			instruction: $instruction,
		);
	}

	/**
	 * A slice up to the boundary of a word: a preview broken in the middle of one reads as a
	 * damaged text rather than a shortened one. Line breaks of the instruction become spaces - the
	 * preview is a single line of a list.
	 */
	private function preview(string $instruction): string
	{
		$text = trim((string)preg_replace('/\s+/u', ' ', $instruction));
		if (mb_strlen($text) <= self::PREVIEW_LENGTH)
		{
			return $text;
		}

		$cut = mb_substr($text, 0, self::PREVIEW_LENGTH);
		$boundary = mb_strrpos($cut, ' ');

		// A single word longer than the whole preview: a hard cut beats an empty preview.
		return $boundary === false || $boundary === 0 ? $cut : mb_substr($cut, 0, $boundary);
	}
}
