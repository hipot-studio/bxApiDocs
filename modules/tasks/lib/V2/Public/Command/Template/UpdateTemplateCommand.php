<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template;

use Bitrix\Main\Error;
use Bitrix\Main\Validation\Rule\Recursive\Validatable;
use Bitrix\Main\Validation\ValidationResult;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Exception\Template\ChangeRightsDeniedException;
use Bitrix\Tasks\V2\Internal\Exception\Template\InvalidReplicationParamsException;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Update\Config\UpdateConfig;
use Bitrix\Tasks\V2\Internal\Service\Template\Author\AuthorAssignmentException;
use Bitrix\Tasks\V2\Public\Command\AbstractCommand;
use Bitrix\Tasks\V2\Internal\Entity;
use Exception;

class UpdateTemplateCommand extends AbstractCommand
{
	public function __construct(
		#[Validatable]
		public readonly Entity\Template $template,
		public readonly UpdateConfig $config,
	)
	{

	}

	protected function validateInternal(): ValidationResult
	{
		return new ValidationResult();
	}

	protected function executeInternal(): Result
	{
		$result = new Result();

		$handler = Container::getInstance()->get(UpdateTemplateHandler::class);

		try
		{
			$template = $handler($this);

			return $result->setObject($template);
		}
		catch (InvalidReplicationParamsException $e)
		{
			return $result->addError($e->toError());
		}
		catch (ChangeRightsDeniedException $e)
		{
			return $result->addError($e->toError());
		}
		catch (Exception $e)
		{
			$denied = $e->getPrevious();
			if ($denied instanceof ChangeRightsDeniedException)
			{
				return $result->addError($denied->toError());
			}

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
