<?php
declare(strict_types=1);

namespace Bitrix\Disk\Public\Command;

use Bitrix\Disk\Configuration;
use Bitrix\Disk\Document\BitrixHandler;
use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Document\Vibeoffice;
use Bitrix\Disk\Document\Vibeoffice\Cloud\AutoConnectSchedule;
use Bitrix\Disk\Document\Vibeoffice\Cloud\CloudAutoConnectJournal;
use Bitrix\Disk\Document\OnlyOffice\OnlyOfficeHandler;
use Bitrix\Disk\Internal\Enum\CustomServerTypes;
use Bitrix\Disk\Internal\Interface\CustomServerInterface;
use Bitrix\Disk\Internal\Service\Environment;
use Bitrix\Disk\Internal\Service\CustomServerConfigsMapper;
use Bitrix\Disk\Public\Command\CustomServer\UnregisterCustomServerCommand;
use Bitrix\Disk\Public\Provider\CustomServerAvailabilityProvider;
use Bitrix\Disk\Public\Provider\CustomServerProvider;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\DI\Exception\CircularDependencyException;
use Bitrix\Main\DI\Exception\ServiceNotFoundException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\NotImplementedException;
use Bitrix\Main\ObjectNotFoundException;
use Throwable;

readonly class ChangeDefaultViewerServiceCommandHandler
{
	/**
	 * @param CustomServerConfigsMapper $customServerConfigsMapper
	 * @param CustomServerProvider $customServerProvider
	 * @param CustomServerAvailabilityProvider $customServerAvailabilityProvider
	 */
	public function __construct(
		protected CustomServerConfigsMapper $customServerConfigsMapper,
		protected CustomServerProvider $customServerProvider,
		protected CustomServerAvailabilityProvider $customServerAvailabilityProvider,
	)
	{
	}

	/**
	 * @param ChangeDefaultViewerServiceCommand $command
	 * @return void
	 * @throws Throwable
	 * @throws SqlQueryException
	 * @throws NotImplementedException
	 */
	public function __invoke(ChangeDefaultViewerServiceCommand $command): void
	{
		// The choice is committed under the selection lock: automatic VibeOffice activation checks it under the same lock.
		$newCode = Vibeoffice\Box\CloudDocumentsSelection::withLock(fn (): string => $this->change($command), 10);
		$this->requestCloudConnection($newCode);
		$this->requestBoxConnection($command->code);
	}

	// A cloud portal switched to the R7 editor is registered on the next agent run instead of after the first-run
	// delay of up to a day, so the editor is usually connected by the time someone opens a document.
	private function requestCloudConnection(string $newCode): void
	{
		if (
			$newCode !== OnlyOfficeHandler::getCode()
			|| !ServiceLocator::getInstance()->get(Environment::class)->isCloudPortal()
		)
		{
			return;
		}

		try
		{
			if (!CloudAutoConnectJournal::requestImmediateAttempt())
			{
				$this->wakeAgentForRepeatedSelection();
			}
		}
		catch (Throwable)
		{
			// The choice is already saved; without the request the agent still connects the portal on its own schedule.
		}
	}

	// The one-time request may already be recorded by an earlier selection that the agent skipped while another
	// editor was chosen; selecting the R7 editor again wakes the agent while the portal is due for an attempt.
	private function wakeAgentForRepeatedSelection(): void
	{
		$journal = CloudAutoConnectJournal::read(true);
		$now = time();
		if (
			$journal['openRequestedAt'] !== null
			&& !in_array($journal['state'], ['disabled', 'done'], true)
			&& ($journal['nextAt'] === null || $journal['nextAt'] <= $now)
		)
		{
			AutoConnectSchedule::runSoon($now);
		}
	}

	private function requestBoxConnection(string $code): void
	{
		try
		{
			if (
				!in_array($code, [OnlyOfficeHandler::getCode(), BitrixHandler::getCode()], true)
				|| ServiceLocator::getInstance()->get(Environment::class)->isCloudPortal()
			)
			{
				return;
			}

			if (Vibeoffice\Box\AutoConnectJournal::requestAttempt())
			{
				AutoConnectSchedule::runSoon(time());
			}
		}
		catch (Throwable)
		{
			// The viewer choice is already saved.
		}
	}

	private function change(ChangeDefaultViewerServiceCommand $command): string
	{
		$transactionCallbacks = [];
		$config = $this->getNormalCodeConfigByCustomHandlerCode($command->code);
		$newCode = $command->code;
		$shouldUnregisterCloudClient = false;

		if (is_array($config))
		{
			$newCode = $config['normalCode'];

			$transactionCallbacks[] = function () use ($config) {
				Configuration::setDefaultViewerCustomConfigType($config['customConfigType']);
			};

			if ($newCode === OnlyOfficeHandler::getCode())
			{
				$shouldUnregisterCloudClient = true;

				$transactionCallbacks[] = function () {
					Option::set('disk', 'documents_enabled', 'Y');
				};
			}
		}
		else
		{
			$transactionCallbacks[] = function () {
				(new UnregisterCustomServerCommand())->run();
			};
		}

		if ($shouldUnregisterCloudClient)
		{
			if ((new Vibeoffice\Configuration())->getManagedState() !== null)
			{
				DocumentSessionTable::deleteByService(DocumentService::OnlyOffice);
			}
			else
			{
				(new UnregisterCloudClientCommand())->run();
			}
		}

		$connection = Application::getConnection();

		$connection->startTransaction();

		try
		{
			Configuration::setDefaultViewerService($newCode);

			foreach ($transactionCallbacks as $transactionCallback)
			{
				$transactionCallback();
			}

			$connection->commitTransaction();
		}
		catch (Throwable $exception)
		{
			$connection->rollbackTransaction();
			throw $exception;
		}

		return $newCode;
	}

	/**
	 * @param string $code
	 * @return array|null
	 * @throws NotImplementedException
	 * @throws ArgumentException
	 * @throws CircularDependencyException
	 * @throws ServiceNotFoundException
	 * @throws ObjectNotFoundException
	 */
	protected function getNormalCodeConfigByCustomHandlerCode(string $code): ?array
	{
		$config = $this->customServerConfigsMapper->getForCustomCodes()[$code] ?? null;
		$customConfigType = $config['customConfigType'] ?? null;

		if (!$customConfigType instanceof CustomServerTypes)
		{
			return null;
		}

		$customServer = $this->customServerProvider->getFirstByType($customConfigType);

		if (!$customServer instanceof CustomServerInterface)
		{
			return null;
		}

		if (!$this->customServerAvailabilityProvider->isAvailableCustomServerForUse($customServer))
		{
			return null;
		}

		return $config;
	}
}
