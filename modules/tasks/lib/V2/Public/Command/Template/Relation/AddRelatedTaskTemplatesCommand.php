<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\Relation;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Validation\Rule\ElementsType;
use Bitrix\Main\Validation\Rule\Enum\Type;
use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Tasks\Onboarding\Validation\Rule\ArrayOfPositiveNumbers;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Command\AbstractCommand;
use Exception;

class AddRelatedTaskTemplatesCommand extends AbstractCommand
{
	public function __construct(
		#[PositiveNumber]
		public readonly int $templateId,
		#[NotEmpty]
		#[ElementsType(typeEnum: Type::Integer)]
		#[ArrayOfPositiveNumbers]
		public readonly array $relatedTaskIds,
	)
	{
	}

	protected function executeInternal(): Result
	{
		$result = new Result();
		$handler = Container::getInstance()->get(AddRelatedTaskTemplatesHandler::class);

		try
		{
			$handler($this);

			return $result;
		}
		catch (ArgumentException $exception)
		{
			return $result->addError(new Error($exception->getMessage(), 'TEMPLATE_RELATION_CONFLICT'));
		}
		catch (Exception $exception)
		{
			return $result->addError(Error::createFromThrowable($exception));
		}
	}
}
