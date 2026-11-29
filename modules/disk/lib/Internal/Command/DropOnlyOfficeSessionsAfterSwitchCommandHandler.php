<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Command;

use Bitrix\Disk\Document\OnlyOffice\Clients\CommandService\CommandServiceClientFactory;
use Bitrix\Disk\Document\OnlyOffice\Clients\CommandService\CommandServiceClientInterface;
use Bitrix\Disk\Internal\Entity\DocumentSession;
use Bitrix\Disk\Internal\Repository\Interface\DocumentRestrictionLogRepositoryInterface;
use Bitrix\Disk\Internal\Repository\Interface\DocumentSessionRepositoryInterface;
use Bitrix\Main\Config\ConfigurationException;
use Bitrix\Main\DI\Exception\CircularDependencyException;
use Bitrix\Main\DI\Exception\ServiceNotFoundException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\ObjectNotFoundException;
use Psr\Container\NotFoundExceptionInterface;
use Throwable;

class DropOnlyOfficeSessionsAfterSwitchCommandHandler
{
	protected DocumentRestrictionLogRepositoryInterface $documentRestrictionLogRepository;
	protected DocumentSessionRepositoryInterface $documentSessionRepository;
	protected CommandServiceClientInterface $commandServiceClient;

	/**
	 * @throws ConfigurationException
	 * @throws CircularDependencyException
	 * @throws ServiceNotFoundException
	 * @throws ObjectNotFoundException
	 * @throws NotFoundExceptionInterface
	 */
	public function __construct()
	{
		$this->documentRestrictionLogRepository =
			ServiceLocator
				::getInstance()
				->get(DocumentRestrictionLogRepositoryInterface::class)
		;

		$this->documentSessionRepository =
			ServiceLocator
				::getInstance()
				->get(DocumentSessionRepositoryInterface::class)
		;

		$this->commandServiceClient = CommandServiceClientFactory::createCommandServiceClient();
	}

	/**
	 * @param DropOnlyOfficeSessionsAfterSwitchCommand $command
	 * @return ErrorCollection|null
	 * @throws Throwable
	 */
	public function __invoke(DropOnlyOfficeSessionsAfterSwitchCommand $command): ?ErrorCollection
	{
		$sessions = $this->documentSessionRepository->getOnlyOfficeForDrop($command->switchedAt);

		foreach ($sessions as $session)
		{
			// drop on the remote server
			/** @var DocumentSession $session */
			$dropResult = $this->commandServiceClient->drop(
				documentKey: $session->getExternalHash(),
				userIds: [(string)$session->getUserId()],
			);

			if (!$dropResult->isSuccess())
			{
				if (count($dropResult->getErrors()) === 1
					&& $dropResult->getError()?->getCode() === CommandServiceClientInterface::ERROR_DOCUMENT_KEY_NOT_FOUND)
				{
					// A missing key may still have a final callback in flight.
					continue;
				}

				// log here, because it's not logged at a lower level
				$command->logger?->error(
					message: $dropResult->getError()?->getMessage() ?? 'undefined',
				);

				return $dropResult->getErrorCollection();
			}

			// The final callback needs the session to save the document and close the restriction log.

		}

		return null;
	}
}