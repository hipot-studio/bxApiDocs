<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

use Bitrix\Main\HttpRequest;
use Bitrix\Main\Validation\Rule\NotEmpty;

final class HintDto
{
	public readonly string $type;

	public function __construct(
		#[NotEmpty]
		public readonly int $userId,
		#[NotEmpty]
		public readonly string $hintId,
		#[NotEmpty]
		public readonly string $title,
		#[NotEmpty]
		public readonly string $content,
		public readonly string $message,
		public readonly bool $skipNotifyMessage,
		#[NotEmpty]
		public readonly string $triggerProgressId,
		#[NotEmpty]
		public readonly string $scenarioId,
		public readonly array $context,
		public readonly int $ttl,
		/** @var HintButton[] */
		public readonly array $buttons = [],
	)
	{
		$this->type = 'openChat';
	}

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
			title: (string)$request->get('title'),
			content: (string)$request->get('content'),
			message: (string)$request->get('message'),
			skipNotifyMessage: (bool)$request->get('skipNotifyMessage'),
			triggerProgressId: (string)$request->get('triggerProgressId'),
			scenarioId: (string)$request->get('scenarioId'),
			context: (array)$request->get('context'),
			ttl: (int)$request->get('ttl'),
			buttons: $buttons,
		);
	}

	public static function createFromArray(array $params, int $userId): self
	{
		$buttonsData = $params['buttons'] ?? [];
		$buttons = [];
		foreach ($buttonsData as $buttonData)
		{
			$buttons[] = HintButton::createFromArray($buttonData);
		}

		return new self(
			userId: $userId,
			hintId: $params['hintId'],
			title: $params['title'],
			content: $params['content'],
			message: $params['message'] ?? '',
			skipNotifyMessage: $params['skipNotifyMessage'],
			triggerProgressId: $params['triggerProgressId'],
			scenarioId: $params['scenarioId'],
			context: $params['context'] ?? [],
			ttl: $params['ttl'] ?? 0,
			buttons: $buttons,
		);
	}

	public function toArray(): array
	{
		$buttonsArray = [];
		foreach ($this->buttons as $button)
		{
			$buttonsArray[] = $button->toArray();
		}

		return [
			'userId' => $this->userId,
			'hintId' => $this->hintId,
			'title' => $this->title,
			'content' => $this->content,
			'message' => $this->message ?? '',
			'skipNotifyMessage' => $this->skipNotifyMessage,
			'triggerProgressId' => $this->triggerProgressId,
			'scenarioId' => $this->scenarioId,
			'context' => $this->context ?? [],
			'ttl' => $this->ttl ?? 0,
			'buttons' => $buttonsArray,
		];
	}
}