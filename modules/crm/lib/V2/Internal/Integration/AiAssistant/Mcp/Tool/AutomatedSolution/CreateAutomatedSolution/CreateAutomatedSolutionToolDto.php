<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\AutomatedSolution\CreateAutomatedSolution;

use Bitrix\Crm\Dto\Validator\NotEmptyField;
use Bitrix\Crm\Dto\Validator\RequiredField;
use Bitrix\Crm\Dto\Validator\StringField;
use Bitrix\Crm\Dto\Validator\StringLengthField;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\AbstractToolDto;

final class CreateAutomatedSolutionToolDto extends AbstractToolDto
{
	public const MAX_TITLE_LENGTH = 255;

	public const MAX_CODE_LENGTH = 255;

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
		return [
			new RequiredField($this, 'title'),
			new StringField($this, 'title'),
			new NotEmptyField($this, 'title'),
			new StringLengthField($this, 'title', max: self::MAX_TITLE_LENGTH),
			// an explicit null is not a string; the format and the uniqueness are checked when the address is saved
			new StringField($this, 'code'),
		];
	}
}
