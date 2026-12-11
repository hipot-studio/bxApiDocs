<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\SmartProcess\CreateSmartProcess;

use Bitrix\Crm\Dto\Validator\IntegerField;
use Bitrix\Crm\Dto\Validator\NotEmptyField;
use Bitrix\Crm\Dto\Validator\RequiredField;
use Bitrix\Crm\Dto\Validator\StringField;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\AbstractToolDto;

final class CreateSmartProcessToolDto extends AbstractToolDto
{
	public const MAX_PAGE_CODE_LENGTH = 255;

	public ?string $title = null;
	public ?int $automatedSolutionId = null;
	public ?string $pageCode = null;

	private bool $isPageCodeProvided = false;

	public function isPageCodeProvided(): bool
	{
		return $this->isPageCodeProvided;
	}

	protected function initProperties(array $fields)
	{
		parent::initProperties($fields);

		$this->isPageCodeProvided = array_key_exists('pageCode', $fields);
	}

	protected function getValidators(array $fields): array
	{
		return [
			new RequiredField($this, 'title'),
			new StringField($this, 'title'),
			new NotEmptyField($this, 'title'),

			new IntegerField($this, 'automatedSolutionId'),
			// an explicit null is not a string; the format and the uniqueness are checked when the address is saved
			new StringField($this, 'pageCode'),
		];
	}
}
