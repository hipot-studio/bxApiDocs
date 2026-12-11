<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\AutomatedSolution\Update;

use Bitrix\Crm\Dto\Validator\IntegerField;
use Bitrix\Crm\Dto\Validator\NotEmptyField;
use Bitrix\Crm\Dto\Validator\RequiredField;
use Bitrix\Crm\Dto\Validator\StringField;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\AbstractToolDto;

final class UpdateToolDto extends AbstractToolDto
{
	public const MAX_CODE_LENGTH = 255;

	public ?int $automatedSolutionId = null;
	public ?string $title = null;
	public ?string $code = null;

	private bool $isCodeProvided = false;

	public function isCodeProvided(): bool
	{
		return $this->isCodeProvided;
	}

	protected function initProperties(array $fields)
	{
		parent::initProperties($fields);

		$this->isCodeProvided = array_key_exists('code', $fields);
	}

	protected function getValidators(array $fields): array
	{
		$validators = [
			new RequiredField($this, 'automatedSolutionId'),
			new IntegerField($this, 'automatedSolutionId', min: 0),
		];

		// the title is required only when there is no other change
		if (!array_key_exists('code', $fields))
		{
			$validators[] = new RequiredField($this, 'title');
		}

		return [
			...$validators,
			new StringField($this, 'title'),
			new NotEmptyField($this, 'title'),
			// an explicit null is not a string; the format and the uniqueness are checked when the address is saved
			new StringField($this, 'code'),
		];
	}
}
