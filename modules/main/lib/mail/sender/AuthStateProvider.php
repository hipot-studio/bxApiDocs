<?php

declare(strict_types=1);

namespace Bitrix\Main\Mail\Sender;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Mail\Internal\SenderTable;
use Bitrix\Main\ORM\Fields\ExpressionField;

class AuthStateProvider
{
	public function getBySenderIds(array $ids): array
	{
		if (!CurrentUser::get()->isAdmin())
		{
			throw new AccessDeniedException();
		}

		if (count($ids) > 300)
		{
			throw new \InvalidArgumentException('Too many sender IDs.');
		}
		$ids = array_values(array_unique(array_filter($ids, static fn($id): bool => is_int($id) && $id > 0)));
		if ($ids === [])
		{
			return [];
		}

		$senders = $this->fetchSenderRows($ids);

		$result = [];
		foreach ($ids as $id)
		{
			$dto = ['status' => 'unknown', 'source' => null, 'checkedAt' => null];
			$sender = $senders[$id] ?? null;
			$state = $sender['OPTIONS']['smtpAuthState'] ?? null;
			if ($sender !== null && is_array($state) && !empty($sender['OPTIONS']['smtp']))
			{
				$generation = $sender['OPTIONS']['smtpGeneration'] ?? AuthStateService::LEGACY_GENERATION;
				if (!is_string($generation) || $generation === '')
				{
					$generation = AuthStateService::LEGACY_GENERATION;
				}
				if (($state['RESULT_KIND'] ?? null) === 'failed')
				{
					$dto['status'] = ($state['RESULT_GENERATION'] ?? null) === $generation ? 'failed' : 'pending';
					$dto['source'] = in_array($state['SOURCE'] ?? null, ['settings_check', 'diagnostic'], true)
						? $state['SOURCE'] : null;
					$dto['checkedAt'] = $this->formatCheckedAt($state['CHECKED_AT'] ?? null);
				}
			}
			$result[$id] = $dto;
		}

		return $result;
	}

	private function formatCheckedAt(mixed $checkedAt): ?string
	{
		if (
			!is_string($checkedAt)
			|| preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $checkedAt) !== 1
		)
		{
			return null;
		}

		// The recorder persists this timezone-less format in UTC.
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $checkedAt, new \DateTimeZone('UTC'));
		if ($date === false || (int)$date->format('Y') === 0 || $date->format('Y-m-d H:i:s') !== $checkedAt)
		{
			return null;
		}

		return $date->format('Y-m-d\TH:i:s\Z');
	}

	protected function fetchSenderRows(array $ids): array
	{
		$rows = SenderTable::query()->setSelect(['ID', 'RAW_OPTIONS'])
			->registerRuntimeField(new ExpressionField('RAW_OPTIONS', '%s', ['OPTIONS']))
			->whereIn('ID', $ids)->fetchAll();
		foreach ($rows as &$row)
		{
			$row['OPTIONS'] = self::decodeOptions($row['RAW_OPTIONS'] ?? null);
			unset($row['RAW_OPTIONS']);
		}
		unset($row);

		return array_column($rows, null, 'ID');
	}

	public static function decodeOptions(mixed $raw): array
	{
		if (!is_string($raw))
		{
			return [];
		}
		try
		{
			$options = @unserialize($raw, ['allowed_classes' => false]);
			return is_array($options) ? $options : [];
		}
		catch (\Throwable)
		{
			return [];
		}
	}
}
