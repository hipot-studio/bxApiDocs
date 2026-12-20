<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Type\DateTime;

final class ViewProjector
{
	public function project(string $scope, array $snapshot, array $presentation = []): array
	{
		$actualAt = $this->date($snapshot['actualAt'] ?? null);
		$version = $snapshot['version'] ?? null;
		$version = is_int($version) && $version >= 0 ? $version : null;
		$fields = [
			'scope' => $scope,
			'actualAt' => $actualAt,
			'version' => $version,
		];

		$payload = $snapshot['payload'] ?? null;
		$availability = $snapshot['availability'] ?? null;
		if ($scope === 'personal' && in_array($availability, ['stale', 'unavailable'], true)
			&& isset($snapshot['displayTier']))
		{
			$fields['displayTier'] = $snapshot['displayTier'];
		}
		if ($actualAt === null || $version === null || !is_array($payload) || $payload === [])
		{
			return $fields + ['availability' => 'unavailable'];
		}

		if ($availability === 'stale' && is_array($payload['windows'] ?? null))
		{
			return $fields + ['availability' => 'stale', 'windows' => $this->historicalWindows($payload['windows'])];
		}

		if ($availability === 'fresh' && (!array_key_exists('windows', $payload) || is_array($payload['windows'])))
		{
			return $fields + $this->freshFields($scope, $payload, $snapshot['receivedAt'] ?? $actualAt, $presentation);
		}

		return $fields + ['availability' => 'unavailable'];
	}

	private function freshFields(string $scope, array $freshPayload, string $receivedAt, array $presentation): array
	{
		$windows = [];
		$exhausted = [];
		$state = 'unavailable';
		foreach ($this->windowRows($freshPayload['windows'] ?? null) as $window)
		{
			$percent = $this->percent($window['usedPercent'] ?? null);
			// Older snapshots may only contain usage.
			$status = $window['status'] ?? match (true)
			{
				$percent === null => 'unavailable',
				$percent >= 100 => 'exhausted',
				default => 'normal',
			};
			if (!in_array($status, ['normal', 'warning', 'exhausted'], true))
			{
				$status = 'unavailable';
				$percent = null;
			}
			$isBlocking = ($window['isBlocking'] ?? true) !== false && ($window['notifyOnly'] ?? false) !== true;
			$resetAt = PlatformDate::parse($window['resetAt'] ?? null);
			$windows[] = [
				'id' => $window['id'],
				'name' => is_string($window['name'] ?? null) ? $window['name'] : $window['id'],
				'usedPercent' => $percent,
				'status' => $status,
				'resetAt' => $this->formatDate($resetAt),
				'isBlocking' => $isBlocking,
			];
			if ($percent !== null && $state === 'unavailable')
			{
				$state = 'normal';
			}
			if (in_array($status, ['warning', 'exhausted'], true) && $state !== 'exhausted')
			{
				$state = 'warning';
			}
			if ($isBlocking && $status === 'exhausted')
			{
				$state = 'exhausted';
				$exhausted[] = ['id' => $window['id'], 'resetAt' => $resetAt];
			}
		}

		if (($freshPayload['state'] ?? null) === 'BLOCKED')
		{
			$state = 'blocked';
		}
		[$recoveryAt, $recoveryWindowId] = $this->recovery($exhausted, $freshPayload['blockedUntil'] ?? null);
		$personalContext = $freshPayload['personalContext'] ?? [];
		$tier = $scope === 'personal' ? ($personalContext['effectiveTier'] ?? null) : ($freshPayload['tier'] ?? null);
		$tier = is_string($tier) && $tier !== '' ? $tier : null;

		$projectedPresentation = [];
		if ($scope === 'personal')
		{
			$projectedPresentation = $this->presentation($presentation);
			if (array_key_exists('nextChargeAt', $freshPayload))
			{
				$charge = $this->presentation([
					'billingActualAt' => $receivedAt,
					'nextChargeAt' => $freshPayload['nextChargeAt'],
				]);
				$projectedPresentation['nextChargeAt'] = $charge['nextChargeAt'] ?? null;
				if ($projectedPresentation['nextChargeAt'] !== null)
				{
					$projectedPresentation['billingActualAt'] = $charge['billingActualAt'];
				}
			}
		}

		return [
			'availability' => 'fresh',
			'receivedAt' => $this->date($receivedAt),
			'tier' => $tier,
			'personalContext' => $scope === 'personal' ? [
				'effectiveTier' => $tier,
				'hasPaidSubscription' => ($freshPayload['state'] ?? null) === 'ACTIVE'
					&& is_string($freshPayload['tier'] ?? null)
					&& $freshPayload['tier'] !== ''
					&& $freshPayload['tier'] !== 'FREE',
				'hasSeat' => is_bool($personalContext['hasSeat'] ?? null) ? $personalContext['hasSeat'] : null,
				'coworkLinked' => is_bool($personalContext['coworkLinked'] ?? null) ? $personalContext['coworkLinked'] : null,
				'noBlockMode' => ($freshPayload['personalCuetNoBlockMode'] ?? null) === true,
			] : null,
			'subscription' => is_array($freshPayload['subscription'] ?? null) ? $freshPayload['subscription'] : null,
			'windows' => $windows,
			'state' => $state,
			'recoveryAt' => $recoveryAt,
			'recoveryWindowId' => $recoveryWindowId,
			'reset' => is_array($freshPayload['reset'] ?? null) ? $freshPayload['reset'] : null,
			'presentation' => $projectedPresentation,
		];
	}

