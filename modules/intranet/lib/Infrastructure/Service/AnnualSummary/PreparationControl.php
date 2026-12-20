<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\Service\AnnualSummary;

use Bitrix\Intranet\Infrastructure\Agent\PrepareAnnualSummaryTexts;
use Bitrix\Intranet\Public\Service\AnnualSummary\AdminAccess;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\SystemException;

class PreparationControl
{
	public function __construct(?Connection $connection = null)
	{
	}

	public function getAgent(): ?array
	{
		(new AdminAccess())->assertAllowed();

		return $this->getAgents()[0] ?? null;
	}

	public function start(): void
	{
		(new AdminAccess())->assertAllowed();
		if ($this->getAgents() !== [])
		{
			return;
		}
		$this->deleteCursorOption(PrepareAnnualSummaryTexts::class);
		$this->deleteCursorOption('\\' . PrepareAnnualSummaryTexts::class);
		$this->registerAgent(1);
		if ($this->getAgents() === [])
		{
			throw new SystemException('Annual summary preparation agent could not be registered.');
		}
	}

	public function stop(): void
	{
		(new AdminAccess())->assertAllowed();
		foreach ($this->getAgents() as $agent)
		{
			if (!$this->deleteAgent((int)$agent['ID']))
			{
				throw new SystemException('Annual summary preparation agent could not be deleted.');
			}
		}
		$this->deleteCursorOption(PrepareAnnualSummaryTexts::class);
		$this->deleteCursorOption('\\' . PrepareAnnualSummaryTexts::class);
	}

	private function getAgents(): array
	{
		$result = \CAgent::GetList(['ID' => 'ASC'], [
			'MODULE_ID' => 'intranet',
			'NAME' => '%' . PrepareAnnualSummaryTexts::class . '::execAgent(%',
		]);
		$name = PrepareAnnualSummaryTexts::class . '::execAgent();';
		$names = [$name, '\\' . $name];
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

	protected function registerAgent(int $delay): void
	{
		PrepareAnnualSummaryTexts::bind($delay);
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
