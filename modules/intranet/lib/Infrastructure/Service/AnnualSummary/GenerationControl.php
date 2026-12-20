<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\Service\AnnualSummary;

use Bitrix\Intranet\Infrastructure\Agent\GenerateAnnualSummaryTexts;
use Bitrix\Intranet\Public\Service\AnnualSummary\AdminAccess;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;

class GenerationControl
{
	private const LOCK_NAME = 'intranet_annual_summary_texts_control';
	private readonly Connection $connection;

	public function __construct(?Connection $connection = null)
	{
		$this->connection = $connection ?? Application::getConnection();
	}

	public function getAgent(): ?array
	{
		(new AdminAccess())->assertAllowed();

		return $this->getAgents()[0] ?? null;
	}

	public function start(bool $ignoreTimeWindow = false, ?string $startAt = null): void
	{
		(new AdminAccess())->assertAllowed();
		$this->withLock(function () use ($startAt, $ignoreTimeWindow): void {
			if ($this->getAgents() !== [])
			{
				return;
			}
			$delay = $startAt === null ? 1 : $this->getDelay($startAt);
			$this->deleteCursorOption(GenerateAnnualSummaryTexts::class);
			$this->deleteCursorOption('\\' . GenerateAnnualSummaryTexts::class);
			$this->registerAgent($delay, [$ignoreTimeWindow ? 1 : 0]);
			if ($this->getAgents() === [])
			{
				throw new SystemException('Annual summary generation agent could not be registered.');
			}
		});
	}

	public function stop(): void
	{
		(new AdminAccess())->assertAllowed();
		$this->withLock(function (): void {
			foreach ($this->getAgents() as $agent)
			{
				if (!$this->deleteAgent((int)$agent['ID']))
				{
					throw new SystemException('Annual summary generation agent could not be deleted.');
				}
			}
			$this->deleteCursorOption(GenerateAnnualSummaryTexts::class);
			$this->deleteCursorOption('\\' . GenerateAnnualSummaryTexts::class);
		});
	}

	private function getAgents(): array
	{
		$result = \CAgent::GetList(['ID' => 'ASC'], [
			'MODULE_ID' => 'intranet',
			'NAME' => '%' . GenerateAnnualSummaryTexts::class . '::execAgent(%',
		]);
		$names = [];
		foreach (['', '0', '1'] as $argument)
		{
			$name = GenerateAnnualSummaryTexts::class . '::execAgent(' . $argument . ');';
			$names[] = $name;
			$names[] = '\\' . $name;
		}
		$agents = [];
		while ($agent = $result->Fetch())
		{
			if ($agent['MODULE_ID'] === 'intranet' && in_array($agent['NAME'], $names, true))
			{
				$agents[] = $agent;
			}
		}

		return $agents;
	}

	private function getDelay(string $startAt): int
	{
		$dateFormat = DateTime::getFormat();
		$isValid = false;
		foreach ([$dateFormat, str_replace(':s', '', $dateFormat)] as $format)
		{
			$parsed = date_parse_from_format($format, $startAt);
			if ($parsed['error_count'] === 0 && $parsed['warning_count'] === 0)
			{
				$isValid = true;

				break;
			}
		}
		if (!$isValid)
		{
			throw new ArgumentException('Annual summary generation start date is invalid.');
		}
		$delay = DateTime::createFromUserTime($startAt)->getTimestamp() - time();
		if ($delay <= 0)
		{
			throw new ArgumentException('Annual summary generation start date must be in the future.');
		}

		return $delay;
	}

	private function withLock(\Closure $action): void
	{
		if (!$this->connection->lock(self::LOCK_NAME, 5))
		{
			throw new SystemException('Annual summary generation control is busy.');
		}
		try
		{
			$action();
		}
		finally
		{
			$this->connection->unlock(self::LOCK_NAME);
		}
	}

	protected function registerAgent(int $delay, array $arguments): void
	{
		GenerateAnnualSummaryTexts::bind($delay, $arguments);
	}

	protected function deleteCursorOption(string $name): void
	{
		Option::delete('main.stepper.intranet', ['name' => $name]);
	}

	protected function deleteAgent(int $id): bool
	{
		return (bool)\CAgent::Delete($id);
	}
}
