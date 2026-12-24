<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Hint;

use Bitrix\AiAssistant\Core\Dto\HintDto;
use Bitrix\AiAssistant\Core\Dto\HintHandlerDto;
use Bitrix\AiAssistant\Core\Message\DefaultMessage;
use Bitrix\AiAssistant\Core\Message\Parameter\DefaultParameter;

/**
 * Factory for creating hint messages
 */
class HintMessageFactory
{
	/**
	 * Creates a hint message from HintHandlerDto
	 */
	public function createFromHintHandlerDto(HintHandlerDto $hintHandlerDto): DefaultMessage
	{
		return $this->createHintMessage(
			$hintHandlerDto->message,
			$hintHandlerDto->hintId,
			$hintHandlerDto->scenarioId,
			$hintHandlerDto->context,
			false,
			$hintHandlerDto->buttons,
		);
	}

	/**
	 * Creates an instant chat message from a trigger HintDto
	 */
	public function createFromHintDto(HintDto $hintDto): DefaultMessage
	{
		return $this->createHintMessage(
			$hintDto->message,
			$hintDto->hintId,
			$hintDto->scenarioId,
			$hintDto->context,
			$hintDto->skipNotifyMessage,
			$hintDto->buttons,
		);
	}

	/**
	 * Creates a hint message with common structure
	 */
	private function createHintMessage(
		string $message,
		?string $hintId,
		?string $scenarioId,
		?array $context,
		bool $skipNotifyMessage = false,
		array $buttons = [],
	): DefaultMessage
	{
		$defaultMessage = (new DefaultMessage($message))
			->setNotify(!$skipNotifyMessage)
			->addParam(new DefaultParameter(
				'hint',
				[
					'hintId' => $hintId,
					'scenarioId' => $scenarioId,
					'context' => $context,
				],
			))
			->addParam(new DefaultParameter(
				'classifier',
				[
					'type' => 'scenario',
					'id' => $scenarioId,
					'status' => 'started',
					'scenario' => $scenarioId,
				],
			))
		;

		foreach ($buttons as $button)
		{
			$defaultMessage->addButton(
				$button->title,
				$button->text,
				$button->link,
				$button->command,
				$button->commandData ?? [],
				$button->style,
				$button->keepActive,
			);
		}

		return $defaultMessage;
	}
}