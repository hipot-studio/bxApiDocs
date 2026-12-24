<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Dto;

use Bitrix\Main\Type\Contract\Arrayable;
use InvalidArgumentException;

final class MartaInputFileDto implements Arrayable
{
	/**
	 * @param array{width: int, height: int}|null $image
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $name,
		public readonly string $mimeType,
		public readonly int $size,
		public readonly string $contentVersion,
		public readonly string $downloadUrl,
		public readonly string $downloadToken,
		public readonly ?array $image = null,
	)
	{
		if (
			trim($id) === ''
			|| trim($name) === ''
			|| trim($mimeType) === ''
			|| $size <= 0
			|| trim($contentVersion) === ''
			|| trim($downloadUrl) === ''
			|| trim($downloadToken) === ''
		)
		{
			throw new InvalidArgumentException('Invalid input file descriptor.');
		}

		if ($image !== null && (($image['width'] ?? 0) <= 0 || ($image['height'] ?? 0) <= 0))
		{
			throw new InvalidArgumentException('Invalid input file image metadata.');
		}
	}

	public function toArray(): array
	{
		$result = [
			'id' => $this->id,
			'source' => 'portal_file',
			'name' => $this->name,
			'mimeType' => $this->mimeType,
			'size' => $this->size,
			'contentVersion' => $this->contentVersion,
			'downloadUrl' => $this->downloadUrl,
			'downloadToken' => $this->downloadToken,
		];
		if ($this->image !== null)
		{
			$result['image'] = $this->image;
		}

		return $result;
	}
}
