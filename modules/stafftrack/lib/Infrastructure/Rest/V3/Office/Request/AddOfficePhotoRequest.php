<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Request;

use Bitrix\Rest\V3\Interaction\Request\Request;

final class AddOfficePhotoRequest extends Request
{
	public int $officeId;
	public array $file = [];

	public function getUploadName(): string
	{
		$name = $this->file['upload']['name'] ?? '';

		return is_string($name) ? $name : '';
	}

	public function getUploadData(): ?string
	{
		$upload = $this->file['upload'] ?? null;
		if (!is_array($upload) || array_key_exists('url', $upload))
		{
			return null;
		}

		$data = $upload['data'] ?? null;

		return is_string($data) && $data !== '' ? $data : null;
	}
}
