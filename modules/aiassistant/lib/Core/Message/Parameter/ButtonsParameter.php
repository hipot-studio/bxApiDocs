<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Message\Parameter;

class ButtonsParameter extends Parameter
{
	/* @var Button[] $value */
	protected mixed $value = [];

	public function addButton(Button $button): self
	{
		$this->value[] = $button;
		$button->setId(array_key_last($this->value));

		return $this;
	}

	/**
	 * @return Button[]
	 */
	public function get(): array
	{
		return $this->value;
	}

	public function getValue(): array
	{
		$buttons = [];
		foreach ($this->value as $button)
		{
			$buttons[] = $button->toArray();
		}

		return $buttons;
	}

}