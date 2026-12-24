<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

use Bitrix\Main\HttpRequest;
use Bitrix\Main\Validation\Rule\NotEmpty;

final class HintHandlerDto
{
	public function __construct(
		#[NotEmpty]
		public readonly int $userId,
		#[NotEmpty]
		public readonly string $hintId,
		public readonly string $message,
		#[NotEmpty]
		public readonly string $triggerProgressId,
		#[NotEmpty]
		public readonly string $scenarioId,
		public readonly array $context,
		/** @var HintButton[] */
		public readonly array $buttons = [],
	)
	{}

	public static function createFromRequest(HttpRequest $request, int $userId): self
	{
		$buttonsData = $request->get('buttons') ?? [];
		$buttons = [];
		foreach ($buttonsData as $buttonData)
		{
			$buttons[] = HintButton::createFromArray($buttonData);
		}

		return new self(
			userId: $userId,
			hintId: (string)$request->get('hintId'),
			message: (string)$request->get('message'),
			triggerProgressId: (string)$request->get('triggerProgressId'),
			scenarioId: (string)$request->get('scenarioId'),
			context: (array)$request->get('context'),
			buttons: $buttons,
		);
	}
}