	private function historicalWindows(array $percentages): array
	{
		$windows = [];
		foreach ($this->windowRows($percentages) as $window)
		{
			$windows[] = [
				'id' => $window['id'],
				'name' => $window['id'],
				'usedPercent' => $this->percent($window['usedPercent'] ?? null),
				'resetAt' => null,
				'isBlocking' => false,
			];
		}

		return $windows;
	}

	private function windowRows(mixed $windows): array
	{
		return is_array($windows) ? array_values(array_filter($windows, static fn (mixed $window): bool =>
			is_array($window) && is_string($window['id'] ?? null) && $window['id'] !== ''
		)) : [];
	}

	private function percent(mixed $value): int|float|null
	{
		return (is_int($value) || is_float($value)) && is_finite((float)$value) && $value >= 0 ? $value : null;
	}

	/** Equal instants use lexical window ids, independent of platform array order. */
	private function recovery(array $exhausted, mixed $blockedUntil): array
	{
		$latest = null;
		$windowId = null;
		foreach ($exhausted as $window)
		{
			$resetAt = $window['resetAt'];
			if ($resetAt === null)
			{
				continue;
			}
			$order = $latest === null ? 1 : PlatformDate::compare($resetAt, $latest);
			if ($order > 0 || ($order === 0 && strcmp($window['id'], $windowId) < 0))
			{
				$latest = $resetAt;
				$windowId = $window['id'];
			}
		}
		$blockedUntil = PlatformDate::parse($blockedUntil);
		if ($blockedUntil !== null && ($latest === null || PlatformDate::compare($blockedUntil, $latest) > 0))
		{
			$latest = $blockedUntil;
			$windowId = null;
		}

		return [$this->formatDate($latest), $windowId];
	}

	private function presentation(array $source): array
	{
		$result = [];
		$sourceTime = PlatformDate::parse($source['billingActualAt'] ?? null);
		$now = new DateTime();
		if ($sourceTime === null || PlatformDate::compare($sourceTime, $now) > 0
			|| PlatformDate::compare($sourceTime, (clone $now)->add('-PT300S')) < 0)
		{
			return $result;
		}

		$result['billingActualAt'] = $this->formatDate($sourceTime);
		$result['proMonthlyPrice'] = $this->money($source['proMonthlyPrice'] ?? null);
		$result['nextChargeAmount'] = $this->money($source['nextChargeAmount'] ?? null);
		$result['nextChargeAt'] = $this->date($source['nextChargeAt'] ?? null);
		$multiplier = $this->percent($source['proLimitMultiplier'] ?? null);
		$result['proLimitMultiplier'] = $multiplier !== null && $multiplier > 0 ? $multiplier : null;
		$previousTier = $source['previousTier'] ?? null;
		$result['previousTier'] = is_string($previousTier) && $previousTier !== '' ? $previousTier : null;

		return $result;
	}

	private function money(mixed $money): ?array
	{
		if (!is_array($money) || ($money['unit'] ?? null) !== 'VIBE' || !is_string($money['amount'] ?? null)
			|| preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $money['amount']) !== 1)
		{
			return null;
		}

		return ['amount' => $money['amount'], 'unit' => 'VIBE'];
	}

	private function date(mixed $value): ?string
	{
		return $this->formatDate(PlatformDate::parse($value));
	}

	private function formatDate(?DateTime $date): ?string
	{
		if ($date === null)
		{
			return null;
		}

		$fraction = rtrim($date->format('u'), '0');
		return $date->format('Y-m-d\TH:i:s') . ($fraction === '' ? '' : '.' . $fraction) . 'Z';
	}
}
