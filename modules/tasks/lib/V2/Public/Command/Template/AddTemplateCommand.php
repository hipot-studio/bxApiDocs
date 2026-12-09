<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template;

use Bitrix\Main\Error;
use Bitrix\Main\Validation\Rule\Recursive\Validatable;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Exception\Template\InvalidReplicationParamsException;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Add\Config\AddConfig;
use Bitrix\Tasks\V2\Internal\Service\Template\Author\AuthorAssignmentException;
use Bitrix\Tasks\V2\Public\Command\AbstractCommand;
use Bitrix\Tasks\V2\Internal\Entity;
use Exception;

class AddTemplateCommand extends AbstractCommand
{
	public function __construct(
		#[Validatable]
		public readonly Entity\Template $template,
		public readonly AddConfig $config,
	)
	{

	}

	protected function executeInternal(): Result
	{
		$result = new Result();

		$handler = Container::getInstance()->get(AddTemplateHandler::class);

		try
		{
			$template = $handler($this);

			return $result->setObject($template);
		}
		catch (InvalidReplicationParamsException $e)
		{
			return $result->addError($e->toError());
		}
		catch (Exception $e)
		{
			if ($e instanceof AuthorAssignmentException)
			{
				return $result->addError($e->toError());
			}

			$previous = $e->getPrevious();
			if ($previous instanceof AuthorAssignmentException)
			{
				return $result->addError($previous->toError());
			}

			return $result->addError(Error::createFromThrowable($e));
		}
	}
}
