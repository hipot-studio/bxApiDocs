<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\OfficesOnboarding;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\SystemException;

final class PortalStageStorage
{
	private const MODULE_ID = 'stafftrack';
	private const SITE_ID = '';

	private const STAGE = 'offices_onboarding_stage';
	private const STAGE1_AT = 'offices_onboarding_stage1_at';
	private const STAGE2_AT = 'offices_onboarding_stage2_at';
	private const STAGE1_RECIPIENTS = 'offices_onboarding_stage1_recipients';
	private const FIRST_OFFICE_AT = 'offices_onboarding_first_office_at';
	private const TRANSITION_DUE_AT = 'offices_onboarding_transition_due_at';

	private const KEYS = [
		self::STAGE,
		self::STAGE1_AT,
		self::STAGE2_AT,
		self::STAGE1_RECIPIENTS,
		self::FIRST_OFFICE_AT,
		self::TRANSITION_DUE_AT,
	];

	private const RECIPIENTS_SEPARATOR = ',';

	public function read(): PortalStageState
	{
		return $this->build(
			static fn(string $name): string => Option::get(self::MODULE_ID, $name, '', self::SITE_ID),
		);
	}

	public function readFresh(): PortalStageState
	{
		$values = $this->selectFromDatabase();

		return $this->build(
			static fn(string $name): string => $values[$name] ?? '',
		);
	}

	public function save(PortalStageState $state): void
	{
		$values = [
			self::STAGE => $state->stage->value,
			self::STAGE1_AT => (string)$state->stage1At,
			self::STAGE2_AT => (string)$state->stage2At,
			self::STAGE1_RECIPIENTS => implode(self::RECIPIENTS_SEPARATOR, $state->stage1Recipients),
			self::FIRST_OFFICE_AT => (string)$state->firstOfficeAt,
			self::TRANSITION_DUE_AT => (string)$state->transitionDueAt,
		];

		foreach ($values as $name => $value)
		{
			Option::set(self::MODULE_ID, $name, $value, self::SITE_ID);
		}
	}

	/**
	 * @return array<string, string>
	 * @throws SystemException
	 */
	private function selectFromDatabase(): array
	{
		$connection = Application::getConnection();
		if (!$connection instanceof Connection)
		{
			throw new SystemException('The options of the module are kept in a database');
		}

		$helper = $connection->getSqlHelper();
		$names = implode(', ', array_map(
			static fn(string $name): string => "'" . $helper->forSql($name) . "'",
			self::KEYS,
		));

		$this->useMasterOnly(true);

		try
		{
			$rows = $connection->query(
				"SELECT NAME, VALUE FROM b_option"
				. " WHERE MODULE_ID = '" . $helper->forSql(self::MODULE_ID) . "' AND NAME IN (" . $names . ")"
			);

			$values = [];
			while ($row = $rows->fetch())
			{
				$values[mb_strtolower((string)$row['NAME'])] = (string)$row['VALUE'];
			}
		}
		finally
		{
			$this->useMasterOnly(false);
		}

		return $values;
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}

	/**
	 * @param callable(string): string $value
	 */
	private function build(callable $value): PortalStageState
	{
		return new PortalStageState(
			PortalStage::tryFrom($value(self::STAGE)) ?? PortalStage::NONE,
			(int)$value(self::STAGE1_AT),
			(int)$value(self::STAGE2_AT),
			$this->parseRecipients($value(self::STAGE1_RECIPIENTS)),
			(int)$value(self::FIRST_OFFICE_AT),
			(int)$value(self::TRANSITION_DUE_AT),
		);
	}

	/**
	 * @return int[]
	 */
	private function parseRecipients(string $stored): array
	{
		$ids = array_map('intval', explode(self::RECIPIENTS_SEPARATOR, $stored));

		return array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
	}
}
