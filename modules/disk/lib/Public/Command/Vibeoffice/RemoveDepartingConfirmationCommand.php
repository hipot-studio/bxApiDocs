<?php

declare(strict_types=1);

namespace Bitrix\Disk\Public\Command\Vibeoffice;

use Bitrix\Disk\Document\Vibeoffice\Box\ConnectionGuard;
use Bitrix\Disk\Document\Vibeoffice\Connection\DepartingConfirmations;
use Bitrix\Disk\Document\Vibeoffice\Connection\DepartingSources;
use Bitrix\Disk\Document\Vibeoffice\Connection\PlatformNamespace;
use Bitrix\Disk\Document\Vibeoffice\Connection\PlatformSource;
use Bitrix\Disk\Document\Vibeoffice\DocumentStateRepository;
use Bitrix\Main\Application;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Validation\ValidationResult;

final class RemoveDepartingConfirmationCommand extends AbstractCommand
{
	public function __construct(
		public readonly string $namespace,
		public readonly bool $decommissionConfirmed,
	)
	{
	}

	protected function validate(): ValidationResult
	{
		return new ValidationResult();
	}

	protected function execute(): Result
	{
		if (preg_match('/\A[0-9a-f]{64}\z/D', $this->namespace) !== 1)
		{
			return (new Result())->addError(new Error('Invalid platform namespace.', 'invalid_namespace'));
		}
		if (!$this->decommissionConfirmed)
		{
			return (new Result())->addError(new Error(
				'Decommissioning has not been confirmed.', 'decommission_not_confirmed',
			));
		}
		if (DocumentStateRepository::hasOpenTransaction(Application::getConnection()))
		{
			return (new Result())->addError(new Error('The caller has an open transaction.', 'open_transaction'));
		}

		try
		{
			return (new ConnectionGuard())->withLock(fn(): Result => $this->remove());
		}
		catch (\Throwable)
		{
			return (new Result())->addError(new Error(
				'The departing confirmation could not be removed.', 'remove_failed',
			));
		}
	}

	private function remove(): Result
	{
		$options = DepartingConfirmations::readPrimaryOptions();
		$current = PlatformNamespace::compute(
			$options['disk_vibeoffice_server'] ?? '', $options['disk_vibeoffice_webhook_secret'] ?? '',
		);
		$sources = DepartingSources::decode($options[DepartingSources::OPTION] ?? null);
		$now = time();
		foreach ($sources as $source)
		{
			if ($source->until > $now && $source->namespace === $this->namespace)
			{
				return $this->activeSource();
			}
		}
		if ($current === $this->namespace)
		{
			return $this->activeSource();
		}

		$archive = DepartingConfirmations::decode($options[DepartingConfirmations::OPTION] ?? null);
		$remainingArchive = array_filter($archive, fn(array $source): bool => $source['namespace'] !== $this->namespace);
		$remainingSources = array_values(array_filter(
			$sources, fn(PlatformSource $source): bool => $source->namespace !== $this->namespace,
		));
		if ($remainingSources === $sources && $remainingArchive === $archive)
		{
			return (new Result())->setData(['changed' => false]);
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			if ($remainingSources !== $sources)
			{
				if ($remainingSources === [])
				{
					Option::delete('disk', ['name' => DepartingSources::OPTION, 'site_id' => '']);
				}
				else
				{
					Option::set('disk', DepartingSources::OPTION, DepartingSources::encode($remainingSources));
				}
			}
			if ($remainingArchive !== $archive)
			{
				DepartingConfirmations::persist($remainingArchive);
			}
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();
			throw $exception;
		}
		finally
		{
			Application::getInstance()->getManagedCache()->clean('b_option:disk', 'b_option');
		}

		return (new Result())->setData(['changed' => true]);
	}

	private function activeSource(): Result
	{
		return (new Result())->addError(new Error('The source can still deliver webhooks.', 'active_source'));
	}
}
