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

class SetBaseRelationsCommand extends AbstractCommand
{
	public function __construct(
		#[NotEmpty]
		#[ElementsType(typeEnum: Type::Integer)]
		#[ArrayOfPositiveNumbers]
		public readonly array $templateIds,
		#[PositiveNumber]
		public readonly int $userId,
		#[PositiveNumber]
		public readonly int $baseTemplateId,
		public readonly bool $noOverride = false,
	)
	{
	}

	protected function executeInternal(): Result
	{
		$result = new Result();
		$handler = Container::getInstance()->get(SetBaseRelationsHandler::class);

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
