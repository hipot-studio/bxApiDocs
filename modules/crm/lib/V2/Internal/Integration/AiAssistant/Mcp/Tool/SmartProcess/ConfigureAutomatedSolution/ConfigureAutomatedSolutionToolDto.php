<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\SmartProcess\ConfigureAutomatedSolution;

use Bitrix\Crm\Dto\Validator\IntegerField;
use Bitrix\Crm\Dto\Validator\RequiredField;
use Bitrix\Crm\Dto\Validator\StringField;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\AbstractToolDto;

final class ConfigureAutomatedSolutionToolDto extends AbstractToolDto
{
	public const MAX_PAGE_CODE_LENGTH = 255;

	public ?int $smartProcessId = null;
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
			new RequiredField($this, 'smartProcessId'),
			new IntegerField($this, 'smartProcessId', min: 0),
			new RequiredField($this, 'automatedSolutionId'),
			// automatedSolutionId >= 0: 0 means unbind; strict > so min: -1
			new IntegerField($this, 'automatedSolutionId', min: -1),
			// an explicit null is not a string; the format and the uniqueness are checked when the address is saved
			new StringField($this, 'pageCode'),
		];
	}
}
