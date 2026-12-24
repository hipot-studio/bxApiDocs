<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Message\Parameter;

use Bitrix\AiAssistant\Core\Enum\ButtonAction;
use Bitrix\AiAssistant\Core\Enum\ButtonStyle;
use Bitrix\Main\Type\Contract\Arrayable;

class Button implements Arrayable
{
	protected int $id;
	protected bool $selected = false;
	public bool $keepActive;

	public function __construct(
		readonly string $title,
		readonly string $text,
		readonly ?string $link,
		readonly ?string $command,
		readonly ?array $commandData,
		readonly ButtonStyle $style = ButtonStyle::Primary,
		bool $keepActive = false,
		readonly ButtonAction $action = ButtonAction::Send,
	)
	{
		$this->keepActive = $keepActive;
	}

	public function setId(int $id): self
	{
		$this->id = $id;

		return $this;
	}

	public function setKeepActive(bool $keepActive): self
	{
		$this->keepActive = $keepActive;

		return $this;
	}

	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'title' => $this->title,
			'text' => $this->text,
			'link' => $this->link,
			'command' => $this->command,
			'commandData' => $this->commandData,
			'style' => $this->style->value,
			'keepActive' => $this->keepActive,
			'action' => $this->action->value,
		];
	}
}