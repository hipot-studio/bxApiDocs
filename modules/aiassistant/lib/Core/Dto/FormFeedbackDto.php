<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

use Bitrix\Main\HttpRequest;
use Bitrix\Main\Validation\Rule\Length;
use Bitrix\Main\Validation\Rule\PositiveNumber;

final class FormFeedbackDto
{
	public function __construct(
		#[PositiveNumber]
		public readonly int $resultId,
		#[PositiveNumber]
		public readonly int $messageId,
		#[PositiveNumber]
		public readonly int $chatId,
		#[PositiveNumber]
		public readonly int $formId,
		#[Length(max: 32)]
		public readonly string $formSec,
		/** @var array<string, string[]> */
		public readonly array $values,
	)
	{
	}

	public static function createFromRequest(HttpRequest $request): self
	{
		return new self(
			resultId: (int)$request->get('resultId'),
			messageId: (int)$request->get('messageId'),
			chatId: (int)$request->get('chatId'),
			formId: (int)$request->get('formId'),
			formSec: (string)$request->get('formSec'),
			values: (array)$request->get('values'),
		);
	}
}
