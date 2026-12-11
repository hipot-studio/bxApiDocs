<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\SmartProcess\Update;

use Bitrix\Crm\Dto\Validator\IntegerField;
use Bitrix\Crm\Dto\Validator\NotEmptyField;
use Bitrix\Crm\Dto\Validator\RequiredField;
use Bitrix\Crm\Dto\Validator\StringField;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Tool\AbstractToolDto;

final class UpdateToolDto extends AbstractToolDto
{
	public const MAX_PAGE_CODE_LENGTH = 255;

	public ?int $smartProcessId = null;
	public ?string $title = null;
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
		$validators = [
			new RequiredField($this, 'smartProcessId'),
			new IntegerField($this, 'smartProcessId', min: 0),
		];

		// the title is required only when there is no other change
		if (!array_key_exists('pageCode', $fields))
		{
			$validators[] = new RequiredField($this, 'title');
		}

		return [
			...$validators,
			new StringField($this, 'title'),
			new NotEmptyField($this, 'title'),
			// an explicit null is not a string; the format and the uniqueness are checked when the address is saved
			new StringField($this, 'pageCode'),
		];
	}
}
