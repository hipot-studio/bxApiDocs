<?php

declare(strict_types=1);

namespace Bitrix\VisualEditor\Public\Adapter;

use Bitrix\Main\Error;

final class EditorRefusal extends Error
{
	public function __construct(
		string $message,
		int|string $code,
		private readonly string $displayText = '',
		mixed $customData = null,
	)
	{
		parent::__construct($message, $code, $customData);
	}

	public function jsonSerialize(): array
	{
		$data = parent::jsonSerialize();
		if (trim($this->displayText) !== '')
		{
			$data['presentation'] = ['kind' => 'standalone', 'text' => $this->displayText];
		}

		return $data;
	}
}
