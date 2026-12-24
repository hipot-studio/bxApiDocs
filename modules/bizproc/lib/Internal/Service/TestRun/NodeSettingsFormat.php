<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

/**
 * The format of an item of NODE_SETTINGS chosen by the author: settings {mode, overrides?, pin?}. An item of
 * the side effect epic is carried over when read, only where its skip or pin keeps the same meaning.
 */
final class NodeSettingsFormat
{
	private const SCHEMA_PREFIX = 'modes/2:';

	public static function schemaOf(string $type): string
	{
		return self::SCHEMA_PREFIX . mb_strtolower($type);
	}

	/**
	 * @param array{type?: mixed, schema?: mixed, settings?: mixed}|null $item the stored item of the activity
	 * @param list<string> $modes the modes the node offers, {@see NodeModePolicy::modesOf()}
	 * @return array{settings: ?array, isNew: bool, notMigrated: bool}
	 */
	public static function normalize(?array $item, string $type, array $modes): array
	{
		if ($item === null || ($item['type'] ?? null) !== $type)
		{
			return ['settings' => null, 'isNew' => true, 'notMigrated' => false];
		}

		$settings = is_array($item['settings'] ?? null) ? $item['settings'] : null;
		if (($item['schema'] ?? null) === self::schemaOf($type))
		{
			return ['settings' => $settings, 'isNew' => false, 'notMigrated' => false];
		}

		$migrated = self::migratedOf($settings, $modes);

		return ['settings' => $migrated, 'isNew' => false, 'notMigrated' => $migrated === null];
	}

	private static function migratedOf(?array $settings, array $modes): ?array
	{
		$mode = $settings['mode'] ?? null;
		if (!in_array($mode, $modes, true))
		{
			return null;
		}

		if ($mode === NodeModePolicy::MODE_SKIP)
		{
			return ['mode' => $mode];
		}

		$pin = $settings['pin'] ?? null;

		return $mode === NodeModePolicy::MODE_PIN && is_array($pin)
			? ['mode' => $mode, 'pin' => ['values' => $pin['values'] ?? [], 'portId' => $pin['portId'] ?? null]]
			: null
		;
	}
}
