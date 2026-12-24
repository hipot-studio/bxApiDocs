<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

use Bitrix\AiAssistant\Core\Enum\ButtonStyle;

final class HintButton
{
	public function __construct(
		public readonly string $title,
		public readonly string $text,
		public readonly ?string $link = null,
		public readonly ?string $command = null,
		public readonly ?array $commandData = null,
		public readonly ButtonStyle $style = ButtonStyle::Primary,
		public readonly bool $keepActive = false,
	)
	{
	}

	public static function link(
		string $title,
		string $url,
		ButtonStyle $style = ButtonStyle::Primary,
	): self
	{
		return new self(
			title: $title,
			text: $title,
			link: $url,
			style: $style,
		);
	}

	public static function sendText(
		string $title,
		string $promptText,
		ButtonStyle $style = ButtonStyle::Primary,
		bool $keepActive = false,
	): self
	{
		return new self(
			title: $title,
			text: $promptText,
			style: $style,
			keepActive: $keepActive,
		);
	}

	public function toArray(): array
	{
		$result = [
			'title' => $this->title,
			'text' => $this->text,
			'style' => $this->style->value,
			'keepActive' => $this->keepActive,
		];

		if ($this->link !== null)
		{
			$result['link'] = $this->link;
		}

		if ($this->command !== null)
		{
			$result['command'] = $this->command;
		}

		if ($this->commandData !== null)
		{
			$result['commandData'] = $this->commandData;
		}

		return $result;
	}

	public static function createFromArray(array $data): self
	{
		$title = isset($data['title']) ? (string)$data['title'] : '';
		$text = isset($data['text']) ? (string)$data['text'] : '';
		$link = isset($data['link']) ? (string)$data['link'] : null;
		$command = isset($data['command']) ? (string)$data['command'] : null;
		$commandData = isset($data['commandData']) && is_array($data['commandData']) ? $data['commandData'] : null;
		$keepActive = isset($data['keepActive']) && $data['keepActive'];

		$style = ButtonStyle::Primary;
		if (isset($data['style']))
		{
			$style = ButtonStyle::tryFrom((string)$data['style']) ?? ButtonStyle::Primary;
		}

		return new self(
			title: $title,
			text: $text,
			link: $link,
			command: $command,
			commandData: $commandData,
			style: $style,
			keepActive: $keepActive,
		);
	}
}